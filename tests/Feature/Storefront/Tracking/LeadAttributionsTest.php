<?php

use App\Modules\Forms\Events\LeadReceived;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\Leads\LeadAttribution;
use App\Modules\Storefront\Tracking\Leads\LeadConversions;
use App\Modules\Storefront\Tracking\Leads\SendLeadWebhook;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
 * Where a lead came from: the ad click ids and campaign tags of the website's own page the form was
 * sent from (its Referer), kept in lead_attributions with the visitor's ads consent and the lead's
 * event id. Only a real lead (not spam) from a page of the same host with a source gets a row; the
 * values are cleaned and bounded; a refused write never costs the visitor their lead.
 */

const LAT_GCLID = 'Cj0KCQiA_abc-1.2';
const LAT_FBCLID = 'IwAR2F4-dbP0l7Mn1Iaw_QQ';
const LAT_TTCLID = 'E.C.P.v3abc_9';
const LAT_NOT_STORED = 'A lead\'s source was not stored.';

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Cache::flush();
    config(['services.turnstile.secret_key' => '']);
    Queue::fake();
    Event::fake([LeadReceived::class]);

    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => Form::query()->create([
            'key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'notify_emails' => [], 'status' => 'active',
        ]));
    }
});

/** The headers of a visitor who granted ads consent. */
const LAT_ADS = ['Cookie' => '__Host-bs_consent=v2.010.vi:{now}'];

/**
 * Posts the contact form of $host from the page $referer (none when null), as a visitor's browser would.
 * `{now}` in the Cookie header is the version of the notice the website's Vietnamese pages show now.
 */
function latPost(?string $referer, array $headers = [], string $host = 'a.test', array $extra = []): void
{
    if (str_contains($headers['Cookie'] ?? '', '{now}')) {
        $version = app(Tenancy::class)->enter($host === 'b.test' ? 2 : 1, fn () => app(ConsentNotices::class)->shown('vi', app(ConsentNotices::class)->tools())['version']);
        $headers['Cookie'] = str_replace('{now}', $version, $headers['Cookie']);
    }
    test()->withHeaders(array_filter([
        'Referer' => $referer,
        'User-Agent' => 'Mozilla/5.0 PestAttribution',
        ...$headers,
    ], fn (?string $value): bool => $value !== null))->post("http://{$host}/forms/contact", [
        'name' => 'Khách Nguồn',
        'email' => 'khach.nguon@example.test',
        'message' => 'Báo giá đồ gá',
        ...$extra,
    ])->assertRedirect()->assertSessionHasNoErrors();
}

/** @return list<LeadAttribution> the rows of $siteId */
function latRows(int $siteId = 1): array
{
    return app(Tenancy::class)->enter($siteId, fn (): array => LeadAttribution::query()->orderBy('id')->get()->all());
}

function latLead(int $siteId = 1): FormSubmission
{
    return app(Tenancy::class)->enter($siteId, fn (): FormSubmission => FormSubmission::query()->latest('id')->firstOrFail());
}

it('keeps the click ids and campaign of the page the lead was sent from, with its event id', function (): void {
    latPost('http://a.test/san-pham/do-ga?utm_source=google&utm_medium=cpc&utm_campaign=Khuy%E1%BA%BFn%20m%C3%A3i&utm_term=%C4%91%E1%BB%93+g%C3%A1&utm_content=banner-1'
        .'&gclid='.LAT_GCLID.'&fbclid='.LAT_FBCLID.'&ttclid='.LAT_TTCLID.'&email=khach%40example.test&q=b%C3%AD+m%E1%BA%ADt#form', LAT_ADS);

    $lead = latLead();
    $rows = latRows();
    expect($rows)->toHaveCount(1);
    $row = $rows[0];
    expect($row->site_id)->toBe(1)
        ->and($row->form_submission_id)->toBe($lead->id)
        ->and([$row->gclid, $row->fbclid, $row->ttclid])->toBe([LAT_GCLID, LAT_FBCLID, LAT_TTCLID])
        ->and($row->first_touch)->toBeNull()
        ->and($row->consent_ads)->toBeTrue()
        ->and($row->event_id)->toBe(LeadConversions::eventId($lead->ulid))
        ->and($row->created_at)->not->toBeNull();
    // exactly these keys: no host, no other query key, no fragment
    expect($row->last_touch)->toEqualCanonicalizing([
        'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'Khuyến mãi', 'utm_term' => 'đồ gá',
        'utm_content' => 'banner-1', 'path' => '/san-pham/do-ga',
    ]);
    expect(latRows(2))->toBe([]);
});

