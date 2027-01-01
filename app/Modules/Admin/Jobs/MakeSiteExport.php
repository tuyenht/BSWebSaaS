<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportContent;
use App\Modules\Admin\Support\SiteExport\SiteExportFile;
use App\Modules\Admin\Support\SiteExport\SiteExportLimits;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Admin\Support\SiteExport\SiteExportStopped;
use App\Modules\Admin\Support\SiteExport\SiteExportStorage;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes the file of one export: reads the website's content, packs it on the server's disk, puts it in the
 * private store and tells whoever asked.
 *
 *  - It runs beside the steps AI writes (WritePostStep), on the connection whose retry_after is longer than
 *    $timeout. One export of the whole platform at a time, so the other workers stay with AI: one that finds
 *    another running is queued anew for later, WAIT_SECONDS at most, then fails with a sentence.
 *  - The rights of whoever asked are asked again here: the person may have lost them since the press.
 *  - No transaction is open while the file is written, packed or sent.
 *  - The key is on the row before the object exists, so whatever stops the job later, a row names the
 *    object and the sweep (exports:sweep) deletes it.
 *  - $tries is 1: a worker killed in the middle leaves the job to be handed out once more after retry_after,
 *    which ends in failed(). Were the queue itself lost, the sweep marks the export failed.
 *  - Its files on the server's disk go in every case: here, in failed(), or else with the next export's start.
 */
final class MakeSiteExport implements ShouldQueue
{
    use Queueable;

    /** How long an export may wait for the ones before it. */
    public const int WAIT_SECONDS = 7200;

    /** The platform's one place; kept longer than $timeout, so a killed export's place opens again by itself. */
    public const string LOCK = 'site-export:running';

    private const int LOCK_SECONDS = 360;

    /** The least and the most seconds one is put back for. */
    private const array PUT_BACK_SECONDS = [30, 60];

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /**
     * @param  int  $since  when it was first queued (a Unix time)
     * @param  string|null  $screenUrl  the settings screen at the website's address, for the mail
     */
    public function __construct(
        public readonly int $siteId,
        public readonly int $exportId,
        public readonly int $since,
        public readonly ?string $screenUrl = null,
    ) {
        $this->onConnection(WritePostStep::CONNECTION);
        $this->onQueue(WritePostStep::QUEUE);
        $this->afterCommit();
    }

    public function handle(Tenancy $tenancy, SiteExportContent $content, SiteExportLimits $limits, SiteExportAccess $access, SiteExportOutcome $outcome): void
    {
        $waits = $tenancy->enter($this->siteId, fn (): bool => SiteExport::query()->whereKey($this->exportId)->where('status', SiteExport::QUEUED)->exists());
        if (! $waits) {
            return;
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->putBack($outcome);

            return;
        }
        try {
            // under the lock no other export writes here, so what is there was left by a killed worker
            SiteExportFile::clearLeftovers($limits);
            $export = $tenancy->enter($this->siteId, fn (): SiteExport|string|null => $this->begin($access));
            if (is_string($export)) {
                $outcome->failed($this->siteId, $this->exportId, $export, $this->screenUrl);
            } elseif ($export !== null) {
                $this->make($tenancy, $content, $limits, $outcome, $export);
            }
        } finally {
            $lock->release();
        }
    }

    /** The worker died, ran out of time, or the job broke: the export says so, and its files here go. */
    public function failed(?Throwable $e = null): void
    {
        try {
            $ulid = app(Tenancy::class)->enter($this->siteId, fn (): mixed => SiteExport::query()->whereKey($this->exportId)->value('ulid'));
            app(SiteExportOutcome::class)->failed($this->siteId, $this->exportId, SiteExportOutcome::FAULT, $this->screenUrl);
            if (is_string($ulid)) {
                SiteExportFile::clear($ulid, app(SiteExportLimits::class));
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    /** Mark it as being made; the code of what stops it; null when it no longer waits. */
    private function begin(SiteExportAccess $access): SiteExport|string|null
    {
        $export = SiteExport::query()->whereKey($this->exportId)->lockForUpdate()->first();
        if ($export === null || $export->status !== SiteExport::QUEUED) {
            return null;
        }
        $asker = $export->requested_by === null ? null : User::query()->find($export->requested_by);
        if ($asker === null || ! $access->allows($asker)) {
            return SiteExportOutcome::RIGHT;
        }
        $export->update(['status' => SiteExport::RUNNING, 'started_at' => now()]);

        return $export;
    }

    private function make(Tenancy $tenancy, SiteExportContent $content, SiteExportLimits $limits, SiteExportOutcome $outcome, SiteExport $export): void
    {
        $key = null;
        $file = null;
        try {
            $file = new SiteExportFile($export->ulid, $limits);
            $file->check();
            $counts = $content->write($this->siteId, $export->format, $export->locale, $file);
            $path = $file->pack();
            $bytes = (int) filesize($path);
            $key = $this->nameObject($tenancy, $export);
            if ($key === null) {
                return;
            }
            SiteExportStorage::put($key, $path);
            if (! $outcome->ready($this->siteId, $export->id, $bytes, $counts, $this->screenUrl)) {
                $this->discard($tenancy, $key);
            }
        } catch (Throwable $e) {
            report($e);
            $outcome->failed($this->siteId, $export->id, $e instanceof SiteExportStopped ? $e->reason : SiteExportOutcome::FAULT, $this->screenUrl);
            if ($key !== null) {
                $this->discard($tenancy, $key);
            }
        } finally {
            $file?->remove();
        }
    }

    /** Write the object's key on the row while the export still runs; null when it ended meanwhile. */
    private function nameObject(Tenancy $tenancy, SiteExport $export): ?string
    {
        return $tenancy->enter($this->siteId, function () use ($export): ?string {
            $key = SiteExportStorage::key(Cast::string(DB::table('sites')->where('id', $this->siteId)->value('ulid')), $export->ulid);
            $named = SiteExport::query()->whereKey($export->id)->where('status', SiteExport::RUNNING)->update(['storage_key' => $key]);

            return $named === 1 ? $key : null;
        });
    }

    /** An object of an export that did not end as ready: gone now, or left to the sweep by its key. */
    private function discard(Tenancy $tenancy, string $key): void
    {
        if (SiteExportStorage::delete($key)) {
            $tenancy->enter($this->siteId, fn (): int => SiteExport::query()->whereKey($this->exportId)->where('status', SiteExport::FAILED)->update(['storage_key' => null]));
        }
    }

    private function putBack(SiteExportOutcome $outcome): void
    {
        if (now()->getTimestamp() - $this->since >= self::WAIT_SECONDS) {
            $outcome->failed($this->siteId, $this->exportId, SiteExportOutcome::BUSY, $this->screenUrl);

            return;
        }
        // a new job rather than release(): a release would count as the one try this job has
        self::dispatch($this->siteId, $this->exportId, $this->since, $this->screenUrl)->delay(random_int(...self::PUT_BACK_SECONDS));
    }
}
