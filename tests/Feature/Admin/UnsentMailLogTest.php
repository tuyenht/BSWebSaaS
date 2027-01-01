<?php

declare(strict_types=1);

use App\Modules\Admin\Notifications\DomainNoticeNotification;
use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\OwnerRecoveredNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/*
 * A mail no outbox could be set up for reaches nobody, and nothing it says reaches a log either: the
 * application log gets its kind and the reason, the website's «Thư gần đây» a failed row. Only on a
 * developer's machine (environment `local`) is the whole mail written to the log, to be read there.
 * A queue worker that sends one website's mail after another's keeps nothing of the earlier one.
 */

beforeEach(function (): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));

    // Whatever any channel is given, at every level.
    $this->umLogged = new ArrayObject;
    $logged = $this->umLogged;
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use ($logged): void {
        $logged[] = ['message' => (string) $entry->message, 'context' => $entry->context];
    });
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');
});

function umPlatformOutbox(): void
{
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'no-reply@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
}

function umOwnOutbox(int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => app(SettingsRepository::class)->put('email', 'config', [
        'provider' => 'other', 'method' => 'smtp_password', 'from_address' => 'info@web-'.$site.'.test', 'reply_to' => 'chu@web-'.$site.'.test',
        'smtp' => ['host' => 'smtp.web-'.$site.'.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u'.$site, 'password' => SecretCipher::encrypt('own')],
    ]));
}

function umInvite(): MemberInvitationNotification
{
    return new MemberInvitationNotification('https://a.test/moi/ma-bi-mat', 'Shop A', 'Lan', [['name' => 'viewer', 'system' => true]], 'Lời nhắn riêng', '30/12/2026');
}

