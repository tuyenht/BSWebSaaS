<?php

use App\Modules\Tenancy\Actions\ChooseRunningSpelling;
use App\Modules\Tenancy\Actions\RemoveDomain;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PrimaryDomainMoved;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Octane\CurrentApplication;

/*
 * A website that moves from one domain name of its own to another is told of inside the change
 * (design.md §28): never for the two spellings of one name, never from or to the platform's subdomain,
 * never for a change that was refused — and what is noted about the move goes with a change undone.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
});

/** A domain of $siteId, verified with HTTPS on; the primary one when $primary. */
function pdmDomain(string $host, bool $primary = false, int $siteId = 1, array $with = []): void
{
    $domains = DB::connection('pgsql_admin')->table('domains');
    if ($primary) {
        (clone $domains)->where('site_id', $siteId)->update(['is_primary' => false]);
    }
    $domains->insert($with + ['site_id' => $siteId, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => $primary, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
}

function pdmMakePrimary(string $host): void
{
    app(Tenancy::class)->enter(1, fn () => app(SetPrimaryDomain::class)->handle($host));
}

function pdmPrimary(): mixed
{
    return DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('is_primary', true)->value('hostname');
}

function pdmNoted(): bool
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'seo')->where('key', 'google_steps')->exists());
}

it('tells of a move from one own domain to another, once, with both names', function (string $to): void {
    Event::fake([PrimaryDomainMoved::class]);
    pdmDomain('shop.example', primary: true);
    pdmDomain($to);

    pdmMakePrimary($to);
    pdmMakePrimary($to); // already the primary: nothing moves

    Event::assertDispatchedTimes(PrimaryDomainMoved::class, 1);
    Event::assertDispatched(fn (PrimaryDomainMoved $event): bool => [$event->siteId, $event->from, $event->to] === [1, 'shop.example', $to]);
})->with(['new.example', 'www.new.example', 'blog.shop.example']);

it('tells nothing of the other spelling of the same name, nor of the platform\'s subdomain', function (string $from, string $to): void {
    Event::fake([PrimaryDomainMoved::class]);
    foreach (array_diff([$from, $to], ['a.test']) as $host) {
        pdmDomain($host, primary: $host === $from);
    }

    pdmMakePrimary($to);

    expect(pdmPrimary())->toBe($to);
    Event::assertNotDispatched(PrimaryDomainMoved::class);
})->with([
    'to the www spelling' => ['shop.example', 'www.shop.example'],
    'from the www spelling' => ['www.shop.example', 'shop.example'],
    'from the subdomain' => ['a.test', 'shop.example'],
    'to the subdomain' => ['shop.example', 'a.test'],
]);

it('tells nothing when the platform makes the first own name primary, the running spelling changes, or the primary is removed', function (): void {
    Event::fake([PrimaryDomainMoved::class]);
    pdmDomain('shop.example');
    pdmDomain('www.shop.example', with: ['is_redirect' => true]);

    app(Tenancy::class)->enter(1, function (): void {
        app(SetPrimaryDomain::class)->overPlatformSubdomain('shop.example');
        app(ChooseRunningSpelling::class)->handle('www.shop.example');
    });
    expect(pdmPrimary())->toBe('www.shop.example');

    app(Tenancy::class)->enter(1, fn () => app(RemoveDomain::class)->handle('shop.example'));
    expect(pdmPrimary())->toBe('a.test');
    Event::assertNotDispatched(PrimaryDomainMoved::class);
});

it('tells nothing when the change is refused', function (array $with, string $reason): void {
    Event::fake([PrimaryDomainMoved::class]);
    pdmDomain('shop.example', primary: true);
    pdmDomain('new.example', with: $with);

    expect(fn () => pdmMakePrimary('new.example'))->toThrow(fn (DomainChangeRejectedException $e) => expect($e->reason)->toBe($reason));
    expect(pdmPrimary())->toBe('shop.example');
    Event::assertNotDispatched(PrimaryDomainMoved::class);
})->with([
    'not verified' => [['verified_at' => null], 'not_verified'],
    'a spelling that only redirects' => [['is_redirect' => true], 'redirect_only'],
    'HTTPS not on' => [['ssl_status' => 'pending'], 'https_not_on'],
    'another website\'s' => [['site_id' => 2], 'not_found'],
]);

it('leaves no note of a move that was rolled back', function (): void {
    pdmDomain('shop.example', primary: true);
    pdmDomain('new.example');

    expect(fn () => app(Tenancy::class)->enter(1, function (): void {
        app(SetPrimaryDomain::class)->handle('new.example');
        expect(SiteSetting::query()->where('group_name', 'seo')->where('key', 'google_steps')->exists())->toBeTrue(); // noted within the change
        throw new RuntimeException('undone');
    }))->toThrow(RuntimeException::class, 'undone');

    expect(pdmPrimary())->toBe('shop.example')->and(pdmNoted())->toBeFalse();

    pdmMakePrimary('new.example');
    expect(pdmPrimary())->toBe('new.example')->and(pdmNoted())->toBeTrue();
});

it('undoes the move when what listens to it fails', function (): void {
    pdmDomain('shop.example', primary: true);
    pdmDomain('new.example');
    Event::listen(PrimaryDomainMoved::class, fn () => throw new RuntimeException('not noted'));

    expect(fn () => pdmMakePrimary('new.example'))->toThrow(RuntimeException::class, 'not noted');
    expect(pdmPrimary())->toBe('shop.example')->and(pdmNoted())->toBeFalse();
});

it('notes no move of another website', function (): void {
    expect(fn () => app(Tenancy::class)->enter(1, fn () => event(new PrimaryDomainMoved(2, 'shop.example', 'new.example'))))->toThrow(LogicException::class)
        ->and(pdmNoted())->toBeFalse();
});

it('notes the move in a request run as Octane\'s Worker runs it, in a sandbox of the booted application', function (): void {
    pdmDomain('shop.example', primary: true);
    pdmDomain('new.example');
    $base = app();
    $base->forgetScopedInstances();
    CurrentApplication::set($sandbox = clone $base);

    try {
        $sandbox->make(Tenancy::class)->enter(1, fn () => $sandbox->make(SetPrimaryDomain::class)->handle('new.example'));
    } finally {
        $sandbox->flush();
        CurrentApplication::set($base);
    }

    expect(pdmPrimary())->toBe('new.example')
        ->and(pdmNoted())->toBeTrue();
});
