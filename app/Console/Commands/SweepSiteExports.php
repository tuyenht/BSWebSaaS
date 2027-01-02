<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Website by website, what an export (MakeSiteExport) leaves behind:
 *
 *  - one no job ends any more (its queue was lost) is marked failed: running for RUNNING_MINUTES, or
 *    waiting for WAITING_MINUTES, since its last sign of work, each longer than its job allows itself;
 *  - the files of an export past its time, or of a failed one, are deleted: the objects first, outside any
 *    transaction, then the key on the row, so a key is never lost while an object may still exist. The one
 *    after the last finished file is deleted too: it may have been on its way. An offered export stays as
 *    «expired», still counted for its day.
 *
 * An export with an object that could not be deleted keeps its key for the next run. A website with nothing to do costs one
 * read through site_exports_sweep_idx. A website that fails is reported; the others go on and the command
 * then fails. Scheduled hourly.
 */
final class SweepSiteExports extends Command
{
    /** Over the 5 minutes of the job and the 6 after which a killed one is handed out again. */
    private const int RUNNING_MINUTES = 15;

    /** Over MakeSiteExport::WAIT_SECONDS. */
    private const int WAITING_MINUTES = 150;

    private const int CHUNK = 200;

    #[\Override]
    protected $signature = 'exports:sweep';

    #[\Override]
    protected $description = 'Delete the files of website exports past their time, and mark failed the exports no job ends any more';

    public function handle(Tenancy $tenancy, SiteExportOutcome $outcome): int
    {
        $deleted = 0;
        $kept = 0;
        $failedSites = 0;
        foreach ($tenancy->siteIds() as $siteId) {
            try {
                $this->sweepSite($tenancy, $outcome, $siteId, $deleted, $kept);
            } catch (Throwable $e) {
                $failedSites++;
                Log::error('exports:sweep could not sweep a website.', ['site_id' => $siteId]);
                report($e);
            }
        }

        $this->info("Deleted {$deleted} export file(s).");
        if ($failedSites > 0 || $kept > 0) {
            $this->error("{$failedSites} website(s) could not be swept and {$kept} file(s) could not be deleted (see the log).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function sweepSite(Tenancy $tenancy, SiteExportOutcome $outcome, int $siteId, int &$deleted, int &$kept): void
    {
        $after = 0;
        do {
            /** @var Collection<int, SiteExport> $rows */
            $rows = $tenancy->enter($siteId, fn (): Collection => SiteExport::query()
                ->where('site_id', $siteId)
                ->where('id', '>', $after)
                ->where(fn ($open) => $open->whereNotNull('storage_key')->orWhereIn('status', [SiteExport::QUEUED, SiteExport::RUNNING]))
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get(['id', 'status', 'storage_key', 'requested_at', 'started_at', 'worked_at', 'files', 'expires_at']));
            foreach ($rows as $export) {
                $after = $export->id;
                if ($this->isLost($export)) {
                    // only as it was read: a waiting one a worker took since goes on
                    if (! $outcome->failed($siteId, $export->id, SiteExportOutcome::FAULT, null, [$export->status])) {
                        continue;
                    }
                } elseif ($export->isActive() || ($export->status === SiteExport::READY && $export->expires_at?->isFuture() === true)) {
                    continue;
                }
                if ($export->storage_key === null) {
                    continue;
                }
                if (! SiteExportStorage::deleteFiles($export->storage_key, $export->files === null ? 1 : $export->finishedFiles() + 1)) {
                    $kept++;

                    continue;
                }
                $tenancy->enter($siteId, function () use ($siteId, $export): void {
                    $row = SiteExport::query()->where('site_id', $siteId)->whereKey($export->id);
                    (clone $row)->where('status', SiteExport::READY)->update(['status' => SiteExport::EXPIRED, 'storage_key' => null]);
                    $row->where('status', SiteExport::FAILED)->update(['storage_key' => null]);
                });
                $deleted++;
            }
        } while ($rows->count() === self::CHUNK);
    }

    private function isLost(SiteExport $export): bool
    {
        $worked = $export->worked_at ?? $export->started_at;

        return match ($export->status) {
            SiteExport::RUNNING => $worked === null || $worked->lt(now()->subMinutes(self::RUNNING_MINUTES)),
            SiteExport::QUEUED => ($worked ?? $export->requested_at)->lt(now()->subMinutes(self::WAITING_MINUTES)),
            default => false,
        };
    }
}
