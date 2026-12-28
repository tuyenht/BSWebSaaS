<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Tracking\Consent\ConsentCookie;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\Leads\LeadAttributions;
use App\Modules\Storefront\Tracking\Leads\LeadConversion;
use App\Modules\Storefront\Tracking\Leads\LeadConversionNotSent;
use App\Modules\Storefront\Tracking\Leads\LeadConversions;
use App\Modules\Storefront\Tracking\Leads\LeadDestinations;
use App\Modules\Storefront\Tracking\Leads\LeadHashes;
use App\Modules\Storefront\Tracking\Leads\SendLeadConversion;
use App\Modules\Storefront\Tracking\Leads\SendLeadWebhook;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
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
 * A lead a visitor really sent from a website's form goes, as one «lead» conversion, to each of the
 * website's switched-on tools that can take one from the server (Google Analytics 4 Measurement
 * Protocol, Meta Conversions API, TikTok Events API), through the queue, as far as the visitor's
 * consent (read from the form's request) allows; hashed before it is queued, the token read in the
 * job inside the website, each tool once per lead.
 */

const LCV_GA4 = 'G-ABC123XYZ';
const LCV_META = '123456789012345';
const LCV_TIKTOK = 'CABCDEFGHIJK12345';
const LCV_TOKENS = ['ga4' => 'ga4-api-secret-0001', 'meta' => 'EAAG-meta-access-token-0001', 'tiktok' => 'tiktok-access-token-0001'];
const LCV_GA = '_ga=GA1.1.1234567890.1700000000; _ga_ABC123XYZ=GS2.1.s1765270000$o3$g1$t1765270100$j0$l0$h0';
const LCV_ADS = '_fbp=fb.1.1765270000123.987654321; _fbc=fb.1.1765270000123.IwAR2F4-dbP0l7Mn1Iaw_QQ; _ttp=2Kq1Z6abcDEF-ghi_jkl';
const LCV_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) PestLead';

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test); their settings, tools and features go with them
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    config(['services.turnstile.secret_key' => '']);
    Http::preventStrayRequests();

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => Form::query()->create([
            'key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'notify_emails' => [], 'status' => 'active',
        ]));
    }
});

/** Switches all three tools on for $siteId with their ids and tokens, server copy allowed by the setting and the plan. */
function lcvTools(int $siteId = 1, array $tokens = LCV_TOKENS, string $mode = 'mode', bool $serverSide = true, bool $plan = true): void
{
    app(Tenancy::class)->enter($siteId, function () use ($tokens, $mode, $serverSide, $plan): void {
        foreach (['ga4' => LCV_GA4, 'meta' => LCV_META, 'tiktok' => LCV_TIKTOK] as $provider => $id) {
            $token = $tokens[$provider] ?? null;
            SiteIntegration::query()->updateOrCreate(['provider' => $provider], [
                'enabled' => true, 'public_id' => $id,
                'secret_enc' => $token === null ? null : app(SecretBox::class)->encrypt($token),
                'secret_last4' => $token === null ? null : substr($token, -4),
            ]);
        }
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => $mode, 'server_side' => $serverSide, 'consent_off_at' => null]]);
        SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.server_side'], ['value' => $plan]);
    });
}

function lcvFakeTools(int $metaStatus = 200): void
{
    Http::fake([
        'https://www.google-analytics.com/*' => Http::response('', 204),
        'https://graph.facebook.com/*' => Http::response($metaStatus === 200 ? ['events_received' => 1] : ['error' => ['code' => 190, 'message' => 'bad token']], $metaStatus),
        'https://business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK']),
    ]);
}

/**
 * $cookies with `{now}` replaced by the version of the notice the pages of $siteId show now in
 * Vietnamese (with the tools switched on so far), as the consent script writes it beside a choice.
 */
function lcvNow(string $cookies, int $siteId = 1): string
{
    if (! str_contains($cookies, '{now}')) {
        return $cookies;
    }
    $now = fn (): string => app(ConsentNotices::class)->shown('vi', app(ConsentNotices::class)->tools())['version'];
    // inside the website already (a request built within enter()): leaving a nested enter() would end it
    $version = app(CurrentSite::class)->hasId() ? $now() : app(Tenancy::class)->enter($siteId, $now);

    return str_replace('{now}', $version, $cookies);
}

/**
 * Posts the contact form of $host (over HTTPS when $secure) with the cookies and headers given, as a
 * visitor's browser would; $server sets the request's server variables (the peer's address).
 */
function lcvPost(string $cookies = '', array $headers = [], string $host = 'a.test', array $extra = [], bool $secure = false, array $server = []): void
{
    $scheme = $secure ? 'https' : 'http';
    test()->withServerVariables($server)->withHeaders(array_filter([
        'Cookie' => lcvNow($cookies, $host === 'b.test' ? 2 : 1),
        'User-Agent' => LCV_UA,
        'Referer' => "{$scheme}://{$host}/lien-he?email=khach%40example.test#form",
        ...$headers,
    ], fn (string $value): bool => $value !== ''))->post("{$scheme}://{$host}/forms/contact", [
        'name' => 'Khách Lead Riêng',
        'email' => '  Khach.Rieng@Example.TEST ',
        'phone' => '0912 345 678',
        'message' => 'Tin nhắn bí mật về đồ gá',
        ...$extra,
    ])->assertRedirect();
}

