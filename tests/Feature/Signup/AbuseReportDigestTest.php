<?php

declare(strict_types=1);

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Signup\Console\SendAbuseReportDigest;
use App\Modules\Signup\Notifications\AbuseReportDigestNotification;
use App\Modules\Signup\Notifications\AbuseReportNotification;
use App\Modules\Signup\Support\AbuseReportDigestMark;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Signup\Support\AbuseReports;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * The morning mail about the abuse reports no mail told of: whole calendar days of the staff (Vietnam),
 * each report in one such mail whether the run is on time, late, missed or repeated, and in the next one when
 * its mail was given up on.
 */

/** 08:35 on 24/12/2026 in Vietnam; the days told of end at its midnight, 17:00 UTC on the 23rd. */
const ARD_MORNING = '2026-12-24 01:35:00+00:00';

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
    config(['support.mailbox' => 'hotro@platform.test']);
    ardClear();
    seedPlatformOutbox();
    $this->travelTo(CarbonImmutable::parse(ARD_MORNING));
});

afterEach(fn () => ardClear());

function ardClear(): void
{
    DB::connection('pgsql_admin')->statement('truncate abuse_reports restart identity');
    DB::connection('pgsql_admin')->table('platform_settings')->whereIn('group_name', ['abuse_reports', 'email', PlatformBrand::GROUP])->delete();
    app(PlatformBrand::class)->forget();
}

/** @param  array<string, mixed>  $overrides */
function ardReport(string $at, array $overrides = []): void
{
    DB::table('abuse_reports')->insert($overrides + [
        'ulid' => (string) Str::ulid(), 'site_id' => 1, 'website_host' => 'a.test', 'kind' => 'fraud', 'description' => null,
        'locale' => 'vi', 'is_mailed' => false, 'created_at' => CarbonImmutable::parse($at),
    ]);
}

/** Runs the command and returns the mails it sent. @return list<AbuseReportDigestNotification> */
function ardRun(): array
{
    Notification::fake();
    test()->artisan('abuse-reports:digest')->assertSuccessful();
    $sent = [];
    foreach (Notification::sentNotifications() as $notifiables) {
        foreach ($notifiables as $classes) {
            foreach ($classes[AbuseReportDigestNotification::class] ?? [] as $entry) {
                $sent[] = $entry['notification'];
            }
        }
    }

    return $sent;
}

it('tells of every report no mail told of, per website, and of no other', function (): void {
    foreach (range(1, 5) as $n) {
        ardReport("2026-12-23 0{$n}:00:00+00:00", ['description' => 'Lần '.$n]);
    }
    ardReport('2026-12-23 06:00:00+00:00', ['kind' => 'other']);
    ardReport('2026-12-23 16:59:59+00:00', ['site_id' => null, 'website_host' => 'gone.test', 'kind' => 'malware']);
    ardReport('2026-12-23 07:00:00+00:00', ['description' => 'có thư riêng', 'is_mailed' => true]);
    ardReport('2026-12-23 17:00:00+00:00', ['description' => 'hôm nay']);

    $this->artisan('abuse-reports:digest')->expectsOutput('Told of 7 abuse report(s).')->assertSuccessful();

    Notification::assertSentOnDemandTimes(AbuseReportDigestNotification::class, 1);
    Notification::assertSentOnDemand(AbuseReportDigestNotification::class, function (AbuseReportDigestNotification $mail, array $channels, AnonymousNotifiable $to): bool {
        expect($to->routes['mail'])->toBe('hotro@platform.test')
            ->and($mail->locale)->toBe('vi')
            ->and([$mail->websiteCount, $mail->reports])->toBe([2, 7])
            ->and(array_column($mail->websites, 'website'))->toBe(['a.test', 'gone.test'])
            ->and($mail->websites[0]['kinds'])->toEqualCanonicalizing(['fraud' => 5, 'other' => 1])
            ->and(array_column($mail->websites[0]['texts'], 'text'))->toBe(['Lần 5', 'Lần 4', 'Lần 3'])
            ->and($mail->websites[1]['texts'])->toBe([]);

        return true;
    });
});

