<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryBytes;
use App\Modules\Cms\Support\EntryTrash;
use App\Modules\Cms\Support\ScheduledSubPages;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Throwable;

/**
 * Delete for good the posts and pages that have sat in the Trash longer than EntryTrash::days(),
 * site by site inside Tenancy::enter, so RLS and the model's scope pick each site's own Trash and
 * nothing else. Only rows already in the Trash are read (onlyTrashed); live content is never touched.
 *
 * Each row goes through the model's forceDelete(), as the Trash's «Xóa vĩnh viễn» does: the foreign
 * keys remove its translations, addresses (routes), category links, versions, change drafts, workflow
 * history, block usages and search words; EntryObserver removes its block-image usage rows
 * (mediables); a redirect keeps its rule and loses only the link back; a child page keeps its place
 * at the top level (a scheduled one in the Trash is waited for, below). The category totals already left
 * the post's category when it went to the Trash.
 *
 * Chunks of CHUNK rows in id order (the order the list's bulk actions lock in, so the two never
 * deadlock), each in its own transaction: the rows a chunk picked are locked until that chunk commits,
 * never for the whole Trash. A restore therefore either commits before the read (the row is not picked)
 * or waits for one chunk and then finds nothing to restore. Re-running deletes nothing twice. One audit
 * row per chunk, committed with it.
 *
 * Where page addresses are nested, a page stays while a scheduled page under it is still in the Trash and
 * does not go in the same chunk: without its parent that page could be restored and go live at an address
 * nobody approved (ScheduledSubPages::trashedAbove() asks for the pages above it). One that is due but in
 * another chunk is waited for too, since that chunk may fail. The page leaves with the first run after the
 * scheduled one is restored or gone, or together with it once one chunk holds both.
 *
 * A website that fails keeps the rest of its Trash for the next run and is reported; the websites after
 * it are still purged, and the command then exits non-zero so the scheduler's failure hooks see it.
 * Scheduled daily.
 */
final class PurgeTrashedEntries extends Command
{
    private const int CHUNK = 200;

    #[\Override]
    protected $signature = 'entries:purge-trash';

    #[\Override]
    protected $description = 'Delete for good the posts and pages left in the Trash longer than the retention window';

    public function handle(Tenancy $tenancy): int
    {
        $days = EntryTrash::days();
        $cutoff = EntryTrash::cutoff(now());
        $purged = 0;
        $failed = 0;

        if ($cutoff === null) {
            $this->info("Purged 0 post(s) and page(s) left in the Trash over {$days} day(s).");

            return self::SUCCESS;
        }

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                $after = 0;
                do {
                    [$read, $done, $after] = $tenancy->enter($siteId, fn (): array => $this->purgeChunk($siteId, $cutoff, $days, $after));
                    $purged += $done;
                } while ($read > 0);
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: the rest of its Trash is left for the next run.");
                $failed++;
            }
        }

        $this->info("Purged {$purged} post(s) and page(s) left in the Trash over {$days} day(s), {$failed} site(s) failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The next CHUNK rows after $after, deleted inside the site's transaction.
     *
     * @return array{int, int, int} how many were read, how many deleted, the last id read
     */
    private function purgeChunk(int $siteId, CarbonInterface $cutoff, int $days, int $after): array
    {
        $chunk = Entry::onlyTrashed()
            ->where('site_id', $siteId)
            ->where('deleted_at', '<', $cutoff)
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->lockForUpdate()
            ->get(['id', 'site_id', 'ulid', 'type', 'status', 'parent_id', 'author_id', 'scheduled_by', 'deleted_at']);
        if ($chunk->isEmpty()) {
            return [0, 0, $after];
        }
        $read = $chunk->count();
        $after = Cast::int($chunk->max('id'));
        // a scheduled page of this chunk that has to stay needs no second look: what it waits for is under the pages above it too
        $picked = $chunk->keyBy('id');
        $waitedFor = array_filter(app(ScheduledSubPages::class)->scheduledUnder($chunk, null), static fn (array $below): bool => array_any(
            $below, static fn (Entry $sub): bool => $sub->deleted_at !== null && ! $picked->has($sub->id)));
        $chunk = $chunk->reject(static fn (Entry $entry): bool => isset($waitedFor[$entry->id]));
        if ($chunk->isEmpty()) {
            return [$read, 0, $after];
        }

        EntryBytes::purging($chunk); // what each takes of the storage, in one read
        foreach ($chunk as $entry) {
            $entry->forceDelete();
        }
        Audit::record('entries.entry.purged', [
            'meta' => ['entries' => $chunk->count(), 'scheduled' => true, 'trash_days' => $days],
        ]);

        return [$read, $chunk->count(), $after];
    }
}
