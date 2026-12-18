<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/*
 * consent:prune — consent records are kept 36 months, then removed website by website as the app's
 * role (RLS and the RESTRICTIVE delete policy still decide), in batches; a banner text past 36 months
 * goes too once no record points at it and a newer text of its language exists. Scheduled daily.
 */

beforeEach(function (): void {
    seedTenancy();
});

function cprNotice(int $siteId, string $version, string $createdAt, string $locale = 'vi'): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_notices')->insertGetId([
        'site_id' => $siteId, 'locale' => $locale, 'version' => $version, 'text' => '{"title":"x"}', 'created_at' => $createdAt,
    ]);
}

function cprRecord(int $siteId, int $noticeId, string $createdAt, string $key): int
{
    return (int) DB::connection('pgsql_admin')->table('consent_records')->insertGetId([
        'site_id' => $siteId, 'visitor_key' => str_pad($key, 22, '0'), 'notice_id' => $noticeId,
        'choices' => '{"analytics":true,"ads":true,"functional":true}', 'gpc' => false, 'source' => 'banner', 'created_at' => $createdAt,
    ]);
}

/** @return list<string> */
function cprKeys(): array
{
    return array_map(fn (object $r): string => rtrim($r->visitor_key, '0').'@'.$r->site_id, DB::connection('pgsql_admin')->select('select visitor_key, site_id from consent_records order by site_id, visitor_key'));
}

it('removes the records past 36 months on every website and keeps the rest', function (): void {
    $past = (string) now()->subMonths(36)->subDay();
    $kept = (string) now()->subMonths(36)->addDay();
    foreach ([1, 2] as $site) {
        $notice = cprNotice($site, 'v1', (string) now()->subMonths(48));
        cprRecord($site, $notice, $past, 'old');
        cprRecord($site, $notice, $kept, 'live');
        cprRecord($site, $notice, (string) now(), 'new');
    }

    $this->artisan('consent:prune')
        ->expectsOutputToContain('Removed 2 consent record(s) and 0 unused notice(s) older than 36 months on 2 site(s), 0 failed.')
        ->assertSuccessful();

    expect(cprKeys())->toBe(['live@1', 'new@1', 'live@2', 'new@2']);
});

it('works through a website’s old records a batch at a time until none is left', function (): void {
    $notice = cprNotice(1, 'v1', (string) now()->subMonths(48));
    $other = cprNotice(1, 'v2', (string) now()->subMonths(40));
    foreach (range(1, 5) as $i) {
        cprRecord(1, $notice, (string) now()->subMonths(37), "a{$i}");
        cprRecord(1, $other, (string) now()->subMonths(37), "b{$i}");
    }
    cprRecord(1, $other, (string) now(), 'keep');

    $this->artisan('consent:prune', ['--batch' => 3])
        ->expectsOutputToContain('Removed 10 consent record(s)')
        ->assertSuccessful();

    expect(cprKeys())->toBe(['keep@1']);
});

it('removes a banner text past 36 months only when nothing points at it and a newer one of its language exists', function (): void {
    $old = (string) now()->subMonths(40);
    $gone = cprNotice(1, 'gone', $old);                       // old, unreferenced once its record goes, superseded
    cprRecord(1, $gone, (string) now()->subMonths(37), 'expired');
    $stillUsed = cprNotice(1, 'used', $old);                  // old, superseded, but a live record points at it
    cprRecord(1, $stillUsed, (string) now()->subMonths(30), 'used');
    cprNotice(1, 'current', $old, 'en');                      // old and unreferenced, but still the current English text
    cprNotice(1, 'young', (string) now()->subMonths(2));       // the current Vietnamese text
    cprNotice(1, 'unused-young', (string) now()->subMonths(1), 'zh');

    $this->artisan('consent:prune')
        ->expectsOutputToContain('Removed 1 consent record(s) and 1 unused notice(s)')
        ->assertSuccessful();

    expect(DB::connection('pgsql_admin')->table('consent_notices')->orderBy('id')->pluck('version')->all())
        ->toBe(['used', 'current', 'young', 'unused-young']);
});