/** Everything logged so far, as one text. */
function umLogText(ArrayObject $logged): string
{
    return (string) json_encode($logged->getArrayCopy(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** @return list<array<array-key, mixed>> the notes of mails that reached nobody */
function umNotes(ArrayObject $logged): array
{
    return array_values(array_map(
        fn (array $entry): array => $entry['context'],
        array_filter($logged->getArrayCopy(), fn (array $entry): bool => $entry['message'] === 'mail: not sent, no outbox was ready'),
    ));
}

it('logs only the kind and the reason of a mail no outbox could carry', function (Closure $make, string $kind, array $secrets): void {
    // The website's own server never stands in for the platform's outbox.
    umOwnOutbox();

    app(Tenancy::class)->enter(1, fn () => Notifications::route('mail', 'nguoi-nhan@example.test')->notifyNow($make()));

    expect(umNotes($this->umLogged))->toBe([['kind' => $kind, 'reason' => 'config']]);
    foreach ([...$secrets, 'nguoi-nhan@example.test', 'Content-Type'] as $text) {
        expect(umLogText($this->umLogged))->not->toContain($text);
    }

    $row = DB::connection('pgsql_admin')->table('mail_logs')->sole();
    expect($row->kind)->toBe($kind)
        ->and($row->via)->toBe('platform')
        ->and($row->status)->toBe('failed')
        ->and($row->reason_code)->toBe('config');
})->with([
    'invitation' => [umInvite(...), 'invitation', ['ma-bi-mat', 'Lời nhắn riêng']],
    'password reset link' => [fn () => new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=ma-bi-mat'), 'password_reset', ['ma-bi-mat']],
    'email verification link' => [fn () => new VerifyEmailLinkNotification('https://a.test/admin/email/verify/u/h?signature=ma-bi-mat'), 'email_verification', ['ma-bi-mat']],
    'sign-in code' => [fn () => new EmailOtpNotification('739154', 10), 'email_otp', ['739154']],
    'sign-in email change code' => [fn () => new EmailChangeCodeNotification('739154', 10, true), 'email_change_code', ['739154']],
    'sign-in email changed' => [fn () => new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test'), 'email_changed', ['l***@moi.test']],
    'second step switched off' => [fn () => new TwoFactorDisabledNotification('10:31 17/12/2026'), 'two_factor_disabled', ['10:31 17/12/2026']],
    'website owner restored' => [fn () => new OwnerRecoveredNotification('Shop A', 'chu-moi@example.test', 'Lý do riêng', '10:31 17/12/2026'), 'owner_recovered', ['chu-moi@example.test', 'Lý do riêng']],
    'support staff signed in' => [fn () => new SupportSignInNotification('Nhân viên Hoa', 'Lan', 'Lý do riêng', '10:31 17/12/2026'), 'support_sign_in', ['Nhân viên Hoa', 'Lý do riêng']],
]);

it('gives the notice of a changed email no «Không phải tôi» link while no platform outbox is stored', function (): void {
    umOwnOutbox();
    $notice = new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test');
    $notice->notMeUrl = 'https://a.test/admin/email/not-me?token=ma-bi-mat';
    $mail = fn () => app(Tenancy::class)->enter(1, fn () => $notice->toMail(new AnonymousNotifiable));

    expect($mail()->actionUrl)->toBeNull()
        ->and((string) $mail()->render())->not->toContain('ma-bi-mat');
    // a developer's machine writes the whole mail to the log
    app()->detectEnvironment(fn (): string => 'local');
    Mail::purge('log');
    app(Tenancy::class)->enter(1, fn () => Notifications::route('mail', 'nguoi-nhan@example.test')->notifyNow($notice));
    app()->detectEnvironment(fn (): string => 'testing');
    Mail::purge('log');
    expect(umLogText($this->umLogged))->toContain('10:30 17/12/2026')->not->toContain('ma-bi-mat');

    umPlatformOutbox();
    expect($mail()->actionUrl)->toBe($notice->notMeUrl);
});

it('logs the same on the platform console, where no website keeps a mail log', function (): void {
    Notifications::route('mail', 'nguoi-nhan@example.test')->notifyNow(new EmailOtpNotification('739154', 10));

    expect(umNotes($this->umLogged))->toBe([['kind' => 'email_otp', 'reason' => 'config']])
        ->and(umLogText($this->umLogged))->not->toContain('739154');
});

it('names a refused mail server as the reason of the website\'s own mail, and logs nothing it says', function (): void {
    umOwnOutbox();
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['10.0.0.5']));

    app(Tenancy::class)->enter(1, fn () => User::factory()->create()->notifyNow(new DomainNoticeNotification('failing', ['ten-mien-cua-toi.test'], '01/01/2027'), ['mail']));

    expect(umNotes($this->umLogged))->toBe([['kind' => 'domain_notice', 'reason' => 'refused_host']])
        ->and(umLogText($this->umLogged))->not->toContain('ten-mien-cua-toi.test');
    $row = DB::connection('pgsql_admin')->table('mail_logs')->sole();
    expect($row->via)->toBe('own')->and($row->status)->toBe('failed')->and($row->reason_code)->toBe('refused_host');
});

it('never writes a mail sent on the log mailer outside the website mails to a log', function (): void {
    Mail::mailer('log')->raw('noi-dung-rieng', fn ($m) => $m->to('ai-do@example.test')->subject('tieu-de-rieng'));

    expect(umNotes($this->umLogged))->toBe([['kind' => 'other', 'reason' => 'config']])
        ->and(umLogText($this->umLogged))->not->toContain('noi-dung-rieng')->not->toContain('tieu-de-rieng');
});

it('fails a mail on the failover mailer when the mail server refuses it, never counting it as sent', function (): void {
    Mail::extend('smtp', fn (): AbstractTransport => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('down');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });

    expect(fn () => Mail::mailer('failover')->raw('noi-dung-rieng', fn ($m) => $m->to('ai-do@example.test')->subject('tieu-de-rieng')))
        ->toThrow(TransportException::class);
});

it('still writes the whole mail to the log on a developer\'s machine', function (): void {
    $before = app()->environment();
    app()->detectEnvironment(fn (): string => 'local');
    Mail::purge('log');

    try {
        Notifications::route('mail', 'nguoi-nhan@example.test')->notifyNow(new EmailOtpNotification('739154', 10));
    } finally {
        app()->detectEnvironment(fn (): string => $before);
        Mail::purge('log');
    }

    expect(umLogText($this->umLogged))->toContain('739154');
});

it('keeps nothing of one website\'s mail server for the next queued mail', function (): void {
    config(['queue.default' => 'redis']);
    Queue::fake([SendQueuedNotifications::class]);
    umPlatformOutbox();
    umOwnOutbox();
    $platform = new ArrayTransport;
    $own = new ArrayTransport;
    Mail::extend('smtp', fn (): ArrayTransport => $platform);
    Mail::extend('site_smtp', fn (): ArrayTransport => $own);

    // As the worker does: one job after another in the same process, a fresh scope between them.
    $run = function (Notification $note, ?int $site, ?User $user = null): void {
        $note->tenantSiteId = $site;
        $user instanceof User ? $user->notify($note) : Notifications::route('mail', 'nguoi-nhan@example.test')->notify($note);
        $job = Queue::pushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->channels === ['mail'])->last();
        try {
            (new Pipeline(app()))->send($job)->through($job->middleware)
                ->then(fn (SendQueuedNotifications $job) => $job->handle(app(ChannelManager::class)));
        } finally {
            app()->forgetScopedInstances();
        }
    };
    $last = function (ArrayTransport $transport): Email {
        $mail = $transport->messages()->last()?->getOriginalMessage();
        assert($mail instanceof Email);

        return $mail;
    };

    // The website's own mail, through its own server …
    $run(new DomainNoticeNotification('failing', ['a.test'], '01/01/2027'), 1, User::factory()->create());
    expect($own->messages())->toHaveCount(1)
        ->and($last($own)->getReplyTo()[0]->getAddress())->toBe('chu@web-1.test');

    // … then an invitation of the same website: the platform's server, address and no website Reply-To.
    $run(umInvite(), 1);
    expect($own->messages())->toHaveCount(1)
        ->and($platform->messages())->toHaveCount(1)
        ->and($last($platform)->getFrom()[0]->getAddress())->toBe('no-reply@nen-tang.test')
        ->and($last($platform)->getReplyTo())->toBe([])
        ->and(config('mail.mailers.smtp.host'))->toBe('smtp.nen-tang.test')
        ->and(config('mail.mailers.smtp.username'))->toBe('relay')
        ->and(config('mail.mailers.smtp.address'))->toBeNull();

    // … another website's notice, and one of the platform's own: nothing of website 1 in either.
    $run(new TwoFactorDisabledNotification('10:31 17/12/2026'), 2);
    expect($last($platform)->getFrom()[0]->getName())->toBe('B');
    $run(new EmailOtpNotification('739154', 10), null);
    expect($last($platform)->getFrom()[0]->getName())->toBe(config('admin.brand.name'))
        ->and($platform->messages())->toHaveCount(3);

    // … and the website's next own mail is back on its own server.
    $run(new DomainNoticeNotification('failing', ['a.test'], '01/01/2027'), 1, User::factory()->create());
    expect($own->messages())->toHaveCount(2)->and($platform->messages())->toHaveCount(3);
});
