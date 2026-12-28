<?php

use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Tracking\Consent\ConsentChoiceTally;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/*
 * The daily tally of consent choices (consent_choice_daily), as the admin's «Lượt chọn 30 ngày qua»
 * reads it. A stored choice counts once, on the website's own calendar day, by what the visitor
 * ended up allowing out of what the banner offered (the notice's tools, without ads under GPC):
 * accepted, rejected, customized; a withdrawal counts apart; a choice made by the GPC signal alone
 * counts nowhere. A refused or repeated choice stores nothing and counts nothing.
 * consent:reconcile-choices rebuilds the tally from the records with the same classification.
 */

const CCT_KEY = 'tally-Visitor-0123456789';

beforeEach(function (): void {
    seedTenancy();
    foreach (['127.0.0.1'] as $ip) {
        RateLimiter::clear('consent-ip:'.$ip);
        RateLimiter::clear('consent:1:'.$ip);
        RateLimiter::clear('consent:2:'.$ip);
    }
});

/** A notice of $siteId offering $tools (stored as the banner stores them: `[]` when none), as the migration role. */
function cctNotice(int $siteId, string $version, mixed $tools, string $locale = 'vi'): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_notices')->insertGetId([
        'site_id' => $siteId, 'locale' => $locale, 'version' => $version,
        'text' => json_encode(['title' => 'Cookie', 'tools' => $tools], JSON_THROW_ON_ERROR),
    ]);
}

/** A record of $siteId, as the migration role (which may set created_at). */
function cctRecord(int $siteId, int $noticeId, array $choices, bool $gpc = false, string $source = 'banner', ?string $createdAt = null, string $key = CCT_KEY): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_records')->insertGetId([
        'site_id' => $siteId, 'visitor_key' => $key, 'notice_id' => $noticeId,
        'choices' => json_encode($choices, JSON_THROW_ON_ERROR), 'gpc' => $gpc, 'source' => $source,
        ...($createdAt === null ? [] : ['created_at' => $createdAt]),
    ]);
}

/** Counts the stored record $id through the live path, inside its website. */
function cctCount(int $siteId, int $id): void
{
    app(Tenancy::class)->enter($siteId, fn () => app(ConsentChoiceTally::class)->record($id));
}

/** @return list<string> every tally row, as «site day a/r/c/w» */
function cctRows(): array
{
    return array_map(
        fn (object $r): string => "{$r->site_id} {$r->day} {$r->accepted}/{$r->rejected}/{$r->customized}/{$r->withdrawn}",
        DB::connection('pgsql_admin')->select('select site_id, day, accepted, rejected, customized, withdrawn from consent_choice_daily order by site_id, day'),
    );
}

/** @return array{accepted: int, rejected: int, customized: int, withdrawn: int} the summed counts of $siteId */
function cctTotals(int $siteId = 1): array
{
    $row = DB::connection('pgsql_admin')->selectOne(
        'select coalesce(sum(accepted), 0)::int as accepted, coalesce(sum(rejected), 0)::int as rejected, coalesce(sum(customized), 0)::int as customized, coalesce(sum(withdrawn), 0)::int as withdrawn from consent_choice_daily where site_id = ?',
        [$siteId],
    );

    return (array) $row;
}

/** The website's today in $zone, as the database's clock reads it. */
function cctToday(string $zone = 'Asia/Ho_Chi_Minh', int $minusDays = 0): string
{
    return (string) DB::connection('pgsql_admin')->scalar('select ((now() at time zone ?)::date - ?::int)::text', [$zone, $minusDays]);
}

/**
 * What a choice counts as, worked out independently of the SQL: a withdrawal apart, the GPC
 * signal's own choice nowhere, nothing allowed = rejected, every offered group allowed = accepted
 * (ads is not offered under GPC), anything else = customized.
 *
 * @param  array<string, mixed>  $tools
 * @param  array{analytics: bool, ads: bool, functional: bool}  $choices
 */
function cctExpected(array $tools, bool $gpc, array $choices, string $source): ?string
{
    if ($source === 'withdraw') {
        return 'withdrawn';
    }
    if ($source === 'gpc') {
        return null;
    }
    if (! in_array(true, $choices, true)) {
        return 'rejected';
    }
    foreach (array_keys($tools) as $group) {
        if (! ($gpc && $group === 'ads') && ! $choices[$group]) {
            return 'customized';
        }
    }

    return 'accepted';
}

