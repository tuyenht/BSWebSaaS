<?php

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Tracking\Leads\LeadConversion;
use App\Modules\Storefront\Tracking\Leads\LeadConversionNotSent;
use App\Modules\Storefront\Tracking\Leads\LeadConversions;
use App\Modules\Storefront\Tracking\Leads\SendLeadConversion;
use App\Modules\Storefront\Tracking\Leads\SendLeadWebhook;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\Webhook\HostResolver;
use App\Modules\Storefront\Tracking\Webhook\WebhookSender;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * «Gửi khách liên hệ sang phần mềm khác»: each lead a visitor really sent is POSTed, signed, from a
 * worker to the website's own webhook address — read encrypted inside the website, never carried by
 * the job, resolved once and pinned to that public address on port 443, tried again only on a
 * timeout-like answer, delivered at least once (X-Event-Id lets the receiver drop a duplicate), and
 * only while the website's server switch and plan allow sending.
 */

const LWH_URL = 'https://hooks.example.com/hooks/catch/123/abc/?secret=receiver-own-secret-lwh';
const LWH_URL_B = 'https://crm.example.org/in/site-b-path';
const LWH_KEY = 'c0ffee00c0ffee00c0ffee00c0ffee00c0ffee00c0ffee00c0ffee00c0ffee00';
const LWH_IP = '93.184.216.34';

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    Cache::flush();
    config(['services.turnstile.secret_key' => '']);
    Http::preventStrayRequests();
    lwhResolve(['hooks.example.com' => [LWH_IP], 'crm.example.org' => ['198.51.200.7']]);

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => Form::query()->create([
            'key' => 'contact', 'name' => ['vi' => 'Liên hệ', 'en' => 'Contact'], 'notify_emails' => [], 'status' => 'active',
        ]));
    }
});

/** The resolver the sender asks: $answers per host; every lookup is counted in lwhLookups(). */
function lwhResolve(array $answers): void
{
    $resolver = new class($answers) implements HostResolver
    {
        public int $lookups = 0;

        public function __construct(public array $answers) {}

        public function resolve(string $host): array
        {
            $this->lookups++;

            return $this->answers[$host] ?? [];
        }
    };
    app()->instance(HostResolver::class, $resolver);
}

function lwhLookups(): int
{
    return app(HostResolver::class)->lookups;
}

/** Stores $siteId's webhook as the screen would (the address and key encrypted together), with the server switch and plan. */
function lwhHook(int $siteId = 1, string $url = LWH_URL, bool $enabled = true, bool $serverSide = true, bool $plan = true, string $key = LWH_KEY): void
{
    app(Tenancy::class)->enter($siteId, function () use ($url, $enabled, $serverSide, $plan, $key): void {
        SiteIntegration::query()->updateOrCreate(['provider' => 'webhook'], [
            'enabled' => $enabled, 'public_id' => null,
            'secret_enc' => app(SecretBox::class)->encrypt(json_encode(['url' => $url, 'key' => $key])),
            'secret_last4' => substr($key, -4),
        ]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => $serverSide, 'consent_off_at' => null]]);
        SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.server_side'], ['value' => $plan]);
    });
}

/** Posts the contact form of $host as a visitor's browser would (no consent cookie unless given). */
function lwhPost(string $host = 'a.test', array $headers = [], array $extra = []): void
{
    test()->withHeaders(['User-Agent' => 'PestWebhook', ...$headers])->post("http://{$host}/forms/contact", [
        'name' => 'Khách Webhook',
        'email' => 'khach.webhook@example.test',
        'phone' => '0912 345 678',
        'message' => 'Cần báo giá đồ gá',
        ...$extra,
    ])->assertRedirect();
}

/** @return list<SendLeadWebhook> the webhook jobs pushed so far, as a worker receives them */
function lwhQueued(): array
{
    return Queue::pushed(SendLeadWebhook::class)->map(fn (SendLeadWebhook $job) => unserialize(serialize($job)))->values()->all();
}

/** Runs $job as a worker would (a fresh scope). */
function lwhRun(SendLeadWebhook $job): void
{
    app()->forgetScopedInstances();
    app()->call([$job, 'handle']);
}

