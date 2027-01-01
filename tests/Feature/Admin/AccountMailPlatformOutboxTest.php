<?php

use App\Modules\Admin\Listeners\SetTenantReplyTo;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Livewire\Users\Index as UsersIndex;
use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\OwnerRecoveredNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\SocialLinkedNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Admin\Support\ClientAddress;
use App\Modules\Admin\Support\Mail\MailSendContext;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SignInVerificationMail;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Livewire\Livewire;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/*
 * The sign-in account is shared by every website. A mail about it — a reset link, a verification
 * link, a sign-in code, a code that changes the sign-in email, an invitation, the notice that the
 * sign-in email or the second step changed or that a sign-in account was linked — leaves through the
 * platform's outbox only, never a website's own mail server. So does the notice that the platform gave a
 * website an owner again, or that its support staff signed in to one.
 * And a website's «Quên mật khẩu» / reset pages serve only the people who may enter that website.
 */

beforeEach(function (): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    truncateRbac();
    seedTenancy();
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    Cache::forget('mail-own-outbox-failing:1');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    Cache::forget('mail-own-outbox-failing:1');
});

function amPlatformOutbox(?string $replyTo = null): void
{
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'no-reply@nen-tang.test',
        'reply_to' => $replyTo,
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
}

/** Site 1 runs its own, working mail server. */
function amOwnOutbox(?string $replyTo = null): void
{
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'chu@cong-ty.test',
        'from_name' => 'Cong Ty A',
        'reply_to' => $replyTo,
        'smtp' => ['host' => 'smtp.cong-ty.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'chu', 'password' => SecretCipher::encrypt('pw')],
    ]));
}

/** @return list<string> The Reply-To a message about to leave now gets. */
function amReplyTo(): array
{
    $event = new MessageSending(new Email);
    app(SetTenantReplyTo::class)->handle($event);

    return array_map(fn (Address $address): string => $address->getAddress(), $event->message->getReplyTo());
}

function amMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'am-member', []));
    app(TeamContext::class)->forget();

    return $user;
}

