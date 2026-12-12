<?php

/*
 * The console's top-bar search lives in the admin module, next to the website admin's search, and reads
 * the platform-wide tables only: none of its classes reaches a website's content (posts and pages,
 * products, leads, a website's members), so a tenant's rows cannot surface in it whatever a query does.
 */

arch('the console search classes live in the admin module')
    ->expect('App\Modules\Admin\Support\Search\Platform')
    ->classes()
    ->toBeFinal()
    ->toOnlyBeUsedIn('App\Modules\Admin');

arch('the staff reader lives in the admin module')
    ->expect('App\Modules\Admin\Support\Staff')
    ->toOnlyBeUsedIn('App\Modules\Admin');

foreach (['App\Modules\Cms', 'App\Modules\Catalog', 'App\Modules\Forms', 'App\Modules\Admin\Support\Members', 'App\Modules\Admin\Support\Search\EntrySource',
    'App\Modules\Admin\Support\Search\ProductSource', 'App\Modules\Admin\Support\Search\MemberSource', 'App\Modules\Admin\Support\Search\SearchContext'] as $tenantContent) {
    foreach (['App\Modules\Admin\Support\Search\Platform', 'App\Modules\Admin\Support\Staff', 'App\Modules\Admin\Support\Customers\CustomerDirectory', 'App\Modules\Admin\Support\Sites\SiteDirectory'] as $reader) {
        arch("{$reader} reads no website content ({$tenantContent})")
            ->expect($reader)
            ->not->toUse($tenantContent);
    }
}
