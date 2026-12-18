<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Illuminate\Support\Facades\DB;

/**
 * The website's page and post totals on "Tổng quan" (site_counters, written through SiteCounters):
 *  - `entries.pages` / `entries.posts`: the pages / posts not in the Trash, any status;
 *  - `entries.pages_public` / `entries.posts_public`: those of them on the website, as the storefront
 *    shows them (PostDetail::query(), SitemapRoutes): `published`, not in the Trash, and at least one
 *    language published (the storefront and CategoryPublicCounts read the language of the page; the
 *    website as a whole has the entry while any language is live). An end time that passed takes a
 *    post off through UnpublishExpiredEntry (a status write), so it leaves the total then.
 *
 * Every change is the difference between an entry's state before and after a write. Two observers
 * give it for every Eloquent write, whichever action makes it (create, publish, a scheduled publish, a
 * status or workflow move, an end time, a duplicate, trash, restore, purge, a content pack):
 * EntryCountsObserver for the entry (the stored values before the write, getOriginal(), and after it)
 * and EntryTranslationCountsObserver for a language going live or off. The change is recorded in
 * SiteCounterBatch and written when the outermost transaction commits, as its last write. A write
 * that skips the model events (a bulk query) must call change() itself; the nightly
 * `counters:reconcile` (EntryCountsReconciler) corrects any drift and logs it.
 *
 * Only the current website's own entries are counted: an entry of another website, or a write with
 * no website entered (a platform job), is left to the reconcile.
 *
 * It holds the request's website and SiteCounterBatch (both scoped): take it from the current
 * container where it is used (`app(...)`), never keep one in an object that outlives the request
 * or that Laravel builds from the booted application (an observer or listener under Octane).
 */
final readonly class EntryCounts
{
    public const string PAGES = 'entries.pages';

    public const string PAGES_PUBLIC = 'entries.pages_public';

    public const string POSTS = 'entries.posts';

    public const string POSTS_PUBLIC = 'entries.posts_public';

    /** @var array<string, array{0: string, 1: string}> entry type => [total, public total] */
    private const array METRICS = ['page' => [self::PAGES, self::PAGES_PUBLIC], 'post' => [self::POSTS, self::POSTS_PUBLIC]];

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current) {}

    /**
     * What an entry adds to its type's totals in this state, its languages aside: `public` here is
     * published and not in the Trash; change() asks whether a language is live.
     *
     * @return array{counted: bool, public: bool}
     */
    public static function state(?string $status, bool $trashed): array
    {
        return ['counted' => ! $trashed, 'public' => ! $trashed && $status === EntryStatus::Published->value];
    }

    /** @return array{counted: bool, public: bool} the state of an entry that adds nothing (gone, or about to be) */
    public static function none(): array
    {
        return ['counted' => false, 'public' => false];
    }

    /** @return array{type: string, counted: bool, public: bool} the entry as stored before the write being made */
    public static function before(Entry $entry): array
    {
        $original = $entry->getOriginal();
        $type = is_string($original['type'] ?? null) ? $original['type'] : (string) $entry->type;
        $status = is_string($original['status'] ?? null) ? $original['status'] : null;

        return ['type' => $type, ...self::state($status, ($original['deleted_at'] ?? null) !== null)];
    }

    /** @return array{type: string, counted: bool, public: bool} the entry as it is now */
    public static function after(Entry $entry): array
    {
        return ['type' => (string) $entry->type, ...self::state($entry->status, $entry->trashed())];
    }

    /**
     * Add the difference between two states of entry $entryId of website $siteId, written by the same
     * write of the entry (its languages unchanged). When it goes on or off the website, or changes type
     * while on it, one statement asks whether a language of it is published (with none it was not on
     * the website before and is not after), unless the caller already knows one is ($hasLiveLanguage:
     * a published language it loaded).
     *
     * @param  array{type: string, counted: bool, public: bool}  $before
     * @param  array{type: string, counted: bool, public: bool}  $after
     */
    public function change(int $siteId, int $entryId, array $before, array $after, bool $hasLiveLanguage = false): void
    {
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            return;
        }

        $deltas = [];
        $public = [];
        foreach ([[$before, -1], [$after, 1]] as [$state, $sign]) {
            $metrics = self::METRICS[$state['type']] ?? null;
            if ($metrics === null) {
                continue;
            }
            $deltas[$metrics[0]] = ($deltas[$metrics[0]] ?? 0) + ($state['counted'] ? $sign : 0);
            $public[$metrics[1]] = ($public[$metrics[1]] ?? 0) + ($state['public'] ? $sign : 0);
        }
        if (array_filter($public) !== [] && ($hasLiveLanguage || $this->hasLiveLanguage($siteId, $entryId))) {
            $deltas += $public;
        }
        $this->batch->add($siteId, $deltas);
    }

    /**
     * A language of entry $entryId of website $siteId went live ($live) or off, written by
     * EntryTranslation $translationId: the entry moves on or off the website when it is published, not
     * in the Trash, and no other language of it is live. One statement.
     */
    public function languageChanged(int $siteId, int $entryId, int $translationId, bool $live): void
    {
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            return;
        }

        $row = (array) DB::selectOne(
            'SELECT e.type, (e.status = ? AND e.deleted_at IS NULL)::int AS shown,
                EXISTS (SELECT 1 FROM entry_translations t WHERE t.site_id = e.site_id AND t.entry_id = e.id AND t.status = ? AND t.id <> ?)::int AS others
            FROM entries e WHERE e.site_id = ? AND e.id = ?',
            [EntryStatus::Published->value, EntryStatus::Published->value, $translationId, $siteId, $entryId],
        );
        if (Cast::int($row['shown'] ?? 0) !== 1 || Cast::int($row['others'] ?? 1) !== 0) {
            return;
        }
        $metrics = self::METRICS[Cast::string($row['type'] ?? '')] ?? null;
        if ($metrics !== null) {
            $this->batch->add($siteId, [$metrics[1] => $live ? 1 : -1]);
        }
    }

    /** Whether entry $entryId of website $siteId has a published language, as the write left it. */
    private function hasLiveLanguage(int $siteId, int $entryId): bool
    {
        return Cast::int(DB::scalar(
            'SELECT EXISTS (SELECT 1 FROM entry_translations WHERE site_id = ? AND entry_id = ? AND status = ?)::int',
            [$siteId, $entryId, EntryStatus::Published->value],
        )) === 1;
    }
}
