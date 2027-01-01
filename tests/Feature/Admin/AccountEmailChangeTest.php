<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SupportSessions;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Fixtures\RecordingQueue;
use Tests\Fixtures\WindowOver;

/*
 * Changing the sign-in email from My account. Besides the password the member passes the second
 * step they use to sign in (the authenticator app or a recovery code when it is on, else a code
 * mailed to the current address), then types the code mailed to the new address. The old address
 * always hears of the change; staff signed in for support cannot do it; the codes are single use,
 * expire after ten minutes, are tried and sent a bounded number of times and never pass as
 * sign-in codes; whether another account holds the new address is told only to whoever reads
 * that mailbox.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    app()->setLocale('vi');
    RateLimiter::clear('email-change-send-ip:'.sha1('127.0.0.1'));
    Notification::fake();
});

function emMember(array $attributes = []): User
{
    $user = User::factory()->create(['email' => 'em-'.Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('old-password-123'), ...$attributes]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    foreach (['account-reauth', 'email-change-send', 'email-change-verify', 'email-otp-send'] as $limiter) {
        RateLimiter::clear($limiter.':'.$user->id);
    }
    Cache::forget('email-change:'.$user->id);

    return $user->fresh();
}

function emWithApp(User $user): User
{
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));

    return $user->fresh();
}

/** @return Livewire\Features\SupportTesting\Testable */
function emPage(User $user): mixed
{
    return Livewire::actingAs($user)->test(Account::class);
}

function emNewAddress(): string
{
    return 'moi-'.Str::lower(Str::random(10)).'@congty.vn';
}

/** @return list<EmailChangeCodeNotification> the code mails sent to $address, oldest first */
function emCodeMails(string $address): array
{
    return Notification::sent(new AnonymousNotifiable, EmailChangeCodeNotification::class,
        fn ($notification, $channels, $notifiable): bool => ($notifiable->routes['mail'] ?? null) === $address,
    )->values()->all();
}

/** The six digits of the newest code mailed to $address, as the member reads them in the mail. */
function emCode(string $address): string
{
    $mails = emCodeMails($address);
    expect($mails)->not->toBe([]);
    $mail = app(Tenancy::class)->enter(1, fn () => end($mails)->toMail(new AnonymousNotifiable));
    preg_match('/\b(\d{6})\b/', implode("\n", $mail->introLines), $m);

    return $m[1] ?? '';
}

/** Walk steps 1 and 2 for a member without the app: returns the page waiting for the new code. */
function emToLastStep(User $user, string $new): mixed
{
    $page = emPage($user)->call('openEmailChange')
        ->set('newEmail', $new)->set('emailPassword', 'old-password-123')
        ->call('startEmailChange')->assertHasNoErrors()->assertSet('emailStep', 2);

    return $page->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor')
        ->assertHasNoErrors()->assertSet('emailStep', 3);
}

function emAudit(string $action, User $user): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', $action)->where('actor_id', $user->id)->get()->all();
}

// ── the whole change ─────────────────────────────────────────────────────────

it('changes the email after the password, a code to the current address and a code to the new one', function (): void {
    $user = emMember();
    $old = $user->email;
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $old, $new): void {
        $page = emPage($user)->call('openEmailChange')->assertSet('emailStep', 1)
            ->set('newEmail', '  '.Str::upper($new).' ')->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')
            ->assertHasNoErrors()->assertSet('emailStep', 2)->assertSet('emailFactor', 'mail');

        // the second step's code goes to the address the member signs in with today, nothing to the new one yet
        expect(emCodeMails($old))->toHaveCount(1)->and(emCodeMails($new))->toBe([]);

        $page->set('emailFactorCode', emCode($old))->call('verifyEmailFactor')
            ->assertHasNoErrors()->assertSet('emailStep', 3);
        expect(emCodeMails($new))->toHaveCount(1);

        $page->set('emailCode', implode(' ', str_split(emCode($new), 3)))->call('confirmEmailChange')
            ->assertHasNoErrors()->assertSet('emailStep', 0)
            ->assertSee('Đã đổi email đăng nhập. Đã gửi thư báo tới địa chỉ cũ.')
            ->assertSee($new);
    });

    $fresh = $user->fresh();
    expect($fresh->email)->toBe($new)
        ->and($fresh->email_verified_at)->not->toBeNull()
        ->and(Cache::get('email-change:'.$user->id))->toBeNull();

    // the old address is told, on its own (a queued mail cannot follow the account to the new one)
    Notification::assertSentOnDemand(EmailChangedNotification::class, fn ($notice, $channels, $notifiable): bool => $notifiable->routes['mail'] === $old && $channels === ['mail']);
    Notification::assertNotSentTo($fresh, EmailChangedNotification::class);

    $rows = emAudit('identity.email.changed', $user);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->actor_label)->toBe($old)
        ->and(json_decode((string) $rows[0]->meta, true))->toBe(['fields' => ['email']])
        ->and(json_encode($rows[0]))->not->toContain($new);

    // the old address's right to undo the change is stored with it
    $reversal = EmailChangeReversal::query()->where('user_id', $user->id)->sole();
    expect($reversal->old_email)->toBe($old)
        ->and($reversal->new_email)->toBe($new)
        ->and($reversal->used_at)->toBeNull();
});

it('keeps the first address\'s right alone when the member moves the account back on this page', function (): void {
    $user = emMember();
    $old = $user->email;
    $new = emNewAddress();
    $move = function (User $user, string $to): void {
        Notification::fake();
        app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $to)->set('emailCode', emCode($to))->call('confirmEmailChange')
            ->assertHasNoErrors()->assertSet('emailStep', 0));
    };

    $move($user, $new);
    expect($user->fresh()->email)->toBe($new);
    $move($user->fresh(), $old);

    $request = EmailChangeReversal::query()->where('user_id', $user->id)->sole();
    expect($user->fresh()->email)->toBe($old)
        ->and($request->old_email)->toBe($old)
        ->and($request->used_at)->toBeNull()
        ->and(emAudit('identity.email.changed', $user))->toHaveCount(2);
});

it('changes the email, and puts it on record, when the notice to the old address cannot be queued', function (): void {
    Exceptions::fake();
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $code = emCode($new);
        Notification::swap(new ChannelManager(app())); // the real one again: the notice must reach the queue
        RecordingQueue::install()->fault = new RuntimeException('the queue is down');

        $page->set('emailCode', $code)->call('confirmEmailChange')->assertHasNoErrors()->assertSet('emailStep', 0);
    });

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the queue is down');
    expect($user->fresh()->email)->toBe($new)
        ->and(emAudit('identity.email.notice_failed', $user))->toHaveCount(1);
});

it('masks the new address in the notice to the old one and says how to reach support', function (): void {
    config(['support.mailbox' => 'hotro@nentang.test']);
    $notice = new EmailChangedNotification('15/11/2026 09:30', EmailChange::mask('nguyen.van@congty.vn'));
    $mail = app(Tenancy::class)->enter(1, fn () => $notice->toMail(new AnonymousNotifiable));
    $text = implode("\n", $mail->introLines);

    expect(EmailChange::mask('nguyen.van@congty.vn'))->toBe('n***@congty.vn')
        ->and($text)->toContain('n***@congty.vn')->toContain('15/11/2026 09:30')->toContain('hotro@nentang.test')
        ->and($text)->not->toContain('nguyen.van')
        ->and($notice->via(new AnonymousNotifiable))->toBe(['mail']);
});

it('never gives a sender\'s address as the way to reach support', function (string $phone, string $sentence): void {
    // no support mailbox set, and the worker still holds the sender of another website's mail
    config(['support.mailbox' => '', 'support.phone' => $phone, 'mail.from.address' => 'info@another-website.test']);
    $notice = new EmailChangedNotification('15/11/2026 09:30', 'n***@congty.vn');
    $lines = app(Tenancy::class)->enter(1, fn () => $notice->toMail(new AnonymousNotifiable))->introLines;

    expect(implode("\n", $lines))->toContain($sentence)->not->toContain('@another-website.test');
})->with([
    'a support phone is set' => ['0912 345 678', 'liên hệ hỗ trợ ngay: 0912 345 678.'],
    'nothing is set' => ['', 'hãy báo ngay cho quản trị website.'],
]);

