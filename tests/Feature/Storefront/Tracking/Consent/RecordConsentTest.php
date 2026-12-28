<?php

use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/*
 * POST /_consent: a visitor's consent choice, sent by the website's own script. Public like /_click —
 * no session, no cookie, no CSRF token — for the host's website only; limited per address and website
 * and per address across websites, counted before the body is looked at; body capped; the body's
 * shape checked field by field and its (locale, version) checked against the website's current notice;
 * a repeat of the visitor's latest choice within 10 minutes stores nothing; no address is stored.
 */

const RC_KEY = 'k3y_Of-A-Visitor-0123456789';

beforeEach(function (): void {
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    foreach (['127.0.0.1', '203.0.113.7', '203.0.113.9', '203.0.113.10'] as $ip) {
        RateLimiter::clear('consent-ip:'.$ip);
        RateLimiter::clear('consent:1:'.$ip);
        RateLimiter::clear('consent:2:'.$ip);
    }
    $admin = DB::connection('pgsql_admin');
    $admin->table('consent_notices')->insert([
        ['site_id' => 1, 'locale' => 'vi', 'version' => 'v1', 'text' => '{"title":"Cũ"}', 'created_at' => now()->subDay()],
        ['site_id' => 1, 'locale' => 'vi', 'version' => 'v2', 'text' => '{"title":"Mới"}', 'created_at' => now()],
        ['site_id' => 1, 'locale' => 'en', 'version' => 'e1', 'text' => '{"title":"New"}', 'created_at' => now()],
        ['site_id' => 2, 'locale' => 'vi', 'version' => 'b1', 'text' => '{"title":"B"}', 'created_at' => now()],
    ]);
});

/** @return array<string, mixed> */
function rcChoice(array $overrides = []): array
{
    return [
        'visitor_key' => RC_KEY, 'locale' => 'vi', 'version' => 'v2', 'source' => 'banner', 'gpc' => false,
        'choices' => ['analytics' => true, 'ads' => false, 'functional' => true],
        ...$overrides,
    ];
}

/** @param array<string, string> $server */
function rcPost(object $test, string $body, string $host = 'a.test', string $ip = '127.0.0.1', array $server = [], array $cookies = [], bool $length = true): TestResponse
{
    return $test->call('POST', 'http://'.$host.RecordConsent::PATH, [], $cookies, [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => $ip, 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ...($length ? ['CONTENT_LENGTH' => (string) strlen($body)] : []),
        ...$server,
    ], $body);
}

function rcJson(array $overrides = []): string
{
    return json_encode(rcChoice($overrides), JSON_THROW_ON_ERROR);
}

/** @return list<array<string, mixed>> every stored record, as the migration role reads them */
function rcRows(): array
{
    return array_map(fn (object $r): array => (array) $r, DB::connection('pgsql_admin')->select(
        'select r.site_id, r.visitor_key, n.version, r.choices::text as choices, r.gpc, r.source from consent_records r join consent_notices n on n.id = r.notice_id order by r.id'
    ));
}

it('stores a choice for the host’s website, with no session and no cookie', function (): void {
    $response = rcPost($this, rcJson())->assertNoContent();

    expect($response->headers->getCookies())->toBe([])
        ->and(rcRows())->toBe([[
            'site_id' => 1, 'visitor_key' => RC_KEY, 'version' => 'v2',
            'choices' => '{"ads": false, "analytics": true, "functional": true}', 'gpc' => false, 'source' => 'banner',
        ]]);
});

it('stores a withdrawal, a change from the settings link and the browser’s privacy signal as they come', function (): void {
    rcPost($this, rcJson(['source' => 'settings', 'choices' => ['analytics' => false, 'ads' => true, 'functional' => false]]))->assertNoContent();
    rcPost($this, rcJson(['source' => 'withdraw', 'choices' => ['analytics' => false, 'ads' => false, 'functional' => false]]))->assertNoContent();
    rcPost($this, rcJson(['source' => 'gpc', 'gpc' => true, 'locale' => 'en', 'version' => 'e1']))->assertNoContent();

    expect(array_map(fn (array $r): string => $r['source'].'/'.$r['version'].'/'.($r['gpc'] ? 'gpc' : '-'), rcRows()))
        ->toBe(['settings/v2/-', 'withdraw/v2/-', 'gpc/e1/gpc']);
});

