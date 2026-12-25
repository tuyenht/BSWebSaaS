<?php

use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Actions\RemoveDomain;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\AuthoritativeDnsLookup;
use App\Modules\Tenancy\Domains\DnsDeadline;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\DomainGroups;
use App\Modules\Tenancy\Domains\DomainHealth;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\PointingMethod;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\SiteFeature;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\FakeDns;
use Tests\Fixtures\FakeDnsServers;

/*
 * A customer's own domain on a site (design.md §28): attaching only makes it WAIT; pointing it at
 * the platform verifies it; a name two sites claim goes to the one that proves ownership by a TXT
 * record, and the other loses it; removing it never leaves the site without a primary domain.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    $this->dns = FakeDns::install();
    // A name that goes live has its certificate requested: never from the test run itself.
    Queue::fake([IssueDomainCertificate::class]);
});

function cdOnSite(int $siteId, Closure $run): mixed
{
    return app(Tenancy::class)->enter($siteId, $run);
}

/** @return list<string> */
function cdAttach(int $siteId, string $input, ?PointingMethod $pointing = null, bool $useWww = false): array
{
    return cdOnSite($siteId, fn (): array => array_map(
        fn ($row): string => $row->hostname,
        app(AttachDomain::class)->handle($input, $pointing, $useWww),
    ));
}

function cdCheck(int $siteId, string $host): DomainCheck
{
    return cdOnSite($siteId, fn (): DomainCheck => app(CheckDomain::class)->handle($host));
}

function cdRow(int $siteId, string $host): ?object
{
    return DB::connection('pgsql_admin')->table('domains')->where('site_id', $siteId)->where('hostname', $host)->first();
}

function cdReason(Closure $run): ?string
{
    try {
        $run();
    } catch (DomainChangeRejectedException $e) {
        return $e->reason;
    }

    return null;
}

function cdLimit(int $siteId, int $limit): void
{
    cdOnSite($siteId, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'custom_domains.max'], ['value' => $limit]));
}

/** $host and its other spelling go live on the site, and the site runs on $host from now on. */
function cdRunsOn(int $siteId, string $host): void
{
    DB::connection('pgsql_admin')->table('domains')->where('site_id', $siteId)
        ->whereIn('hostname', [$host, DomainName::sibling($host)])->update(['verified_at' => now(), 'ssl_status' => 'active']);
    cdOnSite($siteId, fn () => app(SetPrimaryDomain::class)->handle($host));
}

/** How many names count toward the plan's limit, asked both ways. */
function cdUsed(int $siteId): int
{
    $used = app(DomainGroups::class)->used($siteId);
    expect(cdOnSite($siteId, fn (): int => app(DomainGroups::class)->forSite($siteId)->used))->toBe($used);

    return $used;
}

// ── The name ────────────────────────────────────────────────────────────────────────────────

it('stores what a person typed as a plain hostname', function (string $typed, string $stored): void {
    expect(DomainName::parse($typed))->toBe($stored);
})->with([
    'plain' => ['shop.example', 'shop.example'],
    'upper case, spaces' => ['  Shop.Example ', 'shop.example'],
    'a pasted address' => ['https://shop.example/lien-he?x=1#top', 'shop.example'],
    'with a port' => ['shop.example:8443', 'shop.example'],
    'trailing dot' => ['shop.example.', 'shop.example'],
    'diacritics become punycode' => ['Công-Ty.vn', 'xn--cng-ty-ixa.vn'],
]);

it('refuses what is not a domain name', function (string $typed): void {
    expect(cdReason(fn () => DomainName::parse($typed)))->toBe('invalid');
})->with(['', 'localhost', '203.0.113.7', 'user@shop.example', '*.shop.example', 'shop_1.example', 'http://']);

