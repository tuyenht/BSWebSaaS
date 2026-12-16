<?php

use App\Modules\Tenancy\Domains\AuthoritativeDnsLookup;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\DnsTransport;
use App\Modules\Tenancy\Domains\Pointing;
use App\Modules\Tenancy\Domains\SystemDnsLookup;
use Tests\Fixtures\FakeDnsServers;

/*
 * Which DNS the domain checks read: the domains' own authoritative servers by default, the server's
 * resolver only when `tenancy.custom_domains.dns_mode` says `system`. Both sides of the pointing
 * check (the customer's domain and the host customers point at) go through the same lookup.
 */

it('reads DNS from the authoritative servers by default', function (): void {
    expect(config('tenancy.custom_domains.dns_mode'))->toBe('authoritative')
        ->and(app(DnsLookup::class))->toBeInstanceOf(AuthoritativeDnsLookup::class);
});

it('reads DNS through the system resolver when told to', function (): void {
    config(['tenancy.custom_domains.dns_mode' => 'system']);

    expect(app(DnsLookup::class))->toBeInstanceOf(SystemDnsLookup::class);
});

it('reads both the domain and the target host from their authoritative servers', function (): void {
    config(['tenancy.custom_domains.target' => 'website.baoson.net']);
    $dns = (new FakeDnsServers)
        ->zone('vn', '45.1.0.1')
        ->zone('net', '45.1.0.2')
        ->delegate('45.1.0.1', 'congty.vn', ['ns1.congty.vn' => ['45.2.0.1']])
        ->answer('45.2.0.1', 'congty.vn', 'A', FakeDnsServers::aa([['congty.vn', 'A', '104.21.0.10']]))
        ->answer('45.2.0.1', 'khac.congty.vn', 'A', FakeDnsServers::aa([['khac.congty.vn', 'A', '104.21.0.99']]))
        ->delegate('45.1.0.2', 'baoson.net', ['ns1.baoson.net' => ['45.3.0.1']])
        ->answer('45.3.0.1', 'website.baoson.net', 'A', FakeDnsServers::aa([['website.baoson.net', 'A', '104.21.0.10']]));
    app()->instance(DnsTransport::class, $dns);

    $pointing = app(Pointing::class);

    expect($pointing->targetResolves())->toBeTrue()
        ->and($pointing->problem('congty.vn'))->toBeNull()
        ->and($pointing->problem('khac.congty.vn'))->toBe('points_elsewhere')
        ->and($pointing->problem('chua.vn'))->toBe('not_pointing')
        ->and(collect($dns->asked)->pluck('server')->unique()->values()->all())
        ->toContain('45.2.0.1', '45.3.0.1');
});