it('counts every kind of choice by what the visitor allowed out of what the banner offered', function (): void {
    $offers = [
        'no tool' => [],
        'Analytics only' => ['analytics' => ['Google Analytics 4']],
        'Ads only' => ['ads' => ['Google Ads']],
        'both' => ['analytics' => ['Google Analytics 4'], 'ads' => ['Google Ads']],
    ];
    $notices = [];
    foreach (array_keys($offers) as $i => $name) {
        $notices[$name] = cctNotice(1, "v{$i}", $offers[$name]);
    }
    $today = cctToday();
    $checked = 0;

    foreach ($offers as $name => $tools) {
        foreach ([false, true] as $gpc) {
            foreach (range(0, 7) as $bits) {
                $choices = ['analytics' => (bool) ($bits & 1), 'ads' => (bool) ($bits & 2), 'functional' => (bool) ($bits & 4)];
                foreach (['banner', 'settings', 'withdraw', 'gpc'] as $source) {
                    $before = cctTotals();
                    cctCount(1, cctRecord(1, $notices[$name], $choices, $gpc, $source));
                    $after = cctTotals();

                    $moved = array_keys(array_filter(array_map(fn (int $a, int $b): int => $a - $b, $after, $before)));
                    $expected = cctExpected($tools, $gpc, $choices, $source);
                    $case = "{$name}, gpc ".($gpc ? 'on' : 'off').', '.json_encode($choices).", {$source}";
                    expect(array_map(fn (int $k): string => array_keys($after)[$k], $moved))->toBe($expected === null ? [] : [$expected], $case)
                        ->and(array_sum($after) - array_sum($before))->toBe($expected === null ? 0 : 1, $case);
                    $checked++;
                }
            }
        }
    }

    expect($checked)->toBe(256)
        ->and(DB::connection('pgsql_admin')->table('consent_choice_daily')->pluck('day')->map(fn ($d): string => (string) $d)->all())->toBe([$today]);
});

it('counts «Đồng ý» as accepted on a website with only some groups, and under GPC', function (?array $tools, bool $gpc, array $choices, string $counted): void {
    cctCount(1, cctRecord(1, cctNotice(1, 'v1', $tools), $choices, $gpc));

    expect(array_filter(cctTotals()))->toBe([$counted => 1]);
})->with([
    // the banner's script sends false for a group without a tool
    'Analytics only: accept' => [['analytics' => ['GA4']], false, ['analytics' => true, 'ads' => false, 'functional' => false], 'accepted'],
    // and false for ads under GPC
    'both under GPC: accept' => [['analytics' => ['GA4'], 'ads' => ['Google Ads']], true, ['analytics' => true, 'ads' => false, 'functional' => false], 'accepted'],
    'both: analytics only' => [['analytics' => ['GA4'], 'ads' => ['Google Ads']], false, ['analytics' => true, 'ads' => false, 'functional' => false], 'customized'],
    // GPC leaves nothing to allow: what is stored is a refusal, whichever button it was
    'Ads only under GPC: accept' => [['ads' => ['Google Ads']], true, ['analytics' => false, 'ads' => false, 'functional' => false], 'rejected'],
    // a notice written before the banner named its tools offers nothing: any grant takes all of it
    'a notice naming no tools' => [null, false, ['analytics' => true, 'ads' => false, 'functional' => false], 'accepted'],
]);

it('files a choice under the website’s own calendar day', function (): void {
    $notice = cctNotice(1, 'v1', []);
    $yes = ['analytics' => true, 'ads' => true, 'functional' => true];

    // 23:59:59 and 00:00:00 in Hồ Chí Minh City (GMT+7, the default zone)
    cctCount(1, cctRecord(1, $notice, $yes, createdAt: '2026-12-01 16:59:59+00'));
    cctCount(1, cctRecord(1, $notice, $yes, createdAt: '2026-12-01 17:00:00+00'));

    // a website on UTC files the same instants under one day
    DB::connection('pgsql_admin')->table('site_settings')->insert(['site_id' => 2, 'group_name' => 'general', 'key' => 'timezone', 'value' => '{"tz":"UTC"}', 'created_at' => now(), 'updated_at' => now()]);
    $other = cctNotice(2, 'v1', []);
    cctCount(2, cctRecord(2, $other, $yes, createdAt: '2026-12-01 16:59:59+00'));
    cctCount(2, cctRecord(2, $other, $yes, createdAt: '2026-12-01 17:00:00+00'));

    expect(cctRows())->toBe(['1 2026-12-01 1/0/0/0', '1 2026-12-02 1/0/0/0', '2 2026-12-01 2/0/0/0']);
});