it('never lets a customer attach a name that belongs to the platform', function (string $host): void {
    config(['tenancy.platform_host' => 'console.platform.test']);

    expect(cdReason(fn () => cdAttach(1, $host)))->toBe('reserved')
        ->and(DB::connection('pgsql_admin')->table('domains')->where('kind', 'custom')->count())->toBe(0);
})->with([
    'the console host' => ['console.platform.test'],
    'the host customers point at' => ['target.platform.test'],
    'a platform base domain' => ['platform.test'],
    'any name under a base domain' => ['someone-else.platform.test'],
    'a reserved label under a base domain' => ['admin.platform.test'],
]);

// ── Attaching ───────────────────────────────────────────────────────────────────────────────

it('attaches a domain as waiting: not verified, not primary, not resolving', function (): void {
    expect(cdAttach(1, 'shop.example', PointingMethod::ARecord))->toBe(['shop.example', 'www.shop.example']);

    $row = cdRow(1, 'shop.example');

    expect($row->kind)->toBe('custom')
        ->and($row->verified_at)->toBeNull()
        ->and($row->is_primary)->toBeFalse()
        ->and($row->ssl_status)->toBeNull()
        ->and($row->pointing_method)->toBe('a_record')
        ->and(app(SiteResolver::class)->resolve('shop.example'))->toBeNull();
});

it('attaches both spellings of any name; the one without www runs unless the owner chose www', function (string $typed, bool $useWww, array $attached): void {
    expect(cdAttach(1, $typed, useWww: $useWww))->toBe($attached);

    $redirects = DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('is_redirect', true)->pluck('hostname')->all();

    expect($redirects)->toBe([$attached[1]]);
})->with([
    'root, default' => ['example.vn', false, ['example.vn', 'www.example.vn']],
    'www typed, default' => ['www.example.vn', false, ['example.vn', 'www.example.vn']],
    'root, www chosen' => ['example.vn', true, ['www.example.vn', 'example.vn']],
    'subdomain, default' => ['shop.example.vn', false, ['shop.example.vn', 'www.shop.example.vn']],
    'subdomain, www chosen' => ['shop.example.vn', true, ['www.shop.example.vn', 'shop.example.vn']],
]);

it('refuses a domain the site already has', function (): void {
    cdAttach(1, 'shop.example');

    expect(cdReason(fn () => cdAttach(1, 'SHOP.example')))->toBe('already_attached');
});

it('stops at the plan limit, counting a name and its www as one', function (): void {
    cdAttach(1, 'example.vn');

    expect(cdReason(fn () => cdAttach(1, 'second.example')))->toBe('limit_reached');

    cdOnSite(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'custom_domains.max'], ['value' => 2]));

    expect(cdAttach(1, 'second.example'))->toBe(['second.example', 'www.second.example'])
        ->and(cdReason(fn () => cdAttach(1, 'third.example')))->toBe('limit_reached');
});

it('lets a site on a plan of one name move to a new one, the old one still redirecting to it', function (): void {
    cdLimit(1, 1);
    cdAttach(1, 'old.example');
    cdRunsOn(1, 'old.example');
    expect(cdUsed(1))->toBe(1);

    expect(cdAttach(1, 'new.example'))->toBe(['new.example', 'www.new.example'])
        ->and(cdUsed(1))->toBe(1);
    cdRunsOn(1, 'new.example');

    foreach (['old.example', 'www.old.example'] as $from) {
        $this->get("http://{$from}/gioi-thieu?utm=x")->assertStatus(301)->assertHeader('Location', 'http://new.example/gioi-thieu?utm=x');
    }
    expect(cdUsed(1))->toBe(1)
        ->and(cdReason(fn () => cdAttach(1, 'third.example')))->toBe('limit_reached');
});

it('gives the place beside the main name once, to the first of two names added one after the other', function (): void {
    cdLimit(1, 1);
    cdAttach(1, 'old.example');
    cdRunsOn(1, 'old.example');

    cdAttach(1, 'www.new.example', useWww: true);

    expect(cdReason(fn () => cdAttach(1, 'third.example')))->toBe('limit_reached')
        ->and(cdRow(1, 'third.example'))->toBeNull();
});

