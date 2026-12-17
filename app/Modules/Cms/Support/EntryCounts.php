<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\Entry;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\SiteCounterBatch;

/**
 * The website's page and post totals on "Tổng quan" (site_counters, written through SiteCounters):
 *  - `entries.pages` / `entries.posts`: the pages / posts not in the Trash, any status;
 *  - `entries.pages_public` / `entries.posts_public`: those of them on the website (`published`), the
 *    status every public list, the sitemap and the category totals read. An end time that passed
 *    takes a post off through UnpublishExpiredEntry (a status write), so it leaves the total then.
 *
 * Every change is the difference between an entry's state before and after a write (state()), added
 * in the write's transaction. EntryCountsObserver gives it for every Eloquent write of an entry,
 * whichever action makes it (create, publish, a scheduled publish, a status or workflow move, an end
 * time, a duplicate, trash, restore, purge, a content pack): the model events see the stored values
 * before the write (getOriginal()) and after it. A bulk action holds its changes back to its end
 * (SiteCounterBatch, opened by CategoryItemCounts::batch). A write that skips the model events (a
 * bulk query) must call change() itself; the nightly `counters:reconcile` (EntryCountsReconciler)
 * corrects any drift and logs it.
 *
 * Only the current website's own entries are counted: an entry of another website, or a write with
 * no website entered (a platform job), is left to the reconcile.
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
     * What an entry adds to its type's totals in this state.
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
     * Add the difference between two states of one entry of website $siteId.
     *
     * @param  array{type: string, counted: bool, public: bool}  $before
     * @param  array{type: string, counted: bool, public: bool}  $after
     */
    public function change(int $siteId, array $before, array $after): void
    {
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            return;
        }

        $deltas = [];
        foreach ([[$before, -1], [$after, 1]] as [$state, $sign]) {
            $metrics = self::METRICS[$state['type']] ?? null;
            if ($metrics === null) {
                continue;
            }
            $deltas[$metrics[0]] = ($deltas[$metrics[0]] ?? 0) + ($state['counted'] ? $sign : 0);
            $deltas[$metrics[1]] = ($deltas[$metrics[1]] ?? 0) + ($state['public'] ? $sign : 0);
        }
        $this->batch->add($deltas);
    }
}