function lwhLead(int $siteId = 1): FormSubmission
{
    return app(Tenancy::class)->enter($siteId, fn () => Form::query()->where('key', 'contact')->firstOrFail()->submissions()->create([
        'data' => ['name' => 'Khách '.$siteId], 'name' => 'Khách '.$siteId, 'email' => "khach{$siteId}@example.test",
        'status' => 'new', 'is_spam' => false,
    ]));
}

/** @return list<string> every log line written while $run runs, with its context */
function lwhLogs(Closure $run): array
{
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message.json_encode($log->context);
    });
    $run();

    return $logged;
}

function lwhRequest(): Request
{
    $request = Request::create('http://a.test/forms/contact', 'POST');
    $request->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, false, 'a.test'));
    app()->instance('request', $request);

    return $request;
}

// ── What is sent, and how ────────────────────────────────────────────────────────────────────────

it('posts the lead signed, with its event id, pinned to the one address it resolved', function (): void {
    Queue::fake();
    lwhHook();
    $sent = [];
    Http::fake(function (HttpRequest $request, array $options) use (&$sent) {
        $sent[] = [$request, $options];

        return Http::response(['status' => 'success'], 200);
    });

    lwhPost();
    $jobs = lwhQueued();
    expect($jobs)->toHaveCount(1);
    lwhRun($jobs[0]);

    $lead = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->firstOrFail());
    expect($sent)->toHaveCount(1);
    [$request, $options] = $sent[0];
    $body = $request->body();
    preg_match('/\At=(\d+),v1=([0-9a-f]{64})\z/', $request->header('X-Signature')[0], $sig);

    expect($request->method())->toBe('POST')
        ->and($request->url())->toBe(LWH_URL)
        ->and($request->header('Content-Type')[0])->toBe('application/json')
        ->and($sig)->toHaveCount(3)
        ->and(abs((int) $sig[1] - time()))->toBeLessThan(60)
        ->and(hash_equals(hash_hmac('sha256', $sig[1].'.'.$body, LWH_KEY), $sig[2]))->toBeTrue()
        ->and($request->header('X-Event-Id')[0])->toBe(LeadConversions::eventId($lead->ulid))
        ->and(json_decode($body, true))->toMatchArray([
            'event' => 'lead.created', 'test' => false, 'lead_id' => $lead->ulid, 'form' => 'Liên hệ', 'site' => 'a.test',
        ])
        ->and(json_decode($body, true)['fields'])->toMatchArray(['name' => 'Khách Webhook', 'email' => 'khach.webhook@example.test', 'message' => 'Cần báo giá đồ gá'])
        ->and(json_decode($body, true)['created_at'])->toMatch('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/')
        ->and(array_keys(json_decode($body, true)))->toBe(['event', 'test', 'lead_id', 'form', 'fields', 'created_at', 'site'])
        ->and($body)->not->toContain('127.0.0.1')->not->toContain('PestWebhook');

    // the connection is pinned to the address the one lookup gave, no redirect is followed, short timeouts
    expect(lwhLookups())->toBe(1)
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:'.LWH_IP])
        ->and($options['allow_redirects'])->toBeFalse()
        ->and($options['timeout'])->toBe(WebhookSender::TIMEOUT)
        ->and($options['connect_timeout'])->toBe(WebhookSender::CONNECT_TIMEOUT)
        ->and($options['decode_content'])->toBeFalse()
        ->and($options['curl'][CURLOPT_PREREQFUNCTION](null, LWH_IP))->toBe(CURL_PREREQFUNC_OK)
        ->and($options['curl'][CURLOPT_PREREQFUNCTION](null, '10.0.0.7'))->toBe(CURL_PREREQFUNC_ABORT)
        ->and($options['curl'][CURLOPT_PREREQFUNCTION](null, '127.0.0.1'))->toBe(CURL_PREREQFUNC_ABORT);
});

it('pins an IPv6 answer in brackets, on https’s port written out or not', function (string $url): void {
    lwhResolve(['hooks.example.com' => ['2606:4700:4700::1111']]);
    $options = null;
    Http::fake(function (HttpRequest $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response('', 204);
    });

    $delivery = app(WebhookSender::class)->send($url, LWH_KEY, '{}', 'evt');

    expect($delivery->status)->toBe(204)
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:[2606:4700:4700::1111]'])
        ->and($options['curl'][CURLOPT_PREREQFUNCTION](null, '2606:4700:4700:0:0:0:0:1111'))->toBe(CURL_PREREQFUNC_OK);
})->with(['https://hooks.example.com/in', 'https://hooks.example.com:443/in']);

