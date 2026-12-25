<?php

use App\Modules\Shared\Contracts\DomainProvisioner;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Http\SafeHttpException;
use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Actions\EnableHttps;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\CaddyOnDemandProvisioner;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\DomainHealth;
use App\Modules\Tenancy\Domains\HttpsRetries;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\UnsecuredDomains;
use App\Modules\Tenancy\Events\DomainMadePrimary;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Models\Domain;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Fixtures\FakeDns;

/*
 * HTTPS, the primary domain and the daily re-check of a customer's own domain (design.md §28):
 * HTTPS is requested the moment a check verifies the name, and the HTTPS step by hand stays as the
 * retry; the primary is always exactly one, a customer's domain becomes it only once HTTPS is on, and
 * the site's first own domain becomes it on its own while the site goes by its platform subdomain; a domain that stops pointing here is marked,
 * and after 30 days it is no longer served — the site falls back to its platform subdomain.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
    RateLimiter::clear('domain-https:shop.example');
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    $this->dns = FakeDns::install();
    Queue::fake();
});

function httpsOnSite(int $siteId, Closure $run): mixed
{
    return app(Tenancy::class)->enter($siteId, $run);
}

/**
 * A domain attached to the site and verified (it points at the platform), its HTTPS off: the request
 * the check made on its own is undone, as after a failed certificate, so the tests of the HTTPS step
 * by hand (the retry) start from a name that has none.
 */
function liveDomain(int $siteId, string $host, FakeDns $dns): void
{
    $dns->pointHere($host);
    httpsOnSite($siteId, function () use ($host): void {
        app(AttachDomain::class)->handle($host);
        app(CheckDomain::class)->handle($host);
    });
    DB::connection('pgsql_admin')->table('domains')->where('hostname', $host)->update(['ssl_status' => null]);
    RateLimiter::clear('domain-https:'.$host);
    releaseCertificateHold($siteId, $host);
    Queue::fake();
}

/** As when the certificate job for $host ended: its hold on the name is let go. */
function releaseCertificateHold(int $siteId, string $host): void
{
    Cache::lock(UniqueLock::getKey(new IssueDomainCertificate($siteId, $host)))->forceRelease();
}

function httpsRow(string $host): ?object
{
    return DB::connection('pgsql_admin')->table('domains')->where('hostname', $host)->first();
}

function httpsReason(Closure $run): ?string
{
    try {
        $run();
    } catch (DomainChangeRejectedException $e) {
        return $e->reason;
    }

    return null;
}

/** Site $siteId attaches the name another site has and proves it: the other site loses it. */
function takeOver(int $siteId, string $host, FakeDns $dns): void
{
    $dns->txt['_site-verification.'.$host] = [app(OwnershipProof::class)->recordValue($siteId, $host)];
    httpsOnSite($siteId, function () use ($host): void {
        app(AttachDomain::class)->handle($host);
        app(CheckDomain::class)->handle($host);
    });
}

/** Stands in for the web server: answers what the test says a certificate request does. */
function provisioner(?string $problem): void
{
    app()->instance(DomainProvisioner::class, new class($problem) implements DomainProvisioner
    {
        public function __construct(private ?string $problem) {}

        #[Override]
        public function ensureCertificate(string $host): ?string
        {
            return $this->problem;
        }
    });
}

// ── HTTPS ───────────────────────────────────────────────────────────────────────────────────

it('turns HTTPS on: the domain waits for its certificate and the certificate gate opens', function (): void {
    liveDomain(1, 'shop.example', $this->dns);

    expect(app(SiteResolver::class)->resolve('shop.example')?->mayHaveCertificate())->toBeFalse();

    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));

    expect(httpsRow('shop.example')->ssl_status)->toBe('pending')
        ->and(app(SiteResolver::class)->resolve('shop.example')?->mayHaveCertificate())->toBeTrue();

    Queue::assertPushed(IssueDomainCertificate::class, fn (IssueDomainCertificate $job): bool => $job->siteId === 1 && $job->host === 'shop.example');
});

it('refuses HTTPS for a domain that is not verified, and requests no certificate', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));

    expect(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('not_verified')
        ->and(httpsRow('shop.example')->ssl_status)->toBeNull();

    Queue::assertNothingPushed();
});

it('refuses HTTPS for a domain the site does not have, the platform subdomain included', function (string $host): void {
    liveDomain(2, 'shop.example', $this->dns);

    expect(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle($host))))->toBe('not_found');
})->with(['shop.example', 'a.test']);

it('allows one HTTPS attempt per domain every five minutes', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    // The job ended quickly with a failure: the five minutes still hold.
    releaseCertificateHold(1, 'shop.example');
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);

    expect(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('too_many_attempts');

    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

it('leaves a domain whose HTTPS is already on alone', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active']);

    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));

    expect(httpsRow('shop.example')->ssl_status)->toBe('active');
    Queue::assertNothingPushed();
});

it('records the outcome of the certificate request', function (?string $problem, string $status): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner($problem);

    // The last try: a certificate still missing then is a failure (earlier tries wait and try again).
    app()->call([certificateJob(5), 'handle']);
    $row = httpsRow('shop.example');

    expect($row->ssl_status)->toBe($status)
        ->and($row->failure_reason)->toBe($problem)
        ->and($row->verified_at)->not->toBeNull();   // a failed certificate never unverifies the domain
})->with([
    'issued' => [null, 'active'],
    'not issued' => ['certificate_not_issued', 'failed'],
]);

it('does nothing when the domain was removed before the certificate job ran', function (): void {
    provisioner(null);

    app()->call([new IssueDomainCertificate(1, 'gone.example'), 'handle']);

    expect(httpsRow('gone.example'))->toBeNull();
});

it('lets a failed domain try again after the wait', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);

    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    $row = httpsRow('shop.example');

    expect($row->ssl_status)->toBe('pending')->and($row->failure_reason)->toBeNull();
});

/** The provisioner for a domain whose name answers $ips. */
function certificateProbe(string ...$ips): CaddyOnDemandProvisioner
{
    return new CaddyOnDemandProvisioner(new SafeHttp(static fn (string $host): array => array_values($ips)));
}

it('is what the application builds when a certificate is asked for', function (): void {
    app()->forgetInstance(SafeHttp::class);    // the tests' stand-in: the real one is built too

    expect(app(DomainProvisioner::class))->toBeInstanceOf(CaddyOnDemandProvisioner::class);
});

it('asks the web server for the certificate with one HTTPS request to the domain', function (): void {
    Http::fake(['https://shop.example/*' => Http::response('', 301, ['Location' => 'https://elsewhere.example/'])]);

    expect(certificateProbe('93.184.216.34')->ensureCertificate('shop.example'))->toBeNull();   // any answer = the handshake worked

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://shop.example/');
});

it('sends no request for a domain that does not point at the public internet', function (string ...$ips): void {
    Http::fake();
    Exceptions::fake();

    expect(certificateProbe(...$ips)->ensureCertificate('shop.example'))->toBe('certificate_not_issued');

    Http::assertNothingSent();
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'shop.example') && $e->getPrevious() instanceof SafeHttpException);
})->with([
    'a private address' => ['10.0.0.7'],
    'this machine' => ['127.0.0.1'],
    'one public answer and one private' => ['93.184.216.34', '192.168.1.5'],
    'an IPv6 address that carries a private one' => ['::ffff:169.254.169.254'],
    'no address at all' => [],
]);

it('sends the request straight to the web server when the platform names one', function (): void {
    config(['tenancy.custom_domains.tls_endpoint' => 'caddy:443']);
    $seen = null;
    Http::fake(function ($request, array $options) use (&$seen) {
        $seen = [$request->url(), $options['curl'][CURLOPT_CONNECT_TO] ?? null, $options['allow_redirects'] ?? null];

        return Http::response('', 200);
    });

    expect(certificateProbe()->ensureCertificate('shop.example'))->toBeNull()
        ->and($seen)->toBe(['https://shop.example/', ['shop.example:443:caddy:443'], false]);
});

