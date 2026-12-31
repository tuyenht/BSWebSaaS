<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Exceptions\EntryDraftTeamMismatchException;
use App\Modules\Cms\Exceptions\EntryLanguageRejectedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\BlankEntrySlug;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\EntryDraftFields;
use App\Modules\Cms\Support\HomePages;
use App\Modules\Cms\Support\ScheduledSubPages;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes ONE more language of a page or post that was never on the website, on behalf of $actor, as
 * the editor's language tab does on its first «Lưu nháp»: for content that does not come from the form
 * (CreateEntryDraft writes the first language). Called once per language, any number of them.
 *
 *  - The entry's row is locked first, as every writer of an entry locks it, and judged as it is then:
 *    the member's right to edit it (EntryPolicy::update, the category limits with it), then that the
 *    website's plan gives the post's section (SectionWrites), then that it is a draft with no publish
 *    date and no address yet, and has no text in this language. Two calls for one language write one
 *    row; the second is refused. An entry published, moved along its approval workflow or sent to
 *    the Trash meanwhile is refused.
 *  - The language is one the website has turned on; the text is cleaned, checked and stored as a new
 *    draft's is (EntryDraftFields). A post must have a main category, as the editor asks.
 *  - An empty link is made from the title and made free under the entry's own path in this language
 *    (BlankEntrySlug). The Home page's link is the website's root in every language, whatever was sent,
 *    unless another page holds the root in this language.
 *  - The link is not written while it would change the address of a scheduled page under the page that
 *    $actor may not publish (ScheduledSubPages::heldBy()), as in the editor.
 *
 * The entry itself is not written: its cover, category, place and edit time stay. It is already counted
 * in the plan's pages and posts, so the cap is not asked. As for any draft: no address, no revision, no
 * audit row, no move in the approval workflow.
 *
 * Refusals: EntryDraftTeamMismatchException, AuthorizationException (SectionReadOnlyException is one),
 * EntryLanguageRejectedException (where the entry stands), ValidationException (locale, title, slug, body,
 * excerpt, seo_title, seo_description, cover_alt, category_id). Holds no state. What the caller does first is what
 * CreateEntryDraft asks: the website's context, one Tenancy::enter per call, PlatformAccess's
 * forgetMemo() at the start of a job.
 */
final readonly class AddEntryLanguageDraft
{
    public function __construct(
        private CurrentSite $site,
        private SiteLocale $locales,
        private EntryDraftFields $fields,
        private BlankEntrySlug $blankSlug,
        private EntryBlockMediaReconciler $media,
        private ScheduledSubPages $scheduledSubPages,
    ) {}

    /**
     * @throws EntryDraftTeamMismatchException
     * @throws AuthorizationException
     * @throws SectionReadOnlyException the plan does not give the section the post is in
     * @throws EntryLanguageRejectedException
     * @throws ValidationException
     */
    public function handle(Entry $entry, EntryLanguageDraftData $data, User $actor): EntryTranslation
    {
        $gate = EntryDraftFields::gateFor($actor, $this->site->id());
        EntryDraftFields::refuseBadEncoding([
            'locale' => $data->locale, 'title' => $data->title, 'slug' => $data->slug, 'body' => $data->bodyHtml,
            'excerpt' => $data->excerpt, 'seo_title' => $data->seoTitle, 'seo_description' => $data->seoDescription,
            'cover_alt' => $data->coverAlt,
        ]);

        return DB::transaction(function () use ($entry, $data, $actor, $gate): EntryTranslation {
            // the lock first, then every question on the row as it is now (this website's rows only)
            $stored = Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->first()
                ?? throw new EntryLanguageRejectedException('gone');
            app(CategoryScopes::class)->forgetReach();   // the member's limits as they are now, not as the screen read them
            if (! $gate->allows('update', $stored)) {
                throw new AuthorizationException(__('entries.err_update_forbidden'));
            }
            app(SectionWrites::class)->guard($stored);
            self::refuseUnlessNewDraft($stored);

            $locale = $data->locale;
            if (! $this->locales->isEnabled($locale)) {
                throw ValidationException::withMessages(['locale' => __('entries.change_err_locale_disabled')]);
            }
            if (EntryTranslation::query()->where('entry_id', $stored->id)->where('locale', $locale)->exists()) {
                throw new EntryLanguageRejectedException('language_exists');
            }
            if ($stored->type === 'post') {
                // the main category decides the path before the link
                $stored->load('taxonomies.translations');
                if ($stored->primaryCategory() === null) {
                    throw ValidationException::withMessages(['category_id' => __('entries.category_required')]);
                }
            }

            $text = $this->fields->clean($data);
            $text['slug'] = $this->link($stored, $locale, $text['slug'], $text['title']);
            $blocks = $this->fields->blocks($data->bodyHtml);
            $this->fields->check($text, $blocks);
            $below = $this->scheduledSubPages->heldBy($stored, $actor, [$locale => $text['slug']]);
            if ($below !== null) {
                throw new EntryLanguageRejectedException('subpage_scheduled', $below);
            }

            $hasCover = EntryCover::identity($stored->cover_media_id, $stored->meta) !== '';
            $translation = $stored->translations()->create(EntryDraftFields::columns($locale, $text, $blocks, $hasCover));
            // block image usage, so the library's «where is this used» finds this language's pictures
            $this->media->reconcile($stored);

            return $translation;
        });
    }

    /**
     * A draft with no publish date and no address: an entry that was on the website keeps its address, one put
     * back to a draft from the list its date too, and a page from a content pack has its address while it is
     * a draft.
     *
     * @throws EntryLanguageRejectedException
     */
    private static function refuseUnlessNewDraft(Entry $entry): void
    {
        $reason = match (true) {
            $entry->trashed() => 'trashed',
            $entry->status === 'published' => 'live',
            $entry->status !== 'draft' => 'not_draft',
            $entry->published_at !== null, SiteRoute::query()->where('entry_id', $entry->id)->exists() => 'has_address',
            default => null,
        };
        if ($reason !== null) {
            throw new EntryLanguageRejectedException($reason);
        }
    }

    private function link(Entry $entry, string $locale, string $slug, string $title): string
    {
        if (HomePages::is($entry) && ! self::rootTaken($entry, $locale)) {
            return PathBuilder::HOME_SLUG;
        }

        return $slug !== '' ? $slug : $this->blankSlug->make($entry, $locale, $title);
    }

    /** Whether another page holds the website's root in this language (a post's `home` sits under its category). */
    private static function rootTaken(Entry $entry, string $locale): bool
    {
        return EntryTranslation::query()->where('locale', $locale)->where('entry_id', '!=', $entry->id)
            ->whereIn('entry_id', Entry::query()->select('id')->where('type', 'page'))
            ->whereIn('slug', [PathBuilder::HOME_SLUG, ''])->exists();
    }
}
