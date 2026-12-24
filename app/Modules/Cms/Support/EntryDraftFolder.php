<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * When a live entry with a pending change leaves the website (retracted, archived, set to draft or
 * private), the change is folded into the entry (design.md §8, owner decision): nobody's work is
 * lost, and nothing unapproved reaches visitors because the entry is offline now. The version that
 * was live is kept in its revisions. The change is then deleted and an audit line says so.
 *
 * Called by the roads that take an entry offline, inside their transaction and after they set the
 * new status — writing while the entry is still published would move live routes. Content that no
 * longer passes the editor's checks (a language whose layout uses a retired block, a category that
 * would leave the approval workflow or lies in another section the plan does not give), and a page's kind the
 * plan's number of pages has no room for, is skipped rather than blocking the entry from going offline.
 * The audit line names the skipped languages and kind; a skipped category is not named. No revision
 * is recorded: nothing new reached visitors.
 *
 * An address is composed from the slug (a post's under its main category), and a fold may change
 * either in any language. The applier moves no route of offline content, and putting the entry back
 * on the website moves the route of the language it is published from only, so every address the
 * entry had is moved here, with its 301, once the content is in: the next publication finds each
 * language where its content says. An address another page took meanwhile is left as it is (the
 * publication then refuses it as taken, as any taken address).
 *
 * A page's live sub-pages keep their addresses (owner decision): the new slug was never approved, and
 * a sub-page's nested address built from it would put it on the website. They move, each with its
 * 301, when the page goes live again (RouteSync::syncSubPagesOf, on every road that publishes).
 *
 * A scheduled sub-page goes live by itself, at the address its parent's stored link gives then. So where
 * page addresses are nested, a page keeps its stored link in each language a scheduled page under it
 * holds (one in the Trash too: it may come back), whoever takes it down and at its end time alike; the
 * rest of the change is folded in. In a language the page has no version in yet there is no link to keep,
 * and leaving the version out would lose its text: it is written with its own link, which the scheduled
 * page's address in that language then starts with. The audit line names both (`proposed_links`): by
 * language, the link the change proposed and the one `kept` instead of it, null where the proposed one was
 * written.
 */
final readonly class EntryDraftFolder
{
    public function __construct(private EntryDraftApplier $applier, private RouteSync $routes, private ScheduledSubPages $scheduledSubPages) {}

    /**
     * Fold the entry's pending change into it; false when it has none.
     *
     * @throws LogicException called while the entry is still live
     */
    public function fold(Entry $entry, ?User $actor): bool
    {
        // Normally already held by the caller; taking it again in the same transaction is free and
        // keeps the lock-then-read order even for a caller that forgot.
        Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

        if ($entry->status === 'published') {
            throw new LogicException("Entry {$entry->id} is still live: set its new status before folding its pending change.");
        }

        $change = EntryDraft::query()->where('entry_id', $entry->id)->first();
        if ($change === null) {
            return false;
        }

        $proposed = array_filter(array_map(static fn (array $text): string => Cast::string($text['slug'] ?? null), $change->content['locales']),
            static fn (string $link): bool => $link !== '');
        $held = $this->scheduledSubPages->linksHeld($entry, $proposed);
        $keep = array_filter($held, static fn (string $now): bool => trim($now) !== '');
        $applied = $this->applier->apply($entry, $change, lenient: true, actor: $actor, keepLinks: $keep);
        $links = [];
        foreach (array_keys(array_intersect_key($held, array_flip($applied['locales']))) as $locale) {
            $links[$locale] = ['proposed' => $proposed[$locale], 'kept' => $keep[$locale] ?? null];
        }
        $change->delete();
        $this->followAddresses($entry);

        EntryDraftAudit::record(EntryDraftAudit::FOLDED, $entry, $actor, $applied['locales'], $change->workflow_state, [
            'skipped_locales' => $applied['skipped'],
            'status' => $entry->status,
            'dropped_media' => $applied['dropped_media'],
        ] + ($applied['skipped_kind'] !== null ? ['skipped_page_kind' => $applied['skipped_kind']] : [])
            + ($links !== [] ? ['proposed_links' => $links] : []));

        return true;
    }

    /** Move each address the entry has to where its content now puts it; its sub-pages stay (see the class doc). */
    private function followAddresses(Entry $entry): void
    {
        $routed = SiteRoute::query()->where('entry_id', $entry->id)->pluck('locale')->all();
        if ($routed === []) {
            return;
        }
        foreach ($entry->translations()->whereIn('locale', $routed)->orderBy('locale')->get() as $translation) {
            try {
                // its own savepoint: a refused address leaves the transaction usable for the next language
                DB::transaction(fn (): string => $this->routes->sync($entry, $translation->locale, $translation->slug));
            } catch (RouteConflictException) {
                // taken by other content meanwhile: left where it was
            }
        }
    }
}