it('reports a certificate that could not be issued', function (): void {
    Http::fake(fn () => throw new ConnectionException('SSL: no alternative certificate subject name matches'));
    Exceptions::fake();

    expect(certificateProbe('93.184.216.34')->ensureCertificate('shop.example'))->toBe('certificate_not_issued');

    // the log says what the connection itself said
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains((string) $e->getPrevious()?->getPrevious()?->getMessage(), 'no alternative certificate subject name'));
});

// ── HTTPS on its own, once the name goes live ───────────────────────────────────────────────

it('requests HTTPS for both spellings the moment a check verifies the name', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example', 'www.shop.example');

    $check = httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));

    expect($check->httpsRequested)->toBe(['shop.example', 'www.shop.example'])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('pending')
        ->and(httpsRow('www.shop.example')->ssl_status)->toBe('pending')
        ->and(app(SiteResolver::class)->resolve('shop.example')?->mayHaveCertificate())->toBeTrue();
    Queue::assertPushed(IssueDomainCertificate::class, 2);
    Queue::assertPushed(IssueDomainCertificate::class, fn (IssueDomainCertificate $job): bool => $job->siteId === 1 && $job->host === 'www.shop.example');
});

it('never requests HTTPS for a name that is not verified', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    // Only the running spelling points here: the other one waits, and gets no certificate.
    $this->dns->pointHere('shop.example');
    // A name nobody pointed yet, on another site (the plan allows one own name per site).
    httpsOnSite(2, fn () => app(AttachDomain::class)->handle('khac.example'));

    $verified = httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));
    $waiting = httpsOnSite(2, fn () => app(CheckDomain::class)->handle('khac.example'));

    expect($verified->httpsRequested)->toBe(['shop.example'])
        ->and(httpsRow('www.shop.example')->ssl_status)->toBeNull()
        ->and($waiting->verified())->toBeFalse()
        ->and($waiting->httpsRequested)->toBe([])
        ->and(httpsRow('khac.example')->ssl_status)->toBeNull()
        ->and(httpsRow('www.khac.example')->ssl_status)->toBeNull();
    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

it('requests nothing again for a spelling whose certificate is on or on its way', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));   // shop.example: pending
    $this->dns->pointHere('www.shop.example');

    // The other spelling goes live later: only it is requested.
    $check = httpsOnSite(1, fn () => app(CheckDomain::class)->handle('www.shop.example'));

    expect($check->httpsRequested)->toBe(['www.shop.example']);
    Queue::assertPushed(IssueDomainCertificate::class, 2);

    // A name already live, checked again, requests nothing.
    expect(httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'))->httpsRequested)->toBe([]);
    Queue::assertPushed(IssueDomainCertificate::class, 2);
});

// ── One certificate job per name ────────────────────────────────────────────────────────────

it('queues one certificate job per name, however often it is dispatched', function (): void {
    IssueDomainCertificate::dispatch(1, 'shop.example');
    IssueDomainCertificate::dispatch(1, 'shop.example');
    IssueDomainCertificate::dispatch(1, 'www.shop.example');

    expect(IssueDomainCertificate::inFlight(1, 'shop.example'))->toBeTrue()
        ->and(IssueDomainCertificate::inFlight(1, 'other.example'))->toBeFalse();
    Queue::assertPushed(IssueDomainCertificate::class, 2);
});

it('answers "in progress" to the HTTPS step while the name\'s certificate job is queued or running', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    RateLimiter::clear('domain-https:shop.example');   // past the five minutes: only the job in flight holds it back

    expect(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('in_progress')
        ->and(httpsRow('shop.example')->ssl_status)->toBe('pending');
    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

it('adds no second job when a check verifies a name whose certificate job is still queued', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('shop.example');
    httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));   // pending, job queued
    RateLimiter::clear('domain-https:shop.example');

    // The name was lost and verified again while its job still waits in the queue.
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['verified_at' => null]);
    $check = httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));

    expect($check->verified())->toBeTrue()
        ->and($check->httpsRequested)->toBe([])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('pending');
    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

it('requests a pending name again when its job is no longer there', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));   // pending, job queued
    RateLimiter::clear('domain-https:shop.example');

    // The job is gone (lost with a worker) while the row still says pending.
    releaseCertificateHold(1, 'shop.example');

    expect(httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example')))->toBe(['shop.example'])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('pending');
    Queue::assertPushed(IssueDomainCertificate::class, 2);

    // And through a check that verifies it again.
    releaseCertificateHold(1, 'shop.example');
    RateLimiter::clear('domain-https:shop.example');
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['verified_at' => null]);

    expect(httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'))->httpsRequested)->toBe(['shop.example']);
    Queue::assertPushed(IssueDomainCertificate::class, 3);
});

it('keeps one job per site and name: a second site holding the same name still gets its own', function (): void {
    IssueDomainCertificate::dispatch(1, 'shop.example');
    IssueDomainCertificate::dispatch(2, 'shop.example');

    expect(IssueDomainCertificate::inFlight(1, 'shop.example'))->toBeTrue()
        ->and(IssueDomainCertificate::inFlight(2, 'shop.example'))->toBeTrue();
    Queue::assertPushed(IssueDomainCertificate::class, 2);
    Queue::assertPushed(IssueDomainCertificate::class, fn (IssueDomainCertificate $job): bool => $job->siteId === 2 && $job->host === 'shop.example');

    // The site that holds the name now asks while the other site's job for it is still queued.
    Cache::flush();
    Queue::fake();
    liveDomain(2, 'shop.example', $this->dns);
    IssueDomainCertificate::dispatch(1, 'shop.example');   // the old owner's job, still queued

    expect(httpsOnSite(2, fn () => app(EnableHttps::class)->handle('shop.example')))->toBe(['shop.example'])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('pending');
    Queue::assertPushed(IssueDomainCertificate::class, fn (IssueDomainCertificate $job): bool => $job->siteId === 2);
});

it('never marks a name pending when its job could not be queued', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    // Another worker queues the name's job after the request saw none in flight, while it reads the
    // name's hold, just before it takes the job's own hold: that hold is refused.
    Event::listen(CacheMissed::class, function (CacheMissed $e): void {
        if ($e->key === 'domain-https:hold:shop.example') {
            Cache::lock(UniqueLock::getKey(new IssueDomainCertificate(1, 'shop.example')), 3600)->get();
        }
    });

    expect(httpsOnSite(1, fn () => app(EnableHttps::class)->automatically('shop.example')))->toBe([])
        ->and(httpsRow('shop.example')->ssl_status)->toBeNull();

    releaseCertificateHold(1, 'shop.example');

    expect(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('in_progress')
        ->and(httpsRow('shop.example')->ssl_status)->toBeNull()
        ->and(EnableHttps::waitSeconds('shop.example'))->toBe(0);   // refused before the five-minute spacing counted
    Queue::assertNothingPushed();
});

it('gives the name\'s hold back when the request that took it is rolled back', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    // The real queue (sync in tests): the job is handed over only once the request commits.
    app()->forgetInstance('queue');
    Queue::clearResolvedInstance('queue');
    provisioner(null);

    expect(fn () => httpsOnSite(1, function (): void {
        app(EnableHttps::class)->handle('shop.example');

        throw new RuntimeException('a later step of the same request failed');
    }))->toThrow(RuntimeException::class, 'a later step of the same request failed');

    expect(IssueDomainCertificate::inFlight(1, 'shop.example'))->toBeFalse()
        ->and(httpsRow('shop.example')->ssl_status)->toBeNull();
});

it('gives the name\'s hold back when marking it pending breaks before its job is queued', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    Domain::saving(function (Domain $row): void {
        if ($row->ssl_status === 'pending') {
            throw new RuntimeException('the database went away');
        }
    });

    expect(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example')))
        ->toThrow(RuntimeException::class, 'the database went away');

    expect(IssueDomainCertificate::inFlight(1, 'shop.example'))->toBeFalse()
        ->and(httpsRow('shop.example')->ssl_status)->toBeNull();
    Queue::assertNothingPushed();
});