/** The lead jobs pushed so far, each as the worker receives it (through serialize, as the queue stores it). */
function lcvQueued(): array
{
    return Queue::pushed(SendLeadConversion::class)->map(fn (SendLeadConversion $job) => unserialize(serialize($job)))->values()->all();
}

/** Runs every queued lead job as a worker would (a fresh scope per job); returns the tools that received a request. */
function lcvRun(): array
{
    foreach (lcvQueued() as $job) {
        app()->forgetScopedInstances();
        app()->call([$job, 'handle']);
    }

    return lcvHit();
}

/** @return list<string> the tools that received a request, sorted */
function lcvHit(): array
{
    $hit = collect(Http::recorded())->map(fn (array $pair): string => match (parse_url($pair[0]->url(), PHP_URL_HOST)) {
        'www.google-analytics.com' => 'ga4',
        'graph.facebook.com' => 'meta',
        'business-api.tiktok.com' => 'tiktok',
        default => 'other',
    })->sort()->values()->all();

    return $hit;
}

function lcvRequest(string $cookies, array $server = []): Request
{
    $request = Request::create('http://a.test/forms/contact', 'POST', server: ['HTTP_COOKIE' => lcvNow($cookies), 'HTTP_USER_AGENT' => LCV_UA, ...$server]);
    $request->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, false, 'a.test'));
    app()->instance('request', $request);
    // the language of the form's page, as StoreLeadRequest sets it
    app()->setLocale('vi');

    return $request;
}

/** A customer's own domain of site 1 (not a platform subdomain), verified, its HTTPS not on yet. */
function lcvCustomerDomain(string $host = 'khach.test'): string
{
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $host;
}

function lcvLead(int $siteId = 1, bool $spam = false): FormSubmission
{
    return app(Tenancy::class)->enter($siteId, fn () => Form::query()->where('key', 'contact')->firstOrFail()->submissions()->create([
        'data' => ['name' => 'Khách'], 'name' => 'Khách', 'email' => 'khach@example.test', 'phone' => '0912345678',
        'status' => $spam ? 'spam' : 'new', 'is_spam' => $spam,
    ]));
}

// ── Consent, from the form's request ────────────────────────────────────────────────────────────

