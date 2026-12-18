<?php

use App\Modules\Admin\Support\ClientAddress as AdminClientAddress;
use App\Modules\Shared\Support\ClientAddress;

/*
 * The address a limiter counts tries against: an IPv6 address by its /64 (one line holds the whole
 * network), an IPv4 address written in IPv6 form as that IPv4 address, anything else as written.
 * The class moved to Shared so the storefront can use it; the old Admin name still answers the same.
 */

it('buckets an IPv6 address by its /64', function (): void {
    expect(ClientAddress::bucket('2001:db8:1:2::1'))->toBe(ClientAddress::bucket('2001:db8:1:2:ffff:ffff:ffff:fffe'))
        ->and(ClientAddress::bucket('2001:db8:1:2::1'))->not->toBe(ClientAddress::bucket('2001:db8:1:3::1'))
        ->and(ClientAddress::bucket('2001:db8:1:2::1'))->toBe('20010db800010002::/64');
});

it('keeps an IPv4 address, also when written in IPv6 form, and anything else as written', function (): void {
    expect(ClientAddress::bucket('203.0.113.7'))->toBe('203.0.113.7')
        ->and(ClientAddress::bucket('::ffff:203.0.113.7'))->toBe('203.0.113.7')
        ->and(ClientAddress::bucket('not an address'))->toBe('not an address');
});

it('still answers through the old Admin name, the same way', function (string $ip): void {
    expect(AdminClientAddress::bucket($ip))->toBe(ClientAddress::bucket($ip));
})->with(['2001:db8:1:2::1', '::ffff:203.0.113.7', '203.0.113.7', 'not an address']);