it('counts the names only once it holds the site, in one read of them', function (): void {
    $sent = [];
    DB::listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });

    cdAttach(1, 'shop.example');

    $lock = array_keys(array_filter($sent, fn (string $sql): bool => str_contains($sql, 'from "sites"') && str_contains($sql, 'for update')));
    $names = array_keys(array_filter($sent, fn (string $sql): bool => str_contains($sql, 'from "domains"')));

    expect($lock)->toHaveCount(1)
        ->and($names)->toHaveCount(1)
        ->and($names[0])->toBeGreaterThan($lock[0]);
});

it('keeps one more name than the plan gives, never two, on a plan of two', function (): void {
    cdLimit(1, 2);
    cdAttach(1, 'one.example');
    cdRunsOn(1, 'one.example');
    cdAttach(1, 'two.example');
    expect(cdUsed(1))->toBe(1);

    cdAttach(1, 'three.example');

    expect(cdUsed(1))->toBe(2)
        ->and(cdReason(fn () => cdAttach(1, 'four.example')))->toBe('limit_reached');
});

it('adds no name on a plan without any, also on a site that still runs on one from an earlier plan', function (): void {
    cdAttach(1, 'shop.example');
    cdRunsOn(1, 'shop.example');
    cdLimit(1, 0);

    expect(cdReason(fn () => cdAttach(1, 'new.example')))->toBe('limit_reached')
        ->and(cdReason(fn () => cdAttach(2, 'other.example')))->toBeNull();

    cdLimit(2, 0);
    expect(cdReason(fn () => cdAttach(2, 'new.example')))->toBe('limit_reached');
});

it('counts every name again when the site no longer runs on a name of its own, and removes none', function (Closure $leave, int $used): void {
    cdLimit(1, 1);
    cdAttach(1, 'old.example');
    cdRunsOn(1, 'old.example');
    cdAttach(1, 'new.example');
    cdRunsOn(1, 'new.example');

    $leave();

    expect(cdRow(1, 'a.test')->is_primary)->toBeTrue()
        ->and(cdRow(1, 'old.example'))->not->toBeNull()
        ->and(cdUsed(1))->toBe($used)
        ->and(cdReason(fn () => cdAttach(1, 'third.example')))->toBe('limit_reached');
})->with([
    'its main name removed' => [fn () => cdOnSite(1, fn () => app(RemoveDomain::class)->handle('new.example')), 1],
    'the platform subdomain chosen as the main name' => [fn () => cdOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('a.test')), 2],
    'its main name stopped after 30 days of not pointing here' => [function (): void {
        app(DnsLookup::class)->pointHere('old.example', 'www.old.example', 'www.new.example');
        DB::connection('pgsql_admin')->table('domains')->where('hostname', 'new.example')->update(['failing_since' => now()->subDays(31)]);
        expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'new.example', 'event' => 'lost']]);
    }, 2],
    'its main name taken by the website that proves it' => [function (): void {
        cdAttach(2, 'new.example');
        $dns = app(DnsLookup::class)->pointHere('new.example', 'www.new.example');
        foreach (['new.example', 'www.new.example'] as $host) {
            $dns->txt['_site-verification.'.$host] = [app(OwnershipProof::class)->recordValue(2, $host)];
        }
        expect(cdCheck(2, 'new.example')->evictedSiteIds)->toBe([1]);
    }, 1],
]);

it('refuses the other spelling of a name the site already has', function (): void {
    cdAttach(1, 'example.vn');

    expect(cdReason(fn () => cdAttach(1, 'www.example.vn', useWww: true)))->toBe('already_attached');
});

it('lets two sites wait for the same name', function (): void {
    cdAttach(1, 'shop.example');

    expect(cdAttach(2, 'shop.example'))->toBe(['shop.example', 'www.shop.example']);
});

// ── Checking ────────────────────────────────────────────────────────────────────────────────