it('sends to each tool only what the visitor consented to', function (string $cookies, array $headers, string $mode, array $expected): void {
    Queue::fake();
    lcvTools(mode: $mode);
    lcvFakeTools();

    // over HTTPS, the only way a browser sends a `__Host-` cookie
    lcvPost($cookies, $headers, secure: true);

    expect(lcvRun())->toBe($expected);
})->with([
    'GPC refuses all, whatever the cookie says' => ['__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, ['Sec-GPC' => '1'], 'mode', []],
    'DNT refuses all, whatever the cookie says' => ['__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, ['DNT' => '1'], 'mode', []],
    'no consent cookie: nothing' => [LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'analytics only: Google Analytics alone' => ['__Host-bs_consent=v2.100.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', ['ga4']],
    'ads only: Meta and TikTok, no Analytics' => ['__Host-bs_consent=v2.010.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', ['meta', 'tiktok']],
    'everything granted: all three' => ['__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', ['ga4', 'meta', 'tiktok']],
    'mode off grants analytics only' => [LCV_GA.'; '.LCV_ADS, [], 'off', ['ga4']],
    'mode off still needs the cookie for ads' => ['__Host-bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'off', ['ga4']],
    'analytics granted but no _ga cookie: nothing' => ['__Host-bs_consent=v2.100.vi:{now}; '.LCV_ADS, [], 'mode', []],
    'a cookie of another shape grants nothing' => ['__Host-bs_consent=v1.11; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'the old shape, naming no notice, grants nothing' => ['__Host-bs_consent=v1.111; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'an upper-case cookie grants nothing' => ['__Host-bs_consent=V2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'an answer to older words of this language grants nothing' => ['__Host-bs_consent=v2.111.vi:default-000000000000; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'an answer in another language only grants nothing on this one' => ['__Host-bs_consent=v2.111.en:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'an answer in this language among others counts' => ['__Host-bs_consent=v2.111.en:e1~vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', ['ga4', 'meta', 'tiktok']],
    // only this host's `__Host-` cookie counts: another website under a shared parent domain can write
    // a plain `bs_consent`, or a name that merely looks alike, for every host under it
    'a plain bs_consent, as a sibling host plants it, grants nothing' => ['bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'a planted plain cookie sent first never outranks the refusal' => ['bs_consent=v2.111.vi:{now}; __Host-bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'beside a plain one, this host’s own grant still counts' => ['bs_consent=v2.000.vi:{now}; __Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', ['ga4', 'meta', 'tiktok']],
    'a look-alike name grants nothing' => ['__host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
    'two of the name (only a planted one can be the second) grant nothing' => ['__Host-bs_consent=v2.111.vi:{now}; __Host-bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, [], 'mode', []],
]);

// Over plain HTTP on a customer's own domain (before its HTTPS is on) the browser drops a `__Host-`
// cookie, so the script keeps the choice in a plain `bs_consent` for the host alone; it is read only
// there, and only when it is the one consent cookie that came: a browser sends no `__Host-` cookie over
// HTTP, so one there can only be planted.
it('reads the plain bs_consent only on a form posted over plain HTTP to a customer’s own domain', function (string $cookies, bool $secure, array $expected): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();

    lcvPost($cookies, host: lcvCustomerDomain(), secure: $secure);

    expect(lcvRun())->toBe($expected);
})->with([
    'over HTTP the plain name counts' => ['bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, ['ga4', 'meta', 'tiktok']],
    'over HTTP the plain name’s refusal counts too' => ['bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, []],
    'over HTTPS the plain name grants nothing' => ['bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, true, []],
    'over HTTPS the `__Host-` name counts' => ['__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, true, ['ga4', 'meta', 'tiktok']],
    'over HTTP a planted `__Host-` grant beside the plain refusal grants nothing' => ['__Host-bs_consent=v2.111.vi:{now}; bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, []],
    'over HTTP a planted `__Host-` copy beside the plain grant makes no choice' => ['__Host-bs_consent=v2.000.vi:{now}; bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, []],
    'over HTTP a planted `__Host-` grant alone grants nothing' => ['__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, []],
    'over HTTP two plain copies (one written on the parent domain) grant nothing' => ['bs_consent=v2.111.vi:{now}; bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, []],
    'over HTTP two `__Host-` copies grant nothing, whatever the plain one says' => ['__Host-bs_consent=v2.111.vi:{now}; __Host-bs_consent=v2.000.vi:{now}; bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, false, []],
]);

// A platform subdomain sits under a base domain shared with every other website on it, where a sibling
// can write a plain `bs_consent` for all of them: only the `__Host-` name counts there, even on a
// request the app sees as plain HTTP (a proxy in front that does not say it was HTTPS).
it('reads only the `__Host-` name on a platform subdomain, even over plain HTTP', function (string $cookies, array $expected): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();

    lcvPost($cookies);

    expect(lcvRun())->toBe($expected);
})->with([
    'a plain grant alone grants nothing' => ['bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, []],
    'the `__Host-` grant counts' => ['__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, ['ga4', 'meta', 'tiktok']],
    'a plain grant never outranks the `__Host-` refusal' => ['bs_consent=v2.111.vi:{now}; __Host-bs_consent=v2.000.vi:{now}; '.LCV_GA.'; '.LCV_ADS, []],
]);

// The edge proxy talks plain HTTP to the app from a private address and says the visit was HTTPS in
// X-Forwarded-Proto (bootstrap/app.php trusts that header from private ranges and loopback only).
it('takes a form behind the edge proxy as HTTPS, and the same header from anyone else as plain HTTP', function (string $peer, string $cookies, array $expected): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();

    lcvPost($cookies, ['X-Forwarded-Proto' => 'https'], lcvCustomerDomain(), server: ['REMOTE_ADDR' => $peer]);

    expect(lcvRun())->toBe($expected);
})->with([
    'the edge proxy: the plain name grants nothing' => ['172.18.0.5', 'bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, []],
    'the edge proxy: the `__Host-` name counts' => ['10.0.0.5', '__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, ['ga4', 'meta', 'tiktok']],
    'a public peer: the header is not trusted, the plain name counts' => ['203.0.113.9', 'bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, ['ga4', 'meta', 'tiktok']],
    'a public peer: the `__Host-` name grants nothing' => ['203.0.113.9', '__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, []],
]);

it('reads no consent from a Cookie header longer than it reads, whatever is in it', function (): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();
    $max = (new ReflectionClassConstant(LeadConversions::class, 'COOKIE_HEADER_MAX'))->getValue();
    // the visitor's grant first, so a reader that cut the header would still see it
    $cookies = lcvNow('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS).'; pad=';
    $fill = fn (int $length): string => $cookies.str_repeat('x', $length - strlen($cookies));

    lcvPost($fill($max), secure: true);
    expect(lcvRun())->toBe(['ga4', 'meta', 'tiktok']);

    Queue::fake();
    Http::fake();
    lcvFakeTools();
    lcvPost($fill($max + 1), secure: true);
    expect(lcvQueued()[0]->lead->analytics)->toBeFalse()
        ->and(lcvQueued()[0]->lead->ads)->toBeFalse()
        ->and(lcvRun())->toBe([]);
});

it('takes a lead posted from a page in another language with that language’s answer, through the form request', function (): void {
    Queue::fake();
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
    lcvTools();
    lcvFakeTools();
    $en = app(Tenancy::class)->enter(1, fn (): string => app(ConsentNotices::class)->shown('en', app(ConsentNotices::class)->tools())['version']);
    expect($en)->not->toBe(lcvNow('{now}'));

    // the English page's form says so (StoreLeadRequest sets the locale); the cookie answers the English notice only
    lcvPost('__Host-bs_consent=v2.100.en:'.$en.'; '.LCV_GA, extra: ['locale' => 'en']);
    expect(lcvQueued()[0]->lead->analytics)->toBeTrue()
        ->and(lcvRun())->toBe(['ga4']);

    // the same cookie from a Vietnamese page grants nothing
    Queue::fake();
    lcvPost('__Host-bs_consent=v2.100.en:'.$en.'; '.LCV_GA);
    expect(lcvQueued()[0]->lead->analytics)->toBeFalse();
});

it('reads the consent cookie only in the contract’s exact shape', function (): void {
    $two = ConsentCookie::parse('v2.110.vi:2026-12~zh-Hant:default-0123456789ab');
    $one = ConsentCookie::parse('v2.001.en:v.1_a-b');
    expect([$two->analytics, $two->ads, $two->functional])->toBe([true, true, false])
        ->and([$two->answering('vi'), $two->answering('zh-Hant'), $two->answering('en')])->toBe(['2026-12', 'default-0123456789ab', null])
        ->and([$one->analytics, $one->ads, $one->functional, $one->grantsTracking()])->toBe([false, false, true, false])
        ->and($one->answering('en'))->toBe('v.1_a-b')
        // the first answer of a language counts, as the script writes one
        ->and(ConsentCookie::parse('v2.100.vi:a~vi:b')->answering('vi'))->toBe('a')
        ->and(ConsentCookie::parse('v2.100.'.implode('~', array_fill(0, ConsentCookie::ANSWERS, 'vi:a')))->analytics)->toBeTrue();
    foreach ([null, '', 'v1.111', 'v2.111', 'v2.111.', 'v2.111.vi', 'v2.111.vi:', 'v2.111.VI:a', 'v2.111.vi:a~', 'v2.111.vi:a b', 'v2.111.vi:a;b',
        'v2.111.vi:'.str_repeat('a', 65), 'v2.111.vi:a ', ' v2.111.vi:a', 'v2.1111.vi:a', 'v2.112.vi:a', 'v2%2E111.vi:a', "v2.111.vi:a\n",
        'v2.100.'.implode('~', array_fill(0, ConsentCookie::ANSWERS + 1, 'vi:a'))] as $bad) {
        $consent = ConsentCookie::parse($bad);
        expect([$consent->analytics, $consent->ads, $consent->functional, $consent->answering('vi')])->toBe([false, false, false, null], (string) $bad);
    }
});

it('queues nothing when nothing could be sent, and adds to the form post only the check of the notice a grant answers', function (): void {
    Queue::fake();
    Event::fake([LeadReceived::class]); // the visitor's own confirmation mail is not a conversion (LeadAcknowledgementTest)
    lcvTools();
    lcvPost(); // warm the request path once

    $count = function (string $cookies): int {
        Cache::flush(); // the per-address limit, not the queries
        $cookies = lcvNow($cookies);
        app()->forgetScopedInstances();
        $queries = 0;
        // each call counts with its own listener, from its own start
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        lcvPost($cookies);
        DB::flushQueryLog();

        return $queries;
    };
    $none = $count('');
    Queue::assertNotPushed(SendLeadConversion::class);
    // the webhook's handover is queued exactly once per real lead (it decides for itself whether to
    // send): the warm-up's lead and this one's
    Queue::assertPushed(SendLeadWebhook::class, 2);
    // a refusal, or an answer in another language only: read with no query
    $refused = $count('__Host-bs_consent=v2.000.vi:{now}; '.LCV_ADS);
    $elsewhere = $count('__Host-bs_consent=v2.111.en:{now}; '.LCV_ADS);
    Queue::assertNotPushed(SendLeadConversion::class);
    $all = $count('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);

    Queue::assertPushed(SendLeadConversion::class, 1);
    Queue::assertPushed(SendLeadWebhook::class, 5);
    // a grant is checked against the notice shown now: the tools in use and the website's newest notice
    expect([$refused, $elsewhere, $all])->toBe([$none, $none, $none + 2]);
});

it('reads nothing but the notice a grant answers while it reads the request and queues the lead', function (): void {
    Queue::fake();
    $lead = lcvLead();
    $queries = fn (Request $request): int => app(Tenancy::class)->enter(1, function () use ($request, $lead): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        app(LeadConversions::class)->capture($request, $lead);

        return $queries;
    });

    // the tools in use and the website's newest notice, to tell whether the grant answers what pages show now
    expect($queries(lcvRequest('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS)))->toBe(2);
    Queue::assertPushed(SendLeadConversion::class, 1);
    expect($queries(lcvRequest('__Host-bs_consent=v2.000.vi:{now}; '.LCV_GA)))->toBe(0);
    Queue::assertPushed(SendLeadConversion::class, 2);
});

it('sends to an ad platform only with ads consent, whatever ids a lead carries', function (): void {
    $lead = fn (bool $ads) => new LeadConversion(1, 'e', 1, 'http://a.test/', LCV_UA, true, $ads, emailHash: str_repeat('a', 64), phoneHash: str_repeat('b', 64), phoneHashPlus: str_repeat('c', 64), fbp: 'fb.1.1.1', ttp: 'x');

    expect(LeadDestinations::allows('meta', $lead(false), true))->toBeFalse()
        ->and(LeadDestinations::allows('tiktok', $lead(false), true))->toBeFalse()
        ->and(LeadDestinations::allows('meta', $lead(true), true))->toBeTrue()
        ->and(LeadDestinations::allows('tiktok', $lead(true), true))->toBeTrue();
});

// ── Which tools ──────────────────────────────────────────────────────────────────────────────────

it('sends only to a tool that is switched on, with an id it accepts and its token', function (Closure $change, array $expected): void {
    Queue::fake();
    lcvTools();
    app(Tenancy::class)->enter(1, $change);
    lcvFakeTools();

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);

    expect(lcvRun())->toBe($expected);
})->with([
    'Meta switched off' => [fn () => SiteIntegration::query()->where('provider', 'meta')->update(['enabled' => false]), ['ga4', 'tiktok']],
    'TikTok without its token' => [fn () => SiteIntegration::query()->where('provider', 'tiktok')->update(['secret_enc' => null, 'secret_last4' => null]), ['ga4', 'meta']],
    'a token the key no longer opens' => [fn () => SiteIntegration::query()->where('provider', 'meta')->update(['secret_enc' => 'not-a-ciphertext']), ['ga4', 'tiktok']],
    'a hand-edited id the tool would not accept' => [fn () => SiteIntegration::query()->where('provider', 'tiktok')->update(['public_id' => 'ttq.load("x")']), ['ga4', 'meta']],
    'Google Analytics without the website’s server switch' => [fn () => SiteSetting::query()->where('group_name', 'tracking')->update(['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]), ['meta', 'tiktok']],
    'Google Analytics without the plan’s server-side feature' => [fn () => SiteFeature::query()->where('feature_key', 'tracking.server_side')->update(['value' => false]), ['meta', 'tiktok']],
    'no tracking setting: the tools were never saved' => [fn () => SiteSetting::query()->where('group_name', 'tracking')->delete(), []],
    'the plan without tracking tools (the free trial): stored, sent to none' => [fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.integrations'], ['value' => false]), []],
]);

it('takes the server-only tokens from the same list the integrations page uses', function (): void {
    $pageServerOnly = array_keys(array_filter(IntegrationsSettings::TOKEN_NAMES, fn (array $token): bool => $token[1]));

    expect(TrackingProviders::SERVER_SIDE_SECRETS)->toBe($pageServerOnly);
});

// ── Which leads ──────────────────────────────────────────────────────────────────────────────────

it('sends nothing for a spam lead', function (): void {
    Queue::fake();
    lcvTools();

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS, extra: ['company_website' => 'http://bot.example']);

    Queue::assertNothingPushed();
    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->where('is_spam', true)->count()))->toBe(1);
});

it('sends nothing from a preview or from a request on no website host', function (): void {
    $cookies = '__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS;
    $lead = lcvLead();
    $from = fn (Request $request) => app(Tenancy::class)->enter(1, fn () => app(LeadConversions::class)->from($request, $lead));

    expect($from(lcvRequest($cookies)))->toBeInstanceOf(LeadConversion::class);

    $preview = lcvRequest($cookies);
    PreviewMode::enable($preview);
    expect($from($preview))->toBeNull();

    $noHost = lcvRequest($cookies);
    $noHost->attributes->remove(ResolvedHost::class);
    expect($from($noHost))->toBeNull()
        ->and($from(lcvRequest($cookies)))->not->toBeNull()
        ->and(app(Tenancy::class)->enter(1, fn () => app(LeadConversions::class)->from(lcvRequest($cookies), lcvLead(spam: true))))->toBeNull();
});

it('queues the conversion only once the lead’s transaction commits, and never for one rolled back', function (): void {
    Queue::fake();
    $cookies = '__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS;

    DB::transaction(function () use ($cookies): void {
        $lead = lcvLead();
        app(Tenancy::class)->enter(1, fn () => app(LeadConversions::class)->capture(lcvRequest($cookies), $lead));
        Queue::assertNothingPushed();
    });
    Queue::assertPushed(SendLeadConversion::class, 1);

    try {
        DB::transaction(function () use ($cookies): void {
            $lead = lcvLead();
            app(Tenancy::class)->enter(1, fn () => app(LeadConversions::class)->capture(lcvRequest($cookies), $lead));

            throw new RuntimeException('the request failed after the lead was written');
        });
    } catch (RuntimeException) {
    }
    Queue::assertPushed(SendLeadConversion::class, 1);
});

it('keeps the visitor’s lead and confirmation when the queue cannot take the conversion', function (): void {
    $bus = Mockery::mock(Dispatcher::class);
    // the webhook's handover and the conversion: each push fails on its own
    $bus->shouldReceive('dispatch')->twice()->andThrow(new RuntimeException('queue unreachable'));
    app()->bind(LeadConversions::class, fn () => new LeadConversions($bus, app(LeadAttributions::class)));

    test()->withHeaders(['Cookie' => lcvNow('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA), 'User-Agent' => LCV_UA])
        ->post('http://a.test/forms/contact', ['name' => 'Khách', 'email' => 'khach@example.test', 'message' => 'Báo giá'])
        ->assertRedirect()->assertSessionHas('form_success');

    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1);
});

// ── What is queued ───────────────────────────────────────────────────────────────────────────────

it('queues hashes and cookie ids, never what the visitor typed, their address or a token', function (): void {
    Queue::fake();
    lcvTools();

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);

    $jobs = lcvQueued();
    expect($jobs)->toHaveCount(1);
    $payload = serialize($jobs[0]);
    foreach (['Khách Lead Riêng', 'Khach.Rieng', 'khach.rieng@example.test', '0912 345 678', '0912345678', '84912345678', 'Tin nhắn bí mật', '127.0.0.1', 'lien-he?', 'khach%40example', ...array_values(LCV_TOKENS)] as $secret) {
        expect($payload)->not->toContain($secret);
    }
    $lead = $jobs[0]->lead;
    expect($lead->siteId)->toBe(1)
        ->and($lead->emailHash)->toBe(hash('sha256', 'khach.rieng@example.test'))
        ->and($lead->phoneHash)->toBe(hash('sha256', '84912345678'))
        ->and($lead->phoneHashPlus)->toBe(hash('sha256', '+84912345678'))
        ->and($lead->gaClientId)->toBe('1234567890.1700000000')
        ->and($lead->gaSessions)->toBe(['ABC123XYZ' => '1765270000'])
        ->and($lead->fbp)->toBe('fb.1.1765270000123.987654321')
        ->and($lead->ttp)->toBe('2Kq1Z6abcDEF-ghi_jkl')
        ->and($lead->pageUrl)->toBe('http://a.test/lien-he')
        ->and($lead->userAgent)->toBe(LCV_UA)
        ->and($jobs[0]->queue)->toBe('tracking');
});

it('hashes no email or phone and takes no ad cookie without ads consent', function (): void {
    Queue::fake();

    lcvPost('__Host-bs_consent=v2.100.vi:{now}; '.LCV_GA.'; '.LCV_ADS);

    $lead = lcvQueued()[0]->lead;
    expect([$lead->emailHash, $lead->phoneHash, $lead->phoneHashPlus, $lead->fbp, $lead->fbc, $lead->ttp, $lead->userAgent])->toBe([null, null, null, null, null, null, null])
        ->and($lead->analytics)->toBeTrue()->and($lead->ads)->toBeFalse();
});

it('reads the Analytics session among cookies whose names are numbers', function (): void {
    Queue::fake();

    lcvPost('1=x; 2=y; __Host-bs_consent=v2.100.vi:{now}; '.LCV_GA);

    expect(lcvQueued()[0]->lead->gaSessions)->toBe(['ABC123XYZ' => '1765270000']);
});

it('gives the same lead the same event id, and two leads different ones', function (): void {
    $lead = lcvLead();
    $from = fn (FormSubmission $lead) => app(Tenancy::class)->enter(1, fn () => app(LeadConversions::class)->from(lcvRequest('__Host-bs_consent=v2.010.vi:{now}'), $lead))->eventId;

    expect($from($lead))->toBe($from($lead))
        ->and($from($lead))->toMatch('/\A[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/')
        ->and($from(lcvLead()))->not->toBe($from($lead));
});

it('normalises email and phone before hashing them', function (?string $input, ?string $digits): void {
    expect(LeadHashes::phoneDigits($input))->toBe($digits)
        ->and(LeadHashes::phone($input))->toBe($digits === null ? null : hash('sha256', $digits))
        ->and(LeadHashes::phoneWithPlus($input))->toBe($digits === null ? null : hash('sha256', '+'.$digits));
})->with([
    'a Vietnamese mobile' => ['0912 345 678', '84912345678'],
    'with dots and dashes' => ['0912.345-678', '84912345678'],
    'already with +84' => ['+84 912 345 678', '84912345678'],
    '+84 with the national 0' => ['+84 (0)912 345 678', '84912345678'],
    'with 0084' => ['0084912345678', '84912345678'],
    '84 without the plus' => ['84912345678', '84912345678'],
    'a Hà Nội landline' => ['024 3825 1234', '842438251234'],
    'another country' => ['+1 (650) 555-1212', '16505551212'],
    'no country, no national prefix' => ['912345678', null],
    'too short' => ['0123', null],
    'letters only' => ['không có', null],
    'empty' => ['', null],
    'none' => [null, null],
]);

it('hashes a trimmed, lower-case email and nothing that is not one', function (): void {
    expect(LeadHashes::email('  Khach.Rieng@Example.TEST '))->toBe(hash('sha256', 'khach.rieng@example.test'))
        ->and(LeadHashes::email('not an email'))->toBeNull()
        ->and(LeadHashes::email(''))->toBeNull()
        ->and(LeadHashes::email(null))->toBeNull();
});

// ── What each tool receives ─────────────────────────────────────────────────────────────────────

it('sends each tool its own payload, with the token read in the job', function (): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();
    $this->freezeSecond();

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    $eventId = lcvQueued()[0]->lead->eventId;
    $time = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->firstOrFail()->created_at->getTimestamp());
    expect(lcvRun())->toBe(['ga4', 'meta', 'tiktok']);

    Http::assertSent(function (HttpRequest $request) use ($time): bool {
        if (! str_starts_with($request->url(), 'https://www.google-analytics.com/mp/collect?')) {
            return false;
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $body = $request->data();

        return $query === ['measurement_id' => LCV_GA4, 'api_secret' => LCV_TOKENS['ga4']]
            && $request->method() === 'POST'
            && $body === [
                'client_id' => '1234567890.1700000000',
                'timestamp_micros' => $time * 1_000_000,
                'consent' => ['ad_user_data' => 'GRANTED', 'ad_personalization' => 'GRANTED'],
                'events' => [['name' => 'generate_lead', 'params' => ['page_location' => 'http://a.test/lien-he', 'engagement_time_msec' => 1, 'session_id' => '1765270000']]],
            ];
    });

    Http::assertSent(function (HttpRequest $request) use ($time, $eventId): bool {
        return $request->url() === 'https://graph.facebook.com/'.config('services.meta.graph_version').'/'.LCV_META.'/events'
            && $request->data() === [
                'data' => [[
                    'event_name' => 'Lead',
                    'event_time' => $time,
                    'event_id' => $eventId,
                    'action_source' => 'website',
                    'event_source_url' => 'http://a.test/lien-he',
                    'user_data' => [
                        'em' => [hash('sha256', 'khach.rieng@example.test')],
                        'ph' => [hash('sha256', '84912345678')],
                        'fbp' => 'fb.1.1765270000123.987654321',
                        'fbc' => 'fb.1.1765270000123.IwAR2F4-dbP0l7Mn1Iaw_QQ',
                        'client_user_agent' => LCV_UA,
                    ],
                ]],
                'access_token' => LCV_TOKENS['meta'],
            ];
    });

    Http::assertSent(function (HttpRequest $request) use ($time, $eventId): bool {
        return $request->url() === 'https://business-api.tiktok.com/open_api/v1.3/event/track/'
            && $request->header('Access-Token') === [LCV_TOKENS['tiktok']]
            && $request->data() === [
                'event_source' => 'web',
                'event_source_id' => LCV_TIKTOK,
                'data' => [[
                    'event' => 'SubmitForm',
                    'event_time' => $time,
                    'event_id' => $eventId,
                    'user' => [
                        'email' => hash('sha256', 'khach.rieng@example.test'),
                        'phone' => hash('sha256', '+84912345678'),
                        'ttp' => '2Kq1Z6abcDEF-ghi_jkl',
                        'user_agent' => LCV_UA,
                    ],
                    'page' => ['url' => 'http://a.test/lien-he'],
                ]],
            ];
    });

    // no address of the visitor goes anywhere
    Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->body().$request->url(), '127.0.0.1'));
});

it('tells Analytics the ad signals are denied when the visitor granted analytics only', function (): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();

    lcvPost('__Host-bs_consent=v2.100.vi:{now}; '.LCV_GA);

    expect(lcvRun())->toBe(['ga4']);
    Http::assertSent(fn (HttpRequest $request): bool => ($request->data()['consent'] ?? null) === ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED']);
});

it('keeps the Graph API version one Meta still serves, well before it expires', function (): void {
    expect(config('services.meta.graph_version'))->toMatch('/\Av\d{2,3}\.\d\z/')
        ->and(now()->addDays(90)->isBefore(CarbonImmutable::parse((string) config('services.meta.graph_version_expires'))))->toBeTrue();
});

// ── Once per tool, failures apart ───────────────────────────────────────────────────────────────

it('sends each tool once per lead, however often the job runs', function (): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    lcvRun();
    lcvRun();

    expect(lcvHit())->toBe(['ga4', 'meta', 'tiktok']);
    $eventId = lcvQueued()[0]->lead->eventId;
    foreach (['ga4', 'meta', 'tiktok'] as $provider) {
        expect(Cache::has(SendLeadConversion::dedupeKey(1, $provider, $eventId)))->toBeTrue();
    }
});

it('still sends to the other tools when one fails, lets the retry send only that one, and logs no token or hash', function (): void {
    Queue::fake();
    lcvTools();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        if (str_contains($log->message, 'tracking tool')) {
            $logged[] = $log->message.json_encode($log->context);
        }
    });
    Http::fake([
        'https://www.google-analytics.com/*' => Http::response('', 204),
        'https://graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['code' => 190, 'message' => 'bad token']], 500)
            ->push(['events_received' => 1]),
        'https://business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK']),
    ]);

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    $job = lcvQueued()[0];

    expect(fn () => app()->call([$job, 'handle']))->toThrow(LeadConversionNotSent::class, 'meta');
    expect(lcvHit())->toBe(['ga4', 'meta', 'tiktok'])
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'meta', $job->lead->eventId)))->toBeFalse()
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'ga4', $job->lead->eventId)))->toBeTrue()
        ->and($logged)->toHaveCount(1)
        ->and($logged[0])->toContain('meta')->toContain('500')->toContain('190');
    foreach ([...array_values(LCV_TOKENS), $job->lead->emailHash, $job->lead->phoneHash, 'bad token'] as $secret) {
        expect($logged[0])->not->toContain((string) $secret);
    }

    // the retry: Meta takes it now, the others are not sent twice
    app()->forgetScopedInstances();
    app()->call([$job, 'handle']);
    expect(lcvHit())->toBe(['ga4', 'meta', 'meta', 'tiktok'])
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'meta', $job->lead->eventId)))->toBeTrue();
});

it('releases a tool’s once-only mark when its request cannot even be built, and still sends to the others', function (): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();
    config(['services.meta.graph_version' => 'not-a-version']);

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    $job = lcvQueued()[0];

    expect(fn () => app()->call([$job, 'handle']))->toThrow(LeadConversionNotSent::class, 'meta');
    expect(lcvHit())->toBe(['ga4', 'tiktok'])
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'meta', $job->lead->eventId)))->toBeFalse();
});

it('counts a TikTok refusal sent with HTTP 200 as a failure, and an unreachable tool as one too', function (): void {
    Queue::fake();
    lcvTools();
    Http::fake([
        'https://www.google-analytics.com/*' => fn () => throw new ConnectionException('cURL error 28: timed out for https://www.google-analytics.com/mp/collect?api_secret='.LCV_TOKENS['ga4']),
        'https://graph.facebook.com/*' => Http::response(['events_received' => 1]),
        'https://business-api.tiktok.com/*' => Http::response(['code' => 40001, 'message' => 'no permission']),
    ]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        if (str_contains($log->message, 'tracking tool')) {
            $logged[] = $log->message.json_encode($log->context);
        }
    });

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    $job = lcvQueued()[0];

    expect(fn () => app()->call([$job, 'handle']))->toThrow(LeadConversionNotSent::class, 'A lead was not taken by: ga4, tiktok.');
    expect(Cache::has(SendLeadConversion::dedupeKey(1, 'meta', $job->lead->eventId)))->toBeTrue()
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'tiktok', $job->lead->eventId)))->toBeFalse()
        ->and(implode("\n", $logged))->not->toContain(LCV_TOKENS['ga4'])->toContain('40001');
});

it('retries with growing pauses on the tracking queue before the job fails for good', function (): void {
    $job = new SendLeadConversion(new LeadConversion(1, 'e', 1, 'http://a.test/', null, true, false));

    expect($job->tries)->toBeGreaterThan(1)
        ->and($job->backoff())->toBe([10, 60, 300, 900])
        ->and($job->queue)->toBe('tracking')
        ->and(config('horizon.defaults.supervisor-tracking.queue'))->toBe(['tracking']);
});

// ── Each website's own ──────────────────────────────────────────────────────────────────────────

it('reads only the lead’s own website’s tools and tokens', function (): void {
    Queue::fake();
    lcvTools(2, ['ga4' => 'site-b-ga4-secret-0002', 'meta' => 'site-b-meta-token-0002', 'tiktok' => 'site-b-tiktok-token-0002']);
    lcvFakeTools();

    // site A has no tool: its lead sends nothing, though site B has all three with tokens
    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    expect(lcvQueued()[0]->lead->siteId)->toBe(1)
        ->and(lcvRun())->toBe([]);

    // site A with its own tokens: only those are used
    lcvTools(1);
    Cache::flush();
    lcvRun();
    $sent = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->url().$pair[0]->body().json_encode($pair[0]->headers()))->implode("\n");
    expect($sent)->toContain(LCV_TOKENS['meta'])->toContain(LCV_TOKENS['tiktok'])->toContain(LCV_TOKENS['ga4'])
        ->not->toContain('site-b-');
});