it('keeps a website’s newest own text however many platform versions came after it', function (): void {
    $old = (string) now()->subMonths(40);
    cprNotice(1, 'own-old', $old);                            // superseded by the website's newer own text
    cprNotice(1, 'own', $old);                                // the words the website's pages still show
    cprNotice(1, 'default-aaaaaaaaaaaa', $old);               // a platform version (another set of tools), superseded
    cprNotice(1, 'default-bbbbbbbbbbbb', (string) now()->subMonths(39));

    $this->artisan('consent:prune')
        ->expectsOutputToContain('Removed 0 consent record(s) and 2 unused notice(s)')
        ->assertSuccessful();

    expect(DB::connection('pgsql_admin')->table('consent_notices')->orderBy('id')->pluck('version')->all())
        ->toBe(['own', 'default-bbbbbbbbbbbb']);
});

it('runs as the app inside each website, so the delete policy still guards the live rows', function (): void {
    $notice = cprNotice(1, 'v1', (string) now()->subMonths(48));
    cprRecord(1, $notice, (string) now()->subMonths(37), 'old');
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, 'delete from consent_records')) {
            $statements[] = [$query->connectionName, DB::connection($query->connectionName)->transactionLevel()];
        }
    });

    $this->artisan('consent:prune')->assertSuccessful();

    // the app's own connection (app_user), inside the website's transaction — never the migration role
    // (one statement per website: two websites)
    expect($statements)->toBe([[DB::getDefaultConnection(), 1], [DB::getDefaultConnection(), 1]])
        ->and(DB::getDefaultConnection())->not->toBe('pgsql_admin');
});

it('is scheduled daily', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e): bool => str_contains((string) $e->command, 'consent:prune'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('45 3 * * *');
});

it('removes the daily choice tallies older than 90 website days on every website, in the same sweep', function (): void {
    $admin = DB::connection('pgsql_admin');
    $day = fn (int $ago): string => (string) $admin->scalar("select ((now() at time zone 'Asia/Ho_Chi_Minh')::date - ?::int)::text", [$ago]);
    foreach ([1, 2] as $site) {
        foreach ([91, 90, 89, 0] as $ago) {
            $admin->table('consent_choice_daily')->insert(['site_id' => $site, 'day' => $day($ago), 'accepted' => $ago]);
        }
    }

    $this->artisan('consent:prune')
        ->expectsOutputToContain('Removed 0 consent record(s) and 0 unused notice(s) older than 36 months on 2 site(s), 0 failed.')
        ->expectsOutputToContain('Removed 4 daily choice tally row(s) older than 90 days.')
        ->assertSuccessful();

    // the last 90 website days, today included, stay
    expect($admin->table('consent_choice_daily')->orderBy('site_id')->orderBy('day')->get(['site_id', 'accepted'])->map(fn (object $r): string => "{$r->site_id}:{$r->accepted}")->all())
        ->toBe(['1:89', '1:0', '2:89', '2:0']);
});

it('counts the 90 days of the tallies in each website’s own time zone', function (): void {
    $admin = DB::connection('pgsql_admin');
    // a zone whose date differs from Hồ Chí Minh City's right now (each of the two does for part of the day, together always)
    $zone = (bool) $admin->scalar("select (now() at time zone 'Pacific/Pago_Pago')::date <> (now() at time zone 'Asia/Ho_Chi_Minh')::date")
        ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati';
    $admin->table('site_settings')->insert(['site_id' => 2, 'group_name' => 'general', 'key' => 'timezone', 'value' => json_encode(['tz' => $zone]), 'created_at' => now(), 'updated_at' => now()]);
    $day = fn (int $ago): string => (string) $admin->scalar('select ((now() at time zone ?)::date - ?::int)::text', [$zone, $ago]);
    foreach ([91, 90, 89, 0] as $ago) {
        $admin->table('consent_choice_daily')->insert(['site_id' => 2, 'day' => $day($ago), 'accepted' => $ago]);
    }

    $this->artisan('consent:prune')
        ->expectsOutputToContain('Removed 2 daily choice tally row(s) older than 90 days.')
        ->assertSuccessful();

    expect($admin->table('consent_choice_daily')->orderBy('day')->pluck('accepted')->all())->toBe([89, 0]);
});
