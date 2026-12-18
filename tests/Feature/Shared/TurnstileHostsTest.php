<?php

use App\Modules\Shared\Support\TurnstileHosts;

/*
 * Which hosts the platform's Turnstile widget serves. Cloudflare's rule: a hostname listed on the
 * widget covers itself and every subdomain under it, with no wildcards. The entries are the
 * platform base domains; a customer's own domain is not one, so it is never covered.
 */

beforeEach(function (): void {
    config(['tenancy.base_domains' => ['baoson.net', 'bsweb.vn'], 'tenancy.primary_base' => 'baoson.net']);
});

it('covers an entry itself and any subdomain under it', function (string $host): void {
    expect(TurnstileHosts::covers($host))->toBeTrue();
})->with([
    'the base itself' => ['baoson.net'],
    'a site subdomain' => ['av1.baoson.net'],
    'a deeper name' => ['www.av1.baoson.net'],
    'the second base' => ['shop.bsweb.vn'],
]);

it('does not cover a look-alike or a customer domain', function (string $host): void {
    expect(TurnstileHosts::covers($host))->toBeFalse();
})->with([
    'a name ending in the base without a dot' => ['evilbaoson.net'],
    'the base followed by another domain' => ['baoson.net.evil.com'],
    'a customer domain' => ['ckanvinh.vn'],
    'its www' => ['www.ckanvinh.vn'],
    'an empty host' => [''],
    'a bare dot' => ['.'],
    'an IP literal' => ['[2001:db8::1]'],
]);

it('reads the host case-insensitively, ignores a trailing dot and a port', function (string $host, bool $covered): void {
    expect(TurnstileHosts::covers($host))->toBe($covered);
})->with([
    'upper case' => ['AV1.BaoSon.NET', true],
    'trailing dot' => ['av1.baoson.net.', true],
    'with a port' => ['av1.baoson.net:8443', true],
    'upper case, port and dot on a customer domain' => ['CKANVINH.VN.:443', false],
]);

it('takes the primary base as an entry even when the list leaves it out', function (): void {
    config(['tenancy.base_domains' => [], 'tenancy.primary_base' => 'baoson.net']);

    expect(TurnstileHosts::covers('av1.baoson.net'))->toBeTrue()
        ->and(TurnstileHosts::covers('ckanvinh.vn'))->toBeFalse();
});

it('normalises the configured entries the same way', function (): void {
    config(['tenancy.base_domains' => [' BaoSon.net. '], 'tenancy.primary_base' => '']);

    expect(TurnstileHosts::covers('av1.baoson.net'))->toBeTrue();
});