it('writes a tool\'s once-only key only after the tool took the lead, holding a send lock meanwhile, so a worker killed mid-send leaves the lead to its retry', function (): void {
    Queue::fake();
    lcvTools();
    $during = [];
    Http::fake(function (HttpRequest $request) use (&$during) {
        if (parse_url($request->url(), PHP_URL_HOST) === 'graph.facebook.com') {
            $job = lcvQueued()[0];
            $key = SendLeadConversion::dedupeKey(1, 'meta', $job->lead->eventId);
            $during = [
                'marked' => Cache::has($key),
                'locked' => ! Cache::lock(SendLeadWebhook::lockKey($key), 5)->get(),
            ];

            return Http::response(['events_received' => 1]);
        }

        return Http::response(['code' => 0, 'message' => 'OK'], str_contains($request->url(), 'google') ? 204 : 200);
    });

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    lcvRun();

    $eventId = lcvQueued()[0]->lead->eventId;
    expect($during)->toBe(['marked' => false, 'locked' => true])
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'meta', $eventId)))->toBeTrue()
        ->and(Cache::lock(SendLeadWebhook::lockKey(SendLeadConversion::dedupeKey(1, 'meta', $eventId)), 5)->get())->toBeTrue();
});

it('leaves a tool to the retry while another worker holds its send lock for the same lead, and sends the others', function (): void {
    Queue::fake();
    lcvTools();
    lcvFakeTools();

    lcvPost('__Host-bs_consent=v2.111.vi:{now}; '.LCV_GA.'; '.LCV_ADS);
    $job = lcvQueued()[0];
    $eventId = $job->lead->eventId;
    Cache::lock(SendLeadWebhook::lockKey(SendLeadConversion::dedupeKey(1, 'meta', $eventId)), 30)->get();

    expect(fn () => app()->call([$job, 'handle']))->toThrow(LeadConversionNotSent::class, 'A lead was not taken by: meta.');
    expect(lcvHit())->toBe(['ga4', 'tiktok'])
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'meta', $eventId)))->toBeFalse()
        ->and(Cache::has(SendLeadConversion::dedupeKey(1, 'ga4', $eventId)))->toBeTrue();
});