it('sends the account mails through the platform outbox, not the website\'s own', function (Closure $send): void {
    amPlatformOutbox();
    amOwnOutbox();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($send, $user): void {
        // Control: ordinary website mail does go through the website's own server.
        app(TenantMailer::class)->apply();
        expect(config('mail.mailers.smtp.host'))->toBe('smtp.cong-ty.test')
            ->and(config('mail.mailers.smtp.transport'))->toBe('site_smtp');

        $send($user);

        expect(config('mail.default'))->toBe('smtp')
            ->and(config('mail.mailers.smtp.host'))->toBe('smtp.nen-tang.test')
            // Nothing of the website's connection stays behind.
            ->and(config('mail.mailers.smtp.transport'))->toBe('smtp')
            ->and(config('mail.mailers.smtp.address'))->toBeNull()
            ->and(config('mail.from.address'))->toBe('no-reply@nen-tang.test')
            // The website's sender name stays; only the server and address are the platform's.
            ->and(config('mail.from.name'))->toBe('Cong Ty A')
            ->and(app(MailSendContext::class)->via)->toBe('platform')
            ->and(app(MailSendContext::class)->mailer)->toBe('smtp');
    });
})->with([
    'password reset link' => [fn (User $user) => (new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t'))->toMail($user)],
    'sign-in code' => [fn (User $user) => (new EmailOtpNotification('123456', 10))->toMail($user)],
    'sign-in email change code' => [fn (User $user) => (new EmailChangeCodeNotification('123456', 10, true))->toMail($user)],
    'email verification link' => [fn (User $user) => (new VerifyEmailLinkNotification('https://a.test/admin/email/verify/u/h?signature=s'))->toMail($user)],
    'member invitation' => [fn (User $user) => (new MemberInvitationNotification('https://a.test/moi/abc', 'Shop A', 'Lan', [], null, '30/12/2026'))->toMail($user)],
    'sign-in email changed' => [fn (User $user) => (new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test'))->toMail($user)],
    'second step switched off' => [fn (User $user) => (new TwoFactorDisabledNotification('10:30 17/12/2026'))->toMail($user)],
    'website owner restored' => [fn (User $user) => (new OwnerRecoveredNotification('Shop A', 'lan@example.test', 'Mất mật khẩu', '10:30 17/12/2026'))->toMail($user)],
    'sign-in account linked' => [fn (User $user) => (new SocialLinkedNotification('Google', '10:30 17/12/2026'))->toMail($user)],
    'support staff signed in' => [fn (User $user) => (new SupportSignInNotification('Nhân viên', 'Lan', 'Sửa menu', '10:30 17/12/2026'))->toMail($user)],
]);

it('gives an account mail no website Reply-To, so a reply cannot carry its link or code to the website', function (Closure $send, ?string $platformReplyTo): void {
    amPlatformOutbox($platformReplyTo);
    amOwnOutbox(replyTo: 'lienhe@cong-ty.test');
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($send, $user, $platformReplyTo): void {
        // Control: an ordinary website notice still answers to the website.
        app(TenantMailer::class)->apply();
        expect(amReplyTo())->toBe(['lienhe@cong-ty.test']);

        $send($user);
        expect(amReplyTo())->toBe($platformReplyTo === null ? [] : [$platformReplyTo]);

        // The next ordinary mail answers to the website again.
        app(TenantMailer::class)->apply();
        expect(amReplyTo())->toBe(['lienhe@cong-ty.test']);
    });
})->with([
    'password reset link' => [fn (User $user) => (new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t'))->toMail($user)],
    'sign-in code' => [fn (User $user) => (new EmailOtpNotification('123456', 10))->toMail($user)],
    'sign-in email change code' => [fn (User $user) => (new EmailChangeCodeNotification('123456', 10, true))->toMail($user)],
    'email verification link' => [fn (User $user) => (new VerifyEmailLinkNotification('https://a.test/admin/email/verify/u/h?signature=s'))->toMail($user)],
    'member invitation' => [fn (User $user) => (new MemberInvitationNotification('https://a.test/moi/abc', 'Shop A', 'Lan', [], null, '30/12/2026'))->toMail($user)],
    'sign-in email changed' => [fn (User $user) => (new EmailChangedNotification('10:30 17/12/2026', 'l***@moi.test'))->toMail($user)],
    'second step switched off' => [fn (User $user) => (new TwoFactorDisabledNotification('10:30 17/12/2026'))->toMail($user)],
    'website owner restored' => [fn (User $user) => (new OwnerRecoveredNotification('Shop A', 'lan@example.test', 'Mất mật khẩu', '10:30 17/12/2026'))->toMail($user)],
    'sign-in account linked' => [fn (User $user) => (new SocialLinkedNotification('Google', '10:30 17/12/2026'))->toMail($user)],
    'support staff signed in' => [fn (User $user) => (new SupportSignInNotification('Nhân viên', 'Lan', 'Sửa menu', '10:30 17/12/2026'))->toMail($user)],
])->with(['no platform reply-to' => [null], 'the platform\'s reply-to' => ['hotro@nen-tang.test']]);

it('sends the verification link of a sign-in on a website through the platform outbox, without the website\'s Reply-To', function (): void {
    config(['services.turnstile.secret_key' => '']);
    amPlatformOutbox();
    amOwnOutbox(replyTo: 'lienhe@cong-ty.test');
    $transport = new ArrayTransport;
    Mail::extend('smtp', fn (): ArrayTransport => $transport);
    $member = amMember();
    $member->forceFill(['email_verified_at' => null])->save();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::test(Login::class)
            ->set('email', $member->email)
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('email');
    });

    expect($transport->messages())->toHaveCount(1);
    $sent = $transport->messages()->first()?->getOriginalMessage();
    expect($sent)->toBeInstanceOf(Email::class);
    assert($sent instanceof Email);
    expect($sent->getFrom()[0]->getAddress())->toBe('no-reply@nen-tang.test')
        ->and($sent->getTo()[0]->getAddress())->toBe($member->email)
        ->and($sent->getReplyTo())->toBe([]);
});

it('sends an account mail nowhere, never through the website\'s own server, when the platform has no outbox', function (): void {
    amOwnOutbox();
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        app(TenantMailer::class)->apply();
        expect(config('mail.default'))->toBe('smtp');

        (new ResetPasswordLinkNotification('https://a.test/admin/reset-password?token=t'))->toMail($user);

        expect(config('mail.default'))->toBe('log')
            ->and(app(MailSendContext::class)->via)->toBe('platform')
            ->and(app(MailSendContext::class)->mailer)->toBe('log');
    });
});

it('sends no reset link to an account that is not a member of this website, with the same reply', function (): void {
    Notification::fake();
    $stranger = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($stranger): void {
        Livewire::test(ForgotPassword::class)
            ->set('email', $stranger->email)
            ->call('submit')
            ->assertSet('sent', true)
            ->assertSet('email', '')
            ->assertHasNoErrors()
            ->assertSee(__('auth.reset_link_sent'));
    });

    Notification::assertNothingSentTo($stranger);
    expect(DB::connection('pgsql_admin')->table('password_reset_tokens')->where('email', $stranger->email)->exists())->toBeFalse();
});

