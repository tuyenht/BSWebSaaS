<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\Sites\SiteNearLimits;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Count what each website uses of its plan's limits and keep the ones it has used 80 % or more of — a use
 * of one is never near — (SiteNearLimits), for the console's «Tổng quan». Writes figures only: it tells
 * nobody and stops nothing.
 *
 * Website by website inside its tenant context, one transaction each, the same few statements for every
 * one. A website that fails keeps the rows it had, is logged and skipped, the others are still measured,
 * and the command then exits non-zero. Safe to run again at any time.
 * With --minutes the run stops on time and the next one goes on with the websites left (SiteTurns).
 * The end of a run that measured any open website, or had none to measure, is kept as the time of measuring;
 * a run in which every open one failed leaves it. The very first one counts
 * only once every website is measured, none failing: before that nobody can say the others are not near a limit.
 */
final class MeasureSiteLimits extends Command
{
    #[\Override]
    protected $signature = 'sites:measure-limits
        {--minutes= : Stop after this many minutes and go on from there the next run; default no limit}';

    #[\Override]
    protected $description = 'Find the websites that have used 80 % or more of a limit of their plan, a use of one never counted (safe to re-run)';

    public function handle(Tenancy $tenancy, PlatformSettings $platform): int
    {
        $minutes = SiteTurns::minutes($this->option('minutes'));
        if ($minutes === false) {
            $this->error('--minutes must be a whole number of minutes, 1 or more.');

            return self::INVALID;
        }
        $turns = new SiteTurns($tenancy, 'sites:measure-limits', $minutes);
        $sites = 0;
        $measured = 0;
        $near = 0;
        $failed = 0;

        foreach ($turns->walk() as $siteId) {
            $sites++;
            try {
                $limits = $tenancy->enter($siteId, fn (): ?int => app(SiteNearLimits::class)->refresh($siteId));
                $measured += $limits === null ? 0 : 1;
                $near += $limits > 0 ? 1 : 0;
            } catch (Throwable $e) {
                $failed++;
                Log::error('The limits of a site could not be measured', ['site_id' => $siteId, 'exception' => $e]);
                $this->error("Site {$siteId}: {$e->getMessage()}");
            }
        }

        $this->info("Measured {$sites} site(s); {$near} near a limit.".$turns->note());
        $kept = $platform->get(SiteNearLimits::MEASURED_GROUP, SiteNearLimits::MEASURED_KEY) !== null;
        if ($kept ? $measured > 0 || $failed === 0 : $failed === 0 && ! $turns->stoppedEarly()) {
            $platform->put(SiteNearLimits::MEASURED_GROUP, SiteNearLimits::MEASURED_KEY, ['at' => now()->toIso8601String()]);
        }
        if ($failed > 0) {
            $this->error("Failed on {$failed} site(s); see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