it('puts the undo button in the notice, with its hours, and leaves both out without a link', function (): void {
    // the button goes only into a mail a stored outbox carries (UnsentMailLogTest has the other half)
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password', 'from_address' => 'no-reply@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
    $notice = new EmailChangedNotification('09:30 15/11/2026', 'n***@congty.vn');
    $draw = fn () => app(Tenancy::class)->enter(1, fn () => $notice->toMail(new AnonymousNotifiable));
    $without = $draw();
    $notice->notMeUrl = 'https://site.test/admin/email/not-me?token=abc';
    $with = $draw();

    expect($without->actionUrl)->toBeNull()
        ->and($with->actionUrl)->toBe($notice->notMeUrl)
        ->and($with->actionText)->toBe('Không phải tôi')
        ->and(implode("\n", $with->introLines))->toContain(EmailChangeReversals::TTL_HOURS.' giờ')
        ->and((string) $with->render())->toContain('token=abc');
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

it('writes the notice in the language the member saved, not the one this browser is switched to', function (): void {
    $user = emMember(['preferences' => ['locale' => 'ja']]);
    $new = emNewAddress();
    emToLastStep($user, $new)->set('emailCode', emCode($new))->call('confirmEmailChange')->assertSet('emailStep', 0);

    expect(Notification::sent(new AnonymousNotifiable, EmailChangedNotification::class)->sole()->locale)->toBe('ja');
});

it('mails each change its own working link, and leaves the token out of the audit log', function (): void {
    $user = emMember();
    foreach ([1, 2] as $turn) {
        $new = emNewAddress();
        emToLastStep($user->fresh(), $new)->set('emailCode', emCode($new))->call('confirmEmailChange')->assertSet('emailStep', 0);
    }

    $links = Notification::sent(new AnonymousNotifiable, EmailChangedNotification::class)->pluck('notMeUrl')->unique();
    expect($links)->toHaveCount(2);
    foreach ($links as $link) {
        parse_str((string) parse_url((string) $link, PHP_URL_QUERY), $query);
        expect(app(EmailChangeReversals::class)->find((string) ($query['token'] ?? '')))->not->toBeNull()
            ->and(DB::connection('pgsql_admin')->table('audit_logs')->whereRaw('meta::text like ?', ['%'.$query['token'].'%'])->exists())->toBeFalse();
    }
});

it('asks for the authenticator app instead of a mailed code when it is on, and takes a recovery code once', function (int $hours, bool $known): void {
    $user = emWithApp(emMember());
    // turned on long ago; the app of today was put in place $hours hours ago
    $user->forceFill(['two_factor_confirmed_at' => now()->subDays(100), 'two_factor_secret_set_at' => now()->subHours($hours)])->save();
    $secret = (string) $user->two_factor_secret;
    $recovery = $user->two_factor_recovery_codes[0];
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $secret, $recovery, $new): void {
        $page = emPage($user)->call('openEmailChange')
            ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')
            ->assertHasNoErrors()->assertSet('emailStep', 2)->assertSet('emailFactor', 'app');
        expect(emCodeMails($user->email))->toBe([]);

        $page->set('emailFactorCode', '000000')->call('verifyEmailFactor')->assertHasErrors('emailFactorCode')->assertSet('emailStep', 2);
        $page->set('emailFactorCode', (new Google2FA)->getCurrentOtp($secret))->call('verifyEmailFactor')
            ->assertHasNoErrors()->assertSet('emailStep', 3);

        // again, with a recovery code: it is used up
        $page->call('cancelEmailChange')->assertSet('emailStep', 0)->call('openEmailChange')
            ->set('newEmail', $new)->set('emailPassword', 'old-password-123')->call('startEmailChange')
            ->set('emailUseRecovery', true)->set('emailFactorCode', ' '.Str::lower($recovery).' ')->call('verifyEmailFactor')
            ->assertHasNoErrors()->assertSet('emailStep', 3);
        $page->set('emailCode', emCode($new))->call('confirmEmailChange')->assertHasNoErrors()->assertSet('emailStep', 0);
    });

    expect($user->fresh()->two_factor_recovery_codes)->not->toContain($recovery)
        ->and($user->fresh()->email)->toBe($new)
        // which app the account had is stored with the right to undo the change, as a hash, unless it
        // was put in place too shortly before
        ->and(EmailChangeReversal::query()->where('user_id', $user->id)->sole()->authenticator_hash)
        ->toBe($known ? hash('sha256', 'email-change-authenticator|'.$secret) : null);
})->with(['an app in place for 73 hours' => [73, true], 'an app moved here an hour ago' => [1, false]]);

it('takes a recovery code issued before the 8-character form once, however it is typed', function (): void {
    $user = emWithApp(emMember());
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'fghij-67890']])->save();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $start = fn () => emPage($user->fresh())->call('openEmailChange')
            ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')->call('startEmailChange')
            ->assertSet('emailFactor', 'app')->set('emailUseRecovery', true);

        $start()->set('emailFactorCode', 'ABCDE 12345')->call('verifyEmailFactor')
            ->assertHasNoErrors()->assertSet('emailStep', 3);
        $start()->set('emailFactorCode', 'abcde-12345')->call('verifyEmailFactor')
            ->assertHasErrors('emailFactorCode')->assertSet('emailStep', 2);
    });

    expect($user->fresh()->two_factor_recovery_codes)->toBe(['fghij-67890']);
});

it('refuses an app code already used to sign in, and takes the next one', function (): void {
    $user = emWithApp(emMember());
    $secret = (string) $user->two_factor_secret;
    $code = totpCode($secret);
    expect(app(TwoFactorService::class)->verifyOnce($user, $code))->toBeTrue(); // the sign-in

    app(Tenancy::class)->enter(1, function () use ($user, $secret, $code): void {
        $page = emPage($user)->call('openEmailChange')
            ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailStep', 2)->assertSet('emailFactor', 'app');

        $page->set('emailFactorCode', $code)->call('verifyEmailFactor')->assertHasErrors('emailFactorCode')->assertSet('emailStep', 2);
        $page->set('emailFactorCode', totpCode($secret, 1))->call('verifyEmailFactor')->assertHasNoErrors()->assertSet('emailStep', 3);
    });
});

// ── step 1 ─────────────────────────────────────────────────────────

it('checks the new address when the member leaves the field, with the board wording', function (string $typed, ?string $error): void {
    $user = emMember();
    $typed = $typed === 'CURRENT' ? Str::upper($user->email) : $typed;

    app(Tenancy::class)->enter(1, function () use ($user, $typed, $error): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', $typed);
        $error === null ? $page->assertHasNoErrors('newEmail') : $page->assertHasErrors(['newEmail' => $error]);
    });
})->with([
    'not an address' => ['ten-congty', 'Email chưa đúng dạng, ví dụ ten@congty.vn.'],
    'no ending' => ['ten@congty', 'Email chưa đúng dạng, ví dụ ten@congty.vn.'],
    'too long' => [str_repeat('a', 250).'@congty.vn', 'Email chưa đúng dạng, ví dụ ten@congty.vn.'],
    'the current one' => ['CURRENT', 'Đây là email bạn đang dùng. Nhập địa chỉ mới.'],
    'a good one' => ['ten@congty.vn', null],
]);

it('sends nothing until the address is right and the password is the member\'s', function (string $new, string $password, string $field, string $error): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, fn () => emPage($user)->call('openEmailChange')
        ->set('newEmail', $new)->set('emailPassword', $password)
        ->call('startEmailChange')
        ->assertHasErrors([$field => $error])->assertSet('emailStep', 1));

    expect(emCodeMails($user->email))->toBe([])->and(Cache::get('email-change:'.$user->id))->toBeNull();
})->with([
    'bad address' => ['ten-congty', 'old-password-123', 'newEmail', 'Email chưa đúng dạng, ví dụ ten@congty.vn.'],
    'no password' => ['ten@congty.vn', '', 'emailPassword', 'Nhập mật khẩu bạn đang dùng để xác nhận là bạn.'],
    'wrong password' => ['ten@congty.vn', 'not-my-password', 'emailPassword', 'Mật khẩu chưa đúng. Gõ lại — chú ý chữ hoa và bộ gõ tiếng Việt.'],
]);

it('pauses the password check after five wrong tries', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', 'ten@congty.vn');
        foreach (range(1, 5) as $_) {
            $page->set('emailPassword', 'not-my-password')->call('startEmailChange');
        }
        $page->set('emailPassword', 'old-password-123')->call('startEmailChange')
            ->assertHasErrors(['emailPassword' => fn (array $rules, array $messages): bool => str_starts_with($messages[0] ?? '', 'Bạn đã thử sai nhiều lần.')])->assertSet('emailStep', 1);
    });
});

it('does not start for an account that has no password', function (): void {
    $user = emMember();
    // No password on record (written past the hashing cast): a social sign-in is the only way in.
    User::query()->whereKey($user->id)->update(['password' => '']);
    $user = $user->fresh();

    app(Tenancy::class)->enter(1, fn () => emPage($user)->call('openEmailChange')
        ->assertSet('emailStep', 0)->assertSet('dialogOpen', false)->assertSet('dialog', '')
        ->assertSee('Tài khoản này chưa có mật khẩu nên chưa đổi được email.'));
});

it('answers an address another account holds exactly as a free one until its mailbox code is typed', function (): void {
    $user = emMember();
    $other = User::factory()->create(['email' => emNewAddress()]);

    app(Tenancy::class)->enter(1, function () use ($user, $other): void {
        $page = emToLastStep($user, Str::upper($other->email));
        expect(emCodeMails($other->email))->toHaveCount(1);

        // only whoever reads that mailbox learns it is taken
        $page->set('emailCode', emCode($other->email))->call('confirmEmailChange')
            ->assertHasErrors(['emailCode' => 'Không đổi được sang địa chỉ này. Nếu đó là tài khoản khác của bạn, hãy nhờ hỗ trợ.']);
    });

    expect($user->fresh()->email)->not->toBe($other->email)
        ->and($other->fresh()->email)->toBe($other->email)
        ->and(emAudit('identity.email.changed', $user))->toBe([]);
    Notification::assertNotSentTo(new AnonymousNotifiable, EmailChangedNotification::class);
});

it('refuses at the last step an address another account took meanwhile', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        User::factory()->create(['email' => Str::upper($new)]);

        $page->set('emailCode', emCode($new))->call('confirmEmailChange')
            ->assertHasErrors(['emailCode' => 'Không đổi được sang địa chỉ này. Nếu đó là tài khoản khác của bạn, hãy nhờ hỗ trợ.']);
        // the signed-in account keeps nothing of the refused address
        expect(auth()->user()?->email)->not->toBe($new)
            ->and(auth()->user()?->isDirty())->toBeFalse();
    });

    expect(User::query()->where('email', $new)->count())->toBe(1)
        ->and($user->fresh()->email)->not->toBe($new)
        ->and(EmailChangeReversal::query()->where('user_id', $user->id)->count())->toBe(0);
});