it('sends the reset link to a member of this website', function (): void {
    Notification::fake();
    $member = amMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::test(ForgotPassword::class)
            ->set('email', $member->email)
            ->call('submit')
            ->assertSet('sent', true)
            ->assertSee(__('auth.reset_link_sent'));
    });

    Notification::assertSentTo($member, ResetPasswordLinkNotification::class);
});

it('sends the reset link to a platform operator on a website\'s host (the operator may enter every website)', function (): void {
    Notification::fake();
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(TeamContext::class)->forget();

    app(Tenancy::class)->enter(1, function () use ($operator): void {
        Livewire::test(ForgotPassword::class)
            ->set('email', $operator->email)
            ->call('submit')
            ->assertSet('sent', true)
            ->assertSee(__('auth.reset_link_sent'));
    });

    Notification::assertSentTo($operator, ResetPasswordLinkNotification::class);
});

it('keeps serving every account on the platform console', function (bool $operator): void {
    Notification::fake();
    $user = User::factory()->create();
    if ($operator) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    }

    Livewire::test(ForgotPassword::class)
        ->set('email', $user->email)
        ->call('submit')
        ->assertSet('sent', true);

    Notification::assertSentTo($user, ResetPasswordLinkNotification::class);
})->with(['operator' => true, 'any account' => false]);

it('refuses a reset link of a non-member on this website\'s reset page and leaves it untouched', function (): void {
    fakePwnedVerifier();
    $stranger = User::factory()->create();
    $token = Password::createToken($stranger);

    app(Tenancy::class)->enter(1, function () use ($stranger, $token): void {
        Livewire::withQueryParams(['token' => $token, 'email' => $stranger->email])->test(ResetPassword::class)
            ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
            ->call('resetPassword')
            ->assertHasErrors('email')
            ->assertSee(__('auth.reset_failed'));
    });

    $stranger->refresh();
    expect(Hash::check('a-fresh-secure-pass', $stranger->password))->toBeFalse()
        ->and(Password::tokenExists($stranger, $token))->toBeTrue();
});

it('lets a member reset on this website\'s reset page', function (): void {
    fakePwnedVerifier();
    $member = amMember();
    $token = Password::createToken($member);

    app(Tenancy::class)->enter(1, function () use ($member, $token): void {
        Livewire::withQueryParams(['token' => $token, 'email' => $member->email])->test(ResetPassword::class)
            ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
            ->call('resetPassword')
            ->assertHasNoErrors();
    });

    expect(Hash::check('a-fresh-secure-pass', $member->fresh()?->password ?? ''))->toBeTrue();
});

/** A Timebox that records each floor it is asked for and returns at once (no sleeping in tests). */
function amTimebox(): Timebox
{
    $box = new class extends Timebox
    {
        /** @var list<int> */
        public array $floors = [];

        public function call(callable $callback, int $microseconds): mixed
        {
            $this->floors[] = $microseconds;

            return $callback($this);
        }
    };
    app()->instance(Timebox::class, $box);

    return $box;
}

