<?php

declare(strict_types=1);

use App\Modules\Monitoring\Console\SendDailySummary;
use App\Modules\Monitoring\Support\DayWindow;
use App\Modules\Monitoring\Support\NoticeMailer;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * Every morning at 08:00 Vietnam time the operator gets one summary of the counting day that just
 * closed (08:00 to 08:00 — the same day the counters use): each fault with its count and the number
 * of sites it hit, the failed jobs still waiting per job class, and the scheduled commands that
 * failed, plus the server disk once it is fuller than the warning level. Nothing to say = no mail. A data-free heartbeat ping every 5 minutes, only when its
 * address is configured, proves from outside that the scheduler is alive.
 */

function monitoringSummaryFault(): RuntimeException
{
    return new RuntimeException('summary fault for khach@example.com');
}

function monitoringScheduled(string $needle): ?ScheduledEvent
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains((string) $event->command, $needle)) {
            return $event;
        }
    }

    return null;
}

/**
 * Leads of a website, newest first, each $step minutes before $newest, with the given statuses
 * (written past RLS so the test controls created_at).
 *
 * @param  list<string>  $statuses
 */
function spamLeads(int $site, array $statuses, Carbon $newest, int $step = 5): void
{
    $admin = DB::connection('pgsql_admin');
    $form = $admin->table('forms')->where('site_id', $site)->where('key', 'contact')->value('id')
        ?? $admin->table('forms')->insertGetId(['site_id' => $site, 'ulid' => (string) Str::ulid(), 'key' => 'contact', 'name' => '{}', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    foreach ($statuses as $i => $status) {
        $at = $newest->copy()->subMinutes($i * $step);
        $admin->table('form_submissions')->insert([
            'site_id' => $site, 'ulid' => (string) Str::ulid(), 'form_id' => $form, 'status' => $status,
            'is_spam' => $status === 'spam', 'created_at' => $at, 'updated_at' => $at,
        ]);
    }
}

/** The summary mail's text after running it at 08:00:30 Vietnam time on 10/10/2026, or null when none was sent. */
function summaryTextAtMorning(): ?string
{
    test()->travelTo(Carbon::parse('2026-10-10 01:00:30', 'UTC'));
    $before = count(monitoringMails());
    test()->artisan('monitoring:summary')->assertSuccessful();
    $mails = array_slice(monitoringMails(), $before);

    return $mails === [] ? null : (string) $mails[0]->getTextBody();
}

beforeEach(function (): void {
    seedTenancy();
    $this->monitoringPrefix = enableMonitoring();
    config(['monitoring.disk.warn_percent' => 101]); // the runner's own disk never decides a test; the disk tests set it
    DB::connection('pgsql_admin')->table('failed_jobs')->delete();
    DB::connection('pgsql_admin')->statement('truncate form_submissions, forms restart identity cascade');
});

afterEach(function (): void {
    forgetMonitoringKeys($this->monitoringPrefix);
    DB::connection('pgsql_admin')->table('failed_jobs')->delete();
});

it('is scheduled at 08:00 Vietnam time while the app clock stays UTC', function (): void {
    $event = monitoringScheduled('monitoring:summary');

    expect(config('app.timezone'))->toBe('UTC')
        ->and($event)->not->toBeNull()
        ->and($event?->expression)->toBe('0 8 * * *')
        ->and($event?->timezone)->toBe('Asia/Ho_Chi_Minh');
});

it('deletes the failed jobs older than 30 days every night, and only those', function (): void {
    $event = monitoringScheduled('queue:prune-failed');
    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('50 3 * * *')
        ->and($event?->timezone)->toBe('UTC')
        ->and($event?->withoutOverlapping)->toBeTrue();
    foreach (['old' => now()->subDays(31), 'kept' => now()->subDays(29)] as $queue => $at) {
        DB::connection('pgsql_admin')->table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => $queue, 'payload' => '{}', 'exception' => 'x', 'failed_at' => $at,
        ]);
    }

    // the command exactly as it is scheduled
    $this->artisan((string) Str::after((string) $event?->command, "'artisan' "))->assertSuccessful();

    expect(DB::connection('pgsql_admin')->table('failed_jobs')->whereIn('queue', ['old', 'kept'])->pluck('queue')->all())->toBe(['kept']);
});