// ── the codes ─────────────────────────────────────────────────────────

it('never lets the change codes pass as sign-in codes or use up the sign-in code sends', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, fn () => emToLastStep($user, emNewAddress()));

    $code = emCode($user->email);
    expect(app(EmailOtp::class)->verify($user, $code))->toBeFalse()
        ->and(RateLimiter::attempts('email-otp-send:'.$user->id))->toBe(0);
});

it('burns a code after five wrong tries, on record, and takes only a fresh one', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $right = emCode($new);
        $wrong = $right === '111111' ? '222222' : '111111';
        foreach (range(1, 5) as $_) {
            $page->set('emailCode', $wrong)->call('confirmEmailChange')->assertHasErrors('emailCode');
        }
        foreach (range(1, 3) as $_) {
            $page->set('emailCode', $right)->call('confirmEmailChange')
                ->assertHasErrors(['emailCode' => 'Bạn đã nhập sai nhiều lần. Bấm Gửi lại mã để nhận mã mới.'])
                ->assertSet('emailStep', 3);
        }
    });

    // one row for the lock, however many tries come after it
    expect($user->fresh()->email)->not->toBe($new)
        ->and(emAudit('identity.email.change_locked', $user))->toHaveCount(1);
});

it('takes six digits only, spaces allowed, with the board wording', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $new)
        ->set('emailCode', '12345')->call('confirmEmailChange')
        ->assertHasErrors(['emailCode' => 'Mã gồm đúng 6 số, ví dụ 123 456.']));

    expect(RateLimiter::attempts('email-change-verify:'.$user->id))->toBe(0);
});

it('lets a code go after ten minutes', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $code = emCode($new);
        $this->travel(11)->minutes();
        $page->set('emailCode', $code)->call('confirmEmailChange')->assertNotSet('emailStep', 0);
    });

    expect($user->fresh()->email)->not->toBe($new)->and(emAudit('identity.email.changed', $user))->toBe([]);
});

it('sends a code again only after a minute, and only the newest one works', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $first = emCode($new);

        $page->set('emailCode', '123 4')->call('resendEmailCode')->assertHasNoErrors()
            ->assertSee('Vừa gửi mã xong. Đợi một chút rồi bấm Gửi lại mã.')
            ->assertSet('emailCode', '123 4'); // the code already mailed stands, so the digits typed stay
        expect(emCodeMails($new))->toHaveCount(1);

        $this->travel(61)->seconds();
        $page->call('resendEmailCode')->assertSee('Đã gửi lại mã tới '.$new.'.')->assertSet('emailCode', '');
        expect(emCodeMails($new))->toHaveCount(2);
        $second = emCode($new);

        if ($first !== $second) {
            $page->set('emailCode', $first)->call('confirmEmailChange')->assertHasErrors('emailCode');
        }
        $page->set('emailCode', $second)->call('confirmEmailChange')->assertHasNoErrors()->assertSet('emailStep', 0);
    });

    expect($user->fresh()->email)->toBe($new);
});

it('caps the code mails of one account in an hour, on record', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new); // two mails: the current address, then the new one
        foreach (range(1, 8) as $_) {
            $this->travel(61)->seconds();
            $page->call('resendEmailCode');
        }
    });

    // one row for the cap, not one per refused click
    expect(count(emCodeMails($user->email)) + count(emCodeMails($new)))->toBe(EmailChange::MAX_SENDS_PER_HOUR)
        ->and(emAudit('identity.email.code_throttled', $user))->toHaveCount(1);
});

it('caps the code mails to one new address in an hour, on its own key', function (): void {
    $user = emMember();
    $new = emNewAddress();
    foreach (range(1, EmailChange::MAX_SENDS_PER_HOUR_PER_ADDRESS) as $_) {
        RateLimiter::hit('email-change-send-to:new:'.sha1($new), 3600);
    }

    app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $new));

    expect(emCodeMails($new))->toBe([])
        ->and(emAudit('identity.email.code_throttled', $user))->toHaveCount(1);
});

it('still sends a member the second-step code when other accounts keep naming their address as a new one', function (): void {
    $user = emMember();
    foreach (range(1, EmailChange::MAX_SENDS_PER_HOUR_PER_ADDRESS) as $_) {
        RateLimiter::hit('email-change-send-to:new:'.sha1($user->email), 3600);
    }

    app(Tenancy::class)->enter(1, fn () => emToLastStep($user, emNewAddress()));

    expect(emCodeMails($user->email))->toHaveCount(1);
});

it('caps the code mails from one network address in an hour', function (): void {
    $user = emMember();
    foreach (range(1, EmailChange::MAX_SENDS_PER_HOUR_PER_IP) as $_) {
        RateLimiter::hit('email-change-send-ip:'.sha1('127.0.0.1'), 3600);
    }

    app(Tenancy::class)->enter(1, fn () => emPage($user)->call('openEmailChange')
        ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
        ->call('startEmailChange')->assertHasNoErrors()->assertSet('emailStep', 2));

    expect(emCodeMails($user->email))->toBe([])
        ->and(emAudit('identity.email.code_throttled', $user))->toHaveCount(1);
});

it('mails only one code when two presses reach the last place of a cap together', function (string $cap): void {
    $user = emMember();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:31:40', 'UTC'));
    [$key, $max] = emCap($cap, $user, null);
    foreach (range(1, $max - 1) as $_) {
        RateLimiter::hit($key, 1800);
    }
    // the other press takes the last place right after this one saw it free
    $counted = [];
    RateLimiter::swap(new class($key, $counted) extends CacheRateLimiter
    {
        private bool $taken = false;

        /** @param  list<string>  $counted */
        public function __construct(private readonly string $watched, private array &$counted)
        {
            parent::__construct(Cache::store(Cast::string(config('cache.limiter')) ?: null));
        }

        #[Override]
        public function increment($key, $decaySeconds = 60, $amount = 1): int
        {
            if (str_starts_with((string) $key, 'email-change-send') && $amount > 0) {
                $this->counted[] = (string) $key;
            }

            return parent::increment($key, $decaySeconds, $amount);
        }

        #[Override]
        public function tooManyAttempts($key, $maxAttempts): bool
        {
            $full = parent::tooManyAttempts($key, $maxAttempts);
            if ($key === $this->watched && ! $this->taken) {
                $this->taken = true;
                $this->hit($key, 1800);
            }

            return $full;
        }
    });

    app(Tenancy::class)->enter(1, function () use ($user): void {
        emStart($user, emNewAddress())->assertSet('emailCap', 'entry')->assertSee('tạm chưa gửi được mã mới');
    });

    expect(emCodeMails($user->email))->toBe([])
        ->and(emAudit('identity.email.code_throttled', $user))->toHaveCount(1);
    // the press stops at the number that refused it: the ones after it were never counted
    $order = array_map(fn (string $each): string => emCap($each, $user, null)[0], ['account', 'ip', 'address']);
    expect(array_slice($counted, 1))->toBe(array_slice($order, 0, (int) array_search($key, $order, true) + 1));
    // what it counted is given back
    foreach (['account', 'ip', 'address'] as $each) {
        [$eachKey, $eachMax] = emCap($each, $user, null);
        expect((int) RateLimiter::attempts($eachKey))->toBe($each === $cap ? $eachMax : 0);
    }
})->with(['account', 'ip', 'address']);

it('takes nothing off a new hour when the last cap refuses a code counted in the one before', function (): void {
    $user = emMember();
    $account = emCap('account', $user, null)[0];
    [$address, $max] = emCap('address', $user, null);
    WindowOver::beforeCounting($address, $max, $account);

    app(Tenancy::class)->enter(1, fn () => emStart($user, emNewAddress()));

    expect(emCodeMails($user->email))->toBe([])
        ->and((int) RateLimiter::attempts($account))->toBe(1)
        ->and((int) RateLimiter::attempts($address))->toBe($max);
});

it('pauses the authenticator step after five wrong codes, even for the right one', function (): void {
    $user = emWithApp(emMember());
    $secret = (string) $user->two_factor_secret;

    app(Tenancy::class)->enter(1, function () use ($user, $secret): void {
        $page = emPage($user)->call('openEmailChange')
            ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailStep', 2)->assertSet('emailFactor', 'app');
        $right = (new Google2FA)->getCurrentOtp($secret);
        $wrong = $right === '111111' ? '222222' : '111111';
        foreach (range(1, EmailChange::MAX_TRIES) as $_) {
            $page->set('emailFactorCode', $wrong)->call('verifyEmailFactor')->assertHasErrors('emailFactorCode');
        }
        $page->set('emailFactorCode', $right)->call('verifyEmailFactor')
            ->assertHasErrors('emailFactorCode')->assertSet('emailStep', 2);
    });

    expect(emAudit('identity.email.change_locked', $user))->toHaveCount(1);
});

it('starts again when the account\'s email changed some other way before the last code', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        User::query()->whereKey($user->id)->update(['email' => 'khac-'.Str::lower(Str::random(8)).'@example.test']);

        $page->set('emailCode', emCode($new))->call('confirmEmailChange')
            ->assertHasNoErrors()->assertSet('emailStep', 1)->assertSee('Yêu cầu đổi email đã hết hạn. Bắt đầu lại từ đầu.');
    });

    expect($user->fresh()->email)->not->toBe($new)
        ->and(emAudit('identity.email.changed', $user))->toBe([]);
});

