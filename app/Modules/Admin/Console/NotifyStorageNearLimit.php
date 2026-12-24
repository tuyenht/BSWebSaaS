<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Notifications\StorageNearLimitNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tell whoever runs a website's settings, and may open its library, that the website has used 80 % or
 * 95 % of its plan's room (MediaStorage::markReached()). The mark last told is kept in site_counters
 * (TOLD): a higher one is told and stored, a lower one only stored, so it is told again when the
 * website fills up again. Skipped: a website in the trash or not open (its people cannot sign in to
 * act), one without the media library, one whose plan gives no room. Where nobody holds both rights
 * nothing is stored: the first person given them is told.
 *
 * Website by website inside its tenant context, one transaction each; the notice is queued once that
 * transaction commits. Raising the mark is one statement, so two runs never tell twice. A website
 * that fails is logged and skipped, the others are still told, and the command then exits non-zero;
 * its mark goes back to what it was, so the next run tells it (a reader already queued hears twice).
 * Only a run killed between the commit and the queueing loses that website's notice of that mark.
 * With --minutes the run stops on time and the next one goes on with the websites left (SiteTurns).
 */
final class NotifyStorageNearLimit extends Command
{
    /** The site_counters metric holding the mark last told: 0, 80 or 95. */
    public const string TOLD = 'storage.told_mark';

    #[\Override]
    protected $signature = 'storage:notify-near-limit
        {--minutes= : Stop after this many minutes and go on from there the next run; default no limit}';

    #[\Override]
    protected $description = 'Tell each website that has used 80 % or 95 % of its storage (once per mark; safe to re-run)';

    public function handle(Tenancy $tenancy): int
    {
        $minutes = SiteTurns::minutes($this->option('minutes'));
        if ($minutes === false) {
            $this->error('--minutes must be a whole number of minutes, 1 or more.');

            return self::INVALID;
        }
        $turns = new SiteTurns($tenancy, 'storage:notify-near-limit', $minutes);
        $sites = 0;
        $told = 0;
        $failed = 0;

        foreach ($turns->walk() as $siteId) {
            $sites++;
            $before = null;
            try {
                $told += $tenancy->enter($siteId, function () use ($siteId, &$before): int {
                    return $this->tell($siteId, $before);
                });
            } catch (Throwable $e) {
                $failed++;
                $this->takeBack($tenancy, $siteId, $before);
                Log::error('Storage notice failed for a site', ['site_id' => $siteId, 'exception' => $e]);
                $this->error("Site {$siteId}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$sites} site(s); told {$told}.".$turns->note());
        if ($failed > 0) {
            $this->error("Failed on {$failed} site(s); see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Look at the current website and tell its people when it reached a higher mark; 1 when it did.
     *
     * @param-out  int|null  $before  the mark that stood before this one was raised
     */
    private function tell(int $siteId, ?int &$before): int
    {
        // the trash is left out by the model's soft-delete scope
        $site = Site::query()->whereKey($siteId)->first(['id', 'status']);
        if ($site === null || $site->status !== 'active' || ! in_array('media', app(Entitlement::class)->entitledModuleKeys(), true)) {
            return 0;
        }

        $usage = app(MediaStorage::class)->usage();
        if ($usage['limit'] <= 0) {
            return 0;
        }

        $mark = MediaStorage::markReached($usage['used'], $usage['limit']);
        $counters = app(SiteCounters::class);
        $told = $counters->read([self::TOLD])['values'][self::TOLD];
        if ($mark <= $told) {
            if ($mark < $told) {
                $counters->lower(self::TOLD, $mark);
            }

            return 0;
        }

        $readers = User::query()->holdingPermission('settings.manage')->holdingPermission('media.view')->get();
        if ($readers->isEmpty() || ! $counters->raise(self::TOLD, $mark)) {
            return 0;
        }
        $before = $told;

        // each reads it in their own language (User::preferredLocale())
        $notice = new StorageNearLimitNotification($mark, $usage['used'], $usage['limit'], app(MediaStorage::class)->refuses());
        $notice->tenantSiteId = $siteId;
        Notification::send($readers, $notice->afterCommit());

        return 1;
    }

    /** Put back the mark a failed website had, when it was raised: its notices may not have been queued. */
    private function takeBack(Tenancy $tenancy, int $siteId, ?int $before): void
    {
        if ($before === null) {
            return;
        }

        try {
            $tenancy->enter($siteId, fn () => app(SiteCounters::class)->lower(self::TOLD, $before));
        } catch (Throwable $e) {
            Log::error('Storage notice: the mark could not be put back', ['site_id' => $siteId, 'exception' => $e]);
        }
    }
}
