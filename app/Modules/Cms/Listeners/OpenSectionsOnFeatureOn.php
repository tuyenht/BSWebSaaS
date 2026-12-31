<?php

declare(strict_types=1);

namespace App\Modules\Cms\Listeners;

use App\Modules\Cms\Actions\OpenDocumentLibrary;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\SiteFeatureOverridden;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A website that has «Văn bản» or «Thư viện tài liệu» after a change of its own value (turned on, or its own
 * «off» taken away while its plan gives the feature) gets the section at once (OpenFeatureSection, which asks
 * whether the feature is on), after that change has committed and in a transaction of its own: a change
 * rolled back opens nothing, and a failure here is logged and leaves the feature on, for the section's daily
 * command (OpenFeatureSections) to try again.
 */
final readonly class OpenSectionsOnFeatureOn
{
    /** The action that opens the section of each feature. */
    private const array ACTIONS = [
        LegalDocumentSection::FEATURE => OpenLegalDocumentSection::class,
        DocumentLibrary::FEATURE => OpenDocumentLibrary::class,
    ];

    public function __construct(private Tenancy $tenancy, private CurrentSite $site) {}

    public function handle(SiteFeatureOverridden $event): void
    {
        $action = self::ACTIONS[$event->feature] ?? null;
        if ($action === null || $event->value === false) {
            return;
        }

        $siteId = $event->siteId;
        DB::afterCommit(function () use ($siteId, $action): void {
            try {
                $this->tenancy->enter($siteId, static fn (): bool => app($action)->handle());
            } catch (Throwable $e) {
                // a fault before the work began leaves the website entered; the caller has none by now
                $this->site->clear();
                Log::error($action::FAULT, ['site_id' => $siteId, 'exception' => $e]);
            }
        });
    }
}
