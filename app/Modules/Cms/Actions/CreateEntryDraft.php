<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\EntryDraftTeamMismatchException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlankEntrySlug;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryDraftFields;
use App\Modules\Cms\Support\HomePages;
use App\Modules\Cms\Support\PageRules;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes ONE new page or post as a draft of the current website, on behalf of $actor, through the
 * checks and side effects of the editor's first «Lưu nháp» (Admin Entries\Editor, a new entry): a
 * road for content that does not come from the form (an import, a tool) and must not be able to do
 * more than the form.
 *
 *  - Rights: `create` before anything is read, then `fileUnder` (the member's category limits: a post
 *    only inside them, no page for a limited member), both through EntryPolicy for $actor. A cover
 *    needs the right to look into the library (`media.view`), as picking one in the editor does.
 *  - Fields cleaned as the editor cleans them (EntryDraftFields), the link made from the title and made
 *    free the editor's way when none is given (BlankEntrySlug), the body written and sanitized by the
 *    editor's own «Soạn thảo» writer (EntryProseBody: a picture that is not one of the website's
 *    library pictures is refused), then the editor's rules (EntryContentRules). A language the
 *    website has not turned on is refused. A post's category is looked up by its ulid among this
 *    website's post categories (never by its row id): an unknown one, one of another website, one
 *    deleted, or one made before categories had a ulid (its ulid still empty) is not found and is
 *    refused. A parent page on a post is refused, as a category on a page is. The cover is one of this
 *    website's library pictures, not in the Trash, held until the draft is written so a purge of the file
 *    waits; it is taken whatever the draft's language, for a new draft has no other. The cover's words
 *    without a cover are not kept.
 *  - One transaction: the plan's cap on pages and posts under its lock (EntryCap), then the entry,
 *    always a draft by $actor, a page at the end of its level under the page-tree lock (PageRules),
 *    its translation, its block image rows (EntryBlockMediaReconciler) and a post's category
 *    (EntryCategoryWriter, which checks the limits again on the write).
 *
 * As for a new draft in the editor: no address is written (a draft has none until PublishEntry), no
 * revision is recorded (only live content keeps versions), no audit row is written, and the approval
 * workflow is not moved: the draft stands at the workflow's first stage (workflow_state stays null,
 * EntryWorkflowResolver::originFor). A typed link that another item holds is kept, as the editor
 * keeps it: publishing is where RouteSync refuses it.
 *
 * Refusals: EntryDraftTeamMismatchException (the member's rights would be read for another website:
 * the permission team in use is not the current website), AuthorizationException (rights; its message
 * is the member's sentence), EntryCapReachedException (the cap, in the plan's words),
 * ValidationException (fields, keyed by column: title, slug, body, excerpt, seo_description, type,
 * locale, category_id, parent_id, seo_title, cover, cover_alt; a field that is not UTF-8 text is refused
 * under its key before it is cleaned; every refusal of the body, its size included, under `body`) and
 * PageMoveRejectedException (a parent page that is not a live page of this website, the Home page or
 * one level too deep). Holds no state.
 *
 * What the caller must do first, because the admin's routes do it for the editor and this class does
 * not repeat it:
 *  - run it inside the website's context (Tenancy::enter), and only for a website that may be
 *    changed now: one that is paused, closed or archived is the caller's to turn away;
 *  - open one Tenancy::enter per item, never one around a whole batch: the cap's lock and the page
 *    tree's lock are held to the end of the caller's transaction, so one enter around a batch keeps
 *    every editor of the website from saving until the batch ends;
 *  - in a long-lived worker (a queue job, a command that runs many items), call PlatformAccess's
 *    forgetMemo() at the start of each job: it remembers who is a platform super_admin or operator,
 *    and only the end of a web request clears it, so a role taken away would otherwise still count.
 *
 * The member's roles and direct rights are read again on every call (the ones the User object holds
 * are dropped first), so a User object already used for another website answers with this website's
 * rights.
 */
