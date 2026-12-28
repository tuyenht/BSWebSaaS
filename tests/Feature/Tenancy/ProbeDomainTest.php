<?php

use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Actions\RemoveDomain;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\DomainProbe;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\ProbeResults;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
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
 * short while for the one screen that asked, and an answer older than the row's last look, or about
 * a row that was removed and added again, never verifies a name.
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
    app()->call([new ProbeDomain(1, $host, 'token', now()->getTimestamp()), 'handle']);

    return app(ProbeResults::class)->take('token', 1, $host);
}

/** Site 1 removes the name and adds it again: the same name on rows of its own. */
function pdAddAgain(): void
{
    pdIn(1, fn () => app(RemoveDomain::class)->handle('shop.example'));
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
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
        ->and($probe->seen)->toBe($before[0]->id.'|-|-|-')
        ->and($probe->pointing)->toBeNull()->and($probe->twin?->pointing)->toBe('not_pointing')
        ->and([pdRow('shop.example'), pdRow('www.shop.example')])->toEqual($before)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse()
        ->and($kept->key)->toBe('domain-probe:1:shop.example:token')
        ->and($kept->seconds)->toBe(120)
        ->and(json_decode((string) json_encode($kept->value), true))->toBe($kept->value);
});

it('has one try, a limit above the DNS time and below its supervisor\'s, on the queue that waits on nameservers', function (): void {
    $job = new ProbeDomain(1, 'shop.example', 'token', 0);

    expect($job->tries)->toBe(1)->and($job->queue)->toBe('tracking')->and($job->failOnTimeout)->toBeTrue()
        ->and((float) $job->timeout)->toBeGreaterThan(CheckDomain::DNS_BUDGET_SECONDS)
        ->and($job->timeout)->toBeLessThan(config('horizon.defaults.supervisor-tracking.timeout'));
});

it('leaves "could not be asked" when the job breaks, or the name is gone', function (): void {
    expect(pdLook('gone.example'))->toBeFalse();

    (new ProbeDomain(1, 'shop.example', 'token', 0))->failed(new RuntimeException('timed out'));
    expect(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeFalse()
        ->and(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeNull();
});

it('asks DNS nothing when its turn comes after the screen gave up', function (): void {
    $this->freezeSecond();
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    $job = new ProbeDomain(1, 'shop.example', 'token', now()->getTimestamp());

    $this->travel(ProbeResults::WAIT_SECONDS)->seconds();
    app()->call([$job, 'handle']);
    expect($this->dns->lookups)->toBe(0)
        ->and(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeFalse();

    // A second earlier the screen still waits for it.
    $this->travel(-1)->seconds();
    app()->call([$job, 'handle']);
    expect($this->dns->lookups)->toBeGreaterThan(0)
        ->and(app(ProbeResults::class)->take('token', 1, 'shop.example'))->toBeInstanceOf(DomainProbe::class);
});

it('drops the answers nobody took within two minutes', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    app()->call([new ProbeDomain(1, 'shop.example', 'token', now()->getTimestamp()), 'handle']);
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
    $row = pdRow('shop.example');
    $this->travel(5)->seconds();

    $check = pdWrite($old);

    expect($check->verified())->toBeTrue()->and($check->newlyVerified)->toBeFalse()
        ->and($row->verified_at)->not->toBeNull()
        ->and(pdRow('shop.example'))->toEqual($row);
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

// ── Answers about a row that was removed and added again ────────────────────────────────────

it('never applies an answer to a name that was removed and added again, and leaves the site it now belongs to alone', function (): void {
    $proof = app(OwnershipProof::class);
    $prove = function (int $site) use ($proof): void {
        foreach (['shop.example', 'www.shop.example'] as $host) {
            $this->dns->txt['_site-verification.'.$host] = [$proof->recordValue($site, $host)];
        }
    };
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example', 'www.shop.example');
    $prove(1);
    $old = pdLook();
    expect($old->proved)->toBeTrue()->and($old->twin?->proved)->toBeTrue();

    // The name changes hands meanwhile, and the first site adds it once more.
    $prove(2);
    pdIn(2, function (): void {
        app(AttachDomain::class)->handle('shop.example');
        app(CheckDomain::class)->handle('shop.example');
    });
    expect(pdRow('shop.example'))->toBeNull()->and(pdRow('www.shop.example'))->toBeNull();
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $rows = fn (): array => [pdRow('shop.example'), pdRow('www.shop.example'), pdRow('shop.example', 2), pdRow('www.shop.example', 2)];
    $before = $rows();
    Event::fake([DomainNeedsAttention::class]);

    $check = pdWrite($old);

    expect($rows())->toEqual($before)
        ->and($before[0]->verified_at)->toBeNull()->and($before[2]->verified_at)->not->toBeNull()->and($before[3]->verified_at)->not->toBeNull()
        ->and($check->status)->toBe('dns_unknown')->and($check->evictedSiteIds)->toBe([])
        ->and($check->twin?->status)->toBe('dns_unknown')->and($check->twin?->evictedSiteIds)->toBe([])
        ->and($check->httpsRequested)->toBe([]);
    Event::assertNotDispatched(DomainNeedsAttention::class);
});

it('never applies an answer to the other spelling when only that one was added again', function (): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example', 'www.shop.example');
    $this->dns->txt['_site-verification.www.shop.example'] = [app(OwnershipProof::class)->recordValue(1, 'www.shop.example')];
    $old = pdLook();
    $table = DB::connection('pgsql_admin')->table('domains');
    $twin = (array) pdRow('www.shop.example');
    unset($twin['id']);
    $table->clone()->where('site_id', 1)->where('hostname', 'www.shop.example')->delete();
    $table->clone()->insert($twin);
    $table->clone()->insert([...$twin, 'site_id' => 2, 'verified_at' => now()]);
    $before = [pdRow('www.shop.example'), pdRow('www.shop.example', 2)];

    $check = pdWrite($old);

    expect([pdRow('www.shop.example'), pdRow('www.shop.example', 2)])->toEqual($before)
        ->and($check->twin?->status)->toBe('dns_unknown')->and($check->twin?->evictedSiteIds)->toBe([])
        // The name itself is the row that was asked about.
        ->and($check->verified())->toBeTrue()->and(pdRow('shop.example')?->verified_at)->not->toBeNull();
});

it('writes nothing on a name added again when the older answer was that it does not point here', function (bool $live): void {
    pdIn(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $old = pdLook();
    expect($old->pointing)->toBe('not_pointing');
    pdAddAgain();
    if ($live) {
        $this->dns->pointHere('shop.example', 'www.shop.example');
        pdIn(1, fn () => app(CheckDomain::class)->handle('shop.example'));
    }
    $before = [pdRow('shop.example'), pdRow('www.shop.example')];
    $this->travel(5)->seconds();

    $check = pdWrite($old);

    expect($check->status)->toBe('not_pointing')->and($check->streak)->toBeNull()
        ->and([pdRow('shop.example'), pdRow('www.shop.example')])->toEqual($before);
})->with(['waiting' => [false], 'live already' => [true]]);
