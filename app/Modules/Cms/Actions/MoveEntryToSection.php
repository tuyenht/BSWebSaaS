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
use App\Modules\Cms\Support\SectionWrites;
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
 * file under the target category; at a governed target, a send move exists that the member's role holds,
 * the member holds the publish right for a scheduled or waiting post, and no language but the one sent
 * stands published or waiting for approval.
 * The writes go through the roads that already guard them — EntryCategoryWriter (category limits, a
 * live official document's facts), TransitionEntryStatus, ApplyEntryWorkflowTransition — inside one
 * transaction: any refusal takes everything back.
 *
 * At a governed target the review covers one language, and with it the default language's text when that
 * was never on the website (DefaultLanguageText; ApplyEntryWorkflowTransition takes it along): the send
 * move puts the language sent at the review stage, and the approval makes the post live with every language whose own status says
 * published. So a language whose own status says published or waiting, other than the one sent, is
 * refused there (languages_live): it would go live at its new address without anyone reviewing it. A
 * post's own status leaves its languages' statuses as they were (TransitionEntryStatus), so an archived
 * post can keep a language marked published; such a post sends nothing (it stays archived), and is
 * refused while any language of it is so marked. The engine takes one send move per post (its stage is
 * the post's), so the other languages cannot be sent alongside.
 *
 * What the move dialog offers is read from this class too, so it offers only what the move takes:
 * refusalFor() (the checks on the post and the member that no target changes) and sectionsFor() (the
 * sections the move takes this post into, from this member, and those it refuses for a reason of the
 * post's own state) are the same checks handle() makes.
 */
final readonly class MoveEntryToSection
{
    /** The statuses a move into a governed section takes off the website before it sends the post for review. */
    private const array TAKEN_OFF = [EntryStatus::Published->value, EntryStatus::Scheduled->value, EntryStatus::Pending->value];

    /** A language with one of these statuses goes live with the post's approval (or is waiting for one). */
    private const array STANDING = [EntryStatus::Published->value, EntryStatus::Pending->value];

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
        private SaveEntryDraft $changes,
    ) {}

    /**
     * Why this member may not move this post anywhere — the checks no target changes, in the order
     * handle() makes them — as a reason key, or null when a target may take it. The post's state:
     * not_post · trashed · approved_later · change_open. The member's rights on the post where it is:
     * forbidden (no edit right, or no publish right while it is live, as its address changes and it may
     * leave the website) · scheduled_later (scheduled, and not theirs to publish). source_governed: the section it leaves runs an approval workflow.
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
        if ($this->changes->scheduleLock($entry, $actor) !== null) {
            return 'scheduled_later';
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
     * How this website's post sections stand to this post moved by this member, keys in menu order (the
     * section the post is in not left out: the dialog leaves it out).
     *
     * open: they take it — post sections this website has and shows, and where an approval workflow
     * governs one, only with a send-for-review move the member's role holds and none of governed()'s
     * refusals. refused: an approval workflow governs them and the member's role holds a send move
     * there, but governed() refuses, for the reason in refusal (one for all of them; null when none).
     * A section left out for any other reason is in neither list.
     *
     * The website's sections are read once, one workflow per section, the post's languages once when a
     * section is governed. Reads only.
     *
     * @param  string  $locale  the language the member works in (handle()'s)
     * @return array{open: list<string>, refused: list<string>, refusal: ?string}
     */
    public function sectionsFor(Entry $entry, User $actor, string $locale): array
    {
        $governedRefusal = null;
        $open = [];
        $refused = [];
        foreach ($this->sections->postSectionKeys() as $key) {
            if ($this->legal->hides($key) || app(SectionWrites::class)->closed($key)) {
                continue;
            }
            $workflow = $this->engine->activeFor($key);
            if ($workflow !== null) {
                if ($this->sendMoveFor($workflow, $actor) === null) {
                    continue;
                }
                $governedRefusal ??= [$this->governed($entry, $actor, $locale)['refusal']];
                if ($governedRefusal[0] !== null) {
                    $refused[] = $key;

                    continue;
                }
            }
            $open[] = $key;
        }

        return ['open' => $open, 'refused' => $refused, 'refusal' => $governedRefusal[0] ?? null];
    }

    /**
     * The target workflow's send-for-review move: the first one, in the workflow's order, from its first
     * stage to one that is neither the first, nor a live one, nor an end of the line (a «Lưu trữ» takes
     * the post off, it sends nothing for review), needing no note, that the member's role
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
                && ! $to->is_initial && ! $to->is_published && ! $to->is_terminal && ! $transition->requires_note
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
            $this->resolver->flush();   // the section the post is in now, and the member's limits: not as the screen read them
            $this->scopes->forgetReach();

            $from = $this->resolver->forEntry($entry)['key'] ?? null;
            $this->assertTarget($sectionKey, $category, $from);
            $this->assertMovable($entry, $actor);
            $this->authorizeTarget($category, $actor);
            app(SectionWrites::class)->guardFiling($entry, [$category->id]);   // out of a section the plan does not give, never into one
            // the category's section is $sectionKey (assertTarget): the workflow sectionsFor() reads
            $workflow = $this->engine->activeFor($sectionKey);
            $send = $workflow !== null
                ? ($this->sendMoveFor($workflow, $actor) ?? throw new EntryMoveRejectedException('target_forbidden'))
                : null;
            // the language sent for review, judged with the refusal on the row as it is, before any write
            $sent = null;
            if ($workflow !== null) {
                ['refusal' => $refused, 'sent' => $sent] = $this->governed($entry, $actor, $locale);
                if ($refused === 'forbidden') {
                    throw new AuthorizationException(Cast::string(__('entries.move.err_forbidden')));
                }
                if ($refused !== null) {
                    throw new EntryMoveRejectedException($refused);
                }
            }

            // Off the website first where the target reviews what goes on it: a live post never arrives
            // there unapproved (a post with no stage would stand at the published one).
            $offline = $workflow !== null && in_array($entry->status, self::TAKEN_OFF, true);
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
                if ($sent !== null) {
                    $this->transitions->handle($entry, $sent, $actor, $send->key);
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

    /**
     * At a governed section, judged before anything is written: why it may not take this post from this
     * member (refusal, null when it may), and the language the move sends for review (sent, null when it
     * sends none). The one source of both for handle() and sectionsFor(). Reads the post's languages once.
     *
     * sent: a post the move leaves a draft (a draft, or one it takes off the website) sends one language:
     * the only one standing (published or waiting) when exactly one does, else the member's (sendLocale).
     * Any other post (archived, or a retired status) sends none: it keeps its status.
     *
     * refusal, in order: forbidden, a scheduled or waiting post is taken off its schedule or its wait
     * first, which is the publish right's (TransitionEntryStatus); a live one needs it already
     * (refusalFor). languages_live, a language other than the one sent (any, when none is) stands
     * published or waiting: the approval would put it live unreviewed (see the class).
     *
     * @return array{refusal: ?string, sent: ?string}
     */
    private function governed(Entry $entry, User $actor, string $locale): array
    {
        if (in_array($entry->status, [EntryStatus::Scheduled->value, EntryStatus::Pending->value], true)
            && ! Gate::forUser($actor)->allows('publish', $entry)) {
            return ['refusal' => 'forbidden', 'sent' => null];
        }
        $languages = $this->languages($entry);
        $standing = array_keys(array_filter($languages, static fn (string $status): bool => in_array($status, self::STANDING, true)));
        $sent = null;
        if ($entry->status === EntryStatus::Draft->value || in_array($entry->status, self::TAKEN_OFF, true)) {
            $sent = count($standing) === 1 ? $standing[0] : $this->sendLocale($languages, $locale);
        }
        foreach ($standing as $language) {
            if ($language !== $sent) {
                return ['refusal' => 'languages_live', 'sent' => $sent];
            }
        }

        return ['refusal' => null, 'sent' => $sent];
    }

    /**
     * The post's languages, each with its own status, in the order they were written.
     *
     * @return array<string, string>
     */
    private function languages(Entry $entry): array
    {
        $statuses = [];
        foreach ($entry->translations()->orderBy('id')->get(['locale', 'status']) as $translation) {
            $statuses[Cast::string($translation->locale)] = Cast::string($translation->status);
        }

        return $statuses;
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

    /**
     * The language whose version is sent: the member's, or the post's first one when it has none in it.
     *
     * @param  array<string, string>  $languages  languages()
     */
    private function sendLocale(array $languages, string $locale): string
    {
        return isset($languages[$locale]) ? $locale : (array_key_first($languages) ?? $locale);
    }
}