it('answers every «Quên mật khẩu» ask after the same floor, whoever the address belongs to', function (string $who): void {
    Notification::fake();
    $email = match ($who) {
        'unknown address' => 'nobody-'.Str::random(8).'@example.test',
        'not a member' => User::factory()->create()->email,
        'member', 'member asking again' => amMember()->email,
    };
    $ask = fn () => app(Tenancy::class)->enter(1, fn () => Livewire::test(ForgotPassword::class)
        ->set('email', $email)->call('submit')->assertSet('sent', true));
    if ($who === 'member asking again') {
        $ask();
    }
    $box = amTimebox();

    $ask();

    expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US, ForgotPassword::QUEUE_FLOOR_US]);
})->with(['unknown address', 'not a member', 'member', 'member asking again']);

it('answers every reset attempt on a website after the same floor, whoever the address belongs to', function (string $who): void {
    fakePwnedVerifier();
    $member = amMember();
    $token = Password::createToken($member);
    [$email, $tokenSent] = match ($who) {
        'unknown address' => ['nobody-'.Str::random(8).'@example.test', Str::random(64)],
        'not a member' => [User::factory()->create()->email, Str::random(64)],
        'member, wrong link' => [$member->email, Str::random(64)],
        'member, right link' => [$member->email, $token],
    };
    $box = amTimebox();

    app(Tenancy::class)->enter(1, function () use ($email, $tokenSent): void {
        Livewire::withQueryParams(['token' => $tokenSent, 'email' => $email])->test(ResetPassword::class)
            ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
            ->call('resetPassword');
    });

    // the page checks the link on opening and the submit checks it again, each after the floor
    expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US, ForgotPassword::REPLY_FLOOR_US])
        ->and(Hash::check('a-fresh-secure-pass', $member->fresh()?->password ?? ''))->toBe($who === 'member, right link');
})->with(['unknown address', 'not a member', 'member, wrong link', 'member, right link']);

/*
 * A link carrying a secret for the shared account is built on the site's platform subdomain, never
 * on a customer's own domain: that domain's owner could point it at another server and read the
 * token when the member clicks.
 */

/** Site 1 also answers on its owner's own domain, which is its primary address. */
function amCustomDomain(): string
{
    $admin = DB::connection('pgsql_admin')->table('domains');
    $admin->where('hostname', 'a.test')->update(['is_primary' => false]);
    $admin->insert([
        'site_id' => 1, 'hostname' => 'cong-ty-a.vn', 'kind' => 'custom', 'is_primary' => true, 'is_redirect' => false,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return 'cong-ty-a.vn';
}

/** The request the next component call is made on. */
function amOnHost(string $host): void
{
    app()->instance('request', Request::create('http://'.$host.'/admin/forgot-password'));
}

/** Asks «Quên mật khẩu» for the user (on site 1 unless $site is null) and returns the mailed link. */
function amMailedResetLink(User $user, ?int $site = 1): string
{
    Notification::fake();
    $ask = fn () => Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('submit')->assertSet('sent', true);
    $site === null ? $ask() : app(Tenancy::class)->enter($site, $ask);

    $link = null;
    Notification::assertSentTo($user, ResetPasswordLinkNotification::class, function (ResetPasswordLinkNotification $mail) use (&$link): bool {
        $link = (new ReflectionProperty($mail, 'resetUrl'))->getValue($mail);

        return true;
    });

    return is_string($link) ? $link : '';
}

it('mails the reset link asked on a website\'s own domain on the website\'s platform subdomain', function (): void {
    $member = amMember();
    amOnHost(amCustomDomain());

    $link = amMailedResetLink($member);

    expect(parse_url($link, PHP_URL_HOST))->toBe('a.test')
        ->and(parse_url($link, PHP_URL_PATH))->toBe('/admin/reset-password')
        // The rest of the request still builds on the host it came in on.
        ->and(parse_url(url('/admin/login'), PHP_URL_HOST))->toBe('cong-ty-a.vn')
        ->and(parse_url(route('admin.login'), PHP_URL_HOST))->toBe('cong-ty-a.vn');
});

it('mails the reset link asked on the platform subdomain on that subdomain', function (): void {
    $member = amMember();
    amCustomDomain();
    amOnHost('a.test');

    expect(parse_url(amMailedResetLink($member), PHP_URL_HOST))->toBe('a.test');
});

it('mails the reset link asked on the platform console on the console, as before', function (): void {
    $user = User::factory()->create();
    $console = (string) config('tenancy.platform_host');
    amOnHost($console);

    $link = amMailedResetLink($user, site: null);

    expect(parse_url($link, PHP_URL_HOST))->toBe($console)
        ->and($link)->toStartWith(route('platform.password.reset'));
});

it('sends no reset link from the website\'s own domain when it has no verified platform subdomain, with the same reply', function (): void {
    $member = amMember();
    amOnHost(amCustomDomain());
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['verified_at' => null]);
    Notification::fake();
    Log::spy();

    app(Tenancy::class)->enter(1, fn () => Livewire::test(ForgotPassword::class)
        ->set('email', $member->email)->call('submit')
        ->assertSet('sent', true)->assertHasNoErrors());

    Notification::assertNothingSent();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => ($context['site_id'] ?? null) === 1)->once();
    // Asked before the broker: no token was written, so an earlier link would still work.
    expect(DB::connection('pgsql_admin')->table((string) config('auth.passwords.users.table'))->where('email', $member->email)->exists())->toBeFalse();
});

