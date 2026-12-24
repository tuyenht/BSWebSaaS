<?php

declare(strict_types=1);

namespace App\Modules\Forms\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Support\LeadBytes;
use App\Modules\Forms\Support\LeadFileStorage;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes, website by website, the files that have left their lead: rows with form_submission_id NULL.
 * Three things set it so: the foreign key, on every way a lead is deleted (erased at the visitor's
 * request, emptied from the Trash, past its retention period, with its form); a member deleting one CV
 * (DeleteLeadFile); and this command itself, which first takes the files whose keeping period has ended
 * (`delete_after`) off their lead, a lead in the Trash included. The lead stays. For each such row the
 * object goes first, then the row, so a key is never lost while its object still exists; a row whose
 * object could not be deleted stays for the next run, and so does what a run that died left behind.
 *
 * The ended files are taken off CHUNK at a time, oldest first, through form_submission_files_expiry_idx,
 * each chunk one short transaction in the website's context (Tenancy::enter: SET LOCAL + RLS). A row
 * another transaction holds at that moment (its lead being deleted) is skipped, not waited for.
 *
 * Then chunks of CHUNK rows in id order through form_submission_files_orphan_idx, the first of them read
 * in the transaction that took off the last ended files. Each chunk is read in
 * one short transaction, its objects are deleted outside any transaction (no database connection is
 * held while the bucket answers), and the rows whose objects are gone are deleted in a second short
 * transaction, still only where the file has left its lead (nothing ever sets it back); there they leave
 * what the website's leads take of its storage (LeadBytes). Re-running deletes nothing twice: deleting
 * an object that is already gone succeeds. A website with nothing to delete costs two indexed reads in one transaction.
 *
 * One audit row per website that lost anything: how many files, how many of them because their keeping
 * period had ended, and no file name or visitor data. Those are the files this command took off their
 * lead, in this run or an earlier one: a CV a member deleted, or one whose lead was deleted, is not among
 * them, even when its period ends before the sweep. The row's updated_at tells them apart: taking a file off
 * is the only change after its creation, a member can do it only before the period ends (DeleteLeadFile),
 * this command only after, and the foreign key leaves the time as it was. A website that fails, or an object that could not
 * be deleted, is reported; the others go on and the command then fails. Scheduled hourly.
 */
final class SweepLeadFiles extends Command
{
    private const int CHUNK = 200;

    #[\Override]
    protected $signature = 'forms:sweep-files';

    #[\Override]
    protected $description = 'Delete the files that have left their lead (object, then row): the lead deleted, the CV deleted by a member, or its keeping period ended';

    public function handle(Tenancy $tenancy): int
    {
        $swept = 0;
        $expired = 0;
        $failedSites = 0;
        $keptObjects = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            $site = ['swept' => 0, 'expired' => 0, 'kept' => 0];
            try {
                $this->sweepSite($tenancy, $siteId, $site);
            } catch (Throwable $e) {
                $failedSites++;
                Log::error('forms:sweep-files could not sweep a website.', ['site_id' => $siteId]);
                report($e);
            } finally {
                if ($site['swept'] > 0) {
                    try {
                        $tenancy->enter($siteId, fn () => Audit::record('forms.lead_files.swept', [
                            'meta' => ['count' => $site['swept'], 'expired' => $site['expired'], 'scheduled' => true],
                        ]));
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
                if ($site['kept'] > 0) {
                    Log::warning('forms:sweep-files could not delete some objects; their rows stay for the next run.', ['site_id' => $siteId, 'count' => $site['kept']]);
                }
            }
            $swept += $site['swept'];
            $expired += $site['expired'];
            $keptObjects += $site['kept'];
        }

        $this->info("Deleted {$swept} file(s) that had left their lead, {$expired} of them because their keeping period had ended.");
        if ($failedSites > 0 || $keptObjects > 0) {
            $this->error("{$failedSites} website(s) could not be swept and {$keptObjects} object(s) could not be deleted (see the log).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Takes the files whose keeping period has ended off their lead, oldest first
     * (form_submission_files_expiry_idx), so that no one reaches them and the walk finds them: up to
     * CHUNK of them, in the website's context and the caller's transaction.
     *
     * @return bool whether there may be more
     */
    private function takeOffExpired(int $siteId): bool
    {
        $ids = FormSubmissionFile::query()
            ->where('site_id', $siteId)
            ->whereNotNull('form_submission_id')
            ->where('delete_after', '<=', now())
            ->orderBy('delete_after')
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->lock('for update skip locked')
            ->toBase()
            ->pluck('id')
            ->all();
        if ($ids !== []) {
            FormSubmissionFile::query()
                ->where('site_id', $siteId)
                ->whereIn('id', $ids)
                ->toBase()
                ->update(['form_submission_id' => null, 'updated_at' => now()]);
        }

        return count($ids) === self::CHUNK;
    }

    /**
     * The next CHUNK files that have left their lead, in id order after $after; on the first read
     * ($after 0) the ended ones are taken off first, so that the walk starts with all of them in it.
     * `expired`: taken off because its period had ended (see the class comment).
     *
     * @return list<object{id: int|string, storage_key: string|null, expired: bool}>|null null while more are to be taken off
     */
    private function nextFiles(int $siteId, int $after): ?array
    {
        if ($after === 0 && $this->takeOffExpired($siteId)) {
            return null;
        }

        /** @var list<object{id: int|string, storage_key: string|null, expired: bool}> $rows */
        $rows = FormSubmissionFile::query()
            ->where('site_id', $siteId)
            ->whereNull('form_submission_id')
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->toBase()
            ->selectRaw('id, storage_key, coalesce(updated_at >= delete_after, false) as expired')
            ->get()
            ->all();

        return $rows;
    }

    /**
     * @param  array{swept: int, expired: int, kept: int}  $site  counts so far, kept up to date chunk by chunk
     */
    private function sweepSite(Tenancy $tenancy, int $siteId, array &$site): void
    {
        $disk = LeadFileStorage::disk();
        $after = 0;
        do {
            do {
                $rows = $tenancy->enter($siteId, fn (): ?array => $this->nextFiles($siteId, $after));
            } while ($rows === null);
            if ($rows === []) {
                return;
            }

            $gone = [];
            $expired = [];
            foreach ($rows as $row) {
                $id = Cast::int($row->id);
                $after = $id;
                $key = Cast::stringOrNull($row->storage_key);
                if ($key === null || $disk->delete($key)) {
                    $gone[] = $id;
                    if ($row->expired) {
                        $expired[] = $id;
                    }
                } else {
                    $site['kept']++;
                }
            }

            if ($gone !== []) {
                [$orphaned, $ended] = $tenancy->enter($siteId, function () use ($siteId, $gone, $expired): array {
                    app(LeadBytes::class)->removingFiles($gone);
                    $delete = fn (array $ids): int => $ids === [] ? 0 : FormSubmissionFile::query()
                        ->where('site_id', $siteId)
                        ->whereNull('form_submission_id')
                        ->whereIn('id', $ids)
                        ->toBase()
                        ->delete();

                    return [$delete(array_values(array_diff($gone, $expired))), $delete($expired)];
                });
                $site['swept'] += $orphaned + $ended;
                $site['expired'] += $ended;
            }
        } while (count($rows) === self::CHUNK);
    }
}
