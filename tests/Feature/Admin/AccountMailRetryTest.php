<?php

declare(strict_types=1);

use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\OwnerRecoveredNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\SiteOwnerInvitationNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\Mail\MailExpired;
use App\Modules\Admin\Support\Mail\PlatformOutboxNotReady;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * An account mail leaves through the platform's outbox only. When that outbox is set up but cannot be
 * used at the moment of sending (its access is being renewed), the queue tries the mail again: it is
 * sent once, or recorded as failed once, when its tries end. With no outbox set up at all it is recorded
 * as not sent at once. A code or link that has stopped working by the time of a try is not sent.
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
    $name = Queue::connection('account-mail-probe')->getQueue(null);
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
    $note->tenantSiteId = $site;
    $note->id = (string) Str::uuid();
    $to = Notifications::route('mail', 'nguoi-nhan@example.test');
    Queue::push((new SendQueuedNotifications($to, $note, ['mail']))->through($note->middleware($to, 'mail')));
}

/** One try as the worker runs it, in a fresh scope: what it threw, or null; false = nothing was due. */
function amrTry(): Throwable|false|null
{
    app()->forgetScopedInstances();
    $job = Queue::connection('account-mail-probe')->pop();
    if ($job === null) {
        return false;
    }

    try {
        app('queue.worker')->process('account-mail-probe', $job, new WorkerOptions);
    } catch (Throwable $e) {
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

dataset('account mails', [
    'password reset link' => [fn () => new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t')],
    'website owner invitation' => [fn () => new SiteOwnerInvitationNotification('https://a.test/admin/reset-password?token=t', 'Shop A', '30/12/2026')],
    'sign-in code' => [fn () => new EmailOtpNotification('739154', 10)],
    'sign-in email change code' => [fn () => new EmailChangeCodeNotification('739154', 10, true)],
    'member invitation' => [fn () => new MemberInvitationNotification('https://a.test/moi/abc', 'Shop A', 'Lan', [['name' => 'viewer', 'system' => true]], null, '30/12/2026')],
    'sign-in email changed' => [fn () => new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test')],
    'second step switched off' => [fn () => new TwoFactorDisabledNotification('10:31 17/12/2026')],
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
    expect(amrTry())->toBeInstanceOf(MailExpired::class);
    $this->travel(1)->minutes();
    expect(amrTry())->toBeInstanceOf(MailExpired::class)
        ->and(amrTry())->toBeFalse()
        ->and($this->amrTransport->messages())->toHaveCount(0)
        ->and(amrLogs()->sole())->toMatchObject(['status' => 'failed', 'reason_code' => 'other']);
})->with([
    'sign-in code' => [fn () => new EmailOtpNotification('739154', 10)],
    'sign-in email change code' => [fn () => new EmailChangeCodeNotification('739154', 10, false)],
    'password reset link' => [fn () => (new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t'))->validUntil(now()->addMinutes(10))],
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