it('tells of each report once, however often it runs', function (): void {
    ardReport('2026-12-23 03:00:00+00:00');
    ardReport('2026-12-24 01:00:00+00:00', ['kind' => 'other']); // this morning

    expect(ardRun())->toHaveCount(1)->and(ardRun())->toBe([]);

    $this->travelTo(CarbonImmutable::parse(ARD_MORNING)->addHours(9)); // late in the same day
    expect(ardRun())->toBe([]);

    $this->travelTo(CarbonImmutable::parse(ARD_MORNING)->addDay());
    $next = ardRun();
    expect($next)->toHaveCount(1)->and($next[0]->reports)->toBe(1)->and($next[0]->websites[0]['kinds'])->toBe(['other' => 1]);
});

it('makes up for the days a run was missed', function (): void {
    expect(ardRun())->toBe([]);
    ardReport('2026-12-24 05:00:00+00:00');
    ardReport('2026-12-25 05:00:00+00:00');
    ardReport('2026-12-26 05:00:00+00:00');

    $this->travelTo(CarbonImmutable::parse(ARD_MORNING)->addDays(3)->addHours(5));
    $mails = ardRun();
    expect($mails)->toHaveCount(1)->and($mails[0]->reports)->toBe(3);
});

it('sends nothing when every report had its mail', function (): void {
    ardReport('2026-12-23 03:00:00+00:00', ['is_mailed' => true]);

    expect(ardRun())->toBe([]);
});

it('tells of a report whose own mail failed all its tries, also when its day was told already', function (bool $told): void {
    ardReport('2026-12-23 03:00:00+00:00', ['ulid' => $code = (string) Str::ulid(), 'is_mailed' => true, 'description' => 'Trang giả', 'reporter_email' => 'lan@example.com']);
    $before = (array) DB::table('abuse_reports')->first();
    if ($told) {
        expect(ardRun())->toBe([]);
    }

    $mail = new AbuseReportNotification($code, 'a.test', AbuseReportKind::Fraud, 'Trang giả', 'lan@example.com', CarbonImmutable::parse('2026-12-23 03:00:00+00:00'), false);
    $mail->failed(new RuntimeException('outbox down'));
    $mail->failed(new RuntimeException('outbox down')); // run again by hand, and failed again

    // the same report, as one no mail told of
    expect(DB::table('abuse_reports')->count())->toBe(1);
    $after = (array) DB::table('abuse_reports')->first();
    expect($after['is_mailed'])->toBeFalse()
        ->and(array_diff_key($after, ['id' => 0, 'is_mailed' => 0]))->toBe(array_diff_key($before, ['id' => 0, 'is_mailed' => 0]));

    $mails = ardRun();
    expect($mails)->toHaveCount(1)->and($mails[0]->websites[0]['texts'][0]['code'])->toBe($code)
        ->and(ardRun())->toBe([]);
})->with(['before the morning mail' => [false], 'after it' => [true]]);

it('tells again of the reports of a morning mail that failed all its tries', function (): void {
    ardReport('2026-12-22 03:00:00+00:00');
    $first = ardRun()[0];
    expect(ardRun())->toBe([]);
    $first->failed(new RuntimeException('outbox down'));
    expect(ardRun()[0]->reports)->toBe(1);

    $this->travelTo(CarbonImmutable::parse(ARD_MORNING)->addDay());
    ardReport('2026-12-24 03:00:00+00:00', ['kind' => 'other']);
    $second = ardRun()[0];
    expect($second->reports)->toBe(1);
    $second->failed(new RuntimeException('outbox down'));

    // only what that mail was about, not what the one before it told
    $again = ardRun();
    expect($again)->toHaveCount(1)->and($again[0]->websites[0]['kinds'])->toBe(['other' => 1])
        ->and(ardRun())->toBe([]);
});

it('waits while the mark is being moved, the very first time included, and a second run has nothing left to tell', function (): void {
    ardReport('2026-12-23 03:00:00+00:00');
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    try {
        $other->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [AbuseReportDigestMark::LOCK]);
        expect(fn () => DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '300ms'");
            $this->artisan('abuse-reports:digest')->run();
        }))->toThrow(QueryException::class, 'lock timeout');
        Notification::assertNothingSent();
    } finally {
        $other->rollBack();
    }

    expect(ardRun())->toHaveCount(1);
    $this->artisan('abuse-reports:digest')->expectsOutput('Told already.')->assertSuccessful();
});

it('goes to the support address staff set, and to the server\'s mailbox while they hide theirs', function (string $set, string $to): void {
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['support_email' => $set]);

    expect(app(AbuseReports::class)->mailbox())->toBe($to);
})->with([['cham-soc@platform.test', 'cham-soc@platform.test'], ['', 'hotro@platform.test']]);