it('keeps a lead with only a click id, or only a campaign tag', function (string $query, ?string $gclid, array $touch): void {
    latPost('https://a.test/lien-he?'.$query, LAT_ADS);

    $row = latRows()[0] ?? null;
    expect($row)->not->toBeNull()
        ->and($row?->gclid)->toBe($gclid)
        ->and($row?->last_touch)->toEqualCanonicalizing($touch);
})->with([
    'a click id alone' => ['gclid='.LAT_GCLID, LAT_GCLID, ['path' => '/lien-he']],
    'a utm key alone' => ['utm_source=zalo', null, ['utm_source' => 'zalo', 'path' => '/lien-he']],
]);

it('keeps no row when the page is not the website’s own or has no source', function (?string $referer): void {
    latPost($referer);

    expect(latLead()->is_spam)->toBeFalse()
        ->and(latRows())->toBe([]);
})->with([
    'no Referer' => [null],
    'another host' => ['https://quang-cao.example/lp?utm_source=google&gclid='.LAT_GCLID],
    'the other website' => ['http://b.test/?utm_source=google&gclid='.LAT_GCLID],
    'a subdomain of the host' => ['http://x.a.test/?utm_source=google'],
    'a host that only starts with it' => ['http://a.test.evil.example/?utm_source=google'],
    'with a user and password' => ['http://u:p@a.test/?utm_source=google'],
    'not a web address' => ['ftp://a.test/?utm_source=google'],
    'a relative address' => ['/lien-he?utm_source=google'],
    'the website’s page with no source' => ['http://a.test/lien-he?q=do-ga&utm_=x&utm_sourcex=y#utm_source=google'],
    'only empty tags' => ['http://a.test/lien-he?utm_source=&utm_medium=%20%00&gclid='],
    'a Referer over 8 KB' => ['http://a.test/lien-he?utm_source=google&pad='.str_repeat('a', 8200)],
]);

it('keeps no ad click id without the visitor’s ads consent, and no row when a click id was all there was', function (array $headers): void {
    latPost('http://a.test/lp?utm_source=google&gclid='.LAT_GCLID.'&fbclid='.LAT_FBCLID.'&ttclid='.LAT_TTCLID, $headers);
    latPost('http://a.test/lp?gclid='.LAT_GCLID, $headers);

    $rows = latRows();
    expect($rows)->toHaveCount(1)
        ->and([$rows[0]->gclid, $rows[0]->fbclid, $rows[0]->ttclid])->toBe([null, null, null])
        ->and($rows[0]->consent_ads)->toBeFalse()
        ->and($rows[0]->last_touch)->toEqualCanonicalizing(['utm_source' => 'google', 'path' => '/lp']);
})->with([
    'no consent cookie' => [[]],
    'analytics only' => [['Cookie' => '__Host-bs_consent=v2.100.vi:{now}']],
    'granted, but the browser sends GPC' => [['Cookie' => '__Host-bs_consent=v2.111.vi:{now}', 'Sec-GPC' => '1']],
    'granted, but the browser sends DNT' => [['Cookie' => '__Host-bs_consent=v2.111.vi:{now}', 'DNT' => '1']],
    'a cookie of another shape' => [['Cookie' => '__Host-bs_consent=v1.11']],
]);

it('keeps no row for spam, even from a page with a source', function (): void {
    latPost('http://a.test/?utm_source=google&gclid='.LAT_GCLID, extra: ['company_website' => 'bot.example']);

    expect(latLead()->is_spam)->toBeTrue()
        ->and(latRows())->toBe([]);
});

it('leaves out a click id of any other shape', function (string $param): void {
    latPost('http://a.test/?utm_source=google&'.$param, LAT_ADS);

    $row = latRows()[0];
    expect([$row->gclid, $row->fbclid, $row->ttclid])->toBe([null, null, null])
        ->and($row->last_touch)->toEqualCanonicalizing(['utm_source' => 'google', 'path' => '/']);
})->with([
    'a space' => ['gclid=Cj0%20KCQ'],
    'a markup character' => ['gclid=a%3Cscript%3E'],
    'a slash' => ['fbclid=IwAR%2F2x'],
    'a letter with an accent' => ['ttclid=%C3%A9'],
    'a line break' => ['gclid=abc%0A'],
    'too long' => ['gclid='.str_repeat('a', 256)],
    'a list' => ['gclid[]=abc&fbclid[x]=def'],
    'empty' => ['gclid=&fbclid=&ttclid='],
]);