it('counts the day from 08:00 to 08:00 Vietnam time', function (): void {
    $window = app(DayWindow::class);

    expect($window->id(Carbon::parse('2026-10-10 00:59:59', 'UTC')))->toBe('20261009')  // 07:59:59 in Vietnam
        ->and($window->id(Carbon::parse('2026-10-10 01:00:00', 'UTC')))->toBe('20261010') // 08:00:00 in Vietnam
        ->and($window->previous(Carbon::parse('2026-10-10 01:00:30', 'UTC')))->toBe('20261009');
});

it('sums up the day that just closed: faults, sites hit, failed jobs and failed commands', function (): void {
    $this->travelTo(Carbon::parse('2026-10-09 05:00:00', 'UTC')); // 12:00 in Vietnam

    app(CurrentSite::class)->setId(1);
    report(monitoringSummaryFault());
    report(monitoringSummaryFault());
    app(CurrentSite::class)->setId(2);
    report(monitoringSummaryFault());
    app(CurrentSite::class)->clear();

    $task = new ScheduledEvent(app(CacheEventMutex::class), "'php' 'artisan' domains:recheck");
    event(new ScheduledTaskFailed($task, $e = new Exception('exit code 1')));
    report($e);

    DB::connection('pgsql_admin')->table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => json_encode(['displayName' => 'App\\Jobs\\SendInvoice', 'data' => ['command' => 'O:8:"secret";khach@example.com']]),
        'exception' => 'RuntimeException: card 4111111111111111 declined for khach@example.com',
        'failed_at' => now(),
    ]);

    $this->travelTo(Carbon::parse('2026-10-10 01:00:30', 'UTC')); // 08:00:30 in Vietnam
    $before = count(monitoringMails());
    $this->artisan('monitoring:summary')->assertSuccessful();

    $mails = array_slice(monitoringMails(), $before);
    expect($mails)->toHaveCount(1);
    $text = (string) $mails[0]->getSubject()."\n".$mails[0]->getTextBody();

    expect((string) $mails[0]->getSubject())->toContain('09/10/2026')
        ->and($text)->toContain('3 lần')
        ->toContain('2 website')
        ->toContain('RuntimeException')
        ->toContain('App\\Jobs\\SendInvoice')
        ->toContain('domains:recheck')
        ->not->toContain('khach@example.com')
        ->not->toContain('4111111111111111')
        ->not->toContain('secret');
});

it('sends no summary when the day was quiet', function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 01:00:30', 'UTC'));

    $this->artisan('monitoring:summary')->assertSuccessful();

    expect(monitoringMails())->toBe([]);
});

it('pings the heartbeat with a bare GET every 5 minutes, only when its address is set', function (): void {
    Http::fake();
    $event = monitoringScheduled('monitoring:heartbeat');

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('*/5 * * * *')
        ->and($event?->filtersPass(app()))->toBeFalse();

    $this->artisan('monitoring:heartbeat')->assertSuccessful();
    Http::assertNothingSent();

    config(['monitoring.heartbeat_url' => 'https://hc.example.test/ping/abc']);

    expect($event?->filtersPass(app()))->toBeTrue();
    $this->artisan('monitoring:heartbeat')->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://hc.example.test/ping/abc'
        && $request->method() === 'GET'
        && $request->body() === '');
    Http::assertSentCount(1);
});

it('warns about a full server disk even on a quiet day, with how full and how much is free', function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 01:00:30', 'UTC'));
    config(['monitoring.disk.warn_percent' => 0]); // any disk is "full" at 0%

    $this->artisan('monitoring:summary')->assertSuccessful();

    $mails = monitoringMails();
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getTextBody())->toMatch('/Ổ đĩa máy chủ đã dùng \d{1,3}%, còn trống [\d.]+ GB/u');
});

