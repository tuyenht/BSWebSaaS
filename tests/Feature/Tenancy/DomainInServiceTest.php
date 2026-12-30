<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Which domain is in service, as its readers in Tenancy tell it: where a website's visitors are sent (SiteResolver)
 * and the address it is read at (SiteDirectory). The admin's website switcher: WebsiteSwitcherTest.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
});

it('sends to a customer\'s own primary domain only while it is in service', function (array $state, bool $redirected, bool $readAt): void {
    $domains = DB::connection('pgsql_admin')->table('domains');
    (clone $domains)->where('site_id', 1)->update(['is_primary' => false]);
    (clone $domains)->insert($state + ['site_id' => 1, 'hostname' => 'own.example', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(),
        'ssl_status' => 'active', 'failing_since' => null, 'created_at' => now(), 'updated_at' => now()]);

    expect(app(SiteResolver::class)->primaryHostFor(1))->toBe($redirected ? 'own.example' : 'a.test')
        ->and(app(SiteDirectory::class)->addressInService(1))->toBe($readAt ? ['host' => 'own.example', 'own' => true] : null);
})->with([
    'verified, HTTPS on' => [[], true, true],
    'HTTPS not on yet' => [['ssl_status' => 'pending'], true, false],
    'marked failing' => [['failing_since' => '2026-01-02 03:04:05+00'], false, false],
    'not verified' => [['verified_at' => null], false, false],
]);

it('reads a website at its platform subdomain while that is the primary one, and nowhere once it is not open', function (): void {
    expect(app(SiteDirectory::class)->addressInService(1))->toBe(['host' => 'a.test', 'own' => false]);

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    expect(app(SiteDirectory::class)->addressInService(1))->toBeNull();
});