it('keeps the name held while its job still waits in a slow queue, past the time a lost job is looked for', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));   // pending, job queued

    // The queue runs an hour behind the time after which a pending name counts as having lost its job.
    $this->travel(UnsecuredDomains::STALE_AFTER_SECONDS + 3600)->seconds();

    expect(IssueDomainCertificate::inFlight(1, 'shop.example'))->toBeTrue()
        ->and(app(UnsecuredDomains::class)->request())->toBe([]);
    Queue::assertPushed(IssueDomainCertificate::class, 1);

    // A job that is really gone lets go of the name in the end, and the sweep asks again.
    $this->travel(2)->hours();

    expect(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 1, 'https' => ['shop.example']]]);
    Queue::assertPushed(IssueDomainCertificate::class, 2);
});

// ── The certificate job ─────────────────────────────────────────────────────────────────────

/** The certificate job as the queue runs it, on its $attempt-th try. */
function certificateJob(int $attempt, string $host = 'shop.example'): IssueDomainCertificate
{
    $job = (new IssueDomainCertificate(1, $host))->withFakeQueueInteractions();
    assert($job->job instanceof FakeJob);
    $job->job->attempts = $attempt;

    return $job;
}

it('tries again after 2, 5, 10 and 20 minutes while the certificate is not there yet, the row still pending', function (int $attempt, int $delay): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner('certificate_not_issued');
    $job = certificateJob($attempt);

    app()->call([$job, 'handle']);

    $job->assertReleased($delay);
    expect(httpsRow('shop.example')->ssl_status)->toBe('pending')
        ->and(httpsRow('shop.example')->failure_reason)->toBeNull()
        // Five tries at 0, 2, 7, 17 and 37 minutes: never more than the certificate authority's
        // five failed validations per name an hour.
        ->and($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([120, 300, 600, 1200])
        ->and(array_sum($job->backoff()))->toBeLessThan($job->uniqueFor);
})->with([[1, 120], [2, 300], [3, 600], [4, 1200]]);

it('marks the certificate failed only on its last try', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner('certificate_not_issued');
    $job = certificateJob(5);

    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    expect(httpsRow('shop.example')->ssl_status)->toBe('failed')
        ->and(httpsRow('shop.example')->failure_reason)->toBe('certificate_not_issued')
        ->and(app(SiteResolver::class)->resolve('shop.example')?->mayHaveCertificate())->toBeTrue();
});

it('marks the certificate failed when its last try broke, and leaves a settled one alone', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));

    (new IssueDomainCertificate(1, 'shop.example'))->failed(new RuntimeException('timed out'));

    expect(httpsRow('shop.example')->ssl_status)->toBe('failed')
        ->and(httpsRow('shop.example')->failure_reason)->toBe('certificate_not_issued');

    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active', 'failure_reason' => null]);
    (new IssueDomainCertificate(1, 'shop.example'))->failed(new RuntimeException('timed out'));

    expect(httpsRow('shop.example')->ssl_status)->toBe('active');
});

it('gives the connection the whole tls_timeout: the web server holds the handshake while it gets the certificate', function (): void {
    config(['tenancy.custom_domains.tls_timeout' => 45]);
    $seen = [];
    Http::fake(function ($request, array $options) use (&$seen) {
        $seen = ['connect' => $options['connect_timeout'] ?? null, 'total' => $options['timeout'] ?? null];

        return Http::response('', 200);
    });

    expect(certificateProbe('93.184.216.34')->ensureCertificate('shop.example'))->toBeNull()
        ->and($seen)->toEqual(['connect' => 45, 'total' => 45]);
});

// ── The first own domain becomes primary ────────────────────────────────────────────────────

it('makes the first own domain primary once its certificate is on, through the primary switch', function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner(null);
    Event::fake([PublicSiteChanged::class]);

    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('active')
        ->and(httpsRow('shop.example')->is_primary)->toBeTrue()
        ->and(httpsRow('a.test')->is_primary)->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('is_primary', true)->count())->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->get(['action', 'actor_label', 'meta'])
            ->map(fn (object $row): array => [$row->action, $row->actor_label, json_decode($row->meta, true)['hostname'] ?? null])->all())
        ->toBe([['tenancy.domain.primary_changed', 'system', 'shop.example']]);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $e): bool => $e->siteId === 1);
});

it('never replaces a primary that is already one of the site\'s own domains', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active']);
    httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'));
    // A second own name of the site (the plan limit is the attach step's business), its certificate on its way.
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'second.example', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
    ]);
    provisioner(null);
    Event::fake([PublicSiteChanged::class, DomainMadePrimary::class]);

    app()->call([certificateJob(1, 'second.example'), 'handle']);

    expect(httpsRow('second.example')->ssl_status)->toBe('active')
        ->and(httpsRow('second.example')->is_primary)->toBeFalse()
        ->and(httpsRow('shop.example')->is_primary)->toBeTrue();
    Event::assertNotDispatched(PublicSiteChanged::class);
    Event::assertNotDispatched(DomainMadePrimary::class);
});

it('switches the primary only while the site goes by its platform subdomain', function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    // The primary is already this own name (no other own name on the site): nothing to switch.
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['is_primary' => false]);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['is_primary' => true]);
    provisioner(null);
    Event::fake([PublicSiteChanged::class, DomainMadePrimary::class]);

    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('active')
        ->and(httpsRow('a.test')->is_primary)->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->count())->toBe(0);
    Event::assertNotDispatched(DomainMadePrimary::class);
});

it('leaves the platform subdomain primary when the site has another own domain', function (string $otherState): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    // Another own name of the site, verified or still waiting (the plan limit is the attach step's business).
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'second.example', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => $otherState === 'verified' ? now() : null, 'ssl_status' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    provisioner(null);
    Event::fake([PublicSiteChanged::class, DomainMadePrimary::class]);

    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('active')
        ->and(httpsRow('shop.example')->is_primary)->toBeFalse()
        ->and(httpsRow('a.test')->is_primary)->toBeTrue();
    Event::assertNotDispatched(DomainMadePrimary::class);
})->with(['verified', 'waiting']);

it('switches the primary only on the try that turned the certificate on', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    // Meanwhile something else settled the row (it is active before this try writes): the try
    // changes no row, so it is not the one that turned the certificate on.
    app()->instance(DomainProvisioner::class, new class implements DomainProvisioner
    {
        #[Override]
        public function ensureCertificate(string $host): ?string
        {
            DB::connection('pgsql_admin')->table('domains')->where('hostname', $host)->update(['ssl_status' => 'active']);

            return null;
        }
    });
    Event::fake([PublicSiteChanged::class, DomainMadePrimary::class]);

    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('active')
        ->and(httpsRow('shop.example')->is_primary)->toBeFalse()
        ->and(httpsRow('a.test')->is_primary)->toBeTrue();
    Event::assertNotDispatched(DomainMadePrimary::class);

    // A name whose certificate is already on, run again (a renewal, a stray job): nothing either.
    provisioner(null);
    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('a.test')->is_primary)->toBeTrue();
    Event::assertNotDispatched(DomainMadePrimary::class);
});

it('never makes the spelling that only redirects primary', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('www.shop.example');
    httpsOnSite(1, fn () => app(CheckDomain::class)->handle('www.shop.example'));   // www verified, requested
    provisioner(null);
    Event::fake([DomainMadePrimary::class]);

    app()->call([certificateJob(1, 'www.shop.example'), 'handle']);

    expect(httpsRow('www.shop.example')->ssl_status)->toBe('active')
        ->and(httpsRow('www.shop.example')->is_primary)->toBeFalse()
        ->and(httpsRow('a.test')->is_primary)->toBeTrue();
    Event::assertNotDispatched(DomainMadePrimary::class);
});