it('cleans and bounds each campaign tag and the path', function (string $query, array $touch, string $path = '/lp'): void {
    latPost('http://a.test'.$path.'?'.$query);

    expect(latRows()[0]->last_touch)->toEqualCanonicalizing($touch);
})->with([
    'control characters taken out, kept as UTF-8' => ['utm_source=Fa%00ce%1Bbo%7Fok%C2%85&utm_medium=x%0Ay', ['utm_source' => 'Facebook', 'utm_medium' => 'xy', 'path' => '/lp']],
    'spaces around trimmed' => ['utm_campaign=+%20T%E1%BA%BFt+2027%20+', ['utm_campaign' => 'Tết 2027', 'path' => '/lp']],
    'cut to 255 characters, by character' => ['utm_campaign='.str_repeat('%E1%BB%AF', 300), ['utm_campaign' => str_repeat('ữ', 255), 'path' => '/lp']],
    'a value that is not UTF-8 left out' => ['utm_source=%FF%FE&utm_medium=cpc', ['utm_medium' => 'cpc', 'path' => '/lp']],
    'a list left out' => ['utm_source[]=a&utm_medium=cpc', ['utm_medium' => 'cpc', 'path' => '/lp']],
    'a path up to 512 kept' => ['utm_source=google', ['utm_source' => 'google', 'path' => '/'.str_repeat('p', 511)], '/'.str_repeat('p', 511)],
    'a longer path left out' => ['utm_source=google', ['utm_source' => 'google'], '/'.str_repeat('p', 512)],
]);

it('keeps the visitor’s ads consent as the lead’s conversion reads it', function (string $cookies, array $headers, bool $ads): void {
    latPost('http://a.test/?utm_source=google&gclid='.LAT_GCLID, ['Cookie' => $cookies, ...$headers]);

    expect(latRows()[0]->consent_ads)->toBe($ads);
})->with([
    'ads granted' => ['__Host-bs_consent=v2.010.vi:{now}', [], true],
    'everything granted' => ['__Host-bs_consent=v2.111.vi:{now}', [], true],
    'analytics only' => ['__Host-bs_consent=v2.100.vi:{now}', [], false],
    'no consent cookie' => ['', [], false],
    'a cookie of another shape' => ['__Host-bs_consent=v1.11', [], false],
    'an answer to older words' => ['__Host-bs_consent=v2.010.vi:default-000000000000', [], false],
    'granted, but the browser sends GPC' => ['__Host-bs_consent=v2.111.vi:{now}', ['Sec-GPC' => '1'], false],
    'granted, but the browser sends DNT' => ['__Host-bs_consent=v2.111.vi:{now}', ['DNT' => '1'], false],
]);

it('keeps the visitor’s lead, confirmation and webhook when the row is refused, and logs no value', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        $logged[] = $e;
    });
    // the database refuses the write: the statement fails inside the request's site transaction
    $admin = DB::connection('pgsql_admin');
    $admin->statement('REVOKE INSERT ON lead_attributions FROM app_user');
    try {
        test()->withHeaders(['Referer' => 'http://a.test/?utm_source=google&utm_campaign=bi-mat&gclid='.LAT_GCLID])
            ->post('http://a.test/forms/contact', ['name' => 'Khách', 'email' => 'khach@example.test', 'message' => 'Báo giá'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('form_success');
    } finally {
        $admin->statement('GRANT INSERT ON lead_attributions TO app_user');
    }

    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1)
        ->and(latRows())->toBe([]);
    // the request's transaction committed: its after-commit work ran
    Queue::assertPushed(SendLeadWebhook::class, 1);

    $warnings = array_values(array_filter($logged, fn (MessageLogged $e): bool => $e->message === LAT_NOT_STORED));
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->context)->toBe(['site_id' => 1, 'exception' => QueryException::class, 'sqlstate' => '42501']);
    $all = json_encode(array_map(fn (MessageLogged $e): array => [$e->message, $e->context], $logged), JSON_THROW_ON_ERROR);
    expect($all)->not->toContain(LAT_GCLID)->not->toContain('bi-mat');
});

it('keeps the visitor’s lead when the write fails before it reaches the database', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
        if ($e->message === LAT_NOT_STORED) {
            $logged[] = $e->context;
        }
    });
    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, 'lead_attributions')) {
            throw new RuntimeException('the write failed: '.LAT_GCLID);
        }
    });

    test()->withHeaders(['Referer' => 'http://a.test/?utm_source=google&gclid='.LAT_GCLID])
        ->post('http://a.test/forms/contact', ['name' => 'Khách', 'email' => 'khach@example.test', 'message' => 'Báo giá'])
        ->assertRedirect()->assertSessionHas('form_success');

    expect(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->count()))->toBe(1)
        ->and($logged)->toBe([['site_id' => 1, 'exception' => RuntimeException::class, 'sqlstate' => null]]);
    Queue::assertPushed(SendLeadWebhook::class, 1);
});

it('adds one query, its insert, to a lead with a source and none to one without', function (): void {
    latPost('http://a.test/lien-he'); // warm the request path once

    $count = function (string $referer): int {
        Cache::flush(); // the per-address limit, not the queries
        app()->forgetScopedInstances();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        latPost($referer);

        return $queries;
    };
    $without = $count('http://a.test/lien-he?q=1');
    $with = $count('http://a.test/lien-he?utm_source=google&gclid='.LAT_GCLID);

    expect($with)->toBe($without + 1)
        ->and(latRows())->toHaveCount(1);
});