it('opens the mailed reset link on the platform subdomain for the member, who resets there', function (): void {
    fakePwnedVerifier();
    $member = amMember();
    amOnHost(amCustomDomain());
    $link = amMailedResetLink($member);

    $this->get($link)->assertOk()->assertSee($member->email);

    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    amOnHost('a.test');
    app(Tenancy::class)->enter(1, function () use ($query): void {
        Livewire::withQueryParams(['token' => $query['token'] ?? '', 'email' => $query['email'] ?? ''])->test(ResetPassword::class)
            ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
            ->call('resetPassword')
            ->assertHasNoErrors();
    });

    expect(Hash::check('a-fresh-secure-pass', $member->fresh()?->password ?? ''))->toBeTrue();
});

it('sends no verification link, and answers the sign-in as usual, when the website has no verified platform subdomain', function (): void {
    config(['services.turnstile.secret_key' => '']);
    $member = amMember();
    $member->forceFill(['email_verified_at' => null])->save();
    amOnHost(amCustomDomain());
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['verified_at' => null]);
    Notification::fake();
    Log::spy();

    app(Tenancy::class)->enter(1, fn () => Livewire::test(Login::class)
        ->set('email', $member->email)->set('password', 'password')->call('login')
        ->assertHasErrors('email')->assertSee(__('auth.email_unverified')));

    Notification::assertNothingSent();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => ($context['site_id'] ?? null) === 1)->once();
});

