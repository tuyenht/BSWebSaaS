<?php

declare(strict_types=1);

namespace App\Modules\Cms\Listeners;

use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\SiteFeatureOverridden;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A website whose own value turns «Văn bản» on gets the section at once (OpenLegalDocumentSection),
 * after that change has committed and in a transaction of its own: a change rolled back opens nothing,
 * and a failure here is logged and leaves the feature on, for the daily `cms:open-legal-documents` to
 * try again.
 */
final readonly class OpenLegalDocumentsOnFeatureOn
{
    public function __construct(private Tenancy $tenancy) {}

    public function handle(SiteFeatureOverridden $event): void
    {
        if ($event->feature !== LegalDocumentSection::FEATURE || $event->value !== true) {
            return;
        }

        $siteId = $event->siteId;
        DB::afterCommit(function () use ($siteId): void {
            try {
                $this->tenancy->enter($siteId, static fn (): bool => app(OpenLegalDocumentSection::class)->handle());
            } catch (Throwable $e) {
                Log::error('Opening the legal documents section failed for a site', ['site_id' => $siteId, 'exception' => $e]);
            }
        });
    }
}