it('never takes one member\'s code for another member\'s change', function (): void {
    $a = emMember();
    $b = emMember();
    $newA = emNewAddress();
    $newB = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($a, $b, $newA, $newB): void {
        emToLastStep($a, $newA);
        $pageB = emToLastStep($b, $newB);
        if (emCode($newA) !== emCode($newB)) { // two random codes alike: nothing to tell apart
            $pageB->set('emailCode', emCode($newA))->call('confirmEmailChange')->assertHasErrors('emailCode')->assertSet('emailStep', 3);
            expect($b->fresh()->email)->toBe($b->email);
        }
        // B's own code still works afterwards: A's code neither passed nor burnt B's change
        $pageB->set('emailCode', emCode($newB))->call('confirmEmailChange')->assertHasNoErrors()->assertSet('emailStep', 0);
    });

    expect($b->fresh()->email)->toBe($newB)->and($a->fresh()->email)->toBe($a->email);
});

it('burns a sign-in code already mailed to the old address once the email moves', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        expect(app(EmailOtp::class)->send($user))->toBeTrue();
        expect(Cache::has('email-otp:'.$user->id))->toBeTrue();

        emToLastStep($user, $new)->set('emailCode', emCode($new))->call('confirmEmailChange')
            ->assertHasNoErrors()->assertSet('emailStep', 0);
    });

    expect($user->fresh()->email)->toBe($new)
        ->and(Cache::has('email-otp:'.$user->id))->toBeFalse();
});

// ── order and binding ─────────────────────────────────────────────────────────

it('never skips the second step, and changes to the address the code went to', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emPage($user)->call('openEmailChange')
            ->set('newEmail', $new)->set('emailPassword', 'old-password-123')->call('startEmailChange')
            ->set('emailCode', '123456')->call('confirmEmailChange');
        expect($user->fresh()->email)->not->toBe($new);

        $page->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor')->assertSet('emailStep', 3)
            ->set('newEmail', 'ke-gian@congty.vn')
            ->set('emailCode', emCode($new))->call('confirmEmailChange')->assertHasNoErrors();
    });

    expect($user->fresh()->email)->toBe($new);
});

it('drops a change begun in another browser session', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->call('openEmailChange')
            ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')->call('startEmailChange');
        $code = emCode($user->email);
        session()->setId(Str::random(40));

        $page->set('emailFactorCode', $code)->call('verifyEmailFactor')
            ->assertSee('Yêu cầu đổi email đã hết hạn. Bắt đầu lại từ đầu.')->assertSet('emailStep', 1);
    });
});

it('starts again from the address when the member goes back', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $new)
        ->call('backEmailChange')->assertSet('emailStep', 1)->assertSet('newEmail', $new)->assertSet('emailPassword', ''));

    expect(Cache::get('email-change:'.$user->id))->toBeNull();
});

// ── after the change ─────────────────────────────────────────────────────────

it('signs the member\'s other devices out, keeps this one with a new session id, and drops a reset link of the old address', function (): void {
    $user = emMember();
    $old = $user->email;
    $new = emNewAddress();
    session()->setId(Str::random(40));
    session()->start();
    $before = session()->getId();
    $token = session()->token();
    $other = Str::random(40);
    app('session.store')->getHandler()->write($other, 'a:0:{}');
    app(SignedInDevices::class)->record($user, $other, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 1, null);
    DB::table('password_reset_tokens')->insert(['email' => $old, 'token' => Hash::make('x'), 'created_at' => now()]);

    $page = app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $new)
        ->set('emailCode', emCode($new))->call('confirmEmailChange')
        ->assertHasNoErrors()->assertSee('1 thiết bị khác đã tự đăng xuất.'));

    expect(app('session.store')->getHandler()->read($other))->toBe('')
        ->and(session()->getId())->not->toBe($before)
        ->and(session()->token())->toBeString()->not->toBe($token)
        ->and(auth()->id())->toBe($user->id)
        ->and(DB::table('password_reset_tokens')->where('email', $old)->exists())->toBeFalse();
    // the page stays, so its next press needs the form token of that new session
    $page->assertNoRedirect()->assertSeeHtml('data-screen="account" data-csrf="'.session()->token().'"');
});

it('only lets support staff look: the email change is refused during a support session', function (string $method): void {
    $user = emMember();
    $before = $user->getAttributes();

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    app(Tenancy::class)->enter(1, fn () => emPage($user)
        ->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
        ->set('emailFactorCode', '123456')->set('emailCode', '123456')
        ->call($method)
        ->assertForbidden());

    expect($user->fresh()->getAttributes())->toBe($before)->and(emCodeMails($user->email))->toBe([]);
})->with(['openEmailChange', 'startEmailChange', 'verifyEmailFactor', 'resendEmailCode', 'confirmEmailChange', 'backEmailChange', 'cancelEmailChange', 'toggleEmailRecovery', 'dismissDialog']);

it('drops a change half an hour after it began, however often its code was sent again', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        foreach (range(1, 3) as $_) {
            $this->travel(9)->minutes();
            $page->call('resendEmailCode')->assertSee('Đã gửi lại mã tới '.$new.'.');
        }
        $this->travel(4)->minutes(); // 31 minutes since it began, 4 since the last code
        $page->set('emailCode', emCode($new))->call('confirmEmailChange')
            ->assertSee('Yêu cầu đổi email đã hết hạn. Bắt đầu lại từ đầu.')->assertSet('emailStep', 1);
    });

    expect($user->fresh()->email)->not->toBe($new);
});

it('never lets another browser session of the member wipe a change pending in this one', function (): void {
    $user = emMember();
    $new = emNewAddress();
    $mine = Str::random(40);
    session()->setId($mine);

    app(Tenancy::class)->enter(1, function () use ($user, $new, $mine): void {
        $page = emToLastStep($user, $new);

        session()->setId(Str::random(40));
        emPage($user)->call('cancelEmailChange');
        session()->setId($mine);

        $page->set('emailCode', emCode($new))->call('confirmEmailChange')->assertHasNoErrors()->assertSet('emailStep', 0);
    });

    expect($user->fresh()->email)->toBe($new);
});

it('says so when the other devices could not be signed out after the change', function (): void {
    Exceptions::fake();
    $user = emMember();
    $new = emNewAddress();

    $config = config('database.redis');
    $flaky = new class(app(), Arr::pull($config, 'client', 'phpredis'), $config) extends RedisManager
    {
        public function __call($method, $parameters)
        {
            if (strtolower($method) === 'zremrangebyscore' && str_starts_with((string) ($parameters[0] ?? ''), 'signed_in_devices:')) {
                throw new RuntimeException('Valkey went away');
            }

            return parent::__call($method, $parameters);
        }
    };

    app(Tenancy::class)->enter(1, function () use ($user, $new, $flaky): void {
        $page = emToLastStep($user, $new)->set('emailCode', emCode($new));
        $real = app('redis');
        app()->instance('redis', $flaky);
        Redis::clearResolvedInstance('redis');
        try {
            $page->call('confirmEmailChange')->assertHasNoErrors()
                ->assertSee('chưa đăng xuất được các thiết bị khác', false)
                ->assertDontSee('Đã đổi email đăng nhập. Đã gửi thư báo tới địa chỉ cũ.</');
        } finally {
            app()->instance('redis', $real);
            Redis::clearResolvedInstance('redis');
        }
    });

    expect($user->fresh()->email)->toBe($new);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Valkey went away');
});

it('changes the email, and says so, when signing the other devices out meets a lock conflict', function (): void {
    Exceptions::fake();
    $user = emMember();
    $new = emNewAddress();
    $code = (string) Str::ulid();
    AuditLog::query()->create([
        'action' => SupportSessions::ENTERED, 'actor_id' => $user->id, 'actor_label' => $user->email,
        'impersonator_id' => User::factory()->create()->id, 'impersonator_label' => 'Support desk', 'site_id' => 1,
        'support_session_ulid' => $code, 'meta' => ['reason' => 'Khách nhờ xem giúp', 'minutes' => 30], 'created_at' => now()->subMinute(),
    ]);
    app(SignedInDevices::class)->record($user, Str::random(40), 'Chrome/131.0', 1, ['site_id' => 1, 'session_ulid' => $code]);
    $met = lockConflictOnce('insert into "audit_logs"', [SupportSessions::ENDED, $code]);

    app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $new)->set('emailCode', emCode($new))
        ->call('confirmEmailChange')->assertHasNoErrors()
        ->assertSee('chưa đăng xuất được các thiết bị khác', false));

    expect($met())->toBeTrue()
        ->and($user->fresh()->email)->toBe($new)
        ->and(emAudit(SupportSessions::ENDED, $user))->toBe([]);
    Exceptions::assertReported(DeadlockException::class);
});

it('leaves the email as it was when the connection is lost while the other devices are signed out', function (): void {
    $user = emMember();
    [$old, $new] = [$user->email, emNewAddress()];
    $code = (string) Str::ulid();
    AuditLog::query()->create([
        'action' => SupportSessions::ENTERED, 'actor_id' => $user->id, 'actor_label' => $user->email,
        'impersonator_id' => User::factory()->create()->id, 'impersonator_label' => 'Support desk', 'site_id' => 1,
        'support_session_ulid' => $code, 'meta' => ['reason' => 'Khách nhờ xem giúp', 'minutes' => 30], 'created_at' => now()->subMinute(),
    ]);
    app(SignedInDevices::class)->record($user, Str::random(40), 'Chrome/131.0', 1, ['site_id' => 1, 'session_ulid' => $code]);
    $met = connectionLostOnce('insert into "audit_logs"', [SupportSessions::ENDED, $code]);

    // the change went with the connection too: a fault, not «đã đổi email»
    expect(fn () => app(Tenancy::class)->enter(1, fn () => emToLastStep($user, $new)->set('emailCode', emCode($new))
        ->call('confirmEmailChange')))->toThrow(PDOException::class);

    expect($met())->toBeTrue()
        ->and($user->fresh()->email)->toBe($old)
        ->and(emAudit(SupportSessions::ENDED, $user))->toBe([]);
});