// ── The site hears that its secure connection is on ─────────────────────────────────────────

it('tells the site once that the secure connection is on, and that the domain became primary in the same step', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner(null);
    Event::fake([DomainNeedsAttention::class]);

    app()->call([certificateJob(1), 'handle']);
    app()->call([certificateJob(1), 'handle']);   // a stray second run finds the certificate already on

    expect(httpsRow('shop.example')->is_primary)->toBeTrue();
    Event::assertDispatchedTimes(DomainNeedsAttention::class, 1);
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->siteId === 1 && $e->variant === 'secured_primary' && $e->hostnames === ['shop.example']);
});

it('tells the site once that the secure connection is on when the domain does not become primary', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'second.example', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    provisioner(null);
    Event::fake([DomainNeedsAttention::class]);

    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('shop.example')->is_primary)->toBeFalse();
    Event::assertDispatchedTimes(DomainNeedsAttention::class, 1);
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->variant === 'secured' && $e->hostnames === ['shop.example']);
});

it('says nothing for the spelling that only redirects, whether its certificate came on or failed', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $this->dns->pointHere('www.shop.example');
    httpsOnSite(1, fn () => app(CheckDomain::class)->handle('www.shop.example'));   // www verified, requested
    Event::fake([DomainNeedsAttention::class]);

    provisioner(null);
    app()->call([certificateJob(1, 'www.shop.example'), 'handle']);

    expect(httpsRow('www.shop.example')->ssl_status)->toBe('active');

    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'www.shop.example')->update(['ssl_status' => 'pending']);
    provisioner('certificate_not_issued');
    app()->call([certificateJob(5, 'www.shop.example'), 'handle']);

    expect(httpsRow('www.shop.example')->ssl_status)->toBe('failed');

    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'www.shop.example')->update(['ssl_status' => 'pending']);
    (new IssueDomainCertificate(1, 'www.shop.example'))->failed(new RuntimeException('timed out'));

    expect(httpsRow('www.shop.example')->ssl_status)->toBe('failed');
    Event::assertNotDispatched(DomainNeedsAttention::class);
});

it('tells the site once when the secure connection could not be turned on, on the last try only', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner('certificate_not_issued');
    Event::fake([DomainNeedsAttention::class]);

    app()->call([certificateJob(1), 'handle']);   // tried again later: nothing to tell yet
    app()->call([certificateJob(4), 'handle']);

    Event::assertNotDispatched(DomainNeedsAttention::class);

    app()->call([certificateJob(5), 'handle']);   // the last try: failed
    app()->call([certificateJob(5), 'handle']);   // a stray second run finds it already settled
    (new IssueDomainCertificate(1, 'shop.example'))->failed(new RuntimeException('timed out'));   // so does a late failure

    expect(httpsRow('shop.example')->ssl_status)->toBe('failed');
    Event::assertDispatchedTimes(DomainNeedsAttention::class, 1);
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->siteId === 1 && $e->variant === 'https_failed' && $e->hostnames === ['shop.example']);
});