it('counts a record only of the website in context', function (): void {
    $id = cctRecord(2, cctNotice(2, 'v1', []), ['analytics' => true, 'ads' => true, 'functional' => true]);

    cctCount(1, $id);

    expect(cctRows())->toBe([]);
});

/** @param array<string, mixed> $overrides */
function cctPost(object $test, array $overrides = []): TestResponse
{
    $body = json_encode([
        'visitor_key' => CCT_KEY, 'locale' => 'vi', 'version' => 'v2', 'source' => 'banner', 'gpc' => false,
        'choices' => ['analytics' => true, 'ads' => false, 'functional' => false],
        ...$overrides,
    ], JSON_THROW_ON_ERROR);

    return $test->call('POST', 'http://a.test'.RecordConsent::PATH, [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        'CONTENT_LENGTH' => (string) strlen($body),
    ], $body);
}

it('counts each stored choice of the endpoint once, and nothing for a refused or repeated one', function (): void {
    // no tool switched on: what the pages show is the website's newest notice, which offers nothing
    cctNotice(1, 'v1', []);
    cctNotice(1, 'v2', []);

    cctPost($this)->assertNoContent();
    cctPost($this)->assertNoContent();                                            // a repeat within 10 minutes: not stored
    cctPost($this, ['source' => 'settings'])->assertNoContent();                  // the same state again
    cctPost($this, ['version' => 'v1'])->assertStatus(422);                       // an older notice
    cctPost($this, ['choices' => ['analytics' => 'yes']])->assertStatus(422);     // malformed
    cctPost($this, ['visitor_key' => 'another-visitor-key-0000', 'choices' => ['analytics' => false, 'ads' => false, 'functional' => false]])->assertNoContent();
    cctPost($this, ['source' => 'withdraw', 'choices' => ['analytics' => false, 'ads' => false, 'functional' => false]])->assertNoContent();

    expect(DB::connection('pgsql_admin')->table('consent_records')->count())->toBe(3)
        ->and(cctRows())->toBe(['1 '.cctToday().' 1/1/0/1']);
});

it('rebuilds from the records exactly what the live count wrote', function (): void {
    $yes = ['analytics' => true, 'ads' => true, 'functional' => false];
    $some = ['analytics' => true, 'ads' => false, 'functional' => false];
    $no = ['analytics' => false, 'ads' => false, 'functional' => false];
    $a = cctNotice(1, 'v1', ['analytics' => ['GA4'], 'ads' => ['Google Ads']]);
    $b = cctNotice(1, 'v2', ['analytics' => ['GA4']]);
    $c = cctNotice(2, 'v1', ['ads' => ['Google Ads']]);
    foreach ([
        [1, $a, $yes, false, 'banner', 0], [1, $a, $some, false, 'settings', 0], [1, $a, $some, true, 'banner', 3],
        [1, $b, $some, false, 'banner', 3], [1, $b, $no, false, 'withdraw', 12], [1, $a, $yes, true, 'gpc', 12],
        [1, $b, $no, false, 'banner', 89], [1, $a, $yes, false, 'banner', 95],
        [2, $c, $yes, false, 'banner', 0], [2, $c, $no, true, 'banner', 5],
    ] as [$site, $notice, $choices, $gpc, $source, $daysAgo]) {
        cctCount($site, cctRecord($site, $notice, $choices, $gpc, $source, (string) now()->subDays($daysAgo)));
    }
    $live = cctRows();

    $this->artisan('consent:reconcile-choices')
        ->expectsOutputToContain('Checked 2 site(s): 0 day(s) differed, 0 failed; rebuilt.')
        ->assertSuccessful();
    expect(cctRows())->toBe($live);

    // lost: rebuilt alike for the window (the record 95 days old is outside the 90 days and stays uncounted)
    DB::connection('pgsql_admin')->table('consent_choice_daily')->delete();
    $this->artisan('consent:reconcile-choices')->assertSuccessful();

    expect(cctRows())->toBe(array_values(array_filter($live, fn (string $row): bool => ! str_contains($row, ' '.cctToday(minusDays: 95).' '))))
        ->and(count($live))->toBe(7);
});