// ── the «Đổi email đăng nhập» dialog ─────────────────────────────────────────

/** The opening tag of the element with $id in the page as drawn now. */
function emTag(mixed $page, string $id): string
{
    preg_match('/<[a-z]+\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*>/', $page->html(), $m);

    return $m[0] ?? '';
}

it('opens «Đổi email đăng nhập» at step 1 from the button beside the sign-in email', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->assertSeeHtml('wire:click="openEmailChange"')->assertSee('Đổi email')
            ->assertSee('Đổi email cần mật khẩu và mã xác minh gửi tới địa chỉ mới.')
            ->assertDontSee('Bước 1/3');
        expect(emTag($page, 'ac-em-open'))->not->toMatch('/\sdisabled(="[^"]*")?[\s>]/');

        $page->call('openEmailChange')
            ->assertSet('dialogOpen', true)->assertSet('dialog', 'email')->assertSet('emailStep', 1)
            ->assertDispatched('account-focus', id: 'ac-em-new')
            ->assertSee('Đổi email đăng nhập')
            ->assertSee('Bước 1/3 · Nhập email mới và mật khẩu hiện tại.')
            ->assertSee('Email mới')->assertSee('Mật khẩu hiện tại')
            ->assertSee('Tiếp theo: xác nhận là bạn (mã gửi tới email hiện tại), rồi nhập mã 6 số gửi tới email mới.')
            ->assertSee('Địa chỉ cũ nhận thư báo, thường kèm nút "Không phải tôi" để chặn ngay nếu không phải bạn đổi.')
            ->assertSeeHtml('wire:click="cancelEmailChange"')->assertSeeHtml('wire:click="startEmailChange"');
        expect(emTag($page, 'ac-em-new'))->toContain('type="email"')->toContain('autocomplete="email"')->toContain('autofocus')
            ->and(emTag($page, 'ac-em-pw'))->toContain('autocomplete="current-password"');
    });
});

it('names the authenticator app as the next step on an account that has it on', function (): void {
    $user = emWithApp(emMember());

    app(Tenancy::class)->enter(1, fn () => emPage($user)->call('openEmailChange')
        ->assertSee('Tiếp theo: xác nhận là bạn (mã trên ứng dụng xác thực), rồi nhập mã 6 số gửi tới email mới.')
        ->assertSee('Địa chỉ cũ nhận thư báo, thường kèm nút "Không phải tôi" để chặn ngay nếu không phải bạn đổi.'));
});

it('shows step 1\'s errors under their fields, linked and announced, and focuses the first one', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', 'khong-dung')->call('startEmailChange')
            ->assertDispatched('account-focus', id: 'ac-em-new')
            ->assertSee('Email chưa đúng dạng, ví dụ ten@congty.vn.')
            ->assertSee('Nhập mật khẩu bạn đang dùng để xác nhận là bạn.');
        expect(emTag($page, 'ac-em-new'))->toContain('aria-invalid="true"')->toContain('aria-describedby="ac-em-new-h"')
            ->and(emTag($page, 'ac-em-new-h'))->toContain('role="alert"')
            ->and(emTag($page, 'ac-em-pw-h'))->toContain('role="alert"');

        $page->set('newEmail', emNewAddress())->set('emailPassword', 'wrong-password-1')->call('startEmailChange')
            ->assertDispatched('account-focus', id: 'ac-em-pw')
            ->assertSee('Mật khẩu chưa đúng. Gõ lại — chú ý chữ hoa và bộ gõ tiếng Việt.')
            ->assertSet('emailStep', 1);
    });
});

it('draws step 2 with a code mailed to the current address, «Gửi lại mã» and «Quay lại»', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailStep', 2)
            ->assertDispatched('account-focus', id: 'ac-em-f')
            ->assertSee('Bước 2/3 · Xác nhận là bạn: đã gửi mã 6 số tới email hiện tại '.$user->email.'.')
            ->assertSee('Mã 6 số trong thư')
            ->assertSee('Không thấy thư? Xem thư mục Quảng cáo hoặc Thư rác, rồi bấm Gửi lại mã.')
            ->assertSee('Gửi lại mã')->assertSee('Đang gửi…')->assertSee('Quay lại')->assertSee('Đang kiểm…')
            ->assertSeeHtml('wire:click="resendEmailCode"')->assertSeeHtml('wire:click="verifyEmailFactor"')
            ->assertSeeHtml('wire:click="backEmailChange"')
            ->assertDontSee('Dùng mã khôi phục');
        expect(emTag($page, 'ac-em-f'))->toContain('maxlength="7"')->toContain('placeholder="123 456"')
            ->toContain('inputmode="numeric"')->toContain('max-w-[220px]')->toContain('aria-describedby="ac-em-f-h"');
    });
});

it('shows each refusal of the mailed second-step code in the dialog, on the code field', function (): void {
    $user = emMember();
    $old = $user->email;

    app(Tenancy::class)->enter(1, function () use ($user, $old): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailStep', 2);
        $right = emCode($old);
        $wrong = $right === '111111' ? '222222' : '111111';

        $page->set('emailFactorCode', '12 34')->call('verifyEmailFactor')
            ->assertSee('Mã gồm đúng 6 số, ví dụ 123 456.')->assertDispatched('account-focus', id: 'ac-em-f');
        expect(emTag($page, 'ac-em-f-h'))->toContain('role="alert"')
            ->and(emTag($page, 'ac-em-f'))->toContain('aria-invalid="true"');

        $page->set('emailFactorCode', $wrong)->call('verifyEmailFactor')
            ->assertSee('Mã chưa đúng. Mở thư mới nhất gửi tới '.$old.' và nhập 6 số trong thư.');

        // resent too soon: a passing notice, as the server always said it
        $page->call('resendEmailCode')->assertSee('Vừa gửi mã xong. Đợi một chút rồi bấm Gửi lại mã.')->assertSet('emailStep', 2);

        foreach (range(1, EmailChange::MAX_TRIES) as $_) {
            $page->set('emailFactorCode', $wrong)->call('verifyEmailFactor');
        }
        $page->assertSee('Bạn đã nhập sai nhiều lần. Bấm Gửi lại mã để nhận mã mới.')->assertSet('emailStep', 2);

        $this->travel(61)->seconds();
        $page->call('resendEmailCode')->assertSee('Đã gửi lại mã tới '.$old.'.');
        // the code is over ten minutes old while the change itself is still kept (the test cache drops
        // the whole record at the same moment, so its send time is moved back instead of the clock)
        $key = 'email-change:'.$user->id;
        Cache::put($key, [...Cache::get($key), 'sent_at' => now()->getTimestamp() - EmailChange::TTL_SECONDS - 1], EmailChange::TTL_SECONDS);
        $page->set('emailFactorCode', emCode($old))->call('verifyEmailFactor')
            ->assertSee('Mã đã hết hạn. Bấm Gửi lại mã để nhận mã mới.')->assertSet('emailStep', 2);
    });
});

it('switches the app\'s code to a recovery code and back, with the board\'s label, hint and field', function (): void {
    $user = emWithApp(emMember());

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailFactor', 'app')
            ->assertSee('Bước 2/3 · Xác nhận là bạn bằng ứng dụng xác thực.')
            ->assertSee('Mã 6 số trên ứng dụng xác thực')
            ->assertSee('Mở ứng dụng xác thực trên điện thoại và nhập 6 số đang hiện.')
            ->assertSee('Dùng mã khôi phục')->assertDontSee('Gửi lại mã');
        expect(emTag($page, 'ac-em-f'))->toContain('maxlength="7"')->toContain('placeholder="123 456"')->toContain('max-w-[220px]');

        $page->set('emailFactorCode', '12')->call('verifyEmailFactor')->assertHasErrors('emailFactorCode')
            ->call('toggleEmailRecovery')
            ->assertSet('emailUseRecovery', true)->assertSet('emailFactorCode', '')->assertHasNoErrors()
            ->assertDispatched('account-focus', id: 'ac-em-f')
            ->assertSee('Mã khôi phục')
            ->assertSee('Nhập một trong các mã khôi phục bạn đã cất. Mỗi mã chỉ dùng được một lần.')
            ->assertSee('Dùng mã trên ứng dụng');
        expect(emTag($page, 'ac-em-f'))->toContain('maxlength="12"')->toContain('placeholder="ABCD-2345"')->toContain('inputmode="text"');

        $page->call('toggleEmailRecovery')->assertSet('emailUseRecovery', false)->assertSee('Dùng mã khôi phục');
    });
});

it('lets the recovery switch work only in step 2 of an account with the app', function (): void {
    $mail = emMember();
    $app = emWithApp(emMember());

    app(Tenancy::class)->enter(1, function () use ($mail, $app): void {
        emPage($mail)->call('openEmailChange')->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailFactor', 'mail')
            ->call('toggleEmailRecovery')->assertSet('emailUseRecovery', false);
        emPage($app)->call('openEmailChange')->call('toggleEmailRecovery')->assertSet('emailUseRecovery', false);
    });
});