it('holds the name from the first failed try, so another site taking it over waits too', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner('certificate_not_issued');

    $job = certificateJob(1);
    app()->call([$job, 'handle']);

    $job->assertReleased();
    expect(IssueDomainCertificate::heldUntil('shop.example'))->toBeGreaterThanOrEqual(now()->getTimestamp() + 3500);

    // Another site proves the name is its own; the five minutes between requests are long past.
    RateLimiter::clear('domain-https:shop.example');
    takeOver(2, 'shop.example', $this->dns);

    expect(httpsReason(fn () => httpsOnSite(2, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('too_many_attempts')
        ->and(httpsRow('shop.example')->ssl_status)->toBeNull();
    Queue::assertPushed(IssueDomainCertificate::class, 1);   // the first site's
});

it('holds the name while the first try still runs, so a takeover meanwhile starts no try of its own', function (?string $outcome, ?string $second): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    RateLimiter::clear('domain-https:shop.example');   // a slow queue ran the first try more than five minutes later
    $seen = new stdClass;
    app()->instance(DomainProvisioner::class, new class($outcome, $seen, $this->dns) implements DomainProvisioner
    {
        public function __construct(private ?string $outcome, private stdClass $seen, private FakeDns $dns) {}

        #[Override]
        public function ensureCertificate(string $host): ?string
        {
            takeOver(2, $host, $this->dns);
            $this->seen->during = httpsReason(fn () => httpsOnSite(2, fn () => app(EnableHttps::class)->handle($host)));

            return $this->outcome;
        }
    });

    app()->call([certificateJob(1), 'handle']);

    expect($seen->during)->toBe('too_many_attempts')
        ->and(httpsReason(fn () => httpsOnSite(2, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe($second);
})->with([
    'it fails: held for the hour' => ['certificate_not_issued', 'too_many_attempts'],
    'it gets the certificate: nothing failed, nothing is held' => [null, null],
]);

it('keeps the name held when the first try broke before it could answer', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    app()->instance(DomainProvisioner::class, new class implements DomainProvisioner
    {
        #[Override]
        public function ensureCertificate(string $host): ?string
        {
            throw new RuntimeException('killed');
        }
    });

    expect(fn () => app()->call([certificateJob(1), 'handle']))->toThrow(RuntimeException::class, 'killed');
    expect(EnableHttps::waitSeconds('shop.example'))->toBe(3600);
});

it('stays quiet when an automatic retry fails again', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    app(HttpsRetries::class)->retried(1, 'shop.example');
    provisioner('certificate_not_issued');
    Event::fake([DomainNeedsAttention::class]);

    app()->call([certificateJob(5), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('failed');
    Event::assertNotDispatched(DomainNeedsAttention::class);
});

it('starts the retry count again once HTTPS is on', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    app(HttpsRetries::class)->retried(1, 'shop.example');
    provisioner(null);

    app()->call([certificateJob(1), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('active')
        ->and(app(HttpsRetries::class)->mark(1, 'shop.example')['count'])->toBe(0);
});

it('tells the site once when the last try of the certificate job broke', function (): void {
    liveDomain(2, 'other.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'other.example')->update(['ssl_status' => 'pending']);
    Event::fake([DomainNeedsAttention::class]);

    (new IssueDomainCertificate(2, 'other.example'))->failed(new RuntimeException('timed out'));
    (new IssueDomainCertificate(2, 'other.example'))->failed(new RuntimeException('timed out'));

    expect(httpsRow('other.example')->ssl_status)->toBe('failed');
    Event::assertDispatchedTimes(DomainNeedsAttention::class, 1);
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->siteId === 2 && $e->variant === 'https_failed' && $e->hostnames === ['other.example']);
});

// ── A failed certificate holds the name for the hour after its last try ─────────────────────

it('holds a name whose job failed until an hour after that job\'s last try, however late the queue ran its tries', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner('certificate_not_issued');

    app()->call([certificateJob(1), 'handle']);   // first try, now
    $this->travel(40)->minutes();
    app()->call([certificateJob(5), 'handle']);   // last try, 40 minutes later (the queue ran late): failed

    RateLimiter::clear('domain-https:shop.example');
    releaseCertificateHold(1, 'shop.example');

    // Tries 2 to 5 may all lie in the last 20 minutes: an hour from the first try would let a new
    // job's 5 tries join them inside one hour.
    expect(httpsRow('shop.example')->ssl_status)->toBe('failed')
        ->and(EnableHttps::waitSeconds('shop.example'))->toBe(3600)
        ->and(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('too_many_attempts')
        ->and(httpsOnSite(1, fn () => app(EnableHttps::class)->automatically('shop.example')))->toBe([])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('failed');

    $this->travel(59)->minutes();

    expect(EnableHttps::waitSeconds('shop.example'))->toBe(60)
        ->and(httpsReason(fn () => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'))))->toBe('too_many_attempts');

    $this->travel(1)->minutes();

    expect(EnableHttps::waitSeconds('shop.example'))->toBe(0)
        ->and(httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example')))->toBe(['shop.example']);
    Queue::assertPushed(IssueDomainCertificate::class, 2);
});

it('holds the name for an hour from the last try of a job that failed, broke or got its certificate after failing', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example'));
    provisioner('certificate_not_issued');

    app()->call([certificateJob(5), 'handle']);

    expect(EnableHttps::waitSeconds('shop.example'))->toBe(3600);

    // A job that broke on its single try holds the name for the full hour.
    Cache::flush();
    (new IssueDomainCertificate(1, 'shop.example'))->failed(new RuntimeException('timed out'));

    expect(EnableHttps::waitSeconds('shop.example'))->toBe(3600);

    // A certificate on the third try: the two failed tries before it still count.
    Cache::flush();
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'pending']);
    provisioner(null);
    app()->call([certificateJob(3), 'handle']);

    expect(httpsRow('shop.example')->ssl_status)->toBe('active')
        ->and(EnableHttps::waitSeconds('shop.example'))->toBe(3600);

    // On the first try: nothing failed, nothing held.
    Cache::flush();
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'pending']);
    app()->call([certificateJob(1), 'handle']);

    expect(EnableHttps::waitSeconds('shop.example'))->toBe(0);
});

it('lets the request through when the hold cannot be read', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);
    Cache::put('domain-https:hold:shop.example', 'not a time', 3600);

    expect(EnableHttps::waitSeconds('shop.example'))->toBe(0)
        ->and(httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example')))->toBe(['shop.example']);
});

// ── The sweep requests what was never requested, or got lost ────────────────────────────────

it('requests HTTPS for a verified name that never had it requested, and for one pending with no job for over an hour', function (): void {
    liveDomain(1, 'shop.example', $this->dns);   // verified, ssl_status null (as before HTTPS went automatic)
    liveDomain(2, 'old.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'old.example')->update(['ssl_status' => 'pending', 'updated_at' => now()->subMinutes(80)]);

    expect(app(UnsecuredDomains::class)->request())->toBe([
        ['site_id' => 1, 'https' => ['shop.example']],
        ['site_id' => 2, 'https' => ['old.example']],
    ])->and(httpsRow('shop.example')->ssl_status)->toBe('pending');
    Queue::assertPushed(IssueDomainCertificate::class, 2);
});

it('leaves a fresh pending name, a pending name whose job still runs, a failing one and a failed one not yet due to themselves', function (): void {
    $insert = fn (string $host, array $columns) => DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(), ...$columns,
    ]);
    $insert('fresh.example', ['ssl_status' => 'pending', 'updated_at' => now()->subMinutes(60)]);
    $insert('running.example', ['ssl_status' => 'pending', 'updated_at' => now()->subHours(2)]);
    IssueDomainCertificate::dispatch(1, 'running.example');
    $insert('failing.example', ['ssl_status' => null, 'failing_since' => now(), 'failure_reason' => 'not_pointing']);
    $insert('failed.example', ['ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);

    expect(app(UnsecuredDomains::class)->request())->toBe([]);
    Queue::assertPushed(IssueDomainCertificate::class, 1);   // only the job dispatched above
});

it('requests fewer than 25 names in one run, the oldest first, and the rest on the next runs', function (): void {
    foreach (range(1, 30) as $n) {
        DB::connection('pgsql_admin')->table('domains')->insert([
            'site_id' => 1, 'hostname' => sprintf('n%02d.example', $n), 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
            'verified_at' => now(), 'ssl_status' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $names = fn (array $requested): array => array_merge(...array_column($requested, 'https'));

    // A run stops while two more names still fit (the next request may cover both spellings of a name).
    expect($names(app(UnsecuredDomains::class)->request()))->toBe(array_map(fn (int $n): string => sprintf('n%02d.example', $n), range(1, 24)))
        ->and($names(app(UnsecuredDomains::class)->request()))->toBe(array_map(fn (int $n): string => sprintf('n%02d.example', $n), range(25, 30)));
    Queue::assertPushed(IssueDomainCertificate::class, 30);
});

it('counts both spellings a request covers, never passing 25 names in one run', function (): void {
    foreach (range(1, 13) as $n) {
        foreach (["p{$n}.example" => false, "www.p{$n}.example" => true] as $host => $redirect) {
            DB::connection('pgsql_admin')->table('domains')->insert([
                'site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => $redirect,
                'verified_at' => now(), 'ssl_status' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    $first = array_merge(...array_column(app(UnsecuredDomains::class)->request(), 'https'));

    expect(count($first))->toBe(24)
        ->and(count(array_merge(...array_column(app(UnsecuredDomains::class)->request(), 'https'))))->toBe(2);
});

it('requests the other spelling of a pair while the first one\'s job still runs', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    DB::connection('pgsql_admin')->table('domains')->whereIn('hostname', ['shop.example', 'www.shop.example'])->update(['verified_at' => now()]);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'pending', 'updated_at' => now()->subHours(2)]);
    IssueDomainCertificate::dispatch(1, 'shop.example');

    expect(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 1, 'https' => ['www.shop.example']]]);
});

// ── The sweep tries a failed name again by itself, when it is due ───────────────────────────

/** As when the certificate job for the verified $hosts ended without one: `failed`, its job gone. */
function httpsFailedNow(int $siteId, string ...$hosts): void
{
    DB::connection('pgsql_admin')->table('domains')->whereIn('hostname', $hosts)
        ->update(['ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued', 'updated_at' => now()]);

    foreach ($hosts as $host) {
        releaseCertificateHold($siteId, $host);
        RateLimiter::clear('domain-https:'.$host);
    }
}

it('tries a failed name again by itself once its hold has ended and 6 hours have passed, when it points here', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsFailedNow(1, 'shop.example');

    $this->travel(6 * 60 - 1)->minutes();
    expect(app(UnsecuredDomains::class)->request())->toBe([]);

    // Due by time, but the name is still held: nothing is asked, not even DNS.
    Cache::put('domain-https:hold:shop.example', now()->addHour()->getTimestamp(), 3600);
    $lookups = $this->dns->lookups;
    $this->travel(2)->minutes();
    expect(app(UnsecuredDomains::class)->request())->toBe([])
        ->and($this->dns->lookups)->toBe($lookups);

    Cache::forget('domain-https:hold:shop.example');

    expect(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 1, 'https' => ['shop.example']]])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('pending')
        ->and(app(HttpsRetries::class)->mark(1, 'shop.example'))->toBe(['count' => 1, 'at' => now()->getTimestamp()]);
    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

it('leaves a failed name alone when a fresh look does not find it pointing here', function (string $answer): void {
    $this->freezeTime();
    $this->dns->pointHere('www.shop.example');
    liveDomain(1, 'shop.example', $this->dns);   // both spellings verified
    httpsFailedNow(1, 'shop.example', 'www.shop.example');
    match ($answer) {
        'elsewhere' => $this->dns->addresses['shop.example'] = ['198.51.100.7'],
        'proxy' => $this->dns->addresses['shop.example'] = ['104.16.0.1', '104.16.0.2'],
        'old address' => $this->dns->addresses['shop.example'] = [FakeDns::PLATFORM_IP, '2001:db8::1'],
        'unknown' => $this->dns->unknown[] = 'shop.example',
        'lame' => $this->dns->lame[] = 'shop.example',
        'target unknown' => $this->dns->unknown[] = 'target.platform.test',
        'twin elsewhere' => $this->dns->addresses['www.shop.example'] = ['198.51.100.7'],
    };
    $this->travel(7)->hours();

    expect(app(UnsecuredDomains::class)->request())->toBe([])
        ->and(httpsRow('shop.example')->ssl_status)->toBe('failed')
        ->and(app(HttpsRetries::class)->mark(1, 'shop.example'))->toBe(['count' => 0, 'at' => null]);
    Queue::assertNothingPushed();
})->with([
    'points elsewhere' => 'elsewhere',
    'behind a proxy' => 'proxy',
    'an old address left' => 'old address',
    'no DNS answer' => 'unknown',
    'its name servers do not serve it' => 'lame',
    'the target gives no answer' => 'target unknown',
    'the other spelling points elsewhere' => 'twin elsewhere',
]);

it('spaces the automatic retries: 6 hours after the failure, then 24 hours after each retry', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsFailedNow(1, 'shop.example');
    $retry = fn (): array => app(UnsecuredDomains::class)->request();

    $this->travel(6 * 60 + 1)->minutes();
    expect($retry())->toHaveCount(1);
    $first = now()->getTimestamp();

    // The retry failed too, 40 minutes later: the next one waits 24 hours from the retry.
    $this->travel(40)->minutes();
    httpsFailedNow(1, 'shop.example');

    $this->travel(7)->hours();
    expect($retry())->toBe([]);

    $this->travel(24 * 60 - 7 * 60 - 40 - 1)->minutes();   // a minute before 24 hours from the retry
    expect(now()->getTimestamp() - $first)->toBe(24 * 3600 - 60)
        ->and($retry())->toBe([]);

    $this->travel(2)->minutes();
    expect($retry())->toHaveCount(1);

    $this->travel(40)->minutes();
    httpsFailedNow(1, 'shop.example');
    $this->travel(23)->hours();
    expect($retry())->toBe([]);

    $this->travel(2)->hours();
    expect($retry())->toHaveCount(1)
        ->and(app(HttpsRetries::class)->mark(1, 'shop.example')['count'])->toBe(3);
    Queue::assertPushed(IssueDomainCertificate::class, 3);
});

it('allows a single retry when the count of retries is lost, never a burst', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsFailedNow(1, 'shop.example');
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['updated_at' => now()->subDays(3)]);
    Cache::forget('domain-https:auto-retry:1:shop.example');   // lost: retried twice before, the cache forgot

    expect(app(UnsecuredDomains::class)->request())->toHaveCount(1);

    $this->travel(40)->minutes();
    httpsFailedNow(1, 'shop.example');

    foreach ([1, 6, 16] as $hours) {
        $this->travel($hours)->hours();
        expect(app(UnsecuredDomains::class)->request())->toBe([]);
    }

    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

it('counts only the names it requested toward the most of one run, the oldest first', function (): void {
    $insert = fn (string $host, array $columns) => DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => null, 'created_at' => now(), 'updated_at' => now(), ...$columns,
    ]);

    // Older rows that only wait this run: held after a failed job, or failed and not yet due.
    foreach (range(1, 5) as $n) {
        $insert("held{$n}.example", []);
        Cache::put("domain-https:hold:held{$n}.example", now()->addMinutes(30)->getTimestamp(), 1800);
        $insert("failed{$n}.example", ['ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);
    }

    foreach (range(1, 30) as $n) {
        $insert(sprintf('n%02d.example', $n), []);
    }

    $names = fn (array $requested): array => array_merge(...array_column($requested, 'https'));

    expect($names(app(UnsecuredDomains::class)->request()))->toBe(array_map(fn (int $n): string => sprintf('n%02d.example', $n), range(1, 24)))
        ->and($names(app(UnsecuredDomains::class)->request()))->toBe(array_map(fn (int $n): string => sprintf('n%02d.example', $n), range(25, 30)));
    Queue::assertPushed(IssueDomainCertificate::class, 30);
});

// ── A failing spelling is never requested ──────────────────────────────────────────────────

it('never requests a failing spelling through its healthy twin, by hand, automatically or on the sweep', function (string $path): void {
    $this->dns->pointHere('www.shop.example');
    liveDomain(1, 'shop.example', $this->dns);   // both spellings verified
    DB::connection('pgsql_admin')->table('domains')->whereIn('hostname', ['shop.example', 'www.shop.example'])->update(['ssl_status' => null]);
    // The other spelling stopped pointing here: the daily look marked it failing.
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'www.shop.example')
        ->update(['failing_since' => now(), 'failure_reason' => 'points_elsewhere']);
    releaseCertificateHold(1, 'www.shop.example');
    RateLimiter::clear('domain-https:www.shop.example');

    $requested = match ($path) {
        'by hand' => httpsOnSite(1, fn () => app(EnableHttps::class)->handle('shop.example')),
        'automatically' => httpsOnSite(1, fn () => app(EnableHttps::class)->automatically('shop.example')),
        'sweep' => array_merge(...array_column(app(UnsecuredDomains::class)->request(), 'https')),
    };

    expect($requested)->toBe(['shop.example'])
        ->and(httpsRow('www.shop.example')->ssl_status)->toBeNull();
    Queue::assertPushed(IssueDomainCertificate::class, 1);
})->with(['by hand', 'automatically', 'sweep']);

it('retries a failed name whose twin is failing without waiting on the twin or looking it up', function (): void {
    $this->freezeTime();
    $this->dns->pointHere('www.shop.example');
    liveDomain(1, 'shop.example', $this->dns);
    httpsFailedNow(1, 'shop.example', 'www.shop.example');
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'www.shop.example')
        ->update(['failing_since' => now(), 'failure_reason' => 'points_elsewhere']);
    $this->dns->addresses['www.shop.example'] = ['198.51.100.7'];
    $this->travel(7)->hours();

    expect(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 1, 'https' => ['shop.example']]])
        ->and(httpsRow('www.shop.example')->ssl_status)->toBe('failed');
});

