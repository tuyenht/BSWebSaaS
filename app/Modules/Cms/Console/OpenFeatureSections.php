<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Actions\OpenFeatureSection;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates one feature's section (OpenFeatureSection) on every website that has the feature and does not
 * have the section yet. Safe to re-run. Each command is scheduled daily (routes/console.php) for websites
 * that get the feature from a plan; a website's own value opens the section as soon as it is turned on
 * (OpenSectionsOnFeatureOn). The section appears in the admin menu and its categories on the website the
 * moment they are created.
 *
 * One website at a time, each in its own tenant transaction (Tenancy::eachSite), so a website that fails is
 * rolled back whole, logged and skipped; the others are still done and the command then exits non-zero.
 */
abstract class OpenFeatureSections extends Command
{
    /** What follows the command's name in its signature. */
    protected const string OPTIONS = '
        {--site= : Only the website with this id}
        {--dry-run : Count the websites that would get the section and write nothing}';

    protected function open(Tenancy $tenancy, OpenFeatureSection $open): int
    {
        $dry = (bool) $this->option('dry-run');
        $only = $this->option('site');

        // `--site` with no number after it reads as null, the same as no option at all: every website
        if ($only !== null || $this->input->hasParameterOption('--site', true)) {
            // a mistyped id must never open the section on another website
            $raw = (string) $only; // an int when called from code (Artisan::call)
            $only = ctype_digit($raw) ? (int) $raw : 0;
            // sites is platform-wide (D6)
            if ($only === 0 || ! DB::table('sites')->where('id', $only)->exists()) {
                $this->error("No website with the id {$raw}.");

                return self::INVALID;
            }
        }

        $opened = 0;
        $failed = 0;

        try {
            $done = $tenancy->eachSite(
                static fn (): bool => $dry ? $open->needed() : $open->handle(),
                // counted once the website's work is committed
                kept: static function (bool $new) use (&$opened): void {
                    $opened += $new ? 1 : 0;
                },
                siteIds: $only === null ? null : [$only],
            );
        } catch (SitesFailed $e) {
            $done = $e->done;
            $failed = count($e->siteIds);
            $this->error($e->getMessage());
        }

        $this->info(sprintf('Checked %d website(s); %s the section on %d; failed on %d.', $done + $failed, $dry ? 'would create' : 'created', $opened, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