it('shows each refusal of the app step in the dialog, on the code field', function (): void {
    $user = emWithApp(emMember());
    $secret = (string) $user->two_factor_secret;
    $recovery = $user->two_factor_recovery_codes[0];

    app(Tenancy::class)->enter(1, function () use ($user, $secret, $recovery): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', emNewAddress())->set('emailPassword', 'old-password-123')
            ->call('startEmailChange');
        $right = totpCode($secret);
        $wrong = $right === '111111' ? '222222' : '111111';

        $page->set('emailFactorCode', $wrong)->call('verifyEmailFactor')
            ->assertSee('Mã không hợp lệ. Mở ứng dụng và nhập 6 số đang hiện — mã đổi sau mỗi 30 giây.');

        $page->call('toggleEmailRecovery')->call('verifyEmailFactor')
            ->assertSee('Mã khôi phục chưa đúng hoặc đã dùng rồi. Mỗi mã chỉ dùng được một lần.');

        foreach (range(1, EmailChange::MAX_TRIES) as $_) {
            $page->set('emailFactorCode', 'ABCD-0000')->call('verifyEmailFactor');
        }
        $page->set('emailFactorCode', $recovery)->call('verifyEmailFactor')
            ->assertSee('Bạn đã thử sai nhiều lần. Hãy thử lại sau')->assertSet('emailStep', 2);
    });

    expect($user->fresh()->two_factor_recovery_codes)->toContain($recovery);
});

it('says how many recovery codes are left once one passed the second step, then draws step 3', function (): void {
    $user = emWithApp(emMember());
    $codes = $user->two_factor_recovery_codes;
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $codes, $new): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', $new)->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->call('toggleEmailRecovery')
            ->set('emailFactorCode', $codes[0])->call('verifyEmailFactor')
            ->assertHasNoErrors()->assertSet('emailStep', 3)
            ->assertSee('Đã dùng 1 mã khôi phục — còn '.(count($codes) - 1).' mã.')
            ->assertDispatched('account-focus', id: 'ac-em-code')
            ->assertSee('Bước 3/3 · Đã gửi mã 6 số tới email mới '.$new.'.')
            ->assertSee('Xác nhận đổi email')->assertSee('Đang đổi…')
            ->assertSeeHtml('wire:click="confirmEmailChange"')->assertSeeHtml('wire:click="backEmailChange"');
        expect(emTag($page, 'ac-em-code'))->toContain('maxlength="7"')->toContain('max-w-[220px]')->toContain('aria-describedby="ac-em-code-h"');

        $page->set('emailCode', '000 000')->call('confirmEmailChange')
            ->assertDispatched('account-focus', id: 'ac-em-code');
        if (emCode($new) !== '000000') {
            $page->assertSee('Mã chưa đúng. Mở thư mới nhất gửi tới '.$new.' và nhập 6 số trong thư.');
        }
    });
});

it('still says how many recovery codes are left when the code to the new address cannot be sent', function (): void {
    $user = emWithApp(emMember());
    $codes = $user->two_factor_recovery_codes;
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:32:41', 'UTC'));
    emFillCap('address', $user, 2280, $new);

    app(Tenancy::class)->enter(1, fn () => emPage($user)->call('openEmailChange')->set('newEmail', $new)->set('emailPassword', 'old-password-123')
        ->call('startEmailChange')->call('toggleEmailRecovery')
        ->set('emailFactorCode', $codes[0])->call('verifyEmailFactor')
        ->assertHasNoErrors()->assertSet('emailStep', 3)
        ->assertSet('toast', 'Đã dùng 1 mã khôi phục — còn '.(count($codes) - 1).' mã. '.emCapEntry('mới', '15:11', 39)));

    expect(emCodeMails($new))->toBe([]);
});

it('goes back to step 1 from steps 2 and 3, keeping the new address and clearing the password', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', $new)->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailStep', 2)
            ->call('backEmailChange')
            ->assertSet('emailStep', 1)->assertSet('dialogOpen', true)->assertSet('newEmail', $new)->assertSet('emailPassword', '')
            ->assertDispatched('account-focus', id: 'ac-em-pw')
            ->assertSee('Bước 1/3 · Nhập email mới và mật khẩu hiện tại.');

        $this->travel(61)->seconds();
        $page->set('emailPassword', 'old-password-123')->call('startEmailChange')
            ->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor')->assertSet('emailStep', 3)
            ->call('backEmailChange')
            ->assertSet('emailStep', 1)->assertSet('dialogOpen', true)->assertSet('newEmail', $new)->assertSet('emailPassword', '');
    });

    expect(Cache::get('email-change:'.$user->id))->toBeNull();
});

it('drops the pending change however the dialog closes: «Hủy», Escape or ✕, and after the change', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $start = fn () => emPage($user->fresh())->call('openEmailChange')->set('newEmail', emNewAddress())
            ->set('emailPassword', 'old-password-123')->call('startEmailChange')->assertSet('emailStep', 2);

        $start()->call('cancelEmailChange')
            ->assertSet('dialogOpen', false)->assertSet('dialog', '')->assertSet('emailStep', 0)->assertSet('newEmail', '');
        expect(Cache::get('email-change:'.$user->id))->toBeNull();

        // Escape, the backdrop or ✕ hide it in the browser, which sends the closed state with the
        // modal's dismiss call in one request at once
        $start()->update(calls: [['method' => 'dismissDialog', 'params' => [], 'path' => '']], updates: ['dialogOpen' => false])
            ->assertSet('dialogOpen', false)->assertSet('dialog', '')->assertSet('emailStep', 0)->assertSet('newEmail', '');
        expect(Cache::get('email-change:'.$user->id))->toBeNull();

        // the dismiss call alone cancels too, whatever the open state reads on the server
        $start()->call('dismissDialog')
            ->assertSet('dialogOpen', false)->assertSet('dialog', '')->assertSet('emailStep', 0)->assertSet('newEmail', '');
        expect(Cache::get('email-change:'.$user->id))->toBeNull();

        $this->travel(61)->seconds();
        emToLastStep($user->fresh(), $new)->assertSet('dialogOpen', true)
            ->set('emailCode', emCode($new))->call('confirmEmailChange')
            ->assertSet('dialogOpen', false)->assertSet('dialog', '')->assertSet('emailStep', 0);
    });

    expect($user->fresh()->email)->toBe($new);
});

it('has the shared dialog call the server as soon as ✕, Escape or the backdrop hides it', function (): void {
    $view = (string) file_get_contents(app_path('Modules/Admin/resources/views/livewire/account.blade.php'));

    expect($view)->toContain('<x-bs-admin::modal model="dialogOpen" dismiss="dismissDialog"');
});

it('leaves any other dialog to its own close when the shared dialog is dismissed', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, fn () => emPage($user)->call('openDialog', 'enable')->assertSet('dialog', 'enable')
        ->call('dismissDialog')->assertSet('dialog', 'enable')->assertSet('dialogOpen', true));
});

it('puts a code error in as a new node in place of the hint, so it is announced', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emPage($user)->call('openEmailChange')->set('newEmail', $new)->set('emailPassword', 'old-password-123')
            ->call('startEmailChange')->assertSet('emailStep', 2);
        expect(emTag($page, 'ac-em-f-h'))->toContain('wire:key="ac-em-f-hint"')->not->toContain('role="alert"');
        $page->set('emailFactorCode', '12')->call('verifyEmailFactor');
        expect(emTag($page, 'ac-em-f-h'))->toContain('wire:key="ac-em-f-error"')->toContain('role="alert"');

        $page->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor')->assertSet('emailStep', 3);
        expect(emTag($page, 'ac-em-code-h'))->toContain('wire:key="ac-em-code-hint"')->not->toContain('role="alert"');
        $page->set('emailCode', '12')->call('confirmEmailChange');
        expect(emTag($page, 'ac-em-code-h'))->toContain('wire:key="ac-em-code-error"')->toContain('role="alert"');
    });
});

// ── the hourly number of code mails is used up ───────────────────────────────

/**
 * The counter of one of the three hourly caps, and its number.
 *
 * @return array{0: string, 1: int}
 */
function emCap(string $cap, User $user, ?string $new): array
{
    return match ($cap) {
        'account' => ['email-change-send:'.$user->id, EmailChange::MAX_SENDS_PER_HOUR],
        'ip' => ['email-change-send-ip:'.sha1('127.0.0.1'), EmailChange::MAX_SENDS_PER_HOUR_PER_IP],
        'address' => ['email-change-send-to:'.($new === null ? 'current:'.sha1($user->email) : 'new:'.sha1($new)), EmailChange::MAX_SENDS_PER_HOUR_PER_ADDRESS],
        default => throw new InvalidArgumentException($cap),
    };
}

/** Fill one of the three hourly caps so that it lifts in $seconds. */
function emFillCap(string $cap, User $user, int $seconds, ?string $new = null): void
{
    [$key, $max] = emCap($cap, $user, $new);
    RateLimiter::clear($key);
    foreach (range(1, $max) as $_) {
        RateLimiter::hit($key, $seconds);
    }
}

function emCapEntry(string $which, string $time, int $minutes): string
{
    return "Đã gửi nhiều mã trong một giờ qua nên chưa gửi được mã tới email {$which}. Đóng hộp này và đổi email lại từ khoảng {$time} (còn {$minutes} phút).";
}