// ── The sweep keeps to its time ─────────────────────────────────────────────────────────────

it('stops taking new names once its time budget is spent, and the next run starts where it stopped', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    liveDomain(2, 'old.example', $this->dns);
    httpsFailedNow(1, 'shop.example');
    httpsFailedNow(2, 'old.example');
    $this->travel(7)->hours();
    // Each look at a customer name takes five minutes, past the run's budget.
    app()->instance(DnsLookup::class, new class($this->dns) implements DnsLookup
    {
        public function __construct(private FakeDns $dns) {}

        public function addresses(string $host): array|false|null
        {
            if (str_ends_with($host, '.example')) {
                Carbon::setTestNow(now()->addMinutes(5));
            }

            return $this->dns->addresses($host);
        }

        public function txt(string $host): ?array
        {
            return $this->dns->txt($host);
        }
    });

    expect(UnsecuredDomains::BUDGET_SECONDS)->toBeLessThan(300)
        ->and(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 1, 'https' => ['shop.example']]])
        ->and(httpsRow('old.example')->ssl_status)->toBe('failed')
        ->and(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 2, 'https' => ['old.example']]]);
});

it('looks at a failed name whose DNS gave no answer again only after 6 hours, not on every run', function (): void {
    $this->freezeTime();
    liveDomain(1, 'shop.example', $this->dns);
    httpsFailedNow(1, 'shop.example');
    $this->dns->unknown[] = 'shop.example';
    $this->travel(7)->hours();

    $lookups = $this->dns->lookups;
    expect(app(UnsecuredDomains::class)->request())->toBe([])
        ->and($this->dns->lookups)->toBeGreaterThan($lookups);

    // Answers now, but the next runs within 6 hours ask nothing.
    $this->dns->unknown = [];
    $lookups = $this->dns->lookups;

    foreach ([15, 60, 4 * 60] as $minutes) {
        $this->travel($minutes)->minutes();
        expect(app(UnsecuredDomains::class)->request())->toBe([]);
    }

    expect($this->dns->lookups)->toBe($lookups);

    $this->travel(46)->minutes();   // 6 hours after the look that got no answer

    expect(app(UnsecuredDomains::class)->request())->toBe([['site_id' => 1, 'https' => ['shop.example']]]);
    Queue::assertPushed(IssueDomainCertificate::class, 1);
});

// ── Primary ─────────────────────────────────────────────────────────────────────────────────