it('stores no address, no browser name, nothing beyond the choice', function (): void {
    rcPost($this, rcJson(), ip: '203.0.113.7', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (UniqueAgent/42)'])->assertNoContent();

    $columns = array_map(fn (object $c): string => $c->column_name, DB::connection('pgsql_admin')->select(
        "select column_name from information_schema.columns where table_name = 'consent_records' order by ordinal_position"
    ));
    $dump = json_encode(DB::connection('pgsql_admin')->select('select * from consent_records'), JSON_THROW_ON_ERROR);

    expect($columns)->toBe(['id', 'site_id', 'visitor_key', 'notice_id', 'choices', 'gpc', 'source', 'created_at'])
        ->and($dump)->not->toContain('203.0.113')
        ->and($dump)->not->toContain('UniqueAgent');
});

it('refuses a body that is not exactly a choice, and stores nothing', function (string $body): void {
    rcPost($this, $body)->assertStatus(422);

    expect(rcRows())->toBe([]);
})->with([
    'not JSON' => ['không phải JSON'],
    'a list' => ['[1,2,3]'],
    'a field missing' => [json_encode(array_diff_key(rcChoice(), ['gpc' => 1]))],
    'an extra field' => [json_encode(rcChoice(['ip' => '1.2.3.4']))],
    'a website named in the body' => [json_encode(rcChoice(['site_id' => 2]))],
    'a visitor key too short' => [json_encode(rcChoice(['visitor_key' => 'abc']))],
    'a visitor key too long' => [json_encode(rcChoice(['visitor_key' => str_repeat('a', 65)]))],
    'a visitor key with + and /' => [json_encode(rcChoice(['visitor_key' => 'abcdefghijklmnopqrstu+/=']))],
    'a visitor key that is a number' => [json_encode(rcChoice(['visitor_key' => 1234567890123456789012]))],
    'a malformed locale' => [json_encode(rcChoice(['locale' => 'VI']))],
    'a group missing' => [json_encode(rcChoice(['choices' => ['analytics' => true, 'ads' => true]]))],
    'an unknown group' => [json_encode(rcChoice(['choices' => ['analytics' => true, 'ads' => true, 'functional' => true, 'necessary' => true]]))],
    'a group that is not a boolean' => [json_encode(rcChoice(['choices' => ['analytics' => 1, 'ads' => false, 'functional' => true]]))],
    'a group that is a string' => [json_encode(rcChoice(['choices' => ['analytics' => 'true', 'ads' => false, 'functional' => true]]))],
    'choices as a list' => [json_encode(rcChoice(['choices' => [true, false, true]]))],
    'gpc that is not a boolean' => [json_encode(rcChoice(['gpc' => 'false']))],
    'an unknown source' => [json_encode(rcChoice(['source' => 'api']))],
]);

it('refuses a choice that does not answer the website’s current notice for its language', function (array $overrides): void {
    rcPost($this, rcJson($overrides))->assertStatus(422);

    expect(rcRows())->toBe([]);
})->with([
    'an older version' => [['version' => 'v1']],
    'an unknown version' => [['version' => 'v3']],
    'a language with no notice' => [['locale' => 'fr', 'version' => 'v2']],
    'another language’s version' => [['locale' => 'en', 'version' => 'v2']],
    'another website’s notice' => [['version' => 'b1']],
    'a withdrawal under a version the website never had' => [['version' => 'v3', 'source' => 'withdraw', 'choices' => ['analytics' => false, 'ads' => false, 'functional' => false]]],
    // read once the app has booted: the words are translations
    'the platform’s default words once the website has its own' => [fn (): array => ['version' => ConsentNotices::defaultVersion('vi')]],
]);

it('takes a withdrawal made on a page that still showed an older notice', function (): void {
    rcPost($this, rcJson(['version' => 'v1', 'source' => 'withdraw', 'choices' => ['analytics' => false, 'ads' => false, 'functional' => false]]))->assertNoContent();

    expect(rcRows())->toHaveCount(1)
        ->and(rcRows()[0]['version'])->toBe('v1')
        ->and(rcRows()[0]['source'])->toBe('withdraw');
});

it('keeps what a choice takes back on a page that still shows an earlier notice, and grants nothing there', function (array $choices, string $left): void {
    rcPost($this, rcJson(['choices' => ['analytics' => true, 'ads' => false, 'functional' => true]]))->assertNoContent();
    rcPost($this, rcJson(['version' => 'v1', 'source' => 'settings', 'choices' => $choices]))->assertStatus(422);
    rcPost($this, rcJson(['version' => 'v1', 'source' => 'settings', 'choices' => $choices]))->assertStatus(422); // sent again: nothing more to take back

    $rows = rcRows();
    $tally = (array) DB::connection('pgsql_admin')->selectOne('select sum(accepted)::int as accepted, sum(rejected)::int as rejected, sum(customized)::int as customized, sum(withdrawn)::int as withdrawn from consent_choice_daily where site_id = 1');
    expect($rows)->toHaveCount(2)
        ->and($rows[1])->toBe(['site_id' => 1, 'visitor_key' => RC_KEY, 'version' => 'v2', 'choices' => $left, 'gpc' => false, 'source' => 'withdraw'])
        ->and($tally['withdrawn'])->toBe(1)
        ->and($tally['accepted'] + $tally['rejected'] + $tally['customized'])->toBe(1);
})->with([
    'one group given back, one added' => [['analytics' => false, 'ads' => true, 'functional' => true], '{"ads": false, "analytics": false, "functional": true}'],
    'one group given back, the other kept' => [['analytics' => true, 'ads' => false, 'functional' => false], '{"ads": false, "analytics": true, "functional": false}'],
    'every group given back, one added' => [['analytics' => false, 'ads' => true, 'functional' => false], '{"ads": false, "analytics": false, "functional": false}'],
]);

it('stores nothing for a choice under a notice not in force that takes nothing back', function (): void {
    rcPost($this, rcJson(['version' => 'v1']))->assertStatus(422); // a first choice: nothing was granted before
    expect(rcRows())->toBe([]);

    rcPost($this, rcJson())->assertNoContent();
    rcPost($this, rcJson(['version' => 'v1', 'choices' => ['analytics' => true, 'ads' => true, 'functional' => true]]))->assertStatus(422);
    rcPost($this, rcJson(['version' => 'v9', 'choices' => ['analytics' => true, 'ads' => true, 'functional' => true]]))->assertStatus(422);
    expect(rcRows())->toHaveCount(1);
});

it('keeps what a choice takes back under a version no record names, by the notice the consent was given for', function (string $version, bool $keeps): void {
    rcPost($this, rcJson(['choices' => ['analytics' => true, 'ads' => false, 'functional' => true]]))->assertNoContent();
    foreach ([1, 2] as $time) { // sent again: nothing more to take back
        rcPost($this, rcJson(['version' => $version, 'choices' => ['analytics' => $keeps, 'ads' => false, 'functional' => false]]))->assertStatus(422);
    }

    $rows = rcRows();
    expect($rows)->toHaveCount(2)
        ->and($rows[1])->toBe(['site_id' => 1, 'visitor_key' => RC_KEY, 'version' => 'v2', 'choices' => '{"ads": false, "analytics": '.($keeps ? 'true' : 'false').', "functional": false}', 'gpc' => false, 'source' => 'withdraw'])
        ->and(DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->where('version', $version)->exists())->toBeFalse();
})->with([
    'a page nobody chose on, one group kept' => ['default-0000000000', true],
    'a page nobody chose on, every group given back' => ['default-0000000000', false],
    'another website’s notice' => ['b1', true],
]);

it('records the platform’s default words as the notice a first choice answers, once, for a public language only', function (): void {
    DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->where('locale', 'vi')->delete();
    $version = ConsentNotices::defaultVersion('vi');

    rcPost($this, rcJson(['version' => $version]))->assertNoContent();
    rcPost($this, rcJson(['version' => $version, 'choices' => ['analytics' => false, 'ads' => true, 'functional' => false]]))->assertNoContent();

    $notices = DB::connection('pgsql_admin')->select("select version, text::text as text from consent_notices where site_id = 1 and locale = 'vi'");
    expect($notices)->toHaveCount(1)
        ->and($notices[0]->version)->toBe($version)
        // jsonb keeps its own key order: the same parts and words
        ->and(json_decode($notices[0]->text, true))->toEqual([...ConsentNotices::defaultText('vi'), 'tools' => []])
        ->and(array_column(rcRows(), 'version'))->toBe([$version, $version]);

    // a language this website does not open to visitors: refused, and no notice is written for it
    rcPost($this, rcJson(['locale' => 'fr', 'version' => ConsentNotices::defaultVersion('fr')]))->assertStatus(422);
    expect(DB::connection('pgsql_admin')->table('consent_notices')->where('locale', 'fr')->count())->toBe(0);
});

it('takes a grant only under what the website’s pages show now: a tool switched on is a new notice', function (): void {
    DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->where('locale', 'vi')->delete();
    $before = ConsentNotices::defaultVersion('vi');
    rcPost($this, rcJson(['version' => $before]))->assertNoContent();

    DB::connection('pgsql_admin')->table('site_integrations')->insert(['site_id' => 1, 'provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-AAAA1111']);
    $tools = ['analytics' => ['Google Analytics 4']];
    $after = ConsentNotices::defaultVersion('vi', $tools);

    rcPost($this, rcJson(['version' => $before, 'visitor_key' => 'another-visitor-key-0000']))->assertStatus(422);
    rcPost($this, rcJson(['version' => $after, 'visitor_key' => 'another-visitor-key-0000']))->assertNoContent();
    // a withdrawal under the notice the visitor answered is still taken
    rcPost($this, rcJson(['version' => $before, 'source' => 'withdraw', 'choices' => ['analytics' => false, 'ads' => false, 'functional' => false]]))->assertNoContent();

    $notice = DB::connection('pgsql_admin')->table('consent_notices')->where('site_id', 1)->where('version', $after)->value('text');
    expect(json_decode((string) $notice, true)['tools'])->toBe($tools)
        ->and(array_column(rcRows(), 'version'))->toBe([$before, $after, $before]);
});

it('stores nothing for a repeat of the visitor’s latest choice within 10 minutes', function (): void {
    rcPost($this, rcJson())->assertNoContent();
    rcPost($this, rcJson())->assertNoContent();
    rcPost($this, rcJson(['source' => 'settings']))->assertNoContent();   // the same state from the settings link

    expect(rcRows())->toHaveCount(1);
});

it('stores every change, a return to an earlier choice included', function (): void {
    $yes = ['analytics' => true, 'ads' => true, 'functional' => true];
    $no = ['analytics' => false, 'ads' => false, 'functional' => false];

    rcPost($this, rcJson(['choices' => $yes]))->assertNoContent();
    rcPost($this, rcJson(['choices' => $no]))->assertNoContent();
    rcPost($this, rcJson(['choices' => $yes]))->assertNoContent();
    rcPost($this, rcJson(['choices' => $yes, 'gpc' => true]))->assertNoContent();
    rcPost($this, rcJson(['choices' => $yes, 'gpc' => true, 'visitor_key' => 'another-visitor-key-0000']))->assertNoContent();

    expect(rcRows())->toHaveCount(5);
});

it('stores the same choice again once 10 minutes have passed or the notice changed', function (): void {
    rcPost($this, rcJson())->assertNoContent();
    DB::connection('pgsql_admin')->table('consent_records')->update(['created_at' => now()->subSeconds(RecordConsent::DEDUPE_SECONDS + 5)]);
    rcPost($this, rcJson())->assertNoContent();

    DB::connection('pgsql_admin')->table('consent_notices')->insert(['site_id' => 1, 'locale' => 'vi', 'version' => 'v3', 'text' => '{"title":"Mới hơn"}']);
    rcPost($this, rcJson(['version' => 'v3']))->assertNoContent();

    expect(array_column(rcRows(), 'version'))->toBe(['v2', 'v2', 'v3']);
});

it('limits each address on each website, and another website keeps its own count', function (): void {
    for ($i = 0; $i < RecordConsent::MAX_ATTEMPTS; $i++) {
        rcPost($this, rcJson())->assertNoContent();
    }
    rcPost($this, rcJson(['choices' => ['analytics' => false, 'ads' => false, 'functional' => false]]))->assertStatus(429);
    rcPost($this, rcJson(['version' => 'b1']), host: 'b.test')->assertNoContent();

    // the refused «Từ chối» stored nothing, so the daily tally holds no refusal either
    expect(rcRows())->toHaveCount(2)
        ->and((int) DB::connection('pgsql_admin')->table('consent_choice_daily')->where('site_id', 1)->sum('rejected'))->toBe(0);
});

it('limits each address across every website, whatever website it names', function (): void {
    // what this address already sent to other websites this minute, one short of its limit
    for ($i = 1; $i < RecordConsent::MAX_ATTEMPTS_PER_ADDRESS; $i++) {
        RateLimiter::hit('consent-ip:203.0.113.9', 60);
    }

    rcPost($this, rcJson(), ip: '203.0.113.9')->assertNoContent();
    // its count on website B is still zero, yet it is past its limit across websites
    rcPost($this, rcJson(['version' => 'b1']), host: 'b.test', ip: '203.0.113.9')->assertStatus(429);
    rcPost($this, rcJson(['version' => 'b1']), host: 'b.test', ip: '203.0.113.10')->assertNoContent();
});

it('counts a refused or oversized body against the limit before looking at it', function (): void {
    $big = rcJson(['visitor_key' => str_repeat('a', RecordConsent::MAX_BODY)]);

    for ($i = 0; $i < RecordConsent::MAX_ATTEMPTS; $i++) {
        rcPost($this, $big)->assertStatus(413);
    }
    rcPost($this, rcJson())->assertStatus(429);
    expect(rcRows())->toBe([]);
});

it('refuses a body over the cap, by its length and by reading no further than the cap', function (): void {
    $big = rcJson(['version' => str_repeat('v', RecordConsent::MAX_BODY)]);

    rcPost($this, $big)->assertStatus(413);
    rcPost($this, $big, length: false)->assertStatus(413);
    // a body at the cap is read
    $padded = rcJson(['visitor_key' => str_repeat('a', 64)]);
    rcPost($this, str_pad($padded, RecordConsent::MAX_BODY, ' '))->assertNoContent();

    expect(rcRows())->toHaveCount(1);
});

it('takes one visitor’s choices one at a time, locking that visitor on this website before it reads the latest one', function (string $version, int $status): void {
    $queries = [];
    DB::listen(function (QueryExecuted $q) use (&$queries): void {
        $queries[] = [$q->sql, $q->bindings];
    });

    rcPost($this, rcJson(['version' => $version]))->assertStatus($status);

    $key = rcChoice()['visitor_key'];
    $lock = array_search(true, array_map(fn (array $q): bool => str_contains($q[0], 'pg_advisory_xact_lock') && $q[1] === ['consent:1:'.$key], $queries), true);
    $read = array_search(true, array_map(fn (array $q): bool => str_contains($q[0], 'from "consent_records"'), $queries), true);
    expect($lock)->toBeInt()
        ->and($read)->toBeInt()
        ->and($lock)->toBeLessThan($read);
})->with(['the notice in force' => ['v2', 204], 'an earlier notice' => ['v1', 422]]);

it('takes a choice from a visitor who brings the session cookie, such as one who has just sent a form', function (): void {
    rcPost($this, rcJson(), cookies: [(string) config('session.cookie') => 'anything'])->assertNoContent();

    expect(rcRows())->toHaveCount(1);
});

it('refuses a request the browser marks as sent from another site', function (string $fetchSite): void {
    rcPost($this, rcJson(), server: ['HTTP_SEC_FETCH_SITE' => $fetchSite])->assertForbidden();

    expect(rcRows())->toBe([]);
})->with(['cross-site', 'same-site', 'none']);

it('answers nothing on the platform console’s host, a host with no website or a website that is not open', function (): void {
    rcPost($this, rcJson(), host: (string) config('tenancy.platform_host'))->assertNotFound();
    rcPost($this, rcJson(), host: 'nobody.test')->assertNotFound();
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']);
    expect(rcPost($this, rcJson(['version' => 'b1']), host: 'b.test')->status())->not->toBe(204);

    expect(rcRows())->toBe([]);
});

it('needs no CSRF token and starts no session', function (): void {
    $response = rcPost($this, rcJson());

    $response->assertNoContent();
    expect(collect($response->headers->getCookies())->map->getName()->all())->not->toContain((string) config('session.cookie'));
});

it('answers only a POST', function (): void {
    $this->get('http://a.test'.RecordConsent::PATH)->assertNotFound(); // a GET is an ordinary missing page
});

it('adds no query to an ordinary page request', function (): void {
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $this->get('http://a.test/');

    expect($sql)->not->toBeEmpty()
        ->and(array_filter($sql, fn (string $q): bool => str_contains($q, 'consent_')))->toBe([]);
});

it('counts a stored choice in the daily tally inside the same transaction, after the visitor’s lock and the record', function (): void {
    $queries = [];
    DB::listen(function (QueryExecuted $q) use (&$queries): void {
        $queries[] = [$q->sql, DB::connection($q->connectionName)->transactionLevel()];
    });

    rcPost($this, rcJson())->assertNoContent();

    $at = fn (string $needle): int|false => array_search(true, array_map(fn (array $q): bool => str_contains($q[0], $needle), $queries), true);
    $lock = $at('pg_advisory_xact_lock');
    $record = $at('insert into "consent_records"');
    $tally = $at('insert into consent_choice_daily');
    expect($lock)->toBeInt()
        ->and($record)->toBeInt()
        ->and($tally)->toBeInt()
        ->and($lock)->toBeLessThan($record)
        ->and($record)->toBeLessThan($tally)
        ->and($queries[$tally][1])->toBeGreaterThanOrEqual(1)
        ->and((int) DB::connection('pgsql_admin')->table('consent_choice_daily')->where('site_id', 1)->sum('accepted'))->toBe(1);
});

it('stores no record when its tally cannot be counted: the two commit or roll back together', function (): void {
    $admin = DB::connection('pgsql_admin');
    // a day already at the largest count an integer holds: one more fails
    $admin->statement("insert into consent_choice_daily (site_id, day, accepted) values (1, (now() at time zone 'Asia/Ho_Chi_Minh')::date, 2147483647)");

    rcPost($this, rcJson())->assertStatus(500);

    expect(rcRows())->toBe([])
        ->and($admin->table('consent_choice_daily')->pluck('accepted')->all())->toBe([2147483647]);
});

it('counts nothing for a repeat it does not store', function (): void {
    rcPost($this, rcJson())->assertNoContent();
    rcPost($this, rcJson())->assertNoContent();

    expect((int) DB::connection('pgsql_admin')->table('consent_choice_daily')->sum('accepted'))->toBe(1);
});