it('reads no answer body past its cap, and keeps the status it saw before stopping', function (): void {
    $cut = null;
    // what Guzzle does with on_headers: calls it once the status line and headers came; a throw there ends the transfer
    Http::fake(function (HttpRequest $request, array $options) use (&$cut) {
        $options['on_headers'](new Psr7Response(200, ['Content-Length' => '120']));
        try {
            $options['on_headers'](new Psr7Response(503, ['Content-Length' => '104857600']));
        } catch (RuntimeException $e) {
            $cut = $e;

            throw new ConnectionException('the transfer ended at the answer’s headers', previous: $e);
        }

        return Http::response('', 200);
    });

    $delivery = app(WebhookSender::class)->send(LWH_URL, LWH_KEY, '{}', 'evt');

    expect($cut)->toBeInstanceOf(RuntimeException::class)
        ->and($delivery->status)->toBe(503)
        ->and($delivery->outcome->value)->toBe('failed');
});

it('sends nothing when the host resolves to any address it may not reach', function (array $answers): void {
    lwhHook();
    lwhResolve(['hooks.example.com' => $answers]);
    Http::fake();
    $job = new SendLeadWebhook(1, lwhLead()->ulid, 'a.test', 'vi');

    $logs = lwhLogs(fn () => lwhRun($job)); // final: no exception, so no retry

    Http::assertNothingSent();
    expect(implode("\n", $logs))->toContain('hooks.example.com')->toContain('blocked');
})->with([
    'loopback' => [['127.0.0.1']],
    'cloud metadata' => [['169.254.169.254']],
    'private 10/8' => [['10.0.0.5']],
    'private 192.168/16' => [['192.168.1.20']],
    'shared address space' => [['100.64.1.1']],
    'this network' => [['0.0.0.0']],
    'IPv6 loopback' => [['::1']],
    'IPv6 unique local' => [['fd00::1']],
    'IPv6 link-local' => [['fe80::1']],
    'IPv4-mapped IPv6' => [['::ffff:127.0.0.1']],
    'multicast' => [['239.1.1.1']],
    'a public address next to a private one' => [[LWH_IP, '10.0.0.1']],
]);

it('refuses a stored address that no longer meets the rules, without looking it up', function (string $url): void {
    Http::fake();

    $delivery = app(WebhookSender::class)->send($url, LWH_KEY, '{}', 'evt');

    expect($delivery->outcome->value)->toBe('blocked')->and(lwhLookups())->toBe(0);
    Http::assertNothingSent();
})->with([
    'http://hooks.example.com/x', 'https://127.0.0.1/x', 'https://user:pw@hooks.example.com/', 'https://localhost/x',
    'another port' => 'https://hooks.example.com:8443/in',
    'a dot at the end of the host' => 'https://hooks.example.com./in',
]);

// ── Retries, the sending lock and the answered mark ──────────────────────────────────────────────

it('tries again on a timeout-like answer, leaving no mark and freeing its lock', function (Closure $answer): void {
    lwhHook();
    Http::fake(['hooks.example.com/*' => $answer]);
    $lead = lwhLead();
    $job = new SendLeadWebhook(1, $lead->ulid, 'a.test', 'vi');

    expect(fn () => lwhRun($job))->toThrow(LeadConversionNotSent::class);

    $key = SendLeadConversion::dedupeKey(1, 'webhook', LeadConversions::eventId($lead->ulid));
    expect(Cache::has($key))->toBeFalse()
        ->and(Cache::lock(SendLeadWebhook::lockKey($key), 1)->get())->toBeTrue()
        ->and($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60])
        ->and($job->queue)->toBe('tracking');
})->with([
    '500' => [fn () => Http::response('down', 500)],
    '503' => [fn () => Http::response('', 503)],
    '429' => [fn () => Http::response('', 429)],
    '408' => [fn () => Http::response('', 408)],
    'a timeout' => [fn () => throw new ConnectionException('cURL error 28: timed out for '.LWH_URL)],
]);

it('tries again when the host has no address yet', function (): void {
    lwhHook();
    lwhResolve([]);
    Http::fake();

    expect(fn () => lwhRun(new SendLeadWebhook(1, lwhLead()->ulid, 'a.test', 'vi')))->toThrow(LeadConversionNotSent::class);
    Http::assertNothingSent();
});

