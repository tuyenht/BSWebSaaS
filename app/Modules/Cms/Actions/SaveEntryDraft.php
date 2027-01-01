<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryContentWriter;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\EntryDraftApplier;
use App\Modules\Cms\Support\EntryNotifier;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Saves an edit of live content into the entry's one pending change instead of onto the website
 * (design.md §8): only an approval (workflow on) or a publisher applying it (workflow off) changes
 * what visitors see. Guarded like an edit (EntryPolicy::update).
 *
 * The change holds whole languages: the first save of a language copies what is live and lays the
 * edit over it, so applying later writes exactly what the editor showed. Fields every language
 * shares (template, cover, meta, primary category) are held once. Live rows are never written and
 * no revision is recorded — nothing reached visitors.
 *
 * A change that was sent for review is what the reviewer reads, so it cannot be edited until it is
 * returned (change_locked). The entry row is locked before the change is read, so two saves, or a
 * save and an approval, queue instead of both reading the old change.
 */
final readonly class SaveEntryDraft
{
    public function __construct(
        private EntryWorkflowResolver $workflows,
        private EntryDraftApplier $applier,
        private EntryContentWriter $writer,
        private EntryNotifier $notifier,
        private SiteLocale $locales,
    ) {}

    /**
     * Whether a save by $actor must go into the pending change rather than onto the website: the
     * entry is live, and an approval workflow governs it, or it already has a pending change (which
     * would otherwise overwrite the save when applied), or $actor may not publish (only the
     * publish right or an approval changes what visitors see).
     */
    public function holdsBack(Entry $entry, User $actor): bool
    {
        if ($entry->status !== 'published' || $entry->trashed()) {
            return false;
        }

        return $this->workflows->forEntry($entry) !== null
            || EntryDraft::query()->where('entry_id', $entry->id)->exists()
            || ! Gate::forUser($actor)->allows('publish', $entry);
    }

    /**
     * Why $actor may not write to a scheduled entry until its schedule is cancelled, or null when they may
     * (also for anything not scheduled). It is cleared to go live, in every language, as it is stored:
     * `approved_later` when an approval cleared it (Entry::approvedForLater(): nobody writes to it),
     * `scheduled_later` when $actor may not publish it. The one rule every write to an entry's content asks, on
     * the row as it is under its lock; the sentence is `entries.err_` and the reason.
     *
     * A move of an approval workflow is the exception (ApplyEntryWorkflowTransition): it follows the
     * workflow's own rights, writes no content, ends the schedule and sends the content back to review (or to
     * its writer). Made by a member who may not publish, it never makes anything go live.
     *
     * @return 'approved_later'|'scheduled_later'|null
     */
    public function scheduleLock(Entry $entry, User $actor): ?string
    {
        return match (true) {
            $entry->approvedForLater() => 'approved_later',
            $entry->status === 'scheduled' && ! Gate::forUser($actor)->allows('publish', $entry) => 'scheduled_later',
            default => null,
        };
    }

    /**
     * Whether a save by $actor goes into the entry's pending change (holdsBack) while that change waits for
     * review: nobody edits it until it is returned.
     */
    public function changeLocked(Entry $entry, User $actor): bool
    {
        if (! $this->holdsBack($entry, $actor)) {
            return false;
        }
        $change = EntryDraft::query()->where('entry_id', $entry->id)->first();

        return $change !== null && ! $this->workflows->changeIsOpen($this->workflows->forEntry($entry), $change);
    }

    /**
     * Save one language's text (EntryDraft::LOCALE_FIELDS) and the shared fields
     * (EntryDraft::SHARED_FIELDS) into the change; a field left out keeps the change's value, or
     * the live one. Unknown keys are ignored.
     *
     * @param  array<string, mixed>  $text
     * @param  array<string, mixed>  $shared
     *
     * @throws AuthorizationException the actor may not edit this entry, or files it outside their category limits
     * @throws EntryDraftRejectedException locale_disabled · not_live · change_locked · content_invalid · category_governed
     */
    public function handle(Entry $entry, User $actor, string $locale, array $text, array $shared = []): EntryDraft
    {
        if (! Gate::forUser($actor)->allows('update', $entry)) {
            throw new AuthorizationException(__('entries.err_update_forbidden'));
        }

        if (! $this->locales->isEnabled($locale)) {
            throw new EntryDraftRejectedException('locale_disabled');
        }

        return DB::transaction(function () use ($entry, $actor, $locale, $text, $shared): EntryDraft {
            // Lock first, then read: a change read before the lock could be sent for review, or
            // applied, by the caller ahead in the queue and still be written over here.
            Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $entry->refresh();
            app(CategoryScopes::class)->forgetReach();   // the member's limits as they are now, not as the screen read them

            // Judged again on the row as it is now: someone may have re-filed the post while this
            // waited, outside the actor's category limits.
            if (! Gate::forUser($actor)->allows('update', $entry)) {
                throw new AuthorizationException(__('entries.err_update_forbidden'));
            }
            app(SectionWrites::class)->guard($entry);

            if ($entry->status !== 'published' || $entry->trashed()) {
                throw new EntryDraftRejectedException('not_live');
            }

            $workflow = $this->workflows->forEntry($entry);
            $change = EntryDraft::query()->where('entry_id', $entry->id)->first();

            if ($change !== null && ! $this->workflows->changeIsOpen($workflow, $change)) {
                throw new EntryDraftRejectedException('change_locked');
            }

            $content = $change !== null ? $change->content : ['v' => RecordEntryRevision::FORMAT, 'locales' => []];
            $sharedBefore = $content['shared'] ?? $this->liveShared($entry);
            $sharedNow = array_replace($sharedBefore, array_intersect_key($shared, array_flip(EntryDraft::SHARED_FIELDS)));
            // a cover named by its row decides alone, and a storage key in the meta names nothing (EntryCover)
            if (is_array($sharedNow['meta'] ?? null)) {
                if (EntryCover::named($sharedNow['cover_media_id'] ?? null)) {
                    unset($sharedNow['meta']['image_url']);
                }
                $sharedNow['meta'] = EntryCover::glyphOrAddressOnly($sharedNow['meta']);
            }
            $held = $content['locales'][$locale] ?? null;
            $textNow = array_replace(
                is_array($held) ? $held : $this->liveText($entry, $locale),
                array_intersect_key($text, array_flip(EntryDraft::LOCALE_FIELDS)),
            );
            // The featured picture (cover_media_id, or a glyph or address in meta.image_url: what every
            // language's page shows) is every language's: words written for another picture are not
            // carried over to the one this change shows (as the editor's direct save does). This
            // language's — from the change, or live words when the change holds none of its text yet —
            // unless words were sent with it; and every other language's the change holds. A change
            // brought back to the live picture takes the live words back: they describe it.
            $same = static fn (array $a, array $b): bool => EntryCover::same($a['cover_media_id'] ?? null, $a['meta'] ?? null, $b['cover_media_id'] ?? null, $b['meta'] ?? null);
            $live = ['cover_media_id' => $entry->getAttribute('cover_media_id'), 'meta' => $entry->getAttribute('meta')];
            $nowIsLive = $same($sharedNow, $live);
            $beforeIsNow = $same($sharedBefore, $sharedNow);
            $wordsFor = static fn (string $in): mixed => $nowIsLive ? $entry->translationFor($in)?->cover_alt : null;
            if (! array_key_exists('cover_alt', $text) && ! (is_array($held) ? $beforeIsNow : $nowIsLive)) {
                $textNow['cover_alt'] = $wordsFor($locale);
            }
            if (! $beforeIsNow) {
                foreach (array_keys($content['locales']) as $other) {
                    if ((string) $other !== $locale) {
                        $content['locales'][$other]['cover_alt'] = $wordsFor((string) $other);
                    }
                }
            }

            $sharedNow['primary_category_id'] = $this->category($entry, $actor, $sharedNow['primary_category_id'] ?? null);
            // A layout of the wrong role is refused only when this request sent it. One carried over from
            // the open change or the live post (a restore can leave the old value behind) is dropped to
            // none, or no later save or publish of that post could ever succeed.
            $sentLayout = array_key_exists('template_override', $shared);
            $readable = $this->writer->read(['v' => RecordEntryRevision::FORMAT] + $sharedNow + $textNow, $entry->type, $this->storedTemplate($entry), ! $sentLayout, EntryContentRules::storedRefs($entry->ulid))
                ?? throw new EntryDraftRejectedException('content_invalid');
            if (! $sentLayout || $entry->type === 'page') {
                $sharedNow['template_override'] = $readable['template_override'];
            }
            // a page's kind as read (a plain page as none), and its layout following it
            if (array_key_exists('page_kind', $readable)) {
                $sharedNow['page_kind'] = $readable['page_kind'];
            }
            // Stored as the editor stores a body: each block's type, props and hidden state, nothing else.
            $textNow['body'] = ['blocks' => $readable['blocks']];

            $content['v'] = RecordEntryRevision::FORMAT;
            $content['shared'] = $sharedNow;
            $content['locales'][$locale] = $textNow;

            $created = $change === null;
            $change ??= new EntryDraft(['entry_id' => $entry->id, 'created_by' => $actor->id]);
            $change->fill(['content' => $content, 'updated_by' => $actor->id]);

            if ($workflow === null) {
                // No workflow (never, or switched off mid-review): an edited change has not been
                // sent anywhere, so a workflow switched on later takes it from its first stage.
                $change->workflow_state = null;
                $change->assigned_to = null;
            }

            $change->save();

            // Without a workflow there is no "send for review" step: the publishers learn of a change
            // when it first appears, and the one who applies it tells its author. Part of the same save.
            if ($created && $workflow === null) {
                $this->notifier->awaitingPublisher($entry, $locale, $actor, $change);
            }

            return $change;
        });
    }

    /**
     * The change's primary category: none for a page; for a post, one of the site's post
     * categories that keeps it under its approval workflow and lies inside the actor's category
     * limits, or none while the live post has none.
     *
     * @throws EntryDraftRejectedException content_invalid · category_governed
     * @throws AuthorizationException the category lies outside the actor's limits
     */
    private function category(Entry $entry, User $actor, mixed $categoryId): ?int
    {
        if ($entry->type !== 'post') {
            return null;
        }

        if (! is_int($categoryId) || $categoryId <= 0) {
            // A post the website shows under no category may stay so; it may not lose the one it has.
            if ($categoryId === null && $entry->primaryCategory() === null) {
                return null;
            }

            throw new EntryDraftRejectedException('content_invalid');
        }

        if ($entry->primaryCategory()?->id !== $categoryId) {
            $this->applier->assertCategory($entry, $categoryId);
            app(SectionWrites::class)->guardFiling($entry, [$categoryId]);
        }

        // Checked on every save, not only a new pick: a change that someone else re-filed outside
        // this member's limits is not theirs to carry on with.
        $response = Gate::forUser($actor)->inspect('fileUnder', [Entry::class, 'post', $categoryId]);
        if ($response->denied()) {
            throw new AuthorizationException($response->message());
        }

        return $categoryId;
    }

    private function storedTemplate(Entry $entry): ?string
    {
        $template = $entry->getAttribute('template_override');

        return is_string($template) ? $template : null;
    }

    /**
     * What visitors see of the shared fields today.
     *
     * @return array<string, mixed>
     */
    private function liveShared(Entry $entry): array
    {
        $meta = $entry->getAttribute('meta');
        $cover = $entry->getAttribute('cover_media_id');
        $template = $entry->getAttribute('template_override');

        return [
            'template_override' => is_string($template) ? $template : null,
            'cover_media_id' => is_numeric($cover) ? (int) $cover : null,
            'meta' => is_array($meta) ? $meta : [],
            'primary_category_id' => $entry->type === 'post' ? $entry->primaryCategory()?->id : null,
        ] + ($entry->type === 'page' ? ['page_kind' => PageKind::stored($entry->page_kind)?->value] : []);
    }

    /**
     * What visitors see of one language today; a language the entry does not have yet starts empty.
     *
     * @return array<string, mixed>
     */
    private function liveText(Entry $entry, string $locale): array
    {
        $translation = $entry->translationFor($locale);

        if ($translation === null) {
            return [
                'title' => '', 'slug' => '', 'body' => ['blocks' => []], 'excerpt' => null,
                'seo_title' => null, 'seo_description' => null, 'og_image_id' => null, 'author_name' => null,
                'focus_keyword' => null,
            ];
        }

        return array_intersect_key(RecordEntryRevision::snapshot($entry, $translation), array_flip(EntryDraft::LOCALE_FIELDS));
    }
}
