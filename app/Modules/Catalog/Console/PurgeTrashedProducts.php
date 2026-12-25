<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Actions\ForceDeleteProducts;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductTrash;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Throwable;

/**
 * Delete for good the products that have sat in the Trash longer than ProductTrash::DAYS days, in
 * id order (the order the bulk actions lock in, so the two never deadlock), through the same action
 * as the Trash's "Xóa vĩnh viễn". Runs site by site inside Tenancy::enter so RLS and the model's
 * scope pick each site's own Trash, one transaction per chunk: the rows a chunk picked are locked until
 * that chunk commits, never for the whole Trash, so a restore either commits before the read (the row
 * is not picked) or waits for one chunk. Live products are never touched.
 *
 * A website that fails keeps the rest of its Trash for the next run and is reported; the websites after
 * it are still purged, and the command then exits non-zero so the scheduler's failure hooks see it.
 * Scheduled daily.
 */
final class PurgeTrashedProducts extends Command
{
    private const int CHUNK = 200;

    #[\Override]
    protected $signature = 'products:purge-trash';

    #[\Override]
    protected $description = 'Delete for good the products left in the Trash longer than the retention window';

    public function handle(Tenancy $tenancy, ForceDeleteProducts $delete): int
    {
        $cutoff = ProductTrash::cutoff(now());
        $purged = 0;
        $failed = 0;

        if ($cutoff === null) {
            $this->info('Purged 0 product(s) left in the Trash over '.ProductTrash::DAYS.' day(s).');

            return self::SUCCESS;
        }

        foreach ($tenancy->siteIds() as $siteId) {
            try {
                $after = 0;
                do {
                    [$done, $after] = $tenancy->enter($siteId, fn (): array => $this->purgeChunk($delete, $siteId, $cutoff, $after));
                    $purged += $done;
                } while ($done > 0);
            } catch (Throwable $e) {
                report($e);
                $this->error("Site {$siteId}: the rest of its Trash is left for the next run.");
                $failed++;
            }
        }

        $this->info("Purged {$purged} product(s) left in the Trash over ".ProductTrash::DAYS." day(s), {$failed} site(s) failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The next CHUNK products after $after, deleted inside the site's transaction.
     *
     * @return array{int, int} how many were deleted, the last id read
     */
    private function purgeChunk(ForceDeleteProducts $delete, int $siteId, CarbonInterface $cutoff, int $after): array
    {
        $chunk = Product::onlyTrashed()
            ->where('site_id', $siteId)
            ->where('deleted_at', '<', $cutoff)
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->lockForUpdate()
            ->get(['id', 'site_id', 'ulid', 'deleted_at']);

        return $chunk->isEmpty() ? [0, $after] : [$delete->handle($chunk, scheduled: true), (int) $chunk->last()->id];
    }
}