it('does not try again when the receiver refuses, and skips a later job for an answered lead', function (int $status): void {
    lwhHook();
    Http::fake(['hooks.example.com/*' => Http::response('', $status)]);
    $job = new SendLeadWebhook(1, lwhLead()->ulid, 'a.test', 'vi');

    lwhRun($job);
    lwhRun(unserialize(serialize($job)));

    Http::assertSentCount(1);
})->with([200, 301, 400, 401, 404, 410]);

it('marks the lead as sent only once the receiver has answered, holding a lock while it sends', function (): void {
    lwhHook();
    $lead = lwhLead();
    $mark = SendLeadConversion::dedupeKey(1, 'webhook', LeadConversions::eventId($lead->ulid));
    $during = null;
    Http::fake(function () use ($mark, &$during) {
        $during = ['marked' => Cache::has($mark), 'lock free' => Cache::lock(SendLeadWebhook::lockKey($mark), 1)->get()];

        return Http::response('', 200);
    });

    lwhRun(new SendLeadWebhook(1, $lead->ulid, 'a.test', 'vi'));

    expect($during)->toBe(['marked' => false, 'lock free' => false])
        ->and(Cache::has($mark))->toBeTrue()
        ->and(Cache::lock(SendLeadWebhook::lockKey($mark), 1)->get())->toBeTrue();
});

it('sends again after a worker stopped in the middle of a send, once its lock has run out', function (): void {
    lwhHook();
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    $lead = lwhLead();
    $job = new SendLeadWebhook(1, $lead->ulid, 'a.test', 'vi');
    $mark = SendLeadConversion::dedupeKey(1, 'webhook', LeadConversions::eventId($lead->ulid));
    // what a worker killed mid-send leaves behind: its lock, and no mark
    expect(Cache::lock(SendLeadWebhook::lockKey($mark), $job->timeout)->get())->toBeTrue();

    // while that lock lasts, a second job does not send beside it
    lwhRun(unserialize(serialize($job)));
    Http::assertNothingSent();

    // the queue hands the job out again only after retry_after, past the lock's end: it sends
    $this->travel($job->timeout + 1)->seconds();
    lwhRun(unserialize(serialize($job)));
    Http::assertSentCount(1);
    expect(Cache::has($mark))->toBeTrue();

    // and any later job for the lead stops at the mark
    lwhRun(unserialize(serialize($job)));
    Http::assertSentCount(1);
});

it('comes back later, not done, while another worker is sending the same lead', function (): void {
    lwhHook();
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    $lead = lwhLead();
    $mark = SendLeadConversion::dedupeKey(1, 'webhook', LeadConversions::eventId($lead->ulid));
    expect(Cache::lock(SendLeadWebhook::lockKey($mark), 30)->get())->toBeTrue();
    $job = (new SendLeadWebhook(1, $lead->ulid, 'a.test', 'vi'))->withFakeQueueInteractions();

    lwhRun($job);

    $job->assertReleased($job->timeout);
    Http::assertNothingSent();
    expect(Cache::has($mark))->toBeFalse();
});

it('gives the tracking queue its own small supervisor, whose timeout covers a try and ends before the queue hands the job out again', function (): void {
    $supervisor = config('horizon.defaults.supervisor-tracking');
    $webhook = new SendLeadWebhook(1, 'u', 'a.test', 'vi');
    $conversion = new SendLeadConversion(new LeadConversion(1, 'e', 1, 'http://a.test/', null, true, false));

    expect($supervisor['queue'])->toBe(['tracking'])
        ->and(config('horizon.defaults.supervisor-1.queue'))->not->toContain('tracking')
        ->and(config('horizon.environments.production.supervisor-tracking.maxProcesses'))->toBe(2)
        ->and(config('horizon.environments.local.supervisor-tracking.maxProcesses'))->toBe(1)
        ->and($webhook->queue)->toBe('tracking')->and($conversion->queue)->toBe('tracking')
        ->and($webhook->timeout)->toBeLessThan($supervisor['timeout'])
        ->and($conversion->timeout)->toBeLessThan($supervisor['timeout'])
        ->and($supervisor['timeout'])->toBeLessThan(config('queue.connections.redis.retry_after'))
        // one try: the lookup's bound (about 20 s) and the POST
        ->and(20 + WebhookSender::TIMEOUT)->toBeLessThanOrEqual($webhook->timeout);
});