function emCapResend(string $time, int $minutes): string
{
    return "Đã gửi nhiều mã trong một giờ qua nên tạm chưa gửi thêm được. Mã trong thư mới nhất vẫn dùng được nếu chưa quá 10 phút; nếu không, đóng hộp này và đổi email lại từ khoảng {$time} (còn {$minutes} phút).";
}

/**
 * What stands under the code field now: its words, and whether an icon is drawn before them.
 *
 * @return array{text: string, icon: bool}
 */
function emHint(mixed $page, string $id): array
{
    preg_match('/<p\b[^>]*\bid="'.$id.'"[^>]*>(.*?)<\/p>/s', $page->html(), $m);
    $html = $m[1] ?? '';

    return ['text' => trim(html_entity_decode(strip_tags($html))), 'icon' => str_contains($html, '<svg')];
}

/** Open the dialog and pass step 1. */
function emStart(User $user, string $new): mixed
{
    return emPage($user)->call('openEmailChange')->set('newEmail', $new)->set('emailPassword', 'old-password-123')
        ->call('startEmailChange')->assertHasNoErrors()->assertSet('emailStep', 2);
}

it('says at step 2 that no code went out, from what time and in how many minutes, the same for each full cap', function (string $cap): void {
    $user = emMember();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:32:41', 'UTC'));
    emFillCap($cap, $user, 2280);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emStart($user, emNewAddress())
            ->assertSet('emailCap', 'entry')
            ->assertSet('toast', emCapEntry('hiện tại', '15:11', 39))->assertSet('toastTone', 'info')
            ->assertSee('Bước 2/3 · Xác nhận là bạn: tạm chưa gửi được mã mới tới email hiện tại '.$user->email.'.')
            ->assertDontSee('đã gửi mã 6 số')->assertDontSee('Vừa gửi mã xong')
            ->assertDispatched('account-focus', id: 'ac-em-f');
        expect(emHint($page, 'ac-em-f-h'))->toBe(['text' => emCapEntry('hiện tại', '15:11', 39), 'icon' => true])
            ->and(emTag($page, 'ac-em-f'))->toContain('aria-describedby="ac-em-f-h"');

        // asked again with still nothing mailed in this step: the same sentence, not the one about a mail already sent
        $page->call('resendEmailCode')->assertSet('emailCap', 'entry')->assertSet('toast', emCapEntry('hiện tại', '15:11', 39));
    });

    expect(emCodeMails($user->email))->toBe([]);
})->with(['account', 'ip', 'address']);

it('says at step 3 that no code went to the new address, the same for each full cap', function (string $cap): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:32:41', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new, $cap): void {
        $page = emStart($user, $new)->assertSet('emailCap', '');
        emFillCap($cap, $user, 3120, $new);
        $page->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor')
            ->assertHasNoErrors()->assertSet('emailStep', 3)
            ->assertSet('emailCap', 'entry') // the code mailed in step 2 does not count as one of this step
            ->assertSet('toast', emCapEntry('mới', '15:25', 53))->assertSet('toastTone', 'info')
            ->assertSee('Bước 3/3 · Tạm chưa gửi được mã mới tới email mới '.$new.'.')
            ->assertDontSee('Đã gửi mã 6 số')
            ->assertDispatched('account-focus', id: 'ac-em-code');
        expect(emHint($page, 'ac-em-code-h'))->toBe(['text' => emCapEntry('mới', '15:25', 53), 'icon' => true])
            ->and(emTag($page, 'ac-em-code'))->toContain('aria-describedby="ac-em-code-h"');
    });

    expect(emCodeMails($new))->toBe([]);
})->with(['account', 'ip', 'address']);

it('refuses «Gửi lại mã» past a cap with the code already mailed still working, untouched, and the digits typed kept', function (int $step, string $cap): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:31:40', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new, $step, $cap): void {
        $page = $step === 2 ? emStart($user, $new) : emToLastStep($user, $new);
        [$to, $field, $hint, $submit] = $step === 2
            ? [$user->email, 'emailFactorCode', 'ac-em-f-h', 'verifyEmailFactor']
            : [$new, 'emailCode', 'ac-em-code-h', 'confirmEmailChange'];
        $this->travel(61)->seconds();
        emFillCap($cap, $user, 2280, $step === 2 ? null : $new);
        $before = Cache::get('email-change:'.$user->id);

        $page->set($field, emCode($to))->call('resendEmailCode')
            ->assertSet('emailCap', 'resend')->assertSet('emailStep', $step)
            ->assertSet('toast', emCapResend('15:11', 39))->assertSet('toastTone', 'info')
            ->assertSee($step === 2
                ? 'Bước 2/3 · Xác nhận là bạn: tạm chưa gửi được mã mới tới email hiện tại '.$user->email.'.'
                : 'Bước 3/3 · Tạm chưa gửi được mã mới tới email mới '.$new.'.')
            ->assertDontSee('ã gửi mã 6 số')
            ->assertSet($field, emCode($to));
        expect(emHint($page, $hint))->toBe(['text' => emCapResend('15:11', 39), 'icon' => true])
            ->and(emCodeMails($to))->toHaveCount(1)
            ->and(Cache::get('email-change:'.$user->id))->toBe($before);

        $page->call($submit)->assertHasNoErrors()->assertSet('emailStep', $step === 2 ? 3 : 0);
    });

    expect($user->fresh()->email)->toBe($step === 2 ? $user->email : $new);
})->with([2, 3])->with(['account', 'ip', 'address']);

it('stops saying the mailed code still works once wrong tries used it up', function (int $tries, bool $cappedFirst): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:31:40', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new, $tries, $cappedFirst): void {
        $page = emToLastStep($user, $new);
        $wrong = emCode($new) === '111111' ? '222222' : '111111';
        $this->travel(61)->seconds();
        emFillCap('account', $user, 2280, $new);
        if ($cappedFirst) {
            $page->call('resendEmailCode')->assertSet('emailCap', 'resend');
        }
        foreach (range(1, $tries) as $_) {
            $page->set('emailCode', $wrong)->call('confirmEmailChange')->assertHasErrors('emailCode');
        }
        if ($tries > EmailChange::MAX_TRIES) {
            // never told to press «Gửi lại mã» while the dialog knows that press is refused
            expect($page->instance()->getErrorBag()->first('emailCode'))->toBe($cappedFirst
                ? emCapEntry('mới', '15:11', 39)
                : 'Bạn đã nhập sai nhiều lần. Bấm Gửi lại mã để nhận mã mới.');
        }

        // the refused press clears the older error, so the hour stands under the field
        $page->call('resendEmailCode')->assertSet('emailCap', 'dead')->assertHasNoErrors()
            ->assertSet('toast', emCapEntry('mới', '15:11', 39));
        expect(emHint($page, 'ac-em-code-h'))->toBe(['text' => emCapEntry('mới', '15:11', 39), 'icon' => true]);

        // and the right code is indeed refused
        $page->set('emailCode', emCode($new))->call('confirmEmailChange')->assertHasErrors('emailCode')->assertSet('emailStep', 3);
    });
})->with(['the last try allowed' => 5, 'one more' => 6])->with(['the cap told first' => true, 'the cap told after' => false]);

it('answers a dead code with the hour while mails are refused and with «Gửi lại mã» after it, then clears that line once the mail goes', function (int $step): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:31:40', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new, $step): void {
        $page = $step === 2 ? emStart($user, $new) : emToLastStep($user, $new);
        [$to, $field, $submit, $sent, $which] = $step === 2
            ? [$user->email, 'emailFactorCode', 'verifyEmailFactor', 'đã gửi mã 6 số', 'hiện tại']
            : [$new, 'emailCode', 'confirmEmailChange', 'Đã gửi mã 6 số', 'mới'];
        $error = fn (): string => $page->instance()->getErrorBag()->first($field);
        $wrong = emCode($to) === '111111' ? '222222' : '111111';
        $this->travel(61)->seconds();
        emFillCap('account', $user, 100);
        foreach (range(1, 6) as $_) {
            $page->set($field, $wrong)->call($submit);
        }
        expect($error())->toBe('Bạn đã nhập sai nhiều lần. Bấm Gửi lại mã để nhận mã mới.');

        $page->call('resendEmailCode')->assertHasNoErrors()->assertSet('emailCap', 'dead');
        $page->set($field, $wrong)->call($submit);
        expect($error())->toBe(emCapEntry($which, '14:35', 3));

        // the hour has come: the press works again, and the step line no longer says it does not
        $this->travel(3)->minutes();
        $page->set($field, $wrong)->call($submit)->assertSee($sent)->assertDontSee('ạm chưa gửi được mã mới');
        expect($error())->toBe('Bạn đã nhập sai nhiều lần. Bấm Gửi lại mã để nhận mã mới.');

        $page->call('resendEmailCode')->assertHasNoErrors()->assertSet('emailCap', '');
        $page->set($field, emCode($to))->call($submit)->assertHasNoErrors()->assertSet('emailStep', $step === 2 ? 3 : 0);
    });
})->with([2, 3]);

it('answers a code typed when none was mailed in this step with the hour, not «Gửi lại mã»', function (): void {
    $user = emMember();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:32:41', 'UTC'));
    emFillCap('account', $user, 2280);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emStart($user, emNewAddress())->set('emailFactorCode', '123456')->call('verifyEmailFactor')
            ->assertSet('emailCap', 'entry')->assertSet('emailStep', 2);
        expect($page->instance()->getErrorBag()->first('emailFactorCode'))->toBe(emCapEntry('hiện tại', '15:11', 39));
    });
});

