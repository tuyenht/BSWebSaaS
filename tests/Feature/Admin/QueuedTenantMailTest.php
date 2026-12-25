<?php

use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\OwnerRecoveredNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Jobs\WithinSite;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Batch 2a — tenant auth mail is queued (ShouldQueue) so login/verify/reset never block on SMTP.
 * The worker holds none of the request's state, so each queued mail must (1) re-enter its site's
 * isolation via WithinSite job middleware and (2) re-apply TenantMailer before building the message.
 */

beforeEach(function (): void {
    // Leftover encrypted SMTP config from another test would DecryptException under this key.
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
});

it('queues the OTP notification and binds it to the sending site', function (): void {
    seedTenancy();

    $note = app(Tenancy::class)->enter(1, fn () => (new EmailOtpNotification('123456', 10))->forCurrentSite());

    expect($note)->toBeInstanceOf(ShouldQueue::class)
        ->and($note->tenantSiteId)->toBe(1)
        ->and($note->middleware())->toHaveCount(1)
        ->and($note->middleware()[0])->toBeInstanceOf(WithinSite::class);
});

it('adds no tenant middleware on the platform plane (no resolved site)', function (): void {
    $note = (new EmailOtpNotification('123456', 10))->forCurrentSite(); // dispatched without a site

    expect($note->tenantSiteId)->toBeNull()
        ->and($note->middleware())->toBe([]);
});

it('processes a platform-plane OTP (no site) through the worker without a tenant-context error', function (): void {
    // Platform plane = no CurrentSite, so no WithinSite middleware and no app.current_site_id in the
    // worker. toMail() still runs TenantMailer::apply() → resolve() → a SiteSetting read (RLS + the
    // BelongsToSite 1=0 no-site guard). This asserts that read does NOT throw with the GUC unset.
    config(['queue.default' => 'sync', 'mail.default' => 'array']);
    $user = User::factory()->create();

    expect(app(CurrentSite::class)->hasId())->toBeFalse();

    $note = (new EmailOtpNotification('123456', 10))->forCurrentSite();
    expect($note->tenantSiteId)->toBeNull()
        ->and($note->middleware())->toBe([]);

    // Would raise a DB/RLS error if the no-site SiteSetting read threw. Reaching the assert proves the
    // worker completed; apply() found no tenant/platform config and fell back to the safe 'log' mailer.
    $user->notify($note);

    expect(config('mail.default'))->toBe('log');
});

it('re-enters the site and re-applies the mailer when the queued OTP is processed', function (): void {
    seedTenancy();
    config(['queue.default' => 'sync', 'mail.default' => 'array']);

    // Record the site that is live at the moment the mailer is (re-)applied inside the worker.
    $probe = new stdClass;
    $probe->site = 'unset';
    app()->instance(TenantMailer::class, new class($probe)
    {
        public function __construct(private object $probe) {}

        public function apply(): bool
        {
            $current = app(CurrentSite::class);
            $this->probe->site = $current->hasId() ? $current->id() : null;

            return true;
        }

        // The sign-in code leaves through the platform's outbox only, still applied inside the site.
        public function applyPlatform(): bool
        {
            return $this->apply();
        }
    });

    $user = User::factory()->create();

    // Dispatch bound to site 1 but from NO ambient context, then let the sync queue run it through
    // the real job-middleware pipeline. Seeing site 1 at apply() time proves WithinSite restored
    // isolation for the queued notification (i.e. the framework honoured its middleware()).
    expect(app(CurrentSite::class)->hasId())->toBeFalse();

    $note = new EmailOtpNotification('123456', 10);
    $note->tenantSiteId = 1;
    $user->notify($note);

    expect($probe->site)->toBe(1);
});

it('bounds OTP retries with $tries and defines no retryUntil override', function (): void {
    // Horizon runs tries=1, so without a retry a transient blip drops the code silently. But a
    // retryUntil() would OVERRIDE $tries (Laravel precedence) and retry every ~20s until the code's
    // 10-min TTL (~30 SMTP attempts) — so it must NOT be defined; tries + backoff finish in ~25s.
    $note = new EmailOtpNotification('123456', 10);

    expect($note->tries)->toBe(3)
        ->and($note->backoff())->toBe([5, 20])
        ->and(method_exists($note, 'retryUntil'))->toBeFalse();
});

it('captures the request locale so the queued code mails in the user language, not app-default', function (): void {
    app()->setLocale('vi');

    $note = (new EmailOtpNotification('123456', 10))->locale(app()->getLocale())->forCurrentSite();

    // Carried on the notification → the worker re-applies it around toMail() (Laravel localized send).
    expect($note->locale)->toBe('vi');
});

it('queues a mail with a code, a link or someone\'s address or name encrypted, so it is never kept readable in the queue', function (Closure $note): void {
    Queue::fake();
    seedTenancy();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, fn () => $user->notify($note()->forCurrentSite()));

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->shouldBeEncrypted === true);
})->with([
    'sign-in code' => [fn () => new EmailOtpNotification('123456', 10)],
    'sign-in email change code' => [fn () => new EmailChangeCodeNotification('123456', 10, true)],
    'password reset link' => [fn () => new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t')],
    'member invitation link' => [fn () => new MemberInvitationNotification(
        acceptUrl: 'https://a.test/admin/invitations/token',
        siteName: 'Shop A',
        inviterName: 'An',
        roles: [['name' => 'viewer', 'system' => true]],
        personalMessage: null,
        expiresOn: '15/10/2026',
    )],
    'sign-in email changed' => [fn () => new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test')],
    'website owner restored' => [fn () => new OwnerRecoveredNotification('Shop A', 'lan@example.test', 'Mất mật khẩu', '10:30 17/12/2026')],
    'support staff signed in' => [fn () => new SupportSignInNotification('Nhân viên', 'Lan', 'Sửa menu', '10:30 17/12/2026')],
]);

it('sends a notice queued readable, before its kind was encrypted, as well as one queued encrypted', function (Closure $note, bool $encrypted): void {
    seedTenancy();
    config(['mail.default' => 'array']);
    app()->instance(TenantMailer::class, new class
    {
        public function applyPlatform(): bool
        {
            return true; // the array mailer set above stands in for the platform's outbox
        }
    });
    $commands = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$commands): void {
        $commands[] = $event->job->payload()['data']['command'];
    });
    $user = User::factory()->create();
    $notice = $note();
    $notice->tenantSiteId = 1;
    $notice->id = (string) Str::uuid();
    $job = (new SendQueuedNotifications($user, $notice, ['mail']))->through($notice->middleware($user, 'mail'));
    $job->shouldBeEncrypted = $encrypted;

    Queue::connection('sync')->push($job);

    // The payload itself was in the form under test, and the worker's own handler read it.
    expect($commands)->toHaveCount(1)
        ->and(str_contains($commands[0], $notice::class))->toBe(! $encrypted);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);
    expect($transport->messages())->toHaveCount(1);
})->with([
    'sign-in email changed' => [fn () => new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test')],
    'website owner restored' => [fn () => new OwnerRecoveredNotification('Shop A', 'lan@example.test', 'Mất mật khẩu', '10:30 17/12/2026')],
    'support staff signed in' => [fn () => new SupportSignInNotification('Nhân viên', 'Lan', 'Sửa menu', '10:30 17/12/2026')],
])->with(['queued readable' => false, 'queued encrypted' => true]);