it('sends what failed on its next try', function (): void {
    lwhHook();
    Http::fakeSequence('hooks.example.com/*')->push('', 503)->push('', 200);
    $job = new SendLeadWebhook(1, lwhLead()->ulid, 'a.test', 'vi');

    expect(fn () => lwhRun($job))->toThrow(LeadConversionNotSent::class);
    lwhRun(unserialize(serialize($job)));
    lwhRun(unserialize(serialize($job)));

    Http::assertSentCount(2);
});

// ── When ─────────────────────────────────────────────────────────────────────────────────────────

it('sends only while the webhook is on and the website’s server switch and plan allow it, and the plan has tracking tools', function (Closure $change): void {
    lwhHook();
    app(Tenancy::class)->enter(1, $change);
    Http::fake();

    lwhRun(new SendLeadWebhook(1, lwhLead()->ulid, 'a.test', 'vi'));

    Http::assertNothingSent();
    expect(lwhLookups())->toBe(0);
})->with([
    'switched off' => [fn () => SiteIntegration::query()->where('provider', 'webhook')->update(['enabled' => false])],
    'the server switch off' => [fn () => SiteSetting::query()->where('group_name', 'tracking')->update(['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]])],
    'the plan without server-side sending' => [fn () => SiteFeature::query()->where('feature_key', 'tracking.server_side')->update(['value' => false])],
    'no tracking setting' => [fn () => SiteSetting::query()->where('group_name', 'tracking')->delete()],
    'a value the key no longer opens' => [fn () => SiteIntegration::query()->where('provider', 'webhook')->update(['secret_enc' => 'not-a-ciphertext'])],
    'an address edited by hand into a private one' => [fn () => SiteIntegration::query()->where('provider', 'webhook')->update(['secret_enc' => app(SecretBox::class)->encrypt(json_encode(['url' => 'https://localhost/x', 'key' => LWH_KEY]))])],
    'no webhook' => [fn () => SiteIntegration::query()->where('provider', 'webhook')->delete()],
    'the plan without tracking tools (the free trial)' => [fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.integrations'], ['value' => false])],
]);

it('hands the lead over whatever the visitor’s ads consent or do-not-track says', function (array $headers): void {
    Queue::fake();
    lwhHook();

    lwhPost(headers: $headers);

    Queue::assertPushed(SendLeadWebhook::class, 1);
    Queue::assertNotPushed(SendLeadConversion::class);
})->with([
    'no consent cookie' => [[]],
    'GPC' => [['Sec-GPC' => '1']],
    'DNT' => [['DNT' => '1']],
]);

it('queues nothing for a spam lead or a preview', function (): void {
    Queue::fake();
    lwhHook();

    lwhPost(extra: ['company_website' => 'http://bot.example']);
    Queue::assertNotPushed(SendLeadWebhook::class);

    $request = lwhRequest();
    PreviewMode::enable($request);
    app(Tenancy::class)->enter(1, fn () => app(LeadConversions::class)->capture($request, lwhLead()));
    Queue::assertNotPushed(SendLeadWebhook::class);
});

it('queues nothing for a lead kept past the website\'s hourly ceiling', function (): void {
    Queue::fake();
    lwhHook();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 1]);

    lwhPost();
    lwhPost(); // past the ceiling: kept, flagged, quiet

    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->orderBy('id')->pluck('is_spam')->all()))->toBe([false, true]);
    Queue::assertPushed(SendLeadWebhook::class, 1);
});

it('runs no query of its own while it queues the lead, and pushes it only once the lead is committed', function (): void {
    Queue::fake();
    lwhHook();
    $lead = lwhLead();
    $request = lwhRequest();

    DB::transaction(function () use ($request, $lead, &$queries): void {
        $queries = app(Tenancy::class)->enter(1, function () use ($request, $lead): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            app(LeadConversions::class)->capture($request, $lead);

            return $queries;
        });
        Queue::assertNotPushed(SendLeadWebhook::class);
    });

    expect($queries)->toBe(0);
    Queue::assertPushed(SendLeadWebhook::class, fn (SendLeadWebhook $job): bool => $job->siteId === 1 && $job->leadUlid === $lead->ulid && $job->host === 'a.test');
});

// ── Secrets and websites ─────────────────────────────────────────────────────────────────────────

