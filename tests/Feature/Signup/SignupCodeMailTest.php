<?php

use App\Modules\Admin\Support\Mail\MailExpired;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupRefusal;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\SentMessage;

/*
 * The sign-up code mail (board mail 2f): the board's wording in the visitor's language, the brand from
 * config (white-label), sent only through the platform's own outbox. The greeting never carries
 * a name that could turn into a link or markup in a mail sent to an address that may not be theirs.
 */

beforeEach(function (): void {
    config([
        'admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef'),
        'admin.brand.name' => 'Nền Tảng',
    ]);
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    $this->signupTransport = new ArrayTransport;
    $transport = $this->signupTransport;
    Mail::extend('smtp', fn (): ArrayTransport => $transport);
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'khong-tra-loi@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

function signupMailBody(SignupCodeNotification $mail): string
{
    return (string) $mail->toMail(new AnonymousNotifiable)->render();
}

it('goes out through the platform outbox with the code in the subject and the board\'s wording', function (): void {
    app()->setLocale('vi');
    $signups = app(PendingSignups::class);
    $token = $signups->start('Nguyễn Văn An', 'an.nguyen@cokhitanphat.vn', null, 'mot cau de nho', null, null, 'v1', false, '203.0.113.7');

    expect($signups->sendCode((string) $token, '203.0.113.7'))->toBeNull();

    $messages = $this->signupTransport->messages();
    expect($messages)->toHaveCount(1);
    /** @var SentMessage $sent */
    $sent = $messages->first();
    $email = $sent->getOriginalMessage();
    $subject = $email->getSubject();
    $code = substr((string) $subject, -6);
    $text = (string) $email->getHtmlBody();

    expect($subject)->toMatch('/\AMã xác minh Nền Tảng: \d{6}\z/')
        ->and($email->getFrom()[0]->getAddress())->toBe('khong-tra-loi@nen-tang.test')
        ->and($email->getTo()[0]->getAddress())->toBe('an.nguyen@cokhitanphat.vn')
        ->and($text)->toContain('Chào Nguyễn Văn An,')
        ->toContain('Mã xác minh email để tạo tài khoản của bạn:')
        ->toContain($code)
        ->toContain('Mã hết hạn sau 10 phút. Không đưa mã này cho ai, kể cả người tự nhận là nhân viên Nền Tảng.')
        ->toContain('Bạn không đăng ký? Bỏ qua thư này, sẽ không có tài khoản nào được tạo.')
        ->and($signups->verify((string) $token, $code))->not->toBeInstanceOf(SignupRefusal::class);
});

it('signs with the brand, never the app\'s internal name, in both parts of the mail', function (): void {
    app()->setLocale('vi');
    config(['app.name' => 'TenNoiBo']);
    $mail = (new SignupCodeNotification('An', '482913', 10))->toMail(new AnonymousNotifiable);
    $html = (string) $mail->render();
    $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());

    expect($html)->not->toContain('TenNoiBo')
        ->toContain('<title>Nền Tảng</title>')
        ->toContain("Trân trọng,<br>\nNền Tảng")
        ->toContain('© '.now(SiteTime::DEFAULT_ZONE)->year.' Nền Tảng.')
        ->and($text)->not->toContain('TenNoiBo')->toContain('Nền Tảng');
});

it('fails, and the failure is audited, when the platform has no outbox: never sent through any other server', function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    $signups = app(PendingSignups::class);
    $token = $signups->start('An', 'an@example.vn', null, 'mot cau de nho', null, null, 'v1', false, '203.0.113.7');

    // the sync queue runs the job at once: its final failure surfaces here
    expect(fn () => $signups->sendCode((string) $token, '203.0.113.7'))->toThrow(RuntimeException::class);

    expect($this->signupTransport->messages())->toHaveCount(0);
    $audits = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'signup.code.send_failed')->get();
    expect($audits)->toHaveCount(1)
        ->and(json_decode((string) $audits[0]->meta, true))->toBe(['error' => RuntimeException::class]);
});

it('queues the code encrypted, so it is never kept readable in the queue', function (): void {
    Queue::fake();
    $signups = app(PendingSignups::class);
    $token = $signups->start('An', 'an@example.vn', null, 'mot cau de nho', null, null, 'v1', false, '203.0.113.7');

    expect($signups->sendCode((string) $token, '203.0.113.7'))->toBeNull();

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof SignupCodeNotification
        && $job->shouldBeEncrypted === true);
});

it('does not send a code past its minutes: audited once, and the job ends', function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    Queue::fake();
    $this->freezeSecond();
    $signups = app(PendingSignups::class);
    $token = $signups->start('An', 'an@example.vn', null, 'mot cau de nho', null, null, 'v1', false, '203.0.113.7');
    $signups->sendCode((string) $token, '203.0.113.7');
    $job = Queue::pushed(SendQueuedNotifications::class)->sole();
    $run = fn () => (new Pipeline(app()))->send($job)->through($job->middleware)
        ->then(fn (SendQueuedNotifications $job) => $job->handle(app(ChannelManager::class)));

    $this->travel(599)->seconds();
    $run();
    expect($this->signupTransport->messages())->toHaveCount(1);

    $this->travel(1)->seconds();
    $run();
    $audits = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'signup.code.send_failed')->get();
    expect($this->signupTransport->messages())->toHaveCount(1)
        ->and($audits)->toHaveCount(1)
        ->and(json_decode((string) $audits[0]->meta, true))->toBe(['error' => MailExpired::class]);
});

it('still sends a code queued before its end was noted', function (): void {
    $values = (new SignupCodeNotification('An', '482913', 10))->__serialize();
    unset($values['validUntil']);
    $old = (new ReflectionClass(SignupCodeNotification::class))->newInstanceWithoutConstructor();
    $old->__unserialize($values);
    $this->travel(11)->minutes();

    expect($old->validUntil)->toBeNull()
        ->and($old->toMail(new AnonymousNotifiable)->subject)->toContain('482913');
});

it('mails in the visitor\'s language', function (string $locale, string $subject): void {
    app()->setLocale($locale);

    $mail = (new SignupCodeNotification('An', '482913', 10))->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe($subject);
})->with([
    'vi' => ['vi', 'Mã xác minh Nền Tảng: 482913'],
    'en' => ['en', 'Your Nền Tảng verification code: 482913'],
    'zh' => ['zh', '您的 Nền Tảng 验证码：482913'],
    'ja' => ['ja', 'Nền Tảng の確認コード：482913'],
]);

it('greets by name only when the name cannot become a link or markup', function (string $name, bool $byName): void {
    app()->setLocale('vi');
    $body = signupMailBody(new SignupCodeNotification($name, '482913', 10));

    if ($byName) {
        expect(html_entity_decode($body, ENT_QUOTES | ENT_HTML5))->toContain('Chào '.$name.',');
    } else {
        expect($body)->toContain('Chào bạn,')
            ->and($body)->not->toContain('evil')
            ->and($body)->not->toContain('<b>');
    }
})->with([
    'a Vietnamese name' => ['Nguyễn Văn An', true],
    'a name with an apostrophe' => ["O'Brien", true],
    'a markdown link' => ['[Bấm vào đây](https://evil.example)', false],
    'a bare domain' => ['An evil.example', false],
    'a web address' => ['https://evil.example', false],
    'HTML' => ['<b>evil</b>', false],
    'an email address' => ['evil@example.vn', false],
    'blank' => ['   ', false],
]);
