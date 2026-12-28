<?php

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Identity\Models\User;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Notifications\SignupWelcomeNotification;
use App\Modules\Signup\Notifications\WebsiteReadyNotification;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupProgress;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/*
 * The welcome mail (board mail 2k), sent once when the account of a sign-up is made, and the closing
 * words of the «website is ready» mail (4i).
 */

require_once __DIR__.'/SignupProvisionerHelpers.php';

beforeEach(function (): void {
    spSetUp();
    config([
        'admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef'),
        'admin.brand.name' => 'Nền Tảng',
        'signup.sign_in_url' => 'https://nen-tang.test/admin/login',
        'support.phone' => null,
        'support.zalo' => null,
        'support.mailbox' => 'ho-tro@nen-tang.test',
        'mail.from.address' => null,
    ]);
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'khong-tra-loi@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    spReset();
});

it('mails the welcome once to the new account, in the sign-up page\'s language: not again on a second press, a website run or a retry', function (): void {
    Queue::fake();
    $email = spEmail();
    $token = spProved($email);
    app()->setLocale('ja');

    $result = spComplete($token);
    spComplete($token);
    $user = User::query()->findOrFail($result->user);

    Notification::assertSentTo($user, SignupWelcomeNotification::class, fn (SignupWelcomeNotification $mail): bool => $mail->locale === 'ja');
    expect($user->email)->toBe($email);

    app(SignupProgress::class)->failed((string) $result->customer, 'error');
    expect(app(RetrySignupWebsite::class)->handle((string) $result->customer, $user->id, SP_IP))->toBe(RetrySignupWebsite::QUEUED);
    spRun(spJob((string) $result->customer));

    Notification::assertSentTo($user, WebsiteReadyNotification::class);
    Notification::assertSentToTimes($user, SignupWelcomeNotification::class, 1);
});

it('mails the address the account was made with when the email was changed before the code', function (): void {
    Queue::fake();
    $signups = app(PendingSignups::class);
    $old = spEmail();
    $dropped = (string) $signups->start('An', $old, null, SP_PASSWORD, null, null, '1', false, SP_IP);
    $signups->forget($dropped);
    $new = spEmail();

    $result = spComplete(spProved($new));

    Notification::assertSentTo(
        User::query()->findOrFail($result->user),
        SignupWelcomeNotification::class,
        fn (SignupWelcomeNotification $mail, array $channels, User $to): bool => $to->email === $new,
    );
    Notification::assertSentTimes(SignupWelcomeNotification::class, 1);
});

it('queues the welcome after the account is committed, not inside its transaction', function (): void {
    Queue::fake();
    $token = spProved();
    $sender = new class extends NotificationFake
    {
        /** @var list<int> how many transactions were open when each welcome was handed over */
        public array $open = [];

        public function send($notifiables, $notification): void
        {
            if ($notification instanceof SignupWelcomeNotification) {
                $this->open[] = DB::transactionLevel();
            }
            parent::send($notifiables, $notification);
        }
    };
    Notification::swap($sender);
    $before = DB::transactionLevel();

    expect(spComplete($token)->ok())->toBeTrue()
        ->and($sender->open)->toBe([$before]);
});

it('mails no welcome for an account that was rolled back', function (): void {
    Queue::fake();
    $token = spProved();
    // the progress record is the last thing the transaction writes
    Event::listen(KeyWritten::class, function (KeyWritten $event): void {
        if (str_starts_with($event->key, 'signup:progress:')) {
            throw new RuntimeException('store hiccup');
        }
    });

    expect(fn () => spComplete($token))->toThrow(RuntimeException::class, 'store hiccup');
    expect(User::query()->count())->toBe(0);

    Notification::assertSentTimes(SignupWelcomeNotification::class, 0);
});

it('queues the welcome encrypted, so the name is never kept readable in the queue', function (): void {
    $token = spProved();
    // the real sender from here on, into a faked queue
    Notification::swap(new ChannelManager(app()));
    Queue::fake();

    expect(spComplete($token)->ok())->toBeTrue();

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof SignupWelcomeNotification
        && $job->shouldBeEncrypted === true);
});