it('keeps the mailed code\'s sentence while a wrong try is left, in place of the older error', function (): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:31:40', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $wrong = emCode($new) === '111111' ? '222222' : '111111';
        $this->travel(61)->seconds();
        emFillCap('account', $user, 2280, $new);
        foreach (range(1, 4) as $_) {
            $page->set('emailCode', $wrong)->call('confirmEmailChange')->assertHasErrors('emailCode');
        }
        $page->call('resendEmailCode')->assertHasNoErrors()->assertSet('emailCap', 'resend');
        expect(emHint($page, 'ac-em-code-h')['text'])->toBe(emCapResend('15:11', 39));

        $page->set('emailCode', emCode($new))->call('confirmEmailChange')->assertHasNoErrors()->assertSet('emailStep', 0);
    });
});

it('drops the notice once the hour it named has come, and never says a code went out when none did', function (): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:31:40', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $this->travel(61)->seconds();
        emFillCap('account', $user, 100, $new);
        $page->call('resendEmailCode')->assertSet('emailCap', 'resend')
            ->assertSet('emailCapUntil', CarbonImmutable::parse('2026-12-20 07:35:00', 'UTC')->getTimestamp()) // no exact second in the page
            ->assertSee('Tạm chưa gửi được mã mới');
        $this->travel(3)->minutes();
        $page->call('$refresh')->assertDontSee('Tạm chưa gửi được mã mới')->assertSee('Đã gửi mã 6 số');
    });

    $other = emMember();
    emFillCap('account', $other, 100);
    app(Tenancy::class)->enter(1, function () use ($other): void {
        $page = emStart($other, emNewAddress())->assertSet('emailCap', 'entry');
        $this->travel(3)->minutes();
        $page->call('$refresh')->assertSee('chưa có mã nào gửi tới email hiện tại')->assertDontSee('đã gửi mã 6 số')
            ->assertSet('emailCap', 'entry');
        expect(emHint($page, 'ac-em-f-h'))->toBe(['text' => 'Chưa có mã nào để nhập. Bấm Gửi lại mã để nhận mã mới.', 'icon' => false]);

        $page->call('resendEmailCode')->assertSet('emailCap', '')->assertSee('đã gửi mã 6 số');
    });
});

it('does not make the code already mailed last longer when a resend is refused', function (): void {
    $user = emMember();
    $new = emNewAddress();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:00:00', 'UTC'));

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emToLastStep($user, $new);
        $code = emCode($new); // read while it works: a mail past its time is no longer written
        emFillCap('account', $user, 3600);
        $this->travel(9)->minutes();
        $page->call('resendEmailCode')->assertSet('emailCap', 'resend');
        $this->travel(61)->seconds();
        $page->set('emailCode', $code)->call('confirmEmailChange')->assertSet('emailStep', 1);
    });

    expect($user->fresh()->email)->not->toBe($new);
});

it('names the time the last of the full caps lifts, whichever is checked first, and records only one of them', function (int $account, int $address): void {
    $user = emMember();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:00:00', 'UTC'));
    emFillCap('account', $user, $account);
    emFillCap('address', $user, $address);

    app(Tenancy::class)->enter(1, fn () => emStart($user, emNewAddress())->assertSet('toast', emCapEntry('hiện tại', '14:50', 50)));

    $rows = emAudit('identity.email.code_throttled', $user);
    expect($rows)->toHaveCount(1)->and(json_decode((string) $rows[0]->meta, true))->toBe(['cap' => 'account']);
})->with(['the first lifts last' => [3000, 600], 'the second lifts last' => [600, 3000]]);

it('works the wait out again on every press, rounds the minutes up and never says 0', function (): void {
    $user = emMember();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:00:00', 'UTC'));
    emFillCap('account', $user, 301);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emStart($user, emNewAddress())->assertSet('toast', emCapEntry('hiện tại', '14:06', 6));
        $this->travel(120)->seconds();
        $page->call('resendEmailCode')->assertSet('toast', emCapEntry('hiện tại', '14:06', 4));
        $this->travel(180)->seconds(); // one second left
        $page->call('resendEmailCode')->assertSet('toast', emCapEntry('hiện tại', '14:06', 1));

        // another cap filled meanwhile: the answer follows the server, not what the page held
        emFillCap('ip', $user, 1800);
        $page->call('resendEmailCode')->assertSet('toast', emCapEntry('hiện tại', '14:35', 30));
    });
});

it('gives the time on the website\'s clock', function (): void {
    $user = emMember();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 07:00:00', 'UTC'));
    emFillCap('account', $user, 1800);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        app(SettingsRepository::class)->put('general', 'timezone', ['tz' => 'America/New_York']);
        app(SiteTime::class)->forget();
        $page = emStart($user, emNewAddress())->assertSet('toast', emCapEntry('hiện tại', '02:30', 30));
        expect(emHint($page, 'ac-em-f-h')['text'])->toBe(emCapEntry('hiện tại', '02:30', 30));
    });
});

it('keeps the short wait between two mails its own answer, even when a cap is full too', function (): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emStart($user, emNewAddress());
        emFillCap('account', $user, 1800);
        $page->call('resendEmailCode')
            ->assertSet('toast', 'Vừa gửi mã xong. Đợi một chút rồi bấm Gửi lại mã.')->assertSet('emailCap', '')
            ->assertSee('đã gửi mã 6 số tới email hiện tại');
        expect(emHint($page, 'ac-em-f-h'))->toBe(['text' => 'Không thấy thư? Xem thư mục Quảng cáo hoặc Thư rác, rồi bấm Gửi lại mã.', 'icon' => false]);
    });
});

it('drops the notice once a code is mailed', function (): void {
    $user = emMember();
    emFillCap('account', $user, 300);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emStart($user, emNewAddress())->assertSet('emailCap', 'entry');
        $this->travel(301)->seconds();
        $page->call('resendEmailCode')
            ->assertSet('emailCap', '')->assertSet('emailCapUntil', 0)
            ->assertSet('toast', 'Đã gửi lại mã tới '.$user->email.'.')
            ->assertSee('Bước 2/3 · Xác nhận là bạn: đã gửi mã 6 số tới email hiện tại '.$user->email.'.');
        expect(emHint($page, 'ac-em-f-h')['icon'])->toBeFalse();
    });
});

it('drops the notice with the step it belongs to: the next step, back to step 1, closed, opened again', function (): void {
    $user = emMember();
    $new = emNewAddress();

    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        $page = emStart($user, $new);
        $this->travel(61)->seconds();
        emFillCap('address', $user, 1800); // the current address only: a code can still go to the new one
        $page->call('resendEmailCode')->assertSet('emailCap', 'resend');
        $page->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor')
            ->assertSet('emailStep', 3)->assertSet('emailCap', '')
            ->assertSee('Bước 3/3 · Đã gửi mã 6 số tới email mới '.$new.'.');

        foreach (['backEmailChange' => 1, 'cancelEmailChange' => 0, 'dismissDialog' => 0, 'closeDialog' => 0, 'openEmailChange' => 1] as $method => $step) {
            emStart($user, $new)->assertSet('emailCap', 'entry')
                ->call($method)
                ->assertSet('emailStep', $step)->assertSet('emailCap', '')->assertSet('emailCapUntil', 0)
                ->assertDontSee('tạm chưa gửi được mã mới');
        }
    });
});

it('never takes the notice from the browser', function (string $property, string|int $value): void {
    $user = emMember();

    app(Tenancy::class)->enter(1, function () use ($user, $property, $value): void {
        $page = emStart($user, emNewAddress());
        expect(fn () => $page->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    });
})->with([['emailCap', 'resend'], ['emailCapUntil', 1]]);

it('draws «Đổi email» disabled, with the reason, while support staff are signed in for a member', function (): void {
    $user = emMember();

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = emPage($user)->assertSet('dialogOpen', false);
        expect(emTag($page, 'ac-em-open'))->toMatch('/\sdisabled(="[^"]*")?[\s>]/')->toContain('aria-describedby="ac-lockwhy"');
    });
});

it('says no code was mailed, never that one was, once a code can be asked for again', function (int $step): void {
    $this->freezeSecond();
    $user = emMember();
    $new = emNewAddress();
    $field = $step === 2 ? 'emailFactorCode' : 'emailCode';
    if ($step === 2) {
        emFillCap('account', $user, 600);
        $page = emStart($user, $new);
    } else {
        $page = emStart($user, $new);
        emFillCap('account', $user, 600);
        $page->set('emailFactorCode', emCode($user->email))->call('verifyEmailFactor');
    }
    $page->assertSet('emailStep', $step)->assertSet('emailCap', 'entry');

    $this->travel(590)->seconds();
    $page->call('$refresh')->assertDontSee('Chưa có mã nào để nhập');
    $this->travel(70)->seconds();
    $page->call('$refresh');
    $none = 'Chưa có mã nào để nhập. Bấm Gửi lại mã để nhận mã mới.';
    expect(emHint($page, $step === 2 ? 'ac-em-f-h' : 'ac-em-code-h'))->toBe(['text' => $none, 'icon' => false]);
    $page->assertSee($step === 2
        ? 'Bước 2/3 · Xác nhận là bạn: chưa có mã nào gửi tới email hiện tại '.$user->email.'.'
        : 'Bước 3/3 · Chưa có mã nào gửi tới email mới '.$new.'.')
        ->call($step === 2 ? 'verifyEmailFactor' : 'confirmEmailChange')->assertHasErrors($field)->assertSee($none);
})->with(['the current address' => 2, 'the new address' => 3]);
