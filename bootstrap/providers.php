<?php

use App\Modules\Admin\Providers\AdminServiceProvider;
use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\Billing\Providers\BillingServiceProvider;
use App\Modules\Catalog\Providers\CatalogServiceProvider;
use App\Modules\Cms\Providers\CmsServiceProvider;
use App\Modules\Forms\Providers\FormsServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Mcp\Providers\McpServiceProvider;
use App\Modules\Media\Providers\MediaServiceProvider;
use App\Modules\Monitoring\Providers\MonitoringServiceProvider;
use App\Modules\Notifications\Providers\NotificationsServiceProvider;
use App\Modules\Provisioning\Providers\ProvisioningServiceProvider;
use App\Modules\Rbac\Providers\RbacServiceProvider;
use App\Modules\Shared\Providers\SharedServiceProvider;
use App\Modules\Signup\Providers\SignupServiceProvider;
use App\Modules\Storefront\Providers\StorefrontServiceProvider;
use App\Modules\Tenancy\Providers\TenancyServiceProvider;
use App\Modules\Theme\Providers\ThemeServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    HorizonServiceProvider::class,
    SharedServiceProvider::class,
    IdentityServiceProvider::class,
    TenancyServiceProvider::class,
    RbacServiceProvider::class,
    AuditServiceProvider::class,
    BillingServiceProvider::class,
    NotificationsServiceProvider::class,
    ProvisioningServiceProvider::class,
    ThemeServiceProvider::class,
    CmsServiceProvider::class,
    FormsServiceProvider::class,
    MediaServiceProvider::class,
    CatalogServiceProvider::class,
    StorefrontServiceProvider::class,
    AdminServiceProvider::class,
    SignupServiceProvider::class,
    MonitoringServiceProvider::class,
    McpServiceProvider::class,
];