it('builds the verification link of a sign-in on a website\'s own domain on its platform subdomain, and it verifies there', function (): void {
    $member = amMember();
    $member->forceFill(['email_verified_at' => null])->save();
    amOnHost(amCustomDomain());

    Notification::fake();
    app(Tenancy::class)->enter(1, fn () => SignInVerificationMail::send($member));
    $sent = Notification::sent($member, VerifyEmailLinkNotification::class)->sole();
    $link = Cast::string((new ReflectionProperty($sent, 'verifyUrl'))->getValue($sent));

    expect(parse_url($link, PHP_URL_HOST))->toBe('a.test')
        ->and(parse_url(url('/admin/login'), PHP_URL_HOST))->toBe('cong-ty-a.vn');

    // Signed for the subdomain: the same link moved onto the website's own domain is refused.
    $this->get(str_replace('://a.test', '://cong-ty-a.vn', $link))->assertForbidden();
    expect($member->fresh()?->hasVerifiedEmail())->toBeFalse();

    $this->get($link)->assertRedirect();
    expect($member->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('counts the tries of an IPv6 address by its /64 network', function (): void {
    $keyFor = function (string $ip): string {
        request()->server->set('REMOTE_ADDR', $ip);

        return ForgotPassword::fastKey('t:');
    };

    expect($keyFor('2001:db8:1:2::1'))->toBe($keyFor('2001:db8:1:2:ffff::9'))
        ->and($keyFor('2001:db8:1:3::1'))->not->toBe($keyFor('2001:db8:1:2::1'))
        ->and($keyFor('203.0.113.7'))->not->toBe($keyFor('203.0.113.8'));
});

it('lets one address start only a few floored replies a minute, refusing the rest at once on both pages', function (): void {
    Notification::fake();
    fakePwnedVerifier();
    $box = amTimebox();
    $forgot = fn () => Livewire::test(ForgotPassword::class)->set('email', 'nobody-'.Str::random(8).'@example.test')->call('submit');
    $reset = fn () => Livewire::withQueryParams(['token' => Str::random(64), 'email' => 'nobody-'.Str::random(8).'@example.test'])->test(ResetPassword::class)
        ->set('password', 'a-fresh-secure-pass')->set('password_confirmation', 'a-fresh-secure-pass')
        ->call('resetPassword');

    foreach ([$forgot, $reset] as $page) {
        foreach (range(1, 10) as $i) {
            $page();
        }
        $page()->assertHasErrors('email')->assertSee(Str::before(__('auth.too_many_attempts'), ':seconds'));
    }

    // ten on «Quên mật khẩu», each with the short floor of its mail, and ten link checks on opening plus ten submits on the reset page (the
    // opening check has its own per-minute limit, so its eleventh opening is not floored)
    expect($box->floors)->toHaveCount(40);
});

/** A site-1 owner who may invite, with the viewer role ready to grant. */
function amInviter(): User
{
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $tpl = PermissionRegistry::tenantRoleTemplates('corporate')['owner'];
        $role = Role::findOrCreate('owner', PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $owner->assignRole($role);
        $viewer = PermissionRegistry::tenantRoleTemplates('corporate')['viewer'];
        Role::findOrCreate('viewer', PermissionRegistry::GUARD)->forceFill(['level' => $viewer['level'], 'is_system' => true])->save();
    });
    app(TeamContext::class)->forget();

    return $owner;
}

it('mails an invitation asked on the website\'s own domain with its link on the platform subdomain', function (): void {
    Notification::fake();
    $owner = amInviter();
    amOnHost(amCustomDomain());

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner->fresh())->test(UsersIndex::class)
        ->set('inviteEmail', 'moi-'.Str::random(6).'@example.test')->set('inviteRoles', ['viewer'])
        ->call('sendInvites'));

    Notification::assertSentOnDemand(MemberInvitationNotification::class, function (MemberInvitationNotification $note, array $channels, object $notifiable): bool {
        return parse_url((string) $note->toMail($notifiable)->actionUrl, PHP_URL_HOST) === 'a.test';
    });
});

it('tells the admin in plain words when an invitation cannot be mailed for want of a platform address', function (): void {
    Notification::fake();
    $owner = amInviter();
    amOnHost(amCustomDomain());
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['verified_at' => null]);
    $email = 'moi-'.Str::random(6).'@example.test';

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner->fresh())->test(UsersIndex::class)
        ->set('inviteEmail', $email)->set('inviteRoles', ['viewer'])
        ->call('sendInvites')
        ->assertHasErrors(['inviteEmail'])
        ->assertSee(__('admin.members.inv_res_no_host')));

    Notification::assertNothingSent();
    // Refused before anything is written: no invitation waits on a link nobody received.
    expect(DB::connection('pgsql_admin')->table('invitations')->where('email', $email)->exists())->toBeFalse();
});

it('counts an IPv4 address written in IPv6 form as that IPv4 address', function (): void {
    expect(ClientAddress::bucket('::ffff:203.0.113.7'))->toBe('203.0.113.7')
        ->and(ClientAddress::bucket('::ffff:203.0.113.7'))->not->toBe(ClientAddress::bucket('::ffff:203.0.113.8'))
        ->and(ClientAddress::bucket('not an address'))->toBe('not an address');
});