it('keeps them for the next run while there is no address or outbox, or while the queue takes no mail', function (): void {
    ardReport('2026-12-23 03:00:00+00:00');
    Log::spy();
    config(['support.mailbox' => '', 'mail.from.address' => '']);
    expect(ardRun())->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'no support address'))->once();

    config(['support.mailbox' => 'hotro@platform.test']);
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'email')->delete();
    expect(ardRun())->toBe([]);

    seedPlatformOutbox();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('queue down'));
    expect(fn () => $this->artisan('abuse-reports:digest')->run())->toThrow(RuntimeException::class, 'queue down');

    expect(ardRun())->toHaveCount(1);
});

it('names the websites with the most reports and counts the others', function (): void {
    foreach (range(1, SendAbuseReportDigest::WEBSITES + 2) as $n) {
        ardReport('2026-12-23 03:00:00+00:00', ['website_host' => sprintf('w%02d.test', $n)]);
    }
    ardReport('2026-12-23 04:00:00+00:00', ['website_host' => 'w22.test']);

    $mail = ardRun()[0];
    expect($mail->websites)->toHaveCount(SendAbuseReportDigest::WEBSITES)
        ->and($mail->websites[0]['website'])->toBe('w22.test')
        ->and($mail->websites[1]['website'])->toBe('w01.test')
        ->and([$mail->websiteCount, $mail->reports])->toBe([22, 23]);

    ardOutbox(true);
    app()->setLocale('vi');
    expect((string) $mail->toMail(new AnonymousNotifiable)->render())->toContain('Website khác, không ghi ở đây: 2, tổng cộng 2 báo cáo.');
});

/** The platform's outbox, set up or not. */
function ardOutbox(bool $ready): void
{
    app()->instance(TenantMailer::class, new class($ready)
    {
        public function __construct(private bool $ready) {}

        public function applyPlatform(): bool
        {
            return $this->ready;
        }
    });
}

function ardMail(): AbuseReportDigestNotification
{
    return new AbuseReportDigestNotification([[
        'website' => 'a.test',
        'kinds' => ['other' => 1, 'fraud' => 4],
        'texts' => [['code' => '01ABUSECODE', 'kind' => 'fraud', 'sent_at' => '2026-12-23T03:00:00+00:00', 'text' => "[bấm đây](https://evil.example) <img src=x>\n# **đậm** ".str_repeat('dài ', 200).'hết']],
    ]], 1, 5, CarbonImmutable::parse('2026-12-23 17:00:00+00:00'));
}

it('shows what was typed as typed, cut when long, and the rest as a number', function (): void {
    ardOutbox(true);
    app()->setLocale('vi');
    $message = ardMail()->toMail(new AnonymousNotifiable);
    $html = (string) $message->render();

    expect($message->subject)->toBe('Báo lạm dụng chưa có thư riêng: 5 (đến hết 23/12/2026)')
        ->and($message->replyTo)->toBe([])
        ->and($html)->toContain('a.test: 5 báo cáo (Giả mạo, lừa đảo: 4 · Khác: 1)')
        ->toContain('10:00 23/12/2026 · Giả mạo, lừa đảo · 01ABUSECODE: [bấm đây](https://evil.example) &lt;img src=x&gt; # **đậm** dài')
        ->toContain('Báo cáo khác về website này, không ghi ở đây: 4.')
        ->not->toContain('href="https://evil.example"')->not->toContain('<img src=x')->not->toContain('<strong>đậm')->not->toContain('hết</p>')
        ->not->toContain('Website khác');
});

it('is queued encrypted, tried again while there is no outbox, and logged by the kind of fault alone', function (): void {
    $mail = ardMail();
    expect($mail)->toBeInstanceOf(ShouldQueue::class)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail->tries)->toBe(3)->and($mail->backoff())->toHaveCount(2);

    ardOutbox(false);
    expect(fn () => $mail->toMail(new AnonymousNotifiable))->toThrow(RuntimeException::class);

    Log::spy();
    $mail->failed(new RuntimeException('smtp://user:secret@outbox'));
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context === ['reports' => 5, 'error' => RuntimeException::class]);
});

it('runs every morning at 08:35 in Vietnam, on one machine', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'abuse-reports:digest')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('35 8 * * *')
        ->and((string) $events[0]->timezone)->toBe('Asia/Ho_Chi_Minh')
        ->and($events[0]->onOneServer)->toBeTrue()
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