it('verifies a domain that points at the platform, and it starts resolving', function (): void {
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');

    $check = cdCheck(1, 'shop.example');

    expect($check->verified())->toBeTrue()
        ->and($check->evictedSiteIds)->toBe([])
        ->and(cdRow(1, 'shop.example')->verified_at)->not->toBeNull()
        ->and(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(1);
});

it('forgets the remembered miss when a domain is verified', function (): void {
    cdAttach(1, 'shop.example');
    app(SiteResolver::class)->resolve('shop.example');   // remembered as unknown
    $this->dns->pointHere('shop.example');

    cdCheck(1, 'shop.example');

    expect(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(1);
});

it('does not verify a domain that does not point at the platform', function (array $addresses, string $status): void {
    cdAttach(1, 'shop.example');
    $this->dns->addresses['shop.example'] = $addresses;

    $check = cdCheck(1, 'shop.example');
    $row = cdRow(1, 'shop.example');

    expect($check->status)->toBe($status)
        ->and($row->verified_at)->toBeNull()
        ->and($row->failure_reason)->toBe($status)
        ->and($row->checked_at)->not->toBeNull()
        ->and(app(SiteResolver::class)->resolve('shop.example'))->toBeNull();
})->with([
    'resolves to nothing' => [[], 'not_pointing'],
    'resolves to another server' => [['198.51.100.9'], 'points_elsewhere'],
    'an old IPv6 record still points away' => [[FakeDns::PLATFORM_IP, '2001:db8::1'], 'points_elsewhere'],
]);

it('refuses to check a domain the site does not have', function (): void {
    cdAttach(2, 'shop.example');

    expect(cdReason(fn () => cdCheck(1, 'shop.example')))->toBe('not_found');
});

it('asks for proof when another site also waits for the name, however early this site attached it', function (): void {
    cdAttach(1, 'shop.example');
    cdAttach(2, 'shop.example');
    $this->dns->pointHere('shop.example');

    $check = cdCheck(2, 'shop.example');

    expect($check->status)->toBe('needs_proof')
        ->and($check->txtName)->toBe('_site-verification.shop.example')
        ->and($check->txtValue)->toBe(app(OwnershipProof::class)->recordValue(2, 'shop.example'))
        ->and(cdRow(2, 'shop.example')->verified_at)->toBeNull()
        ->and(cdCheck(1, 'shop.example')->status)->toBe('needs_proof');
});

it('gives a contested name to the site that publishes its TXT record, and the other loses it', function (): void {
    cdAttach(1, 'shop.example');
    cdAttach(2, 'shop.example');
    $this->dns->pointHere('shop.example');
    $this->dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];

    expect(cdCheck(1, 'shop.example')->status)->toBe('needs_proof');   // site 1's value is not the one published

    $check = cdCheck(2, 'shop.example');

    expect($check->verified())->toBeTrue()
        ->and($check->evictedSiteIds)->toBe([1])
        ->and(cdRow(1, 'shop.example'))->toBeNull()
        ->and(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(2);
});

it('lets the real owner take a live domain back with the TXT record', function (): void {
    // Site 1 got the name first and made it its primary domain.
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');
    cdCheck(1, 'shop.example');
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['is_primary' => true]);
    app(SiteResolver::class)->resolve('shop.example');   // remembered as site 1

    cdAttach(2, 'shop.example');
    expect(cdCheck(2, 'shop.example')->status)->toBe('needs_proof');

    $this->dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];
    $check = cdCheck(2, 'shop.example');

    expect($check->evictedSiteIds)->toBe([1])
        ->and(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(2)
        ->and(cdRow(1, 'shop.example'))->toBeNull()
        ->and(cdRow(1, 'a.test')->is_primary)->toBeTrue();   // site 1 falls back to its subdomain
});

it('keeps a live domain with its site when a newcomer merely waits for it', function (): void {
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');
    cdCheck(1, 'shop.example');
    cdAttach(2, 'shop.example');

    expect(cdCheck(1, 'shop.example')->verified())->toBeTrue()
        ->and(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(1);
});

it('gives each site and each domain its own proof value', function (): void {
    $proof = app(OwnershipProof::class);

    expect($proof->recordValue(1, 'shop.example'))->not->toBe($proof->recordValue(2, 'shop.example'))
        ->and($proof->recordValue(1, 'shop.example'))->not->toBe($proof->recordValue(1, 'other.example'))
        ->and($proof->recordValue(1, 'shop.example'))->toMatch('/^[a-f0-9]{40}$/');
});

it('marks a live domain as failing when it stops pointing here, without unverifying it', function (): void {
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');
    cdCheck(1, 'shop.example');

    $this->dns->addresses['shop.example'] = ['198.51.100.9'];
    cdCheck(1, 'shop.example');
    $row = cdRow(1, 'shop.example');

    expect($row->verified_at)->not->toBeNull()
        ->and($row->failing_since)->not->toBeNull()
        ->and($row->failure_reason)->toBe('points_elsewhere');

    $this->dns->pointHere('shop.example');
    cdCheck(1, 'shop.example');

    expect(cdRow(1, 'shop.example')->failing_since)->toBeNull();
});

// ── DNS that gives no answer ────────────────────────────────────────────────────────────────

it('never verifies a waiting domain whose DNS gives no answer, and records no failure for it', function (string $silent): void {
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');
    $this->dns->unknown = [$silent];

    $check = cdCheck(1, 'shop.example');
    $row = cdRow(1, 'shop.example');

    expect($check->status)->toBe('dns_unknown')
        ->and($check->verified())->toBeFalse()
        ->and($check->httpsRequested)->toBe([])
        ->and($row->verified_at)->toBeNull()
        ->and($row->failure_reason)->toBeNull()
        ->and($row->checked_at)->not->toBeNull()
        ->and(app(SiteResolver::class)->resolve('shop.example'))->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'the domain' => 'shop.example',
    'the host customers point at' => 'target.platform.test',
]);

it('neither starts nor ends the failing streak of a live domain while its DNS gives no answer', function (): void {
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');
    cdCheck(1, 'shop.example');
    $this->dns->unknown = ['shop.example'];

    expect(cdCheck(1, 'shop.example')->status)->toBe('dns_unknown')
        ->and(cdRow(1, 'shop.example')->failing_since)->toBeNull()
        ->and(cdRow(1, 'shop.example')->verified_at)->not->toBeNull();

    // Already failing: an unknown answer does not count as back either.
    $since = now()->subDays(3)->startOfSecond();
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')
        ->update(['failing_since' => $since, 'failure_reason' => 'points_elsewhere']);

    expect(cdCheck(1, 'shop.example')->status)->toBe('dns_unknown')
        ->and(cdRow(1, 'shop.example')->failure_reason)->toBe('points_elsewhere')
        ->and(CarbonImmutable::parse(cdRow(1, 'shop.example')->failing_since)->equalTo($since))->toBeTrue();
});

it('never takes a TXT lookup that gives no answer as proof', function (): void {
    cdAttach(1, 'shop.example');
    cdAttach(2, 'shop.example');
    $this->dns->pointHere('shop.example');
    $this->dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];
    $this->dns->unknown = ['_site-verification.shop.example'];

    $check = cdCheck(2, 'shop.example');

    expect($check->verified())->toBeFalse()
        ->and($check->evictedSiteIds)->toBe([])
        ->and(cdRow(2, 'shop.example')->verified_at)->toBeNull()
        ->and(cdRow(1, 'shop.example'))->not->toBeNull();
});

it('gives a whole check one time limit, and leaves what it did not hear in time unknown', function (): void {
    // shop.example points here at once; the host customers point at answers after 5 s; the TXT
    // proof name and the www spelling sit on dead servers, so each of those lookups spends its
    // whole CALL_BUDGET. Without the shared limit the check would take 5 + 8 + 8 seconds.
    $dead = ['45.2.0.1', '45.2.0.2', '45.2.0.3', '45.2.0.4'];
    $deadServers = array_combine(array_map(fn (int $i): string => "ns{$i}.shop.example", range(1, 4)), array_map(fn (string $ip): array => [$ip], $dead));
    $servers = (new FakeDnsServers)
        ->zone('test', '45.1.0.9')
        ->delegate('45.1.0.9', 'platform.test', ['ns1.platform.test' => ['45.3.0.1']])
        ->answer('45.3.0.1', 'target.platform.test', 'A', FakeDnsServers::aa([['target.platform.test', 'A', FakeDns::PLATFORM_IP]]))
        ->answer('45.3.0.1', 'target.platform.test', 'AAAA', FakeDnsServers::aa([]))
        ->zone('example', '45.1.0.1')
        ->delegate('45.1.0.1', 'shop.example', ['ns.shop.example' => ['45.2.0.9']])
        ->answer('45.2.0.9', 'shop.example', 'A', FakeDnsServers::aa([['shop.example', 'A', FakeDns::PLATFORM_IP]]))
        ->answer('45.2.0.9', 'shop.example', 'AAAA', FakeDnsServers::aa([]))
        ->delegate('45.2.0.9', 'www.shop.example', $deadServers)
        ->delegate('45.2.0.9', '_site-verification.shop.example', $deadServers);
    $servers->dead = $dead;
    $servers->zoneDelays = ['test' => 5.0];
    app()->scoped(DnsDeadline::class, fn (): DnsDeadline => new DnsDeadline($servers->clock(...)));
    app()->bind(DnsLookup::class, fn (): DnsLookup => new AuthoritativeDnsLookup($servers, $servers->clock(...), app(DnsDeadline::class)));
    cdAttach(1, 'shop.example');
    $start = $servers->now;

    $check = cdCheck(1, 'shop.example');
    $www = cdRow(1, 'www.shop.example');

    expect($check->verified())->toBeTrue()   // pointed, and no other site waits for it: no proof needed
        ->and($www->verified_at)->toBeNull()
        ->and($www->failure_reason)->toBeNull()   // not heard in time: nothing recorded against it
        ->and($servers->now - $start)->toBeLessThanOrEqual(CheckDomain::DNS_BUDGET_SECONDS + 0.001)
        ->and($servers->now - $start)->toBeGreaterThan(CheckDomain::DNS_BUDGET_SECONDS - AuthoritativeDnsLookup::QUERY_TIMEOUT);
});

// ── Removing ────────────────────────────────────────────────────────────────────────────────

it('removes a name together with its www, and they stop resolving', function (): void {
    cdAttach(1, 'example.vn');
    $this->dns->pointHere('example.vn', 'www.example.vn');
    cdCheck(1, 'example.vn');

    $removed = cdOnSite(1, fn (): array => app(RemoveDomain::class)->handle('www.example.vn'));

    expect($removed)->toEqualCanonicalizing(['example.vn', 'www.example.vn'])
        ->and(app(SiteResolver::class)->resolve('example.vn'))->toBeNull()
        ->and(app(SiteResolver::class)->resolve('www.example.vn'))->toBeNull();
});

it('makes the platform subdomain primary again when the primary domain is removed', function (): void {
    cdAttach(1, 'shop.example');
    $this->dns->pointHere('shop.example');
    cdCheck(1, 'shop.example');
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['is_primary' => true]);

    cdOnSite(1, fn (): array => app(RemoveDomain::class)->handle('shop.example'));

    expect(cdRow(1, 'a.test')->is_primary)->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('is_primary', true)->count())->toBe(1);
});

it('never removes the platform subdomain, or another site\'s domain', function (): void {
    cdAttach(2, 'shop.example');

    expect(cdReason(fn () => cdOnSite(1, fn () => app(RemoveDomain::class)->handle('a.test'))))->toBe('platform_subdomain')
        ->and(cdReason(fn () => cdOnSite(1, fn () => app(RemoveDomain::class)->handle('shop.example'))))->toBe('not_found')
        ->and(cdReason(fn () => cdOnSite(1, fn () => app(RemoveDomain::class)->handle('b.test'))))->toBe('not_found')
        ->and(cdRow(2, 'shop.example'))->not->toBeNull();
});
