<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Data\EntryMoveResult;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Exceptions\EntryMoveRejectedException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryPublicCounts;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowTransition;
use App\Modules\Workflow\Services\WorkflowEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * «Chuyển sang mục khác…» (board 07): ONE post leaves its content section for another one. A post
 * belongs to a section only through its main category, so the move replaces its categories with one
 * main category of the target section (facet terms stay; its meta and document facts stay, so a move
 * back finds them), and every address it has, in every language, follows: each old one answers 301
 * to the new one (RouteSync). Where the target runs an approval workflow the post may not arrive live:
 * it is taken off the website first, then sent for review by the target's own send move — the board's
 * «Chuyển và gửi duyệt». An archived post stays archived (nothing to review until someone wants it back).
 *
 * The one road that may cross sections; the editor's own save keeps a post inside its section. Every
 * check is judged on the post's locked row, in order, cheap and side-effect-free first: the target is a
 * section and category of this website; the post's state; the member's rights on the post where it is
 * (edit; publish too while it is live); the section it leaves runs no approval workflow (re-filing out
 * of one is refused everywhere); the member gives up no category outside their limits; the member may
 * file under the target category; at a governed target, a send move exists that the member's role holds.
 * The writes go through the roads that already guard them — EntryCategoryWriter (category limits, a
 * live official document's facts), TransitionEntryStatus, ApplyEntryWorkflowTransition — inside one
 * transaction: any refusal takes everything back.
 *
 * What the move dialog offers is read from this class too, so it offers only what the move takes:
 * refusalFor() (the checks on the post and the member that no target changes) and opensTo() (a section
 * the move takes a post into, from this member) are the same checks handle() makes.
 */
final readonly class MoveEntryToSection
{
    public function __construct(
        private ContentSections $sections,
        private LegalDocumentSection $legal,
        private SectionResolver $resolver,
        private EntryWorkflowResolver $workflows,
        private CategoryScopes $scopes,
        private EntryCategoryWriter $writer,
        private RouteSync $routes,
        private TransitionEntryStatus $statuses,
        private ApplyEntryWorkflowTransition $transitions,
        private CategoryPublicCounts $publicCounts,
        private CurrentSite $site,
        private WorkflowEngine $engine,
    ) {}

    /**
     * Why this member may not move this post anywhere — the checks no target changes, in the order
     * handle() makes them — as a reason key, or null when a target may take it. The post's state:
     * not_post · trashed · approved_later · change_open. The member's rights on the post where it is:
     * forbidden (no edit right, or no publish right while it is live, as its address changes and it may
     * leave the website). source_governed: the section it leaves runs an approval workflow.
     * outside_limits: a member limited to some categories, and the post has one outside them, which the
     * move would take off (a target category among them is judged by fileUnder in handle(), which
     * refuses it as outside the limits too). Reads only.
     */
    public function refusalFor(Entry $entry, User $actor): ?string
    {
        $reason = match (true) {
            $entry->type !== 'post' => 'not_post',
            $entry->trashed() => 'trashed',
            $entry->approvedForLater() => 'approved_later',
            EntryDraft::query()->where('entry_id', $entry->id)->exists() => 'change_open',
            default => null,
        };
        if ($reason !== null) {
            return $reason;
        }
        $gate = Gate::forUser($actor);
        if (! $gate->allows('update', $entry) || ($entry->status === EntryStatus::Published->value && ! $gate->allows('publish', $entry))) {
            return 'forbidden';
        }
        if ($this->workflows->forEntry($entry) !== null) {
            return 'source_governed';
        }
        if ($this->scopes->isLimited($actor)) {
            $current = $entry->taxonomies()->wherePivot('position', '<', Entry::FACET_POSITION_BASE)->pluck('taxonomies.id')->all();
            foreach ($current as $id) {
                if (! $this->scopes->coversId($actor, Cast::int($id))) {
                    return 'outside_limits';
                }
            }
        }

        return null;
    }

    /**
     * Whether the section with key $sectionKey takes a post moved by this member (the section the post
     * is in aside): a post section this website has and shows, and where an approval workflow governs it,
     * one with a send-for-review move the member's role holds. Reads one workflow per call.
     */
    public function opensTo(string $sectionKey, User $actor): bool
    {
        if (! $this->offers($sectionKey)) {
            return false;
        }
        $workflow = $this->engine->activeFor($sectionKey);

        return $workflow === null || $this->sendMoveFor($workflow, $actor) !== null;
    }

    /**
     * The target workflow's send-for-review move: the first one, in the workflow's order, from its first
     * stage to one that is neither the first nor a live one, needing no note, that the member's role
     * holds (whether they may send THIS post is judged again by the workflow road once it is filed
     * there); null when it has none.
     */
    public function sendMoveFor(Workflow $workflow, User $actor): ?WorkflowTransition
    {
        $workflow->loadMissing(['states', 'transitions']);
        $initial = $workflow->initialState();
        foreach ($workflow->transitions->sortBy('id') as $transition) {
            $to = $workflow->states->firstWhere('key', $transition->to_state);
            if ($initial !== null && $transition->from_state === $initial->key && $to !== null
                && ! $to->is_initial && ! $to->is_published && ! $transition->requires_note
                // another send move further down may be one the member's role holds
                && $actor->can($transition->required_permission)) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * @param  string  $locale  the language the member works in: the one whose version is sent for review
     *
     * @throws EntryMoveRejectedException a business refusal (its reason key)
     * @throws AuthorizationException the member may not change this post, or file it where it would go
     * @throws IncompleteLegalDocumentException a live post into the «Văn bản» section without a document's facts
     * @throws ModelNotFoundException the post is gone (purged), or is not this website's
     */
    public function handle(Entry $entry, string $sectionKey, Taxonomy $category, User $actor, string $locale): EntryMoveResult
    {
        return DB::transaction(fn (): EntryMoveResult => $this->publicCounts->track('entry_taxonomies', [$entry->id], function () use ($entry, $sectionKey, $category, $actor, $locale): EntryMoveResult {
            $locked = Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Entry::class, [$entry->id]);
            $entry->setRawAttributes($locked->getAttributes(), true);
            // read once, under the lock: every check below asks for the main category
            $entry->load('taxonomies');

            $from = $this->resolver->forEntry($entry)['key'] ?? null;
            $this->assertTarget($sectionKey, $category, $from);
            $this->assertMovable($entry, $actor);
            $this->authorizeTarget($category, $actor);
            // the category's section is $sectionKey (assertTarget): the workflow opensTo() reads
            $workflow = $this->engine->activeFor($sectionKey);
            $send = $workflow !== null
                ? ($this->sendMoveFor($workflow, $actor) ?? throw new EntryMoveRejectedException('target_forbidden'))
                : null;

            // Off the website first where the target reviews what goes on it: a live post never arrives
            // there unapproved (a post with no stage would stand at the published one).
            $offline = $workflow !== null && in_array($entry->status, [EntryStatus::Published->value, EntryStatus::Scheduled->value, EntryStatus::Pending->value], true);
            if ($offline) {
                if ($entry->status === EntryStatus::Scheduled->value) {
                    $this->statuses->unschedule($entry, $actor);
                } else {
                    $this->statuses->handle($entry, EntryStatus::Draft, $actor);
                }
            }

            $this->writer->assign($entry, [$category->id], $actor);
            // the new filing, read once for every address below (the target category's section is known already)
            $entry->load('taxonomies');
            $moved = $this->syncRoutes($entry);

            $submitted = false;
            if ($send !== null) {
                // a stage kept from a flow this post was under before means nothing here: it starts at the beginning
                if ($entry->workflow_state !== null) {
                    $entry->update(['workflow_state' => null]);
                }
                if ($entry->status === EntryStatus::Draft->value) {
                    $this->transitions->handle($entry, $this->sendLocale($entry, $locale), $actor, $send->key);
                    $submitted = true;
                }
            }

            Audit::record('cms.entry.section_moved', [
                'auditable_type' => Entry::class,
                'auditable_id' => $entry->id,
                'meta' => [
                    'from_section' => $from,
                    'to_section' => $sectionKey,
                    'category' => $category->id,
                    'routes_moved' => $moved,
                    'submitted' => $submitted,
                ],
            ]);

            return new EntryMoveResult($sectionKey, $category->id, $entry->status, $moved, $submitted);
        }));
    }

    /**
     * The target is a post section this website has and shows, not the one the post is in, and the
     * category is one of this website's post categories that files posts under that section.
     *
     * @throws EntryMoveRejectedException
     */
    private function assertTarget(string $sectionKey, Taxonomy $category, ?string $from): void
    {
        if ($sectionKey === $from || ! $this->offers($sectionKey)) {
            throw new EntryMoveRejectedException('section_unavailable');
        }
        if (! $category->exists || $category->vocabulary !== 'post_cat' || Cast::int($category->site_id) !== $this->site->id()
            || ($this->resolver->forCategory($category)['key'] ?? null) !== $sectionKey) {
            throw new EntryMoveRejectedException('category_invalid');
        }
    }

    /** A post section this website has and shows now. */
    private function offers(string $sectionKey): bool
    {
        return ! $this->legal->hides($sectionKey) && in_array($sectionKey, $this->sections->postSectionKeys(), true);
    }

    /**
     * refusalFor(), thrown: a right missing as an AuthorizationException, any other reason as the
     * business refusal.
     *
     * @throws EntryMoveRejectedException
     * @throws AuthorizationException
     */
    private function assertMovable(Entry $entry, User $actor): void
    {
        $reason = $this->refusalFor($entry, $actor);
        if ($reason === 'forbidden') {
            throw new AuthorizationException(Cast::string(__('entries.move.err_forbidden')));
        }
        if ($reason === 'outside_limits') {
            throw new AuthorizationException($this->scopes->refusal($actor));
        }
        if ($reason !== null) {
            throw new EntryMoveRejectedException($reason);
        }
    }

    /**
     * The member may file the post under the target category.
     *
     * @throws AuthorizationException
     */
    private function authorizeTarget(Taxonomy $category, User $actor): void
    {
        $response = Gate::forUser($actor)->inspect('fileUnder', [Entry::class, 'post', $category->id]);
        if ($response->denied()) {
            throw new AuthorizationException($response->message());
        }
    }

    /**
     * Every address the post has, in every language and whatever its status, moved to where its new
     * section puts it; each move records its 301. Returns how many moved.
     *
     * @throws EntryMoveRejectedException path_taken
     */
    private function syncRoutes(Entry $entry): int
    {
        $routes = SiteRoute::query()->where('entry_id', $entry->id)->orderBy('locale')->get(['id', 'locale', 'path']);
        if ($routes->isEmpty()) {
            return 0;
        }
        $slugs = $entry->translations()->whereIn('locale', $routes->pluck('locale')->all())->pluck('slug', 'locale')->all();
        $moved = 0;
        foreach ($routes as $route) {
            $slug = $slugs[$route->locale] ?? null;
            if (! is_string($slug)) {
                continue;
            }
            try {
                $path = $this->routes->sync($entry, $route->locale, $slug);
            } catch (RouteConflictException $e) {
                throw new EntryMoveRejectedException('path_taken', $e->path, $e);
            }
            if ($path !== $route->path) {
                $moved++;
            }
        }

        return $moved;
    }

    /** The language whose version is sent: the member's, or the post's first one when it has none in it. */
    private function sendLocale(Entry $entry, string $locale): string
    {
        if ($entry->translationFor($locale) !== null) {
            return $locale;
        }

        return Cast::string($entry->translations()->orderBy('id')->value('locale') ?? $locale);
    }
}
