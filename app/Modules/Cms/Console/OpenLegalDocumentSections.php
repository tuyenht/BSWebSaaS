<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Creates the «Văn bản» section and its ready-made kinds (OpenLegalDocumentSection) on every website
 * whose plan includes it and that does not have it yet. Safe to re-run. Scheduled daily
 * (routes/console.php) for websites that get the feature from a plan; a website's own value opens the
 * section as soon as it is turned on (OpenLegalDocumentsOnFeatureOn). The section appears in the admin
 * menu and its categories on the website the moment they are created.
 *
 * One website at a time, each in its own tenant transaction, so a website that fails is rolled back
 * whole, logged and skipped; the others are still done and the command then exits non-zero.
 */
final class OpenLegalDocumentSections extends Command
{
    #[\Override]
    protected $signature = 'cms:open-legal-documents
        {--site= : Only the website with this id}
        {--dry-run : Count the websites that would get the section and write nothing}';

    #[\Override]
    protected $description = 'Create the «Văn bản» section and its kinds on websites whose plan includes it (safe to re-run)';

    public function handle(Tenancy $tenancy, OpenLegalDocumentSection $open): int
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

        $checked = 0;
        $opened = 0;
        $failed = 0;

        foreach ($only === null ? $tenancy->siteIds() : [$only] as $siteId) {
            $checked++;
            try {
                $opened += $tenancy->enter($siteId, static fn (): bool => $dry ? $open->needed() : $open->handle()) === true ? 1 : 0;
            } catch (Throwable $e) {
                $failed++;
                Log::error('Opening the legal documents section failed for a site', ['site_id' => $siteId, 'exception' => $e]);
                $this->error("Site {$siteId}: {$e->getMessage()}");
            }
        }

        $this->info(sprintf('Checked %d website(s); %s the section on %d; failed on %d.', $checked, $dry ? 'would create' : 'created', $opened, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
