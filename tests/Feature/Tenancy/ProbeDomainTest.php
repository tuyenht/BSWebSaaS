<?php

use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\DomainProbe;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\ProbeResults;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Jobs\ProbeDomain;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\FakeDns;

/*
 * The DNS part of a check by hand, asked on the queue: the job writes no row, its answers wait a
 * short while for the one screen that asked, and an answer older than the row's last look never
 * verifies a name.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    $this->dns = FakeDns::install();
    Queue::fake([IssueDomainCertificate::class]);
});

function pdIn(int $site, Closure $run): mixed
{
    return app(Tenancy::class)->enter($site, $run);
}

function pdRow(string $host, int $site = 1): ?object
{
    return DB::connection('pgsql_admin')->table('domains')->where('site_id', $site)->where('hostname', $host)->first();
}

/** Ask about $host for site 1 as the job does, and take the answers. */
function pdLook(string $host = 'shop.example'): DomainProbe|false|null
{
    app()->call([new ProbeDomain(1, $host, 'token'), 'handle']);

    return app(ProbeResults::class)->take('token', 1, $host);
}

function pdWrite(DomainProbe $probe): DomainCheck
{
    return pdIn(1, fn (): DomainCheck => app(CheckDomain::class)->apply($probe, waited: true));
}

it('asks outside any site, writes no row, and keeps plain values that rebuild the same answers', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    $before = [pdRow('shop.example'), pdRow('www.shop.example')];
    $kept = null;
    Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$kept): void {
        $kept = $e;
    });

    $probe = pdLook();

    expect($probe)->toEqual(app(CheckDomain::class)->probe('shop.example', 1))
        ->and($probe->pointing)->toBeNull()->and($probe->twin?->pointing)->toBe('not_pointing')
        ->and([pdRow('shop.example'), pdRow('www.shop.example')])->toEqual($before)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and($kept->key)->toBe('domain-probe:1:shop.example:token')
        ->and($kept->seconds)->toBe(120)
        ->and(json_decode((string) json_encode($kept->value), true))->toBe($kept->value);
});

it('has one try, a limit above the DNS time and below its supervisor\'s, on the queue that waits on nameservers', function (): void {
    $job = new ProbeDomain(1, 'shop.example', 'token');

    expect($job->tries)->toBe(1)->and($job->queue)->toBe('tracking')->and($job->failOnTimeout)->toBeTrue()
        ->and((float) $job->timeout)->toBeGreaterThan(CheckDomain::DNS_BUDGET_SECONDS)
        ->and($job->timeout)->toBeLessThan(config('horizon.defaults.supervisor-tracking.timeout'));
});

it('leaves "could not be asked" when the job breaks, or the name is gone', function (): void {
    expect(pdLook('gone.example'))->toBeFalse();

    (new ProbeDomain(1, 'shop.example', 'token'))->failed(new RuntimeException('timed out'));
    expect(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeFalse()
        ->and(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeNull();
});

it('drops the answers nobody took within two minutes', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    app()->call([new ProbeDomain(1, 'shop.example', 'token'), 'handle']);
    $this->travel(121)->seconds();

    expect(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeNull();
});

it('reads anything unexpected in the cache as no result', function (mixed $changed): void {
    $good = ['site_id' => 1, 'host' => 'shop.example', 'txt_name' => 'n', 'txt_value' => 'v', 'pointing' => null, 'proved' => true, 'seen' => '-|-|-', 'twin' => null];
    Cache::put('domain-probe:1:shop.example:token', ['probe' => $good], 60);
    expect(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeInstanceOf(DomainProbe::class);

    $probe = is_array($changed) ? array_filter([...$good, ...$changed], fn (mixed $v): bool => $v !== 'DROP') : $changed;
    Cache::put('domain-probe:1:shop.example:token', ['probe' => $probe], 60);
    expect(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeNull();
})->with([
    'not an array' => ['yes'],
    'another site' => [['site_id' => 2]],
    'a site id as text' => [['site_id' => '1']],
    'another name' => [['host' => 'other.example']],
    'no pointing (null means it points here)' => [['pointing' => 'DROP']],
    'an unknown pointing' => [['pointing' => 'verified']],
    'a proof that is not yes or no' => [['proved' => 1]],
    'no state of the row' => [['seen' => 'DROP']],
    'a second name that is not its other spelling' => [['twin' => ['site_id' => 1, 'host' => 'other.example', 'txt_name' => 'n', 'txt_value' => 'v', 'pointing' => null, 'proved' => true, 'seen' => '-|-|-', 'twin' => null]]],
    'a second name of another site' => [['twin' => ['site_id' => 2, 'host' => 'www.shop.example', 'txt_name' => 'n', 'txt_value' => 'v', 'pointing' => null, 'proved' => true, 'seen' => '-|-|-', 'twin' => null]]],
]);

// ── Answers older than the row ──────────────────────────────────────────────────────────────

it('never verifies a waiting name on a look older than the row\'s last one', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example', 'www.shop.example');
    $old = pdLook();

    // The automatic look comes after it and finds the name pointed away again.
    $this->dns->addresses = array_diff_key($this->dns->addresses, ['shop.example' => 1, 'www.shop.example' => 1]);
    pdIn(1, fn () => app(CheckDomain::class)->handle('shop.example'));
    $rows = [pdRow('shop.example'), pdRow('www.shop.example')];

    $check = pdWrite($old);

    expect($check->status)->toBe('dns_unknown')->and($check->twin?->status)->toBe('dns_unknown')
        ->and($check->httpsRequested)->toBe([])
        ->and([pdRow('shop.example'), pdRow('www.shop.example')])->toEqual($rows)
        ->and($rows[0]->verified_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('never ends a failing streak on a look older than the one that began it', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    pdIn(1, fn () => app(CheckDomain::class)->handle('shop.example'));
    $old = pdLook();
    unset($this->dns->addresses['shop.example']);
    pdIn(1, fn () => app(CheckDomain::class)->handle('shop.example'));

    expect(pdWrite($old)->status)->toBe('dns_unknown')
        ->and(pdRow('shop.example')?->failing_since)->not->toBeNull();
});

it('agrees with a name another look verified meanwhile', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    $old = pdLook();
    pdIn(1, fn () => app(CheckDomain::class)->handle('shop.example'));
    $verified = pdRow('shop.example')?->verified_at;

    $check = pdWrite($old);

    expect($check->verified())->toBeTrue()->and($check->newlyVerified)->toBeFalse()
        ->and(pdRow('shop.example')?->verified_at)->toBe($verified);
});

it('asks for the proof when another site took the name between the look and the write', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    $old = pdLook();
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 2, 'hostname' => 'shop.example', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(pdWrite($old)->status)->toBe('needs_proof')
        ->and(pdRow('shop.example')?->verified_at)->toBeNull()
        ->and(pdRow('shop.example', 2)?->verified_at)->not->toBeNull();
});

it('writes nothing for a site that lost the name between the look and the write', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    $old = pdLook();
    $this->dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];
    pdIn(2, function (): void {
        app(AttachDomain::class)->handle('shop.example');
        app(CheckDomain::class)->handle('shop.example');
    });

    expect(fn () => pdWrite($old))->toThrow(DomainException::class, 'not_found');
    expect(pdRow('shop.example', 2)?->verified_at)->not->toBeNull();
});
