<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\OwnerRecoveredNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\SiteOwnerInvitationNotification;
use App\Modules\Admin\Notifications\SocialLinkedNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Admin\Support\Mail\PlatformOutboxNotReady;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Identity\Models\User;
use App\Modules\Monitoring\Jobs\SendErrorNotice;
use App\Modules\Monitoring\Support\DayWindow;
use App\Modules\Monitoring\Support\ErrorCounter;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Notifications\SignupWelcomeNotification;
use App\Modules\Signup\Notifications\WebsiteReadyNotification;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;

/*
 * An account mail leaves through the platform's outbox only. When that outbox is set up but cannot be
 * used at the moment of sending (its access is being renewed), the queue tries the mail again: it is
 * sent once, or recorded as failed once, when its tries end. With no outbox set up at all it is recorded
 * as not sent at once. A code or link that has stopped working by the time of a try is not sent: the mail
 * is recorded as failed once and ends there. The operator hears of a fault once per mail, when its last try
 * fails, and never of one a later try got past or of a mail past its end.
 *
 * The mails go through a real Valkey queue of their own and the framework's worker, one try at a time.
 */

beforeEach(function (): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');

    $this->amrQueue = 'account-mail-probe-'.Str::lower(Str::random(12));
    Queue::extend('account-mail-probe', fn (): ConnectorInterface => new class implements ConnectorInterface
    {
        public function connect(array $config): RedisQueue
        {
            return new RedisQueue(app('redis'), $config['queue'], 'default');
        }
    });
    config([
        'queue.default' => 'account-mail-probe',
        'queue.connections.account-mail-probe' => ['driver' => 'account-mail-probe', 'queue' => $this->amrQueue],
    ]);

    // Kept, since a queue fake (enableMonitoring()) stands in front of the connections later on.
    app()->instance('amr.queue', Queue::connection('account-mail-probe'));

    // The platform's outbox signs in with a token renewed at the provider, answering $amrRenewal.
    $this->amrTransport = new ArrayTransport;
    $transport = $this->amrTransport;
    Mail::extend('admin_xoauth2', fn (): ArrayTransport => $transport);
    $this->amrRenewal = new stdClass;
    $this->amrRenewal->works = false;
    $renewal = $this->amrRenewal;
    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => $renewal->works
        ? Http::response(['access_token' => 'token', 'expires_in' => 3600])
        : Http::response(['error' => 'temporarily_unavailable'], 503));
});

afterEach(function (): void {
    $name = app('amr.queue')->getQueue(null);
    Redis::connection('default')->del([$name, $name.':delayed', $name.':reserved', $name.':notify']);
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');
});

function amrPlatformOutbox(): void
{
    app(PlatformSettings::class)->put('email', 'config', [
        'provider' => 'google', 'method' => 'oauth2',
        'oauth' => [
            'provider' => 'google', 'client_id' => 'cid', 'email' => 'no-reply@nen-tang.test',
            'client_secret' => SecretCipher::encrypt('secret'),
            'refresh_token' => SecretCipher::encrypt('refresh-'.Str::random(12)), // its own token cache entry
        ],
    ]);
}

/** Queues $note for site 1 (null = the platform console), its mail only. */
function amrQueue(Notification $note, ?int $site = 1): void
{
    if (property_exists($note, 'tenantSiteId')) {
        $note->tenantSiteId = $site; // a sign-up mail belongs to no website
    }
    $note->id = (string) Str::uuid();
    $to = Notifications::route('mail', 'nguoi-nhan@example.test');
    Queue::push((new SendQueuedNotifications($to, $note, ['mail']))->through(method_exists($note, 'middleware') ? $note->middleware($to, 'mail') : []));
}

/** One try as the worker runs it, in a fresh scope: what it threw (reported, as the worker does), or null; false = nothing was due. */
function amrTry(): Throwable|false|null
{
    app()->forgetScopedInstances();
    $job = app('amr.queue')->pop();
    if ($job === null) {
        return false;
    }

    try {
        app('queue.worker')->process('account-mail-probe', $job, new WorkerOptions);
    } catch (Throwable $e) {
        report($e);

        return $e;
    } finally {
        app()->forgetScopedInstances();
    }

    return null;
}

/** @return Collection<int, object> */
function amrLogs(): Collection
{
    return DB::connection('pgsql_admin')->table('mail_logs')->orderBy('id')->get();
}

