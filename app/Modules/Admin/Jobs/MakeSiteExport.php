<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportContent;
use App\Modules\Admin\Support\SiteExport\SiteExportFile;
use App\Modules\Admin\Support\SiteExport\SiteExportLibrary;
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
 * Makes one file of one export: reads what goes in it, packs it on the server's disk, puts it in the private
 * store and tells whoever asked. An export of the content is one file; one with the library of pictures is as
 * many as it needs, one run each.
 *
 *  - After a file that is not the last, the row goes back to queued with what is done so far and the next run
 *    is queued for later, past the time any other export waits before it asks again: the platform's
 *    one place is open to them between two files.
 *  - A run goes on, and ends the export, only while the export stands at the very try of the very file it
 *    makes ($file, $attempt; SiteExport::isAt()): one handed out twice does nothing, and the late word that
 *    a worker died ends no other run.
 *  - A file with pictures is tried again, RETRIES times at most, when the store, the time or something nobody
 *    foresaw (the database gone for a moment) failed it, and when its worker was killed (a release stops the
 *    workers): hours of finished files would go with it.
 *  - It runs beside the steps AI writes (WritePostStep), on the connection whose retry_after is longer than
 *    $timeout. One export of the whole platform at a time, so the other workers stay with AI: one that finds
 *    another running is queued anew for later, WAIT_SECONDS at most, then fails with a sentence.
 *  - The rights of whoever asked are asked again here: the person may have lost them since the press.
 *  - No transaction is open while the file is written, packed or sent.
 *  - The first file's key is on the row before its object exists and names the others, so whatever stops the
 *    job later, a row names every object and the sweep (exports:sweep) deletes them. An export that fails
 *    here takes the files made before with it.
 *  - $tries is 1: a worker killed in the middle leaves the job to be handed out once more after retry_after,
 *    which ends in failed(). Were the queue itself lost, the sweep marks the export failed.
 *  - The next run is queued before the row that waits for it is committed: a worker killed between the two then
 *    leaves a run that does nothing, never an export without one. Its delay is far longer than the commit.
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

    /**
     * The least seconds one is put back for, at first and after a long wait; the most is twice that. The place goes to
     * whoever asks first once it is free, so one that waits longer asks more often: a second less for each ASK_SOONER
     * seconds. Else, with many at once, the same one could lose every turn, and its finished files with them.
     */
    private const array PUT_BACK_SECONDS = [30, 2];

    private const int ASK_SOONER = 180;

    /** How often one file with pictures is tried again, and the seconds before each. */
    private const int RETRIES = 2;

    private const int RETRY_SECONDS = 60;

    /** Longer than any export is put back for, so each that waits asks once before the next file of this one. */
    private const int NEXT_FILE_SECONDS = 65;

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /** Which file of the export this run makes, and the how manieth try of it. Not promoted: a job queued without them reads these values. */
    public int $file = 1;

    public int $attempt = 1;

    /**
     * @param  int  $since  when this file was first queued (a Unix time)
     * @param  string|null  $screenUrl  the settings screen at the website's address, for the mail
     */
    public function __construct(
        public readonly int $siteId,
        public readonly int $exportId,
        public readonly int $since,
        public readonly ?string $screenUrl = null,
        int $file = 1,
        int $attempt = 1,
    ) {
        $this->file = $file;
        $this->attempt = $attempt;
        $this->onConnection(WritePostStep::CONNECTION);
        $this->onQueue(WritePostStep::QUEUE);
        $this->afterCommit();
    }

    public function handle(Tenancy $tenancy, SiteExportContent $content, SiteExportLibrary $library, SiteExportLimits $limits, SiteExportAccess $access, SiteExportOutcome $outcome): void
    {
        $export = $tenancy->enter($this->siteId, fn (): ?SiteExport => SiteExport::query()->whereKey($this->exportId)->first(['id', 'site_id', 'status', 'files', 'attempt']));
        if (! $this->isNext($export)) {
            return;
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->putBack($tenancy, $outcome);

            return;
        }
        try {
            // under the lock no other export writes here, so what is there was left by a killed worker
            SiteExportFile::clearLeftovers($limits);
            $export = $tenancy->enter($this->siteId, fn (): SiteExport|string|null => $this->begin($access));
            if (is_string($export)) {
                $this->fail($tenancy, $outcome, $export);
            } elseif ($export !== null) {
                $this->make($tenancy, $content, $library, $limits, $outcome, $export);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The worker died, ran out of time, or the job broke: the file is made again, or the export says that it
     * failed; what this run left on the server's disk goes. An export already past this run is left alone.
     */
    public function failed(?Throwable $e = null): void
    {
        try {
            $tenancy = app(Tenancy::class);
            $export = $tenancy->enter($this->siteId, fn (): ?SiteExport => SiteExport::query()->whereKey($this->exportId)->first(['id', 'site_id', 'ulid', 'scope', 'files', 'attempt']));
            if ($export === null || ! $export->isAt($this->file, $this->attempt)) {
                return;
            }
            if (! $this->tryAgain($tenancy, $export)) {
                app(SiteExportOutcome::class)->failed($this->siteId, $this->exportId, SiteExportOutcome::FAULT, $this->screenUrl, run: $this->run());
            }
            SiteExportFile::clear($export->ulid, app(SiteExportLimits::class));
        } catch (Throwable $error) {
            report($error);
        }
    }

    /** Whether the export waits for this run. */
    private function isNext(?SiteExport $export): bool
    {
        return $export !== null && $export->status === SiteExport::QUEUED && $export->isAt($this->file, $this->attempt);
    }

    /** @return array{file: int, attempt: int} */
    private function run(): array
    {
        return ['file' => $this->file, 'attempt' => $this->attempt];
    }

    /** Mark it as being made; the code of what stops it; null when it no longer waits. */
    private function begin(SiteExportAccess $access): SiteExport|string|null
    {
        $export = SiteExport::query()->whereKey($this->exportId)->lockForUpdate()->first();
        if ($export === null || ! $this->isNext($export)) {
            return null;
        }
        $asker = $export->requested_by === null ? null : User::query()->find($export->requested_by);
        if ($asker === null || ! $access->allows($asker, $export->scope)) {
            return SiteExportOutcome::RIGHT;
        }
        $export->update(['status' => SiteExport::RUNNING, 'started_at' => $export->started_at ?? now(), 'worked_at' => now()]);

        return $export;
    }

    private function make(Tenancy $tenancy, SiteExportContent $content, SiteExportLibrary $library, SiteExportLimits $limits, SiteExportOutcome $outcome, SiteExport $export): void
    {
        $first = $export->storage_key;
        $file = null;
        try {
            $file = new SiteExportFile($export->ulid, $limits);
            $file->check();
            $part = $export->scope === SiteExport::CONTENT
                ? ['counts' => $content->write($this->siteId, $export->format, $export->locale, $file), 'last' => true]
                : $library->fill($export, $this->file, $file, $this->attempt > self::RETRIES);
            if (! $part['last'] && $this->file >= $limits->maxFiles) {
                throw new SiteExportStopped(SiteExportStopped::TOO_MANY);
            }
            $path = $file->pack();
            $bytes = (int) filesize($path);
            $first = $this->nameObject($tenancy, $export);
            if ($first === null) {
                return;
            }
            SiteExportStorage::put(SiteExportStorage::ofFile($first, $this->file), $path);
            $files = isset($part['pictures']) ? [...$export->files ?? [], ['bytes' => $bytes, 'pictures' => $part['pictures']]] : null;
            $stands = $files === null || $part['last']
                ? $outcome->ready($this->siteId, $export->id, $files === null ? $bytes : array_sum(array_column($files, 'bytes')), $part['counts'], $this->screenUrl, $files, $this->run())
                : $this->goOn($tenancy, ['files' => $files, 'counts' => $part['counts'], ...$part['place']]);
            if (! $stands) {
                $this->discard($tenancy, $first);
            }
        } catch (Throwable $e) {
            report($e);
            // another moment may not have it; no room on the disk, too large or too many would only fail again
            $passes = ! $e instanceof SiteExportStopped || in_array($e->reason, [SiteExportStopped::STORAGE, SiteExportStopped::READING, SiteExportStopped::TIME], true);
            if (! $passes || ! $this->tryAgain($tenancy, $export)) {
                $this->fail($tenancy, $outcome, $e instanceof SiteExportStopped ? $e->reason : SiteExportOutcome::FAULT, $first);
            }
        } finally {
            $file?->remove();
        }
    }

    /** Write the key of the first object on the row while the export still runs, and answer it; null when it ended meanwhile. */
    private function nameObject(Tenancy $tenancy, SiteExport $export): ?string
    {
        return $tenancy->enter($this->siteId, function () use ($export): ?string {
            $key = SiteExportStorage::key(Cast::string(DB::table('sites')->where('id', $this->siteId)->value('ulid')), $export->ulid);
            $named = SiteExport::query()->whereKey($export->id)->where('status', SiteExport::RUNNING)->update(['storage_key' => $key]);

            return $named === 1 ? $key : null;
        });
    }

    /**
     * Put the export back in the queue for its next file, with what is done so far.
     *
     * @param  array<string, mixed>  $done
     * @return bool false: it ended meanwhile
     */
    private function goOn(Tenancy $tenancy, array $done): bool
    {
        return $this->requeue($tenancy, $done, new self($this->siteId, $this->exportId, now()->getTimestamp(), $this->screenUrl, $this->file + 1), self::NEXT_FILE_SECONDS);
    }

    /** Queue the same file once more; false when its tries are used up, or the export is not at this run any more. */
    private function tryAgain(Tenancy $tenancy, SiteExport $export): bool
    {
        if ($export->scope === SiteExport::CONTENT || $this->attempt > self::RETRIES) {
            return false;
        }
        try {
            return $this->requeue($tenancy, [], new self($this->siteId, $this->exportId, now()->getTimestamp(), $this->screenUrl, $this->file, $this->attempt + 1), self::RETRY_SECONDS);
        } catch (Throwable $error) {
            report($error);

            return false;
        }
    }

    /**
     * The export waits for $next, which is queued; false, and nothing changes, when it is not at this run any more.
     *
     * @param  array<string, mixed>  $change
     */
    private function requeue(Tenancy $tenancy, array $change, self $next, int $seconds): bool
    {
        return $tenancy->enter($this->siteId, function () use ($change, $next, $seconds): bool {
            $export = SiteExport::query()->whereKey($this->exportId)->lockForUpdate()->first();
            if ($export === null || ! $export->isActive() || ! $export->isAt($this->file, $this->attempt)) {
                return false;
            }
            $export->update([...$change, 'status' => SiteExport::QUEUED, 'attempt' => $next->attempt, 'worked_at' => now()]);
            dispatch($next->beforeCommit()->delay($seconds));

            return true;
        });
    }

    /** End the export as failed, and delete every file it has in the store; nothing when another run makes it. */
    private function fail(Tenancy $tenancy, SiteExportOutcome $outcome, string $code, ?string $first = null): void
    {
        $outcome->failed($this->siteId, $this->exportId, $code, $this->screenUrl, run: $this->run());
        $this->discard($tenancy, $first);
    }

    /**
     * The objects of an export that did not end as ready, this run's own included: gone now, or left to the
     * sweep by the key on the row. $first: the key of its first file, when this run knows it.
     */
    private function discard(Tenancy $tenancy, ?string $first): void
    {
        $export = $tenancy->enter($this->siteId, fn (): ?SiteExport => SiteExport::query()->whereKey($this->exportId)->first(['id', 'site_id', 'status', 'storage_key']));
        if ($export !== null && ($export->status === SiteExport::READY || $export->isActive())) {
            return; // only its mail failed, and its files are offered; or another run goes on with them
        }
        $first = $export->storage_key ?? $first;
        if ($first !== null && SiteExportStorage::deleteFiles($first, $this->file)) {
            $tenancy->enter($this->siteId, fn (): int => SiteExport::query()->whereKey($this->exportId)->where('status', SiteExport::FAILED)->update(['storage_key' => null]));
        }
    }

    private function putBack(Tenancy $tenancy, SiteExportOutcome $outcome): void
    {
        $waited = now()->getTimestamp() - $this->since;
        if ($waited >= self::WAIT_SECONDS) {
            $this->fail($tenancy, $outcome, SiteExportOutcome::BUSY);

            return;
        }
        [$first, $last] = self::PUT_BACK_SECONDS;
        $least = min($first, max($last, $first - intdiv($waited, self::ASK_SOONER)));
        // a new job rather than release(): a release would count as the one try this job has
        self::dispatch($this->siteId, $this->exportId, $this->since, $this->screenUrl, $this->file, $this->attempt)->delay($least + random_int(0, $least));
    }
}
