<?php

use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainHealth;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\PrimaryDomain;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\FakeDns;

/*
 * A site's primary domain changes one step at a time: whoever changes it holds the site's row first.
 * Two steps are the platform's own: the daily sweep that stops a name after 30 days of failing, and
 * the check that gives a name to the site that proves it.
 *
 * PHP runs one statement at a time, so the race is staged on two real connections, like the other
 * lock tests here: a person's change holds the site on pgsql_admin, uncommitted, while the
 * platform's step runs on the app connection with a short lock_timeout. Only the site's row is held,
 * so that row is the only thing the step can wait on.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    $this->dns = FakeDns::install()->pointHere('shop.example', 'www.shop.example');
    Queue::fake([IssueDomainCertificate::class]);

    // site 1 runs on shop.example
    app(Tenancy::class)->enter(1, function (): void {
        app(AttachDomain::class)->handle('shop.example');
        app(CheckDomain::class)->handle('shop.example');
    });
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['ssl_status' => 'active']);
    app(Tenancy::class)->enter(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'));
});

/**
 * Runs $step on the app connection while site 1 is held on another one.
 *
 * @param  bool  $held  false: nothing is held
 */
function aplStep(Closure $step, bool $held): mixed
{
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();

    try {
        if ($held) {
            $admin->table('sites')->where('id', 1)->lockForUpdate()->value('id');
        }

        return DB::connection('pgsql')->transaction(function () use ($step): mixed {
            DB::connection('pgsql')->statement("set local lock_timeout = '300ms'");

            return $step();
        });
    } finally {
        $admin->rollBack();
    }
}

/** @return list<string> the primary names of site 1, committed */
function aplPrimary(): array
{
    return DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('is_primary', true)->pluck('hostname')->all();
}

it('makes the sweep that stops a name wait for a change of the same site, and stop it on the next run', function (): void {
    $this->dns->addresses['shop.example'] = [];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['failing_since' => now()->subDays(31)]);
    $sweep = fn (): array => array_column(app(DomainHealth::class)->sweep(), 'event');

    expect(aplStep($sweep, held: true))->toBe([])
        ->and(aplPrimary())->toBe(['shop.example'])
        ->and(aplStep($sweep, held: false))->toBe(['lost'])
        ->and(aplPrimary())->toBe(['a.test']);
});

it('makes the check that takes a name wait for a change of the site that has it', function (): void {
    app(Tenancy::class)->enter(2, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];
    $check = fn () => app(Tenancy::class)->enter(2, fn (): array => app(CheckDomain::class)->handle('shop.example')->evictedSiteIds);

    expect(fn () => aplStep($check, held: true))->toThrow(QueryException::class, 'lock timeout')
        ->and(aplPrimary())->toBe(['shop.example'])
        ->and(aplStep($check, held: false))->toBe([1])
        ->and(aplPrimary())->toBe(['a.test']);
});

it('makes a check of a site\'s own name wait for a change of that site', function (): void {
    $check = fn () => app(Tenancy::class)->enter(1, fn (): bool => app(CheckDomain::class)->handle('shop.example')->verified());

    expect(fn () => aplStep($check, held: true))->toThrow(QueryException::class, 'lock timeout')
        ->and(aplStep($check, held: false))->toBeTrue();
});

it('holds a site against another change of it, not against what only refers to it', function (): void {
    $wait = fn (string $lock): ?string => DB::connection('pgsql_admin')->transaction(function () use ($lock): ?string {
        $admin = DB::connection('pgsql_admin');
        $admin->statement("set local lock_timeout = '300ms'");
        try {
            $admin->select("select id from sites where id = 1 {$lock}");
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    });

    DB::transaction(function () use ($wait): void {
        PrimaryDomain::hold([1]);

        expect($wait('for update'))->toBe('55P03')
            ->and($wait('for key share'))->toBeNull();
    });
});