it('makes a domain with HTTPS on the primary, and the site still has exactly one', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active']);

    httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'));

    expect(httpsRow('shop.example')->is_primary)->toBeTrue()
        ->and(httpsRow('a.test')->is_primary)->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('is_primary', true)->count())->toBe(1)
        ->and(httpsRow('b.test')->is_primary)->toBeTrue();   // the other site is untouched
});

it('refuses a primary that could not answer visitors', function (?string $sslStatus, bool $verified, string $reason): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')
        ->update(['ssl_status' => $sslStatus, 'verified_at' => $verified ? now() : null]);

    expect(httpsReason(fn () => httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'))))->toBe($reason)
        ->and(httpsRow('a.test')->is_primary)->toBeTrue();
})->with([
    'not verified' => [null, false, 'not_verified'],
    'HTTPS not turned on' => [null, true, 'https_not_on'],
    'certificate still being issued' => ['pending', true, 'https_not_on'],
    'certificate failed' => ['failed', true, 'https_not_on'],
]);

it('can make the platform subdomain primary again, and never another site\'s domain', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active']);
    httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'));

    httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('a.test'));

    expect(httpsRow('a.test')->is_primary)->toBeTrue()
        ->and(httpsRow('shop.example')->is_primary)->toBeFalse()
        ->and(httpsReason(fn () => httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('b.test'))))->toBe('not_found');
});

// ── Daily re-check ──────────────────────────────────────────────────────────────────────────

it('marks a live domain that stopped pointing here, and clears the mark when it is back', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['shop.example'] = ['198.51.100.9'];

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'failing']])
        ->and(app(DomainHealth::class)->sweep())->toBe([])   // still failing: reported once
        ->and(httpsRow('shop.example')->failure_reason)->toBe('points_elsewhere')
        ->and(httpsRow('shop.example')->verified_at)->not->toBeNull();

    $this->dns->pointHere('shop.example');

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'recovered']])
        ->and(httpsRow('shop.example')->failing_since)->toBeNull();
});

it('stops serving a domain that has been failing for 30 days and hands the primary back', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active']);
    httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'));
    app(SiteResolver::class)->resolve('shop.example');   // remembered as site 1

    $this->dns->addresses['shop.example'] = [];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['failing_since' => now()->subDays(31)]);

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'lost']]);

    $row = httpsRow('shop.example');

    expect($row->verified_at)->toBeNull()
        ->and($row->ssl_status)->toBeNull()
        ->and($row->is_primary)->toBeFalse()
        ->and(httpsRow('a.test')->is_primary)->toBeTrue()
        ->and(app(SiteResolver::class)->resolve('shop.example'))->toBeNull();
});

it('leaves a domain that was settled while the sweep ran as it was settled', function (Closure $settle, bool $kept): void {
    liveDomain(1, 'shop.example', $this->dns);
    $rows = fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example');
    $rows()->update(['ssl_status' => 'active']);
    httpsOnSite(1, fn () => app(SetPrimaryDomain::class)->handle('shop.example'));
    $this->dns->addresses['shop.example'] = [];
    $rows()->update(['failing_since' => now()->subDays(31)]);

    // someone settles the name after the sweep read it, before the sweep writes
    $settled = false;
    DB::listen(function (QueryExecuted $query) use (&$settled, $settle, $rows): void {
        if (! $settled && str_contains($query->sql, 'from "sites"') && str_contains($query->sql, 'for no key update')) {
            $settled = true;
            $settle($rows());
        }
    });

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and($settled)->toBeTrue()
        ->and(httpsRow('shop.example')?->is_primary)->toBe($kept ? true : null)
        ->and(httpsRow('shop.example')?->verified_at !== null)->toBe($kept);
})->with([
    'found pointing here again' => [fn ($rows) => $rows->update(['failing_since' => null, 'failure_reason' => null]), true],
    'removed' => [fn ($rows) => $rows->delete(), false],
]);

it('tells nothing of a name removed while the sweep ran', function (?string $failingFor, bool $pointsHere): void {
    liveDomain(1, 'shop.example', $this->dns);
    $rows = fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example');
    $rows()->update(['failing_since' => $failingFor !== null ? now()->sub($failingFor) : null]);
    if (! $pointsHere) {
        $this->dns->addresses['shop.example'] = [];
    }

    // removed after the sweep read its names, before it writes
    $removed = 0;
    DB::listen(function (QueryExecuted $query) use (&$removed, $rows): void {
        if ($removed === 0 && $query->connectionName !== 'pgsql_admin' && str_starts_with($query->sql, 'select * from "domains"')) {
            $removed = $rows()->delete();
        }
    });

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and($removed)->toBe(1);
})->with([
    'it would start to fail' => [null, false],
    'it would be a week from its end' => ['25 days', false],
    'it would be back' => ['3 days', true],
]);

it('drops a name that waited too long only while it still waits', function (Closure $settle, array $events, bool $kept): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('shop.example'));
    $rows = fn () => DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('kind', 'custom');
    $rows()->where('hostname', 'www.shop.example')->delete();
    $rows()->update(['created_at' => now()->subYear()]);

    // someone settles the name after the sweep read it, before the sweep drops it
    $settled = false;
    DB::listen(function (QueryExecuted $query) use (&$settled, $settle, $rows): void {
        if (! $settled && str_contains($query->sql, 'from "sites"') && str_contains($query->sql, 'for no key update')) {
            $settled = true;
            $settle($rows());
        }
    });

    expect(array_column(app(DomainHealth::class)->sweep(), 'event'))->toBe($events)
        ->and($settled)->toBeTrue()
        ->and(httpsRow('shop.example') !== null)->toBe($kept);
})->with([
    'nobody touched it' => [fn ($rows) => null, ['wait_expired'], false],
    'found pointing here' => [fn ($rows) => $rows->update(['verified_at' => now()]), [], true],
    'its other spelling found pointing here' => [fn ($rows) => $rows->insert(['site_id' => 1, 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => true,
        'hostname' => 'www.shop.example', 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]), [], true],
    'removed' => [fn ($rows) => $rows->delete(), [], false],
]);

it('keeps the row of a lost domain on later sweeps, so its owner can see why and check it again', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['shop.example'] = [];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')
        ->update(['failing_since' => now()->subDays(31), 'created_at' => now()->subDays(60)]);

    expect(array_column(app(DomainHealth::class)->sweep(), 'event'))->toBe(['lost'])
        ->and(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')?->failure_reason)->toBe('not_pointing');

    // Pointed back and checked: it serves again.
    $this->dns->pointHere('shop.example');
    httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));

    expect(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(1)
        ->and(httpsRow('shop.example')->failing_since)->toBeNull();
});

it('keeps a lost domain that someone checks while it still does not point here', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['shop.example'] = [];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')
        ->update(['failing_since' => now()->subDays(31), 'created_at' => now()->subDays(60)]);
    app(DomainHealth::class)->sweep();   // lost

    httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example'))->not->toBeNull();
});

it('skips the whole re-check when the target host itself does not resolve', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['target.platform.test'] = [];   // a resolver outage, not the customers' fault

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->failing_since)->toBeNull();
});

it('skips a live domain whose DNS gives no answer on its first looks: no failing streak, no notice, no recovery', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->unknown = ['shop.example'];

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->failing_since)->toBeNull()
        ->and(httpsRow('shop.example')->failure_reason)->toBeNull();

    // A failing domain stays failing (and is not lost) while no answer comes, even past 30 days.
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')
        ->update(['failing_since' => now()->subDays(31), 'failure_reason' => 'points_elsewhere']);

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->verified_at)->not->toBeNull()
        ->and(httpsRow('shop.example')->failure_reason)->toBe('points_elsewhere');
});

