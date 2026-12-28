<?php

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\AuthoritativeDnsLookup;
use App\Modules\Tenancy\Domains\DnsDeadline;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\DnsTransport;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Laravel\Octane\CurrentApplication;
use Tests\Fixtures\FakeDnsServers;

/*
 * Under Octane a service provider boots once, with the base application, while each request runs in a
 * clone of it (the sandbox) that is made current. A provider closure that runs later must read the
 * request's services from the current application: the base one holds no current website and no
 * request's time limit, so a check that reads it would pass silently.
 */

beforeEach(function (): void {
    seedTenancy();
});

/**
 * $work in a fresh sandbox of the base application, made current as Octane's Worker does, and the
 * base made current again after it.
 *
 * @template T
 *
 * @param  Closure(Application): T  $work
 * @return T
 */
function pcRequest(Closure $work): mixed
{
    $base = app();
    $base->forgetScopedInstances();
    CurrentApplication::set($sandbox = clone $base);

    try {
        return $work($sandbox);
    } finally {
        $sandbox->flush();
        CurrentApplication::set($base);
    }
}

it('refuses a query outside a transaction while the request has a website', function (): void {
    pcRequest(function (Application $sandbox): void {
        $sandbox->make(CurrentSite::class)->setId(1);
        expect(DB::transactionLevel())->toBe(0)
            ->and(fn () => DB::select('select 1'))->toThrow(RuntimeException::class, 'outside a transaction');
    });
});

it('lets the request read inside the website\'s transaction, and outside it once the website is left', function (): void {
    pcRequest(function (Application $sandbox): void {
        $inside = $sandbox->make(Tenancy::class)->enter(1, fn (): mixed => DB::scalar('select 1'));
        expect($inside)->toBe(1)
            ->and(DB::scalar('select 1'))->toBe(1);
    });
});

it('does not carry one request\'s website into the next one\'s queries', function (): void {
    pcRequest(fn (Application $sandbox) => $sandbox->make(CurrentSite::class)->setId(1));
    pcRequest(function (): void {
        expect(DB::scalar('select 1'))->toBe(1);
    });
});

it('gives the DNS lookup the request\'s own time limit', function (): void {
    config(['tenancy.custom_domains.dns_mode' => 'authoritative']);
    $servers = new FakeDnsServers;
    app()->bind(DnsTransport::class, fn (): DnsTransport => $servers);

    pcRequest(function (Application $sandbox): void {
        $lookup = $sandbox->make(DnsLookup::class);
        expect($lookup)->toBeInstanceOf(AuthoritativeDnsLookup::class);

        $limit = (new ReflectionProperty(AuthoritativeDnsLookup::class, 'limit'))->getValue($lookup);
        expect($limit)->toBe($sandbox->make(DnsDeadline::class));
        $sandbox->make(DnsDeadline::class)->within(0.0, function () use ($lookup): void {
            expect($lookup->txt('example.test'))->toBeNull('no time left: the answer is "unknown"');
        });
    });
});