it('rebuilds a website on another time zone by its own days, from the first instant of its window', function (): void {
    // New York, not Hồ Chí Minh City: 23:30 and 00:30 there are one Hồ Chí Minh City day (11:30 and 12:30)
    $zone = 'America/New_York';
    DB::connection('pgsql_admin')->table('site_settings')->insert(['site_id' => 2, 'group_name' => 'general', 'key' => 'timezone', 'value' => json_encode(['tz' => $zone]), 'created_at' => now(), 'updated_at' => now()]);
    $at = fn (int $daysAgo, string $time): string => (string) DB::connection('pgsql_admin')->scalar(
        'select ((((now() at time zone ?)::date - ?::int)::timestamp + ?::interval) at time zone ?)::text',
        [$zone, $daysAgo, $time, $zone],
    );
    $notice = cctNotice(2, 'v1', []);
    $yes = ['analytics' => true, 'ads' => true, 'functional' => true];
    $no = ['analytics' => false, 'ads' => false, 'functional' => false];
    foreach ([
        [$yes, $at(3, '23:30'), 'before-window-key-00000'],   // the evening before a 3-day window starts
        [$no, $at(2, '00:30'), 'window-start-key-000000'],    // half an hour into the window
        [$yes, $at(2, '23:30'), 'evening-key-00000000000'],
        [$no, $at(1, '00:30'), 'morning-key-00000000000'],
    ] as [$choices, $createdAt, $key]) {
        cctCount(2, cctRecord(2, $notice, $choices, createdAt: $createdAt, key: $key));
    }
    $live = cctRows();

    $this->artisan('consent:reconcile-choices', ['--site' => ['2'], '--days' => 3, '--dry-run' => true])
        ->expectsOutputToContain('Checked 1 site(s): 0 day(s) differed, 0 failed; nothing changed (dry run).')
        ->assertSuccessful();

    DB::connection('pgsql_admin')->table('consent_choice_daily')->delete();
    $this->artisan('consent:reconcile-choices', ['--site' => ['2'], '--days' => 3])->assertSuccessful();

    expect($live)->toBe([
        '2 '.cctToday($zone, 3).' 1/0/0/0',
        '2 '.cctToday($zone, 2).' 1/1/0/0',
        '2 '.cctToday($zone, 1).' 0/1/0/0',
    ])
        // the day before the window is not rebuilt
        ->and(cctRows())->toBe(array_slice($live, 1));
});

it('previews without locking the tally, so a choice being counted meanwhile never waits for it; the real run still locks', function (): void {
    $notice = cctNotice(1, 'v1', []);
    cctCount(1, cctRecord(1, $notice, ['analytics' => true, 'ads' => true, 'functional' => true]));
    $admin = DB::connection('pgsql_admin');

    // another session holds today's row, as a choice being counted does until its request ends
    $admin->beginTransaction();
    try {
        $admin->select('select 1 from consent_choice_daily where site_id = 1 and day = ?::date for update', [cctToday()]);
        $rebuild = fn (bool $dryRun) => app(Tenancy::class)->enter(1, function () use ($dryRun): array {
            DB::statement("set local lock_timeout = '500ms'");

            return app(ConsentChoiceTally::class)->rebuild(90, $dryRun);
        });

        expect($rebuild(true))->toBe([])
            ->and(fn () => $rebuild(false))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $admin->rollBack();
    }
});

it('previews with --dry-run and changes nothing, then sets each day of the window to what the records say', function (): void {
    $notice = cctNotice(1, 'v1', []);
    $yes = ['analytics' => true, 'ads' => true, 'functional' => true];
    cctCount(1, cctRecord(1, $notice, $yes, createdAt: (string) now()->subDays(2)));
    cctCount(1, cctRecord(1, $notice, $yes, key: 'second-visitor-key-0000'));
    $admin = DB::connection('pgsql_admin');
    $admin->table('consent_choice_daily')->where('day', cctToday())->update(['accepted' => 5, 'rejected' => 1]);   // drifted
    $admin->table('consent_choice_daily')->insert(['site_id' => 1, 'day' => cctToday(minusDays: 7), 'customized' => 4]);   // a day with no record
    $admin->table('consent_choice_daily')->insert(['site_id' => 1, 'day' => cctToday(minusDays: 120), 'customized' => 9]); // outside the window
    $before = cctRows();

    $this->artisan('consent:reconcile-choices', ['--dry-run' => true])
        ->expectsOutputToContain('Site 1 '.cctToday().': stored 5/1/0/0, records 1/0/0/0')
        ->expectsOutputToContain('Site 1 '.cctToday(minusDays: 7).': stored 0/0/4/0, records 0/0/0/0')
        ->expectsOutputToContain('Checked 2 site(s): 2 day(s) differed, 0 failed; nothing changed (dry run).')
        ->assertSuccessful();
    expect(cctRows())->toBe($before);

    $this->artisan('consent:reconcile-choices')
        ->expectsOutputToContain('Checked 2 site(s): 2 day(s) differed, 0 failed; rebuilt.')
        ->assertSuccessful();
    expect(cctRows())->toBe([
        '1 '.cctToday(minusDays: 120).' 0/0/9/0',
        '1 '.cctToday(minusDays: 2).' 1/0/0/0',
        '1 '.cctToday().' 1/0/0/0',
    ]);

    $this->artisan('consent:reconcile-choices', ['--dry-run' => true])
        ->expectsOutputToContain('Checked 2 site(s): 0 day(s) differed, 0 failed; nothing changed (dry run).')
        ->assertSuccessful();
});