final readonly class CreateEntryDraft
{
    public function __construct(
        private CurrentSite $site,
        private SiteLocale $locales,
        private EntryDraftFields $fields,
        private BlankEntrySlug $blankSlug,
        private EntryCap $cap,
        private EntryCategoryWriter $categories,
        private EntryBlockMediaReconciler $media,
        private MediaUrlResolver $mediaUrls,
    ) {}

    /**
     * @throws EntryDraftTeamMismatchException
     * @throws AuthorizationException
     * @throws EntryCapReachedException
     * @throws ValidationException
     * @throws PageMoveRejectedException
     */
    public function handle(EntryDraftData $data, User $actor): Entry
    {
        $siteId = $this->site->id();
        $gate = EntryDraftFields::gateFor($actor, $siteId);
        if (! $gate->allows('create', Entry::class)) {
            throw new AuthorizationException(__('entries.err_create_forbidden'));
        }

        EntryDraftFields::refuseBadEncoding([
            'type' => $data->type, 'locale' => $data->locale, 'title' => $data->title, 'slug' => $data->slug,
            'body' => $data->bodyHtml, 'excerpt' => $data->excerpt, 'seo_description' => $data->seoDescription,
            'category_id' => $data->categoryUlid, 'parent_id' => $data->parentUlid,
            'seo_title' => $data->seoTitle, 'cover' => $data->coverUrl, 'cover_alt' => $data->coverAlt,
        ]);
        $cover = PlainText::line($data->coverUrl);
        if ($cover !== '' && ! $gate->allows('media.view')) {
            throw new AuthorizationException(__('entries.err_cover_forbidden'));
        }
        $type = $data->type;
        $locale = $data->locale;
        if (! in_array($type, ['page', 'post'], true)) {
            throw ValidationException::withMessages(['type' => __('validation.in', ['attribute' => 'type'])]);
        }
        if (! $this->locales->isEnabled($locale)) {
            throw ValidationException::withMessages(['locale' => __('entries.change_err_locale_disabled')]);
        }
        // the category read by its ulid in this website only (its scope and row security): another
        // website's is not found, nor one whose ulid is still empty
        $categoryUlid = $data->categoryUlid;
        $category = $type === 'post' && $categoryUlid !== null && Str::isUlid($categoryUlid)
            ? Taxonomy::query()->with('translations')->where('vocabulary', 'post_cat')->where('ulid', $categoryUlid)->first()
            : null;

        $text = $this->fields->clean($data);
        if ($text['slug'] === '') {
            $text['slug'] = $this->blankSlug->make($this->unsaved($type, $category), $locale, $text['title']);
        }
        $blocks = $this->fields->blocks($data->bodyHtml);
        $this->fields->check(
            $text,
            $blocks,
            ['category_id' => $categoryUlid, 'parent_id' => $data->parentUlid],
            [
                'category_id' => $type === 'post'
                    ? ['required', static function (string $attribute, mixed $value, Closure $fail) use ($category): void {
                        if (! $category instanceof Taxonomy) {
                            $fail(__('entries.category_invalid'));
                        }
                    }]
                    : ['prohibited'],
                // a post has no parent page (a page with none is a top-level page)
                'parent_id' => $type === 'post' ? ['prohibited'] : [],
            ],
            [
                'category_id.required' => __('entries.category_required'),
                'category_id.prohibited' => __('entries.category_invalid'),
                'parent_id.prohibited' => __('entries.post_parent_refused'),
            ],
        );

        // what is written must lie inside the member's category limits (a page has no category, so a
        // limited member writes no page)
        $filing = $gate->inspect('fileUnder', [Entry::class, $type, $category?->id]);
        if ($filing->denied()) {
            throw new AuthorizationException($filing->message());
        }

        /** @var Entry $entry */
        $entry = DB::transaction(function () use ($siteId, $type, $locale, $category, $actor, $data, $text, $blocks, $cover): Entry {
            // the plan's cap on pages and posts (the free trial's): its lock first, held to the transaction's end
            $full = $this->cap->refusal($type);
            if ($full !== null) {
                throw new EntryCapReachedException($full);
            }
            $coverId = $cover === '' ? null : $this->cover($cover);
            $fields = [
                'type' => $type,
                'status' => 'draft',
                'author_id' => $actor->id,
                'meta' => [],
                'cover_media_id' => $coverId,
            ];
            $entry = $type === 'page'
                ? $this->createInTree($siteId, $fields, $data->parentUlid)
                : Entry::query()->create($fields);

            $entry->translations()->create(EntryDraftFields::columns($locale, $text, $blocks, $coverId !== null));
            // block image usage, so the library's «where is this used» finds the draft
            $this->media->reconcile($entry);
            if ($category instanceof Taxonomy) {
                $this->categories->assign($entry, [(int) $category->id], $actor);
            }

            return $entry;
        });

        return $entry;
    }

    /**
     * The library picture of this website an address names (as a picture in the body is named), locked FOR
     * KEY SHARE until the draft is written.
     *
     * @throws ValidationException
     */
    private function cover(string $address): int
    {
        $key = $this->mediaUrls->keyFromUrl($address);
        $id = MediaRefs::looksLikeKey($key)
            ? Media::query()->where('storage_key', $key)->where('mime', 'like', 'image/%')->lock('for key share')->value('id')
            : null;
        if ($id === null) {
            throw ValidationException::withMessages(['cover' => __('entries.err_cover_foreign')]);
        }

        return Cast::int($id);
    }

    /**
     * The entry not written yet, as the editor composes its public path for a blank link: its type, and
     * a post's picked category as its main one.
     */
    private function unsaved(string $type, ?Taxonomy $category): Entry
    {
        $entry = new Entry(['type' => $type]);
        if ($type === 'post') {
            $categories = new EloquentCollection;
            if ($category instanceof Taxonomy) {
                $category->setRelation('pivot', (new Pivot)->forceFill(['position' => 0]));
                $categories->push($category);
            }
            $entry->setRelation('taxonomies', $categories);
        }

        return $entry;
    }

    /**
     * A new page in the site's page tree, as the editor makes one: the page-tree lock first (after the
     * cap's), then the page made the last of the top-level pages, or, under the named parent, the parent
     * read again and checked (a live page of this website, not the Home page, with room for one more
     * level) and the page made the last of its sub-pages.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws PageMoveRejectedException
     */
    private function createInTree(int $siteId, array $fields, ?string $parentUlid): Entry
    {
        PageRules::lock($siteId);
        if ($parentUlid === null) {
            $last = Entry::query()->where('type', 'page')->whereNull('parent_id')->max('position');

            return Entry::query()->create($fields + ['position' => $last === null ? 0 : Cast::int($last) + 1]);
        }
        $parent = Str::isUlid($parentUlid) ? Entry::query()->where('ulid', $parentUlid)->where('type', 'page')->first() : null;
        if (! $parent instanceof Entry) {
            throw new PageMoveRejectedException('parent_invalid');
        }
        if (HomePages::is($parent)) {
            throw new PageMoveRejectedException('parent_home');
        }
        if (PageRules::levelOf($parent) + 1 > PageRules::MAX_DEPTH) {
            throw new PageMoveRejectedException('too_deep');
        }
        $last = Entry::query()->where('type', 'page')->where('parent_id', $parent->id)->max('position');

        return Entry::query()->create($fields + ['parent_id' => $parent->id, 'position' => $last === null ? 0 : Cast::int($last) + 1]);
    }
}
