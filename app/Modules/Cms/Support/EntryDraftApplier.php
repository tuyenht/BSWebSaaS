<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Writes a pending change's content onto its entry (design.md §8): the primary category first, so
 * a live post's new address is composed under it, then each language — in locale order, never the
 * order jsonb returns — through EntryContentWriter, which holds the editor's checks and side
 * effects (route + 301 on a live slug change, block media usage). A changed category moves every
 * live language's address.
 *
 * On a live entry every language the change carries goes live with it, one that was still a draft
 * included: what the reviewer approved is what visitors get, and a live entry offers no other way
 * to publish a language. Otherwise it never touches a status, records no revision and does not
 * delete the change: approving, applying and folding differ exactly there, so each caller decides. Runs in the caller's
 * transaction, after the caller locked the entry row.
 *
 * @phpstan-type AppliedChange array{locales: list<string>, all_locales: bool, translations: list<EntryTranslation>, dropped_media: int, skipped: list<string>, skipped_kind: string|null}
 */
final readonly class EntryDraftApplier
{
    /** The shared fields a revision snapshot carries (the category is written separately; a page's kind only when the change holds one). */
    private const array SNAPSHOT_SHARED = ['template_override', 'cover_media_id', 'meta', 'page_kind'];

    public function __construct(
        private EntryContentWriter $writer,
        private EntryWorkflowResolver $workflows,
        private RouteSync $routes,
        private SiteLocale $siteLocales,
        private EntryCategoryWriter $categories,
        private PageCap $pages,
    ) {}

    /**
     * Apply the change. Strict (approving, applying): content that no longer passes the checks, or
     * a language the site has switched off since, refuses the whole change. Lenient (folding into
     * content that is leaving the website): such a language, or such a category, is skipped and
     * reported, so taking content offline never fails on it. `skipped_kind` is the page's kind the change
     * held and the plan's number of pages left out (PageCap::staysLegal), null when none was.
     *
     * `all_locales` is true when a field every language shares (template, cover, meta, a page's kind, category)
     * changed — the caller then records every language's revision.
     *
     * $actor is the person whose decision puts the change in: a new primary category must lie
     * inside their category limits as well (the current one is their policy check's business), and
     * secondary categories outside them stay (EntryCategoryWriter). Null when no person acts.
     *
     * $keepLinks is the link to write in a language instead of the change's own (EntryDraftFolder).
     *
     * @param  array<string, string>  $keepLinks
     * @return AppliedChange
     *
     * @throws EntryDraftRejectedException content_invalid|category_governed|locale_disabled (strict only)
     * @throws AuthorizationException the new category lies outside the actor's limits (strict only)
     * @throws EntryCapReachedException the change would make one page more than the plan holds (strict, a person acting)
     * @throws RouteConflictException a new address of live content belongs to other content
     */
    public function apply(Entry $entry, EntryDraft $change, bool $lenient = false, ?User $actor = null, array $keepLinks = []): array
    {
        $shared = $change->content['shared'] ?? [];
        $locales = $change->content['locales'];
        ksort($locales, SORT_STRING);

        $categoryChanged = false;
        try {
            $categoryChanged = $this->applyCategory($entry, $shared['primary_category_id'] ?? null, $actor);
        } catch (EntryDraftRejectedException|AuthorizationException $refused) {
            if (! $lenient) {
                throw $refused;
            }
        }

        $snapshotShared = array_intersect_key($shared, array_flip(self::SNAPSHOT_SHARED));
        // a legal text the change makes an ordinary page is one more page of the website's own: over the
        // plan's number a person's approval is refused, and what no person decides now (content leaving the
        // website, a scheduled time) goes on with the page's kind left as it is, the picked one reported
        $skippedKind = null;
        if (array_key_exists('page_kind', $snapshotShared)) {
            $kind = is_string($snapshotShared['page_kind']) ? PageKind::tryFrom($snapshotShared['page_kind']) : null;
            if ($lenient || $actor === null) {
                if ($this->pages->staysLegal($entry, $kind)) {
                    $skippedKind = ($kind ?? PageKind::Standard)->value;
                    unset($snapshotShared['page_kind']);
                }
            } elseif (($refusal = $this->pages->refusalOfKind($entry, $kind)) !== null) {
                throw new EntryCapReachedException($refusal);
            }
        }
        $sharedChanged = false;
        $written = [];
        $applied = [];
        // the language whose picture is written (EntryShareImage::setBy); a named one drops the others' own
        $shareFrom = EntryShareImage::setBy($change);
        $named = is_string($shared['share_from'] ?? null);
        $shareGone = false;
        $skipped = [];
        $dropped = 0;

        foreach ($locales as $locale => $text) {
            $locale = (string) $locale;

            if (! $this->siteLocales->isEnabled($locale)) {
                if (! $lenient) {
                    throw new EntryDraftRejectedException('locale_disabled');
                }
                $skipped[] = $locale;

                continue;
            }
            if (isset($keepLinks[$locale])) {
                $text['slug'] = $keepLinks[$locale];
            }

            $content = $this->writer->read(
                ['v' => RecordEntryRevision::FORMAT] + $snapshotShared + array_intersect_key($text, array_flip(EntryDraft::LOCALE_FIELDS)),
                $entry->type,
                is_string($entry->template_override) ? $entry->template_override : null,
                // A stored change is never this request's input: a layout that no longer fits is dropped, not refused.
                true,
                EntryContentRules::storedRefs($entry->ulid),
            );

            if ($content === null) {
                if (! $lenient) {
                    throw new EntryDraftRejectedException('content_invalid');
                }
                $skipped[] = $locale;

                continue;
            }

            // a language that writes no picture brings none, so a missing one is not counted
            $setsShare = $locale === $shareFrom;
            if (! $setsShare) {
                $content['og_image_id'] = null;
            }
            $picked = $content['og_image_id'];
            [$content, $droppedHere] = $this->writer->withoutMissingMedia($content);
            $gone = $picked !== null && $content['og_image_id'] === null;
            $shareGone = $shareGone || $gone;
            $result = $this->writer->write($entry, $locale, $content, $setsShare, $gone);

            if ($entry->status === 'published' && $result['translation']->status !== 'published') {
                $result['translation']->update(['status' => 'published']);
                $this->routes->sync($entry, $locale, $result['translation']->slug);
                // a language going live here: the page's sub-pages follow its address in it
                $this->routes->syncSubPagesOf($entry, $locale);
            }

            $dropped += $droppedHere;
            $sharedChanged = $sharedChanged || $result['shared_changed'];
            $written[] = $result['translation'];
            $applied[] = $locale;
        }

        // set or removed, even to what that language already stored: the other versions drop their own
        // (a picture that left the library is not a removal)
        if ($named && ! $shareGone && in_array($shareFrom, $applied, true) && EntryShareImage::clearOthers($entry, (string) $shareFrom)) {
            $sharedChanged = true;
        }

        // The post's address is composed under its primary category: a new category moves every
        // live language, including those the change did not edit (a no-op where the permalink
        // pattern does not use the category).
        if ($categoryChanged && $entry->status === 'published') {
            foreach ($entry->translations()->where('status', 'published')->orderBy('locale')->get() as $translation) {
                $this->routes->sync($entry, $translation->locale, $translation->slug);
            }
        }

        return [
            'locales' => $applied,
            'all_locales' => $sharedChanged || $categoryChanged,
            'translations' => $written,
            'dropped_media' => $dropped,
            'skipped' => $skipped,
            'skipped_kind' => $skippedKind,
        ];
    }

    /**
     * A post may be filed under any post category, but one an active workflow governs may not be
     * re-filed out of that workflow's section — the same rule the editor applies, since the section
     * decides which workflow approves the post.
     *
     * @throws EntryDraftRejectedException content_invalid (not a post category) · category_governed
     */
    public function assertCategory(Entry $entry, int $categoryId): void
    {
        $target = Taxonomy::query()->whereKey($categoryId)->where('vocabulary', 'post_cat')->first()
            ?? throw new EntryDraftRejectedException('content_invalid');

        $current = $this->workflows->forEntry($entry);
        if ($current !== null && $this->workflows->forCategory($target)?->id !== $current->id) {
            throw new EntryDraftRejectedException('category_governed');
        }
    }

    /**
     * File the post under the change's primary category when it differs; returns whether it did.
     * A change holds the main category only: the post's other categories stay, after the new main
     * one, and a promoted secondary keeps the old main among them (EntryDraft::filingUnder).
     *
     * @throws EntryDraftRejectedException see assertCategory()
     * @throws AuthorizationException the category lies outside the actor's limits
     */
    private function applyCategory(Entry $entry, mixed $categoryId, ?User $actor): bool
    {
        if ($entry->type !== 'post' || ! is_int($categoryId) || $categoryId <= 0) {
            return false;
        }

        if ($entry->primaryCategory()?->id === $categoryId) {
            return false;
        }

        $this->assertCategory($entry, $categoryId);
        $stored = $entry->taxonomies()
            ->wherePivot('position', '<', Entry::FACET_POSITION_BASE)
            ->orderByPivot('position')->pluck('taxonomies.id')
            ->map(static fn (mixed $id): int => Cast::int($id))
            ->all();
        $this->categories->assign($entry, EntryDraft::filingUnder(array_values($stored), $categoryId), $actor);

        return true;
    }
}