it('rebuilds only the websites named, and only the days asked for', function (): void {
    $yes = ['analytics' => true, 'ads' => true, 'functional' => true];
    cctRecord(1, cctNotice(1, 'v1', []), $yes, createdAt: (string) now()->subDays(10));
    cctRecord(2, cctNotice(2, 'v1', []), $yes);

    $this->artisan('consent:reconcile-choices', ['--site' => ['2'], '--days' => 5])
        ->expectsOutputToContain('Checked 1 site(s): 1 day(s) differed, 0 failed; rebuilt.')
        ->assertSuccessful();
    $this->artisan('consent:reconcile-choices', ['--site' => ['1'], '--days' => 5])
        ->expectsOutputToContain('Checked 1 site(s): 0 day(s) differed, 0 failed')
        ->assertSuccessful();

    expect(cctRows())->toBe(['2 '.cctToday().' 1/0/0/0']);
});

it('rebuilds as the app inside each website', function (): void {
    cctRecord(1, cctNotice(1, 'v1', []), ['analytics' => true, 'ads' => true, 'functional' => true]);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, 'consent_choice_daily')) {
            $statements[] = [$query->connectionName, DB::connection($query->connectionName)->transactionLevel() >= 1];
        }
    });

    $this->artisan('consent:reconcile-choices', ['--site' => ['1']])->assertSuccessful();

    expect($statements)->not->toBeEmpty()
        ->and(array_unique($statements, SORT_REGULAR))->toBe([[DB::getDefaultConnection(), true]])
        ->and(DB::getDefaultConnection())->not->toBe('pgsql_admin');
});

it('gives the shares of the last 30 website days in whole percents that add up to 100, withdrawals apart', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('consent_choice_daily')->insert([
        ['site_id' => 1, 'day' => cctToday(), 'accepted' => 1, 'rejected' => 1, 'customized' => 0, 'withdrawn' => 5],
        ['site_id' => 1, 'day' => cctToday(minusDays: 29), 'accepted' => 0, 'rejected' => 0, 'customized' => 1, 'withdrawn' => 0],
        ['site_id' => 1, 'day' => cctToday(minusDays: 30), 'accepted' => 50, 'rejected' => 0, 'customized' => 0, 'withdrawn' => 0],  // 31st day: out
        ['site_id' => 2, 'day' => cctToday(), 'accepted' => 70, 'rejected' => 0, 'customized' => 0, 'withdrawn' => 0],             // another website
    ]);
    $shares = fn (int $site): array => app(Tenancy::class)->enter($site, fn () => app(ConsentChoiceTally::class)->shares(30));

    // a third each: the remainders tie, so the first in order takes the spare point
    expect($shares(1))->toBe(['total' => 3, 'accepted' => 34, 'rejected' => 33, 'customized' => 33])
        ->and($shares(2))->toBe(['total' => 70, 'accepted' => 100, 'rejected' => 0, 'customized' => 0]);

    $admin->table('consent_choice_daily')->delete();
    expect($shares(1))->toBe(['total' => 0, 'accepted' => 0, 'rejected' => 0, 'customized' => 0]);

    $admin->table('consent_choice_daily')->insert(['site_id' => 1, 'day' => cctToday(), 'accepted' => 2, 'rejected' => 1, 'customized' => 4, 'withdrawn' => 0]);
    // 28.57 / 14.29 / 57.14 → 29 / 14 / 57
    expect($shares(1))->toBe(['total' => 7, 'accepted' => 29, 'rejected' => 14, 'customized' => 57]);
});

it('can bucket a day in every time zone a website may choose, so no zone makes a consent save fail', function (): void {
    // A website's zone is any PHP identifier (SiteTime::zoneFrom); the tally buckets the day in
    // PostgreSQL (AT TIME ZONE). A zone PHP knows and the database's tzdata does not would make the
    // count, and with it the stored choice, fail.
    $known = array_map(
        fn (object $r): string => (string) $r->name,
        DB::connection('pgsql_admin')->select('select name from pg_timezone_names'),
    );

    expect(array_values(array_diff(DateTimeZone::listIdentifiers(), $known)))->toBe([]);
});