/** @return list<array{exception: string, job: ?string, siteId: ?int}> the faults counted for the operator, one each time */
function amrToldOperator(): array
{
    $window = app(ErrorCounter::class)->window(app(DayWindow::class)->id(now()));
    $told = array_map(
        fn (SendErrorNotice $job): array => ['exception' => $job->event['exception'], 'job' => $job->event['job'], 'siteId' => $job->event['siteId']],
        queuedMonitoringNotices(),
    );
    expect(array_sum($window['counts']))->toBe(count($told)); // every count is the first of its kind here

    return $told;
}

dataset('account mails', [
    'password reset link' => [fn () => new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t')],
    'email verification link' => [fn () => new VerifyEmailLinkNotification('https://a.test/admin/email/verify/u/h?signature=s')],
    'website owner invitation' => [fn () => new SiteOwnerInvitationNotification('https://a.test/admin/reset-password?token=t', 'Shop A', '30/12/2026')],
    'sign-in code' => [fn () => new EmailOtpNotification('739154', 10)],
    'sign-in email change code' => [fn () => new EmailChangeCodeNotification('739154', 10, true)],
    'member invitation' => [fn () => new MemberInvitationNotification('https://a.test/moi/abc', 'Shop A', 'Lan', [['name' => 'viewer', 'system' => true]], null, '30/12/2026')],
    'sign-in email changed' => [fn () => new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test')],
    'second step switched off' => [fn () => new TwoFactorDisabledNotification('10:31 17/12/2026')],
    'sign-in account linked' => [fn () => new SocialLinkedNotification('Google', '10:31 17/12/2026')],
    'website owner restored' => [fn () => new OwnerRecoveredNotification('Shop A', 'chu-moi@example.test', 'Lý do', '10:31 17/12/2026')],
    'support staff signed in' => [fn () => new SupportSignInNotification('Nhân viên', 'Lan', 'Lý do', '10:31 17/12/2026')],
]);

it('tries an account mail again when the platform\'s outbox cannot be used just now, and sends it once', function (Closure $make): void {
    amrPlatformOutbox();
    amrQueue($make());

    expect(amrTry())->toBeInstanceOf(PlatformOutboxNotReady::class)
        ->and(amrTry())->toBeFalse() // it waits before the next try
        ->and($this->amrTransport->messages())->toHaveCount(0)
        ->and(amrLogs())->toHaveCount(0);

    $this->amrRenewal->works = true;
    $this->travel(6)->seconds();

    expect(amrTry())->toBeNull()
        ->and($this->amrTransport->messages())->toHaveCount(1)
        ->and(amrLogs()->pluck('status')->all())->toBe(['sent']);

    $this->travel(5)->minutes();
    expect(amrTry())->toBeFalse()
        ->and($this->amrTransport->messages())->toHaveCount(1);
})->with('account mails');

it('records an account mail as failed once, when its tries end', function (Closure $make): void {
    amrPlatformOutbox();
    amrQueue($make());

    foreach (range(1, 3) as $try) {
        expect(amrLogs())->toHaveCount(0)
            ->and(amrTry())->toBeInstanceOf(PlatformOutboxNotReady::class);
        $this->travel(1)->minutes();
    }

    $log = amrLogs()->sole();
    expect($log->status)->toBe('failed')
        ->and($log->via)->toBe('platform')
        ->and($log->reason_code)->toBe('config')
        ->and(DB::connection('pgsql_admin')->table('mail_daily')->where('site_id', 1)->sole())
        ->toMatchObject(['via' => 'platform', 'sent' => 0, 'failed' => 1])
        ->and($this->amrTransport->messages())->toHaveCount(0)
        ->and(amrTry())->toBeFalse();
})->with('account mails');

it('tries a mail of the platform console again too', function (): void {
    amrPlatformOutbox();
    amrQueue(new EmailOtpNotification('739154', 10), null);

    expect(amrTry())->toBeInstanceOf(PlatformOutboxNotReady::class);

    $this->amrRenewal->works = true;
    $this->travel(6)->seconds();
    expect(amrTry())->toBeNull()
        ->and($this->amrTransport->messages())->toHaveCount(1);
});

it('does not try again when no platform outbox is set up at all: the mail is recorded as not sent at once', function (): void {
    amrQueue(new EmailOtpNotification('739154', 10));

    expect(amrTry())->toBeNull()
        ->and(amrLogs()->sole())->toMatchObject(['status' => 'failed', 'via' => 'platform', 'reason_code' => 'config']);

    $this->travel(1)->minutes();
    expect(amrTry())->toBeFalse()
        ->and(amrLogs())->toHaveCount(1);
});

it('does not send a code or link that has stopped working by the time of the try', function (Closure $make): void {
    amrPlatformOutbox();
    amrQueue($make());
    expect(amrTry())->toBeInstanceOf(PlatformOutboxNotReady::class);

    // The outbox is back, but only once the code or link is past its 10 minutes.
    $this->amrRenewal->works = true;
    $this->travel(10)->minutes();
    $failedJobs = 0;
    Event::listen(JobFailed::class, function () use (&$failedJobs): void {
        $failedJobs++;
    });
    $prefix = enableMonitoring();
    try {
        expect(amrTry())->toBeNull()
            ->and(amrToldOperator())->toBe([]);
    } finally {
        forgetMonitoringKeys($prefix);
    }
    $this->travel(5)->minutes();
    expect(amrTry())->toBeFalse()
        ->and($failedJobs)->toBe(0)
        ->and($this->amrTransport->messages())->toHaveCount(0)
        ->and(amrLogs()->sole())->toMatchObject(['status' => 'failed', 'reason_code' => 'other']);
})->with([
    'sign-in code' => [fn () => new EmailOtpNotification('739154', 10)],
    'sign-in email change code' => [fn () => new EmailChangeCodeNotification('739154', 10, false)],
    'password reset link' => [fn () => (new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t'))->validUntil(now()->addMinutes(10))],
    'email verification link' => [fn () => (new VerifyEmailLinkNotification('https://a.test/admin/email/verify/u/h?signature=s'))->validUntil(now()->addMinutes(10))],
    'website owner invitation' => [fn () => (new SiteOwnerInvitationNotification('https://a.test/admin/reset-password?token=t', 'Shop A', '30/12/2026'))->validUntil(now()->addMinutes(10))],
    'member invitation' => [fn () => (new MemberInvitationNotification('https://a.test/moi/abc', 'Shop A', 'Lan', [], null, '30/12/2026'))->validUntil(now()->addMinutes(10))],
]);

it('still sends a code just before it stops working, and a mail queued before the end of its link was noted', function (): void {
    amrPlatformOutbox();
    $this->amrRenewal->works = true;
    $this->freezeSecond();

    amrQueue(new EmailOtpNotification('739154', 10));
    $this->travel(599)->seconds();
    expect(amrTry())->toBeNull()
        ->and($this->amrTransport->messages())->toHaveCount(1);

    // As it was queued then: the job knows nothing of the property.
    $old = serialize(new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t'));
    expect($old)->not->toContain('validUntil');
    amrQueue(unserialize($old));
    expect(amrTry())->toBeNull()
        ->and($this->amrTransport->messages())->toHaveCount(2);
});

/** Signs in on site 1, on a screen in $language, as an account whose address is not confirmed yet: refused, as ever. */
function amrSignInUnverified(string $language): User
{
    config(['services.turnstile.secret_key' => '']);
    $user = User::factory()->unverified()->create();
    app()->instance('request', HttpRequest::create('http://a.test/admin/login'));
    app()->setLocale($language);
    app(Tenancy::class)->enter(1, fn () => Livewire::test(Login::class)
        ->set('email', $user->email)->set('password', 'password')->call('login')
        ->assertHasErrors('email')->assertSee(__('auth.email_unverified', [], $language)));
    test()->assertGuest();

    // the worker that follows knows neither the screen's language nor its address
    app()->setLocale('vi');
    app()->instance('request', HttpRequest::create('http://localhost'));

    return $user;
}

it('leaves the verification link of a sign-in to a worker, which sends it in the language of the screen', function (): void {
    amrPlatformOutbox();
    $this->amrRenewal->works = true;
    $user = amrSignInUnverified('ja');

    // nothing leaves inside the request, and what waits in the queue says nothing of the link
    $waiting = implode('', Redis::connection('default')->lrange(app('amr.queue')->getQueue(null), 0, -1));
    expect($this->amrTransport->messages())->toHaveCount(0)
        ->and($waiting)->not->toBe('')->not->toContain($user->ulid)->not->toContain('a.test');

    expect(amrTry())->toBeNull()
        ->and($this->amrTransport->messages())->toHaveCount(1)
        ->and(amrLogs()->sole())->toMatchObject(['site_id' => 1, 'kind' => 'email_verification', 'via' => 'platform', 'status' => 'sent']);
    $mail = $this->amrTransport->messages()->first()?->getOriginalMessage();
    assert($mail instanceof Email);
    expect($mail->getSubject())->toBe(__('auth.verify_email_subject', [], 'ja'))
        ->and($mail->getTo()[0]->getAddress())->toBe($user->email)
        ->and($mail->getFrom()[0]->getAddress())->toBe('no-reply@nen-tang.test');

    // the link is of the website's own address, and confirms the account there
    expect(preg_match('~href="(http://a\.test/[^"]*'.$user->ulid.'[^"]*)"~', (string) $mail->getHtmlBody(), $link))->toBe(1);
    $this->get(html_entity_decode($link[1]))->assertRedirect();
    expect($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('answers a sign-in as usual while the outbox is down, and records its verification link as failed once its tries end', function (): void {
    amrPlatformOutbox();
    $user = amrSignInUnverified('vi');

    foreach (range(1, 3) as $try) {
        expect(amrTry())->toBeInstanceOf(PlatformOutboxNotReady::class);
        $this->travel(1)->minutes();
    }

    $audit = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'identity.email.verify_send_failed')->where('actor_id', $user->id)->sole();
    expect(json_decode((string) $audit->meta, true))->toMatchArray(['site_id' => 1, 'error' => PlatformOutboxNotReady::class])
        ->and(amrLogs()->sole())->toMatchObject(['kind' => 'email_verification', 'via' => 'platform', 'status' => 'failed'])
        ->and(amrTry())->toBeFalse();
});

it('takes no place on the website\'s day for a try that sent nothing', function (): void {
    amrPlatformOutbox();
    amrQueue(new MemberInvitationNotification('https://a.test/moi/abc', 'Shop A', 'Lan', [], null, '30/12/2026'));
    amrTry();

    expect(DB::connection('pgsql_admin')->table('mail_daily')->count())->toBe(0);

    $this->amrRenewal->works = true;
    $this->travel(6)->seconds();
    amrTry();
    expect((int) DB::connection('pgsql_admin')->table('mail_daily')->where('site_id', 1)->sole()->sent)->toBe(1);
});

dataset('mails of the platform outbox', [
    'a website\'s account mail' => [fn () => new TwoFactorDisabledNotification('10:31 17/12/2026'), 1],
    'sign-up code' => [fn () => new SignupCodeNotification('An', '739154', 10), null],
    'sign-up welcome' => [fn () => new SignupWelcomeNotification('An'), null],
    'website ready' => [fn () => new WebsiteReadyNotification('An', 'Shop A', 'a.test'), null],
]);

it('tells the operator nothing of a fault that a later try gets past', function (Closure $make): void {
    amrPlatformOutbox();
    $prefix = enableMonitoring();

    try {
        amrQueue($make());
        $first = amrTry();
        $this->amrRenewal->works = true;
        $this->travel(1)->minutes();

        // The fault itself stays in the error log, behind the try's own exception.
        expect($first)->toBeInstanceOf(PlatformOutboxNotReady::class)
            ->and($first->getPrevious())->toBeInstanceOf(RequestException::class)
            ->and(amrTry())->toBeNull()
            ->and($this->amrTransport->messages())->toHaveCount(1)
            ->and(amrToldOperator())->toBe([]);
    } finally {
        forgetMonitoringKeys($prefix);
    }
})->with('mails of the platform outbox');

it('tells the operator of a lasting fault once, when the last try fails', function (Closure $make, ?int $site): void {
    $this->travelTo(now('Asia/Ho_Chi_Minh')->setTime(12, 0)); // the tries stay within one counting day, which turns at 08:00
    amrPlatformOutbox();
    $prefix = enableMonitoring();

    try {
        $note = $make();
        amrQueue($note);
        foreach (range(1, 3) as $try) {
            expect(amrToldOperator())->toBe([])
                ->and(amrTry())->toBeInstanceOf(PlatformOutboxNotReady::class);
            $this->travel(3)->minutes();
        }

        expect(amrTry())->toBeFalse()
            ->and(amrToldOperator())->toBe([['exception' => PlatformOutboxNotReady::class, 'job' => $note::class, 'siteId' => $site]]);
    } finally {
        forgetMonitoringKeys($prefix);
    }
})->with('mails of the platform outbox');

it('still reports the fault itself where the outbox is set up outside such a mail, also right after one', function (): void {
    amrPlatformOutbox();
    $prefix = enableMonitoring();

    try {
        expect(fn () => (new SignupCodeNotification('An', '739154', 10))->toMail(new AnonymousNotifiable))->toThrow(PlatformOutboxNotReady::class)
            ->and(amrToldOperator())->toBe([])
            ->and(app(TenantMailer::class)->applyPlatform())->toBeFalse()
            ->and(amrToldOperator())->toBe([['exception' => RequestException::class, 'job' => null, 'siteId' => null]]);
    } finally {
        forgetMonitoringKeys($prefix);
    }
});