/** $count live rows on site 1 (n1.example …), each pointing here. */
function liveRows(FakeDns $dns, int $count): void
{
    foreach (range(1, $count) as $n) {
        DB::connection('pgsql_admin')->table('domains')->insert([
            'site_id' => 1, 'hostname' => "n{$n}.example", 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
            'verified_at' => now()->subDays(20), 'checked_at' => now()->subDays(1), 'ssl_status' => 'active',
            'created_at' => now()->subDays(20), 'updated_at' => now(),
        ]);
        $dns->pointHere("n{$n}.example");
    }
}

it('starts the failing streak on the third daily look in a row without a DNS answer, and tells what to look at', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->unknown = ['shop.example'];
    $lastAnswer = now()->subDays(1);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['checked_at' => $lastAnswer]);
    Event::fake([DomainNeedsAttention::class]);

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->failing_since)->toBeNull();
    Event::assertNotDispatched(DomainNeedsAttention::class);

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'failing']])
        ->and(httpsRow('shop.example')->failing_since)->not->toBeNull()
        ->and(httpsRow('shop.example')->failure_reason)->toBe('dns_unknown')
        ->and(httpsRow('shop.example')->verified_at)->not->toBeNull()
        // The last definite answer stays: a look without an answer writes nothing over it.
        ->and(CarbonImmutable::parse(httpsRow('shop.example')->checked_at)->getTimestamp())->toBe($lastAnswer->getTimestamp())
        ->and(app(DomainHealth::class)->sweep())->toBe([]);   // reported once
    Event::assertDispatchedTimes(DomainNeedsAttention::class, 1);
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->variant === 'failing_unknown' && $e->hostnames === ['shop.example']);

    // An answer that the name points here ends the streak.
    $this->dns->unknown = [];

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'recovered']]);
});

it('starts nothing on one look without an answer, however long since the last answer (the sweep did not run for days)', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->unknown = ['shop.example'];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['checked_at' => now()->subDays(5)]);

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->failing_since)->toBeNull();
});

it('counts the looks without an answer again after any definite answer', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->unknown = ['shop.example'];
    app(DomainHealth::class)->sweep();
    app(DomainHealth::class)->sweep();

    $this->dns->unknown = [];
    $this->travel(1)->days();
    app(DomainHealth::class)->sweep();   // a definite answer: it points here

    $this->dns->unknown = ['shop.example'];

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->failing_since)->toBeNull()
        ->and(array_column(app(DomainHealth::class)->sweep(), 'event'))->toBe(['failing']);
});

it('only delays the streak when the count of looks without an answer is lost', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->unknown = ['shop.example'];
    app(DomainHealth::class)->sweep();
    app(DomainHealth::class)->sweep();

    Cache::flush();   // the cache lost the count

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(app(DomainHealth::class)->sweep())->toBe([])
        ->and(array_column(app(DomainHealth::class)->sweep(), 'event'))->toBe(['failing']);
});

it('counts no look without an answer in a sweep where most names got none, and says so in the log', function (): void {
    liveRows($this->dns, 6);
    $this->dns->unknown = ['n1.example', 'n2.example', 'n3.example', 'n4.example'];
    Log::spy();

    foreach (range(1, 4) as $day) {
        expect(app(DomainHealth::class)->sweep())->toBe([]);
    }

    expect(DB::connection('pgsql_admin')->table('domains')->whereNotNull('failing_since')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->times(4)->withArgs(fn (string $message, array $context): bool => str_contains($message, 'most names got no DNS answer') && $context === ['asked' => 6, 'unknown' => 4]);
});

it('counts the looks without an answer when half the names got none, or when too few names were asked to tell', function (int $live, int $silent): void {
    liveRows($this->dns, $live);
    $this->dns->unknown = array_map(fn (int $n): string => "n{$n}.example", range(1, $silent));
    Log::spy();

    app(DomainHealth::class)->sweep();
    app(DomainHealth::class)->sweep();

    expect(array_column(app(DomainHealth::class)->sweep(), 'hostname'))->toBe($this->dns->unknown);
    Log::shouldNotHaveReceived('warning');
})->with([
    'half of six' => [6, 3],
    'all of four' => [4, 4],
]);

it('marks a live domain whose name servers answer without serving it as failing for that reason, at once', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->lame = ['shop.example'];
    Event::fake([DomainNeedsAttention::class]);

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'failing']])
        ->and(httpsRow('shop.example')->failure_reason)->toBe('dns_lame');
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->variant === 'failing_lame' && $e->hostnames === ['shop.example']);
});

it('tells the plain failing notice when the name points elsewhere or nowhere', function (array $addresses): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['shop.example'] = $addresses;
    Event::fake([DomainNeedsAttention::class]);

    app(DomainHealth::class)->sweep();

    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->variant === 'failing');
})->with([
    'elsewhere' => [['198.51.100.9']],
    'nowhere' => [[]],
]);

it('says the name servers no longer serve the name when a check finds it so, and starts the streak with that reason', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->lame = ['shop.example'];
    Event::fake([DomainNeedsAttention::class]);

    $check = httpsOnSite(1, fn () => app(CheckDomain::class)->handle('shop.example'));

    expect($check->status)->toBe('dns_lame')
        ->and($check->streak)->toBe('started')
        ->and(httpsRow('shop.example')->failure_reason)->toBe('dns_lame');
    Event::assertDispatched(DomainNeedsAttention::class, fn (DomainNeedsAttention $e): bool => $e->variant === 'failing_lame' && $e->hostnames === ['shop.example']);
});

it('stops serving a domain failing for 30 days whose DNS has stayed silent for three looks, keeping why it started failing', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->unknown = ['shop.example'];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')
        ->update(['failing_since' => now()->subDays(31), 'failure_reason' => 'points_elsewhere', 'checked_at' => now()->subDays(4)]);

    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(app(DomainHealth::class)->sweep())->toBe([])
        ->and(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'shop.example', 'event' => 'lost']])
        ->and(httpsRow('shop.example')->verified_at)->toBeNull()
        ->and(httpsRow('shop.example')->failure_reason)->toBe('points_elsewhere');
});

it('forgets a host only once the change is committed', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $sites = app(SiteResolver::class);
    $sites->resolve('shop.example');   // remembered

    DB::transaction(function () use ($sites): void {
        DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->delete();
        $sites->forget('shop.example');

        // Still inside the transaction: a concurrent request must not be able to re-read the old
        // row and remember it again, so the remembered answer stays until the commit.
        expect($sites->resolve('shop.example'))->not->toBeNull();
    });

    expect($sites->resolve('shop.example'))->toBeNull();
});

it('keeps a domain that has been failing for less than 30 days', function (): void {
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['shop.example'] = [];
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['failing_since' => now()->subDays(29)]);

    expect(array_column(app(DomainHealth::class)->sweep(), 'event'))->toBe(['expiring'])   // the last week: warned, once
        ->and(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('shop.example')->verified_at)->not->toBeNull();
});

it('drops a domain nobody pointed here within 7 days, and keeps a fresh one', function (): void {
    httpsOnSite(1, fn () => app(AttachDomain::class)->handle('old.example'));
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'old.example')->update(['created_at' => now()->subDays(8)]);
    httpsOnSite(2, fn () => app(AttachDomain::class)->handle('fresh.example'));

    expect(app(DomainHealth::class)->sweep())->toBe([['site_id' => 1, 'hostname' => 'old.example', 'event' => 'wait_expired']])
        ->and(httpsRow('old.example'))->toBeNull()
        ->and(httpsRow('fresh.example'))->not->toBeNull();
});

it('never touches a platform subdomain', function (): void {
    expect(app(DomainHealth::class)->sweep())->toBe([])
        ->and(httpsRow('a.test')->verified_at)->not->toBeNull();
});

it('runs the daily re-check as a command and audits each change', function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    liveDomain(1, 'shop.example', $this->dns);
    $this->dns->addresses['shop.example'] = [];

    $this->artisan('domains:recheck')->expectsOutputToContain('failing: shop.example')->assertSuccessful();

    expect(DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->pluck('action')->all())->toBe(['tenancy.domain.failing']);
});