it('queues neither the address, its key nor what the visitor typed', function (): void {
    Queue::fake();
    lwhHook();

    lwhPost();

    $payload = serialize(lwhQueued()[0]);
    foreach ([LWH_URL, 'hooks.example.com', 'receiver-own-secret', LWH_KEY, 'Khách Webhook', 'khach.webhook', '0912 345 678', 'báo giá'] as $secret) {
        expect($payload)->not->toContain($secret);
    }
});

it('logs the receiver’s host, never its path, query, key or the lead', function (): void {
    lwhHook();
    Http::fake(['hooks.example.com/*' => fn () => throw new ConnectionException('cURL error 28: timed out for '.LWH_URL)]);
    $job = new SendLeadWebhook(1, lwhLead()->ulid, 'a.test', 'vi');

    $logs = implode("\n", lwhLogs(function () use ($job): void {
        try {
            lwhRun($job);
        } catch (LeadConversionNotSent $e) {
            expect($e->getMessage())->not->toContain('hooks.example.com');
        }
    }));

    expect($logs)->toContain('hooks.example.com')->toContain('ConnectionException')
        ->not->toContain('/hooks/catch')->not->toContain('receiver-own-secret')->not->toContain(LWH_KEY)->not->toContain('Khách');
});

it('sends a website’s lead only to that website’s address, and never another website’s lead', function (): void {
    lwhHook(1);
    lwhHook(2, LWH_URL_B, key: str_repeat('9', 64));
    Http::fake(fn () => Http::response('', 200));
    $leadA = lwhLead(1);
    $leadB = lwhLead(2);

    // site 1's job naming site 2's lead finds nothing inside site 1
    lwhRun(new SendLeadWebhook(1, $leadB->ulid, 'a.test', 'vi'));
    Http::assertNothingSent();

    lwhRun(new SendLeadWebhook(2, $leadB->ulid, 'b.test', 'vi'));
    lwhRun(new SendLeadWebhook(1, $leadA->ulid, 'a.test', 'vi'));

    $sent = collect(Http::recorded())->map(fn (array $pair): array => [$pair[0]->url(), json_decode($pair[0]->body(), true)['lead_id'], json_decode($pair[0]->body(), true)['fields']['name']])->all();
    expect($sent)->toBe([
        [LWH_URL_B, $leadB->ulid, 'Khách 2'],
        [LWH_URL, $leadA->ulid, 'Khách 1'],
    ]);
    // each website's lead is signed with that website's own key
    Http::assertSent(function (HttpRequest $request): bool {
        preg_match('/\At=(\d+),v1=([0-9a-f]{64})\z/', $request->header('X-Signature')[0], $sig);

        return $request->url() === LWH_URL_B && hash_equals(hash_hmac('sha256', $sig[1].'.'.$request->body(), str_repeat('9', 64)), $sig[2]);
    });
});

it('signs a lead with the key read as it is sent: a renewed key signs new leads and those already waiting', function (): void {
    lwhHook();
    Http::fake(['*' => Http::response('', 200)]);
    Queue::fake([SendLeadWebhook::class]);
    lwhPost();
    [$waiting] = lwhQueued();

    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful(); // the permissions themselves: no other test file leaves them here
    $manager = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($manager, 'site-admin', ['settings.manage']));
    $this->actingAs($manager->fresh());
    $end = app(Tenancy::class)->enter(1, fn () => app(SiteIntegrations::class)->renewWebhookKey());
    $key = app(Tenancy::class)->enter(1, fn () => app(SiteIntegrations::class)->webhook()['key']);
    expect($key)->not->toBe(LWH_KEY)->and(substr($key, -4))->toBe($end);

    lwhRun($waiting);
    lwhRun(new SendLeadWebhook(1, (string) lwhLead()->ulid, 'a.test', 'vi'));

    $signed = fn (string $with): Closure => function ($request) use ($with): bool {
        preg_match('/\At=(\d+),v1=([0-9a-f]{64})\z/', $request->header('X-Signature')[0], $sig);

        return hash_equals(hash_hmac('sha256', $sig[1].'.'.$request->body(), $with), $sig[2]);
    };
    Http::assertSentCount(2);
    expect(Http::recorded($signed($key)))->toHaveCount(2)
        ->and(Http::recorded($signed(LWH_KEY)))->toHaveCount(0);
});
