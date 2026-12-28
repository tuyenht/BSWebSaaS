<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Providers;

use App\Modules\Provisioning\Console\AiUnpauseCommand;
use App\Modules\Provisioning\Console\FillEntryAuthorsCommand;
use App\Modules\Provisioning\Console\ImportAdminUnitsCommand;
use App\Modules\Provisioning\Console\LinkContactPageCommand;
use App\Modules\Provisioning\Console\LoadContentPackCommand;
use App\Modules\Provisioning\Console\PlatformAiWordsCommand;
use App\Modules\Provisioning\Console\PlatformPlanCommand;
use App\Modules\Provisioning\Console\PromoteAnVinhProductPostsToCatalogCommand;
use App\Modules\Provisioning\Console\ProvisionSiteCommand;
use App\Modules\Provisioning\Console\RecheckDomainsCommand;
use App\Modules\Provisioning\Console\RecheckWaitingDomainsCommand;
use App\Modules\Provisioning\Console\ReflowSitePermalinksCommand;
use App\Modules\Provisioning\Console\SeedAnVinhContentCommand;
use App\Modules\Provisioning\Console\SeedMeasurementCommand;
use App\Modules\Provisioning\Console\SiteDomainCommand;
use App\Modules\Provisioning\Console\SiteFeatureCommand;
use App\Modules\Provisioning\Console\SiteLocaleCommand;
use App\Modules\Provisioning\Console\SyncProductRoutesCommand;
use App\Modules\Provisioning\Console\SyncSiteProfilesFromBrandCommand;
use App\Modules\Provisioning\Support\PaidWebsites;
use App\Modules\Provisioning\Support\StaffSiteProvisioner;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Contracts\SiteProvisioner;
use Illuminate\Support\ServiceProvider;

final class ProvisioningServiceProvider extends ServiceProvider
{
    /**
     * The console's «Tạo website», and a customer buying a further website, ask for one through these seams
     * (the admin may not name Provisioning, which builds on the admin's settings readers).
     *
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        PaidWebsiteStarter::class => PaidWebsites::class,
        SiteProvisioner::class => StaffSiteProvisioner::class,
    ];

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ProvisionSiteCommand::class,
                SeedAnVinhContentCommand::class,
                LoadContentPackCommand::class,
                SeedMeasurementCommand::class,
                PromoteAnVinhProductPostsToCatalogCommand::class,
                ReflowSitePermalinksCommand::class,
                SyncSiteProfilesFromBrandCommand::class,
                ImportAdminUnitsCommand::class,
                SyncProductRoutesCommand::class,
                SiteLocaleCommand::class,
                LinkContactPageCommand::class,
                FillEntryAuthorsCommand::class,
                SiteFeatureCommand::class,
                AiUnpauseCommand::class,
                PlatformPlanCommand::class,
                PlatformAiWordsCommand::class,
                SiteDomainCommand::class,
                RecheckDomainsCommand::class,
                RecheckWaitingDomainsCommand::class,
            ]);
        }
    }
}