it('fails when the platform has no outbox: not taken as sent, never sent through any other server', function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    Notification::swap(new ChannelManager(app()));
    $transport = new ArrayTransport;
    Mail::extend('smtp', fn (): ArrayTransport => $transport);
    $fallback = Mail::mailer('array')->getSymfonyTransport();
    assert($fallback instanceof ArrayTransport);

    // the sync queue runs the job at once: its failure surfaces here
    expect(fn () => (new AnonymousNotifiable)->route('mail', 'an@example.vn')->notify(new SignupWelcomeNotification('Lan')))
        ->toThrow(RuntimeException::class, 'no outbox set up');

    expect($transport->messages())->toHaveCount(0)
        ->and($fallback->messages())->toHaveCount(0);
});

it('finishes the sign-up and queues the website when the welcome mail cannot be queued', function (): void {
    Queue::fake();
    Exceptions::fake();
    $token = spProved();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));

    $result = spComplete($token);

    expect($result->ok())->toBeTrue();
    spJob((string) $result->customer);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'queue down');
});

it('words the welcome in the reader\'s language, with no button and no link to sign in', function (string $locale, string $subject, string $card): void {
    app()->setLocale($locale);

    $mail = (new SignupWelcomeNotification('Lan'))->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe($subject)
        ->and($mail->greeting)->toBe(__('signup.code_mail.greeting', ['name' => 'Lan']))
        ->and($mail->introLines)->toBe([__('signup.welcome_mail.account'), __('signup.welcome_mail.website_follows'), __('signup.welcome_mail.footer_help')])
        ->and($mail->introLines[2])->toContain($card)
        ->and($mail->actionText)->toBeNull()
        ->and($mail->actionUrl)->toBeNull()
        ->and((string) $mail->render())->not->toContain('nen-tang.test/admin/login')
        ->not->toContain('signup.welcome_mail');
})->with([
    ['vi', 'Chào mừng bạn đến với Nền Tảng', '«Cần giúp?»'],
    ['en', 'Welcome to Nền Tảng', '“Need help?”'],
    ['ja', 'Nền Tảng へようこそ', '「お困りですか？」'],
    ['zh', '欢迎使用 Nền Tảng', '“需要帮助？”'],
]);

it('points at the help card when the platform has any one support channel', function (string $key, string $value): void {
    config(['support.mailbox' => null, $key => $value]);

    $mail = (new SignupWelcomeNotification('Lan'))->toMail(new AnonymousNotifiable);

    expect($mail->introLines[2])->toBe(__('signup.welcome_mail.footer_help'));
})->with([
    ['support.phone', '0900 000 000'],
    ['support.zalo', '0900 000 000'],
    ['support.mailbox', 'ho-tro@nen-tang.test'],
]);

it('says nothing about help when the platform has no support channel', function (string $locale): void {
    app()->setLocale($locale);
    config(['support.mailbox' => null]);

    $mail = (new SignupWelcomeNotification('Lan'))->toMail(new AnonymousNotifiable);

    expect($mail->introLines[2])->toBe(__('signup.welcome_mail.footer'))
        ->and(__('signup.welcome_mail.footer_help'))->toEndWith(__('signup.welcome_mail.footer'))
        ->not->toBe(__('signup.welcome_mail.footer'));
})->with(['vi', 'en', 'ja', 'zh']);

it('greets plainly when the typed name could carry a link or markup', function (string $name): void {
    $mail = (new SignupWelcomeNotification($name))->toMail(new AnonymousNotifiable);

    expect($mail->greeting)->toBe(__('signup.code_mail.greeting_plain'))
        ->and((string) $mail->render())->not->toContain('evil');
})->with(['https://evil.test', 'evil.test', '[evil](x)', '<b>evil</b>']);

it('says under the ready mail\'s button where it leads and that no password is ever asked by mail', function (string $locale, string $words): void {
    app()->setLocale($locale);

    $mail = (new WebsiteReadyNotification('Lan', 'An Vinh', 'anvinh.test'))->toMail(new AnonymousNotifiable);

    expect($mail->outroLines)->toBe([__('signup.ready_mail.action_note')])
        ->and($mail->outroLines[0])->toContain($words);
})->with([
    ['vi', 'không bao giờ hỏi mật khẩu qua email'],
    ['en', 'never ask for your password by email'],
    ['ja', 'メールでパスワードをお尋ねすることはありません'],
    ['zh', '绝不会通过邮件向您索要密码'],
]);