it('says nothing about the disk while it is below the warning level', function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 01:00:30', 'UTC'));
    config(['monitoring.disk.warn_percent' => 100]);

    $this->artisan('monitoring:summary')->assertSuccessful();

    expect(monitoringMails())->toBe([]);
});

it('lists a website whose last 10 leads are all spam when the newest came in the closed day', function (): void {
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    $text = summaryTextAtMorning();

    expect($text)->not->toBeNull()
        ->and($text)->toContain('a.test')
        ->toContain("\n- a.test: thư rác mới nhất ngày 09/10/2026")
        ->toContain('10 khách liên hệ gần nhất');
});

it('does not list a website with a real lead among its last 10', function (): void {
    spamLeads(1, ['new', ...array_fill(0, 9, 'spam')], Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    expect(summaryTextAtMorning())->toBeNull();
});

it('does not list a website with fewer than 10 leads', function (): void {
    spamLeads(1, array_fill(0, 9, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    expect(summaryTextAtMorning())->toBeNull();
});

it('leaves leads held past the hourly ceiling out of the ten: they neither cause the report nor silence it', function (int $spam, bool $told): void {
    spamLeads(1, array_fill(0, $spam + 1, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    $admin = DB::connection('pgsql_admin');
    $newest = $admin->table('form_submissions')->where('site_id', 1)->orderByDesc('created_at')->orderByDesc('ulid')->value('id');
    $admin->table('form_submissions')->where('id', $newest)->update(['is_held' => true]);

    expect(str_contains(summaryTextAtMorning() ?? '', 'a.test'))->toBe($told);
})->with([
    'nine judged spam and one held' => [9, false],
    'ten judged spam and one held' => [10, true],
]);

it('does not repeat a website whose newest spam lead is older than the closed day', function (): void {
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-08 10:00:00', 'UTC'));

    expect(summaryTextAtMorning())->toBeNull();
});

it('lists only the website that is all spam, by its primary host', function (): void {
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    spamLeads(2, ['spam', 'read', ...array_fill(0, 8, 'spam')], Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    $text = summaryTextAtMorning();

    expect($text)->toContain('a.test')->not->toContain('b.test');
});

it('ignores leads in the Trash when it takes a website\'s last 10', function (): void {
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    spamLeads(1, ['new'], Carbon::parse('2026-10-09 11:00:00', 'UTC'));
    DB::connection('pgsql_admin')->table('form_submissions')->where('status', 'new')->update(['deleted_at' => now()]);

    expect(summaryTextAtMorning())->toContain('a.test');
});

it('lists the whole line of a spam-only website: host and the date of its newest spam lead', function (): void {
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    expect(summaryTextAtMorning())->toContain("\n- a.test: thư rác mới nhất ngày 09/10/2026");
});

it('labels a website without a primary domain by its name', function (): void {
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->delete();
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    expect(summaryTextAtMorning())->toContain("\n- A: thư rác mới nhất ngày 09/10/2026");
});

it('takes only the newest 10 leads: older real leads do not hide a spam-only run', function (): void {
    spamLeads(1, ['new'], Carbon::parse('2026-10-09 03:00:00', 'UTC')); // stored first, so an unordered read would pick it up
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    expect(summaryTextAtMorning())->toContain('a.test');
});

it('judges the day by the newest lead, not the oldest of the last 10', function (): void {
    // newest at 09:00 Vietnam time on the closed day, the 10th newest at midnight Vietnam time, before the day began
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 02:00:00', 'UTC'), 60);

    expect(summaryTextAtMorning())->toContain("\n- a.test: thư rác mới nhất ngày 09/10/2026");
});

it('names at most the cap of spam-only websites and counts the rest in one line', function (): void {
    $admin = DB::connection('pgsql_admin');
    $total = SendDailySummary::SPAM_SITE_LIMIT + 2;

    for ($id = 3; $id <= $total; $id++) {
        $admin->table('sites')->insert([
            'ulid' => sprintf('SITEX%021d', $id), 'tenant_id' => 1, 'code' => sprintf('x%05d', $id),
            'name' => sprintf('Site %02d', $id), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    for ($id = 1; $id <= $total; $id++) {
        spamLeads($id, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    }

    $text = (string) summaryTextAtMorning();

    expect(preg_match_all('/^- .+: thư rác mới nhất ngày /mu', $text))->toBe(SendDailySummary::SPAM_SITE_LIMIT)
        ->and($text)->toContain('… và 2 website khác.')
        ->toContain('Site 20')
        ->not->toContain('Site 21');
});

it('adds no «và … website khác» line when the spam-only websites are exactly the cap', function (): void {
    $admin = DB::connection('pgsql_admin');

    for ($id = 3; $id <= SendDailySummary::SPAM_SITE_LIMIT; $id++) {
        $admin->table('sites')->insert([
            'ulid' => sprintf('SITEX%021d', $id), 'tenant_id' => 1, 'code' => sprintf('x%05d', $id),
            'name' => sprintf('Site %02d', $id), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    for ($id = 1; $id <= SendDailySummary::SPAM_SITE_LIMIT; $id++) {
        spamLeads($id, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    }

    $text = (string) summaryTextAtMorning();

    expect(preg_match_all('/^- .+: thư rác mới nhất ngày /mu', $text))->toBe(SendDailySummary::SPAM_SITE_LIMIT)
        ->and($text)->not->toContain('website khác');
});

it('leaves the spam section out of a mail sent for another reason when no website is spam-only', function (): void {
    config(['monitoring.disk.warn_percent' => 0]);
    spamLeads(1, ['new', ...array_fill(0, 9, 'spam')], Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    $text = (string) summaryTextAtMorning();

    expect($text)->toContain('Ổ đĩa máy chủ')
        ->not->toContain('khách liên hệ gần nhất');
});

it('keeps listing the other websites when reading one website fails', function (): void {
    spamLeads(1, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));
    spamLeads(2, array_fill(0, 10, 'spam'), Carbon::parse('2026-10-09 10:00:00', 'UTC'));

    // a failed statement right before site 1's read aborts that site's transaction, so the read itself fails in SQL
    $failed = false;
    DB::beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$failed): void {
        if (! $failed && $connection->getName() !== 'pgsql_admin' && str_contains($sql, 'form_submissions') && ($bindings[0] ?? null) === 1) {
            $failed = true;
            try {
                $connection->statement('select 1 / 0');
            } catch (QueryException) {
                // the transaction is now aborted: the read that follows fails
            }
        }
    });

    $text = (string) summaryTextAtMorning();

    expect($text)->toContain('b.test')->not->toContain('a.test');
});

it('adds one line on the background bot check of the day before, and sends no mail for it alone', function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 01:00:30', 'UTC'));
    $counts = app(BotCheckCounts::class);
    $keys = ['botcheck:20261009', 'botcheck:20261009:all'];
    Redis::del(...$keys);
    $this->travelTo(Carbon::parse('2026-10-09 05:00:00', 'UTC'));
    $counts->add(1, 'contact', ['verified']);
    $counts->add(1, 'contact', ['missing']);
    $counts->add(null, 'login', ['verified', 'passed']);

    expect(summaryTextAtMorning())->toBeNull();

    $this->travelTo(Carbon::parse('2026-10-09 05:00:00', 'UTC'));
    report(monitoringSummaryFault());
    $line = app(NoticeMailer::class)->t('monitoring.mail.summary.bot_check', ['forms' => '2', 'forms_refused' => '1', 'signins' => '1', 'signins_refused' => '0']);
    expect(summaryTextAtMorning())->toContain($line);
    Redis::del(...$keys);
});
