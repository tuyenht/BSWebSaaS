<?php

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\LastPlaceTaken;

/*
 * The reset page as the board «Đặt lại mật khẩu» draws it: a link that holds shows «Đặt mật khẩu
 * mới» for the account (its address shown in part) and the password rule under the field; a dead
 * link says «Chưa đặt lại được mật khẩu» with its reason (expired only when the page can truly
 * tell, «broken» otherwise) and the next step: «Gửi liên kết mới» to the link's own address for an
 * ordinary link (one ask, then the wait), «Quên mật khẩu» for an invitation. The reply never tells
 * whether an address has an account.
 */

beforeEach(function (): void {
    seedTenancy();
    fakePwnedVerifier();
    Notification::fake();
    // the board's own words
    app()->setLocale('vi');
    $this->freezeSecond();
});

/** A Timebox that records each floor it is asked for and returns at once (no sleeping in tests). */
function rnTimebox(): Timebox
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

/** A new account that may enter website 1's admin, with a fixed address to read masked. */
function rnMember(string $name = 'quanly'): User
{
    $user = User::factory()->create(['email' => $name.'-'.Str::lower(Str::random(8)).'@anvinh.test']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'rn-member', []));
    app(TeamContext::class)->forget();

    return $user;
}

/** Website 1's reset page, opened from a link carrying $query. */
function rnOpen(array $query): Testable
{
    return app(Tenancy::class)->enter(1, fn () => Livewire::withQueryParams($query)->test(ResetPassword::class));
}

/** An ordinary link of $user that ran out. */
function rnExpired(User $user): array
{
    $token = Password::createToken($user);
    test()->travel(config('auth.passwords.users.expire') + 1)->minutes();

    return ['token' => $token, 'email' => $user->email];
}

/** The page's own markup, without Livewire's per-instance attributes and with $email's mask blanked. */
function rnBody(Testable $page, string $masked): string
{
    $html = $page->html();
    $html = (string) preg_replace('/ wire:(snapshot|id|effects)="[^"]*"/', '', $html);

    return str_replace($masked, '<masked>', $html);
}

it('shows a link that holds as «Đặt mật khẩu mới» for the account, its address in part, and the real password rule', function (): void {
    $member = rnMember();
    $masked = 'qu***@anvinh.test';

    rnOpen(['token' => Password::createToken($member), 'email' => $member->email])
        ->assertSet('linkValid', true)
        ->assertSeeHtml('<h1 class="auth-title" id="rp-h" tabindex="-1"')
        ->assertSee('Đặt mật khẩu mới')
        ->assertSee('Cho tài khoản '.$masked.'.')
        ->assertDontSee($member->email)
        ->assertSee('Mật khẩu mới')
        ->assertSee('Ít nhất 10 ký tự. Dễ nhớ mà khó đoán: ghép 3–4 từ.')
        ->assertSeeHtml('aria-describedby="password-hint"')
        ->assertSee('Nhập lại mật khẩu mới')
        ->assertSee('Đặt mật khẩu')
        ->assertDontSee('Gửi liên kết mới')
        // as the board draws them: the field icons, a show-password button on each field (named for
        // what it does) and the way back to sign-in, worded as on the board's other states
        ->assertSeeHtml('aria-controls="password"')
        ->assertSeeHtml('aria-controls="password_confirmation"')
        ->assertSeeHtml('aria-label="Hiện mật khẩu"')
        ->assertSeeHtml('class="auth-input-icon"')
        ->assertSee('Quay lại đăng nhập')
        ->assertNotDispatched('auth-focus');

    // the hint states the rule the submit applies
    expect(Illuminate\Validation\Rules\Password::defaults()->appliedRules()['min'])->toBe(10);
});

it('says a broken link cannot be used, why, and offers a new link to its address', function (array $query): void {
    rnOpen($query)
        ->assertSet('linkValid', false)
        ->assertSet('deadReason', 'broken')
        ->assertSee('Chưa đặt lại được mật khẩu')
        ->assertSee('Liên kết bạn vừa mở không dùng được nữa.')
        ->assertSee('Liên kết không đúng')
        ->assertSee('Liên kết đặt lại không hợp lệ hoặc đã hết hạn. Có thể liên kết bị cắt mất một đoạn khi sao chép.')
        ->assertSeeHtml('role="alert"')
        ->assertSee('Gửi liên kết mới')
        ->assertSee('Gửi tới qu***@anvinh.test. Liên kết mới dùng được trong 60 phút, một lần.')
        ->assertSee('Quay lại đăng nhập')
        ->assertDontSeeHtml('wire:model="password"')
        ->assertDontSee('Quên mật khẩu — nhận liên kết mới')
        // the cursor goes to the title, so a screen reader hears the reason first
        ->assertDispatched('auth-focus', field: 'rp-h');
})->with([
    'a wrong token' => fn () => ['token' => Str::random(64), 'email' => rnMember()->email],
    'an unknown address' => fn () => ['token' => Str::random(64), 'email' => 'quanly-'.Str::lower(Str::random(8)).'@anvinh.test'],
    // a reset deletes the row, so a used link cannot be told from a wrong one: the board's «Hỏng»
    'a used link' => function (): array {
        $member = rnMember();
        $token = Password::createToken($member);
        Password::reset(
            ['email' => $member->email, 'token' => $token, 'password' => 'first-new-pass-2026', 'password_confirmation' => 'first-new-pass-2026'],
            fn (User $user, string $password) => $user->forceFill(['password' => $password])->save(),
        );

        return ['token' => $token, 'email' => $member->email];
    },
    'a link replaced by a newer one' => function (): array {
        $member = rnMember();
        $old = Password::createToken($member);
        test()->travel(2)->minutes();
        Password::createToken($member);

        return ['token' => $old, 'email' => $member->email];
    },
]);

it('says an expired link ran out, with the minutes the broker really allows', function (): void {
    config(['auth.passwords.users.expire' => 45]);
    $member = rnMember();

    rnOpen(rnExpired($member))
        ->assertSet('linkValid', false)
        ->assertSet('deadReason', 'expired')
        ->assertSee('Liên kết đã hết hạn')
        ->assertSee('Liên kết đặt lại chỉ dùng được trong 45 phút.')
        ->assertSee('Gửi tới qu***@anvinh.test. Liên kết mới dùng được trong 45 phút, một lần.')
        ->assertDontSee('Liên kết không đúng');
});

it('says expired when the submit finds the link ran out after the page opened', function (): void {
    $member = rnMember();
    $token = Password::createToken($member);
    rnTimebox();

    $page = rnOpen(['token' => $token, 'email' => $member->email])->assertSet('linkValid', true);
    $this->travel(config('auth.passwords.users.expire') + 1)->minutes();

    app(Tenancy::class)->enter(1, fn () => $page->set('password', 'too-late-pass-2026')->set('password_confirmation', 'too-late-pass-2026')->call('resetPassword'));
    $page->assertSet('linkValid', false)
        ->assertSet('deadReason', 'expired')
        ->assertSee('Liên kết đã hết hạn')
        ->assertSee('Gửi liên kết mới')
        ->assertDispatched('auth-focus', field: 'rp-h');
});

it('answers a wrong link for an account and one for no account with the same page and floor', function (): void {
    $member = rnMember();
    $box = rnTimebox();

    $known = rnOpen(['token' => Str::random(64), 'email' => $member->email]);
    $unknown = rnOpen(['token' => Str::random(64), 'email' => 'quanly-'.Str::lower(Str::random(8)).'@anvinh.test']);

    expect(rnBody($known, 'qu***@anvinh.test'))->toBe(rnBody($unknown, 'qu***@anvinh.test'))
        ->and($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US, ForgotPassword::REPLY_FLOOR_US]);
});

it('sends no new link when another press at the same moment took the wait\'s one send', function (): void {
    $member = rnMember();
    $page = rnOpen(rnExpired($member));
    LastPlaceTaken::on((new ReflectionMethod(ResetPassword::class, 'resendKey'))->invoke(null, $member->email), 1, 600);

    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));

    $page->assertSet('sent', false)->assertSet('resendWait', 10);
    Notification::assertNotSentTo($member, ResetPasswordLinkNotification::class);
});

it('sends one new link to the link\'s own address, then shows the wait', function (): void {
    $member = rnMember();
    $query = rnExpired($member);
    $box = rnTimebox();

    $page = rnOpen($query);
    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    $page->assertSet('sent', true)
        ->assertSee('Kiểm tra hộp thư')
        ->assertSee('Đã gửi liên kết mới')
        ->assertSee('Mở thư tới qu***@anvinh.test và bấm liên kết trong 60 phút. Không thấy thư thì xem mục Thư rác.')
        ->assertSeeHtml('role="status"')
        ->assertSee('Quay lại đăng nhập')
        ->assertDontSee('Gửi liên kết mới')
        ->assertDispatched('auth-focus', field: 'rp-h');
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 1);
    // never sent once the link is past its hour
    Notification::assertSentTo($member, ResetPasswordLinkNotification::class, fn (ResetPasswordLinkNotification $mail): bool => abs((int) $mail->validUntil - now()->addMinutes(60)->getTimestamp()) < 30);
    // the open and the send, each after the floor, then the queue push after the commit
    expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US, ForgotPassword::REPLY_FLOOR_US, ForgotPassword::QUEUE_FLOOR_US]);

    // the same page asks once only
    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 1);

    // the old link opened again: the button shows the wait, and asking sends nothing
    $again = rnOpen($query)
        ->assertSet('resendWait', 10)
        ->assertSee('Gửi lại sau 10 phút')
        ->assertSeeHtml('wire:click="resend"');
    // pressing it while the address waits spends nothing of the shared «Quên mật khẩu» per-minute budget
    $fast = ForgotPassword::fastKey('admin-forgot-ip-minute:');
    $spent = RateLimiter::attempts($fast);
    app(Tenancy::class)->enter(1, fn () => $again->call('resend'));
    $again->assertSet('sent', false)->assertSee('Gửi lại sau 10 phút');
    expect(RateLimiter::attempts($fast))->toBe($spent);
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 1);

    // the wait runs down, then a new ask goes through
    $this->travel(ResetPassword::RESEND_EVERY_S / 60)->minutes();
    $later = rnOpen($query)->assertSet('resendWait', 0)->assertSee('Gửi liên kết mới');
    app(Tenancy::class)->enter(1, fn () => $later->call('resend'));
    $later->assertSet('sent', true);
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 2);
});

it('holds a new link behind the shared «Quên mật khẩu» per-minute guard of the source address', function (): void {
    $member = rnMember();
    $query = rnExpired($member);
    rnTimebox();

    $page = rnOpen($query);
    $fast = ForgotPassword::fastKey('admin-forgot-ip-minute:');
    for ($i = RateLimiter::attempts($fast); $i < ForgotPassword::FLOORS_PER_IP_MINUTE; $i++) {
        RateLimiter::hit($fast, 60);
    }

    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    $page->assertSet('sent', false)->assertSet('resendWait', 1)->assertSee('Gửi lại sau 1 phút');
    Notification::assertNothingSentTo($member);
});

it('gives an address with no account the same «sent» page and the same wait, and mails nobody', function (): void {
    $email = 'quanly-'.Str::lower(Str::random(8)).'@anvinh.test';
    $box = rnTimebox();

    $page = rnOpen(['token' => Str::random(64), 'email' => $email]);
    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    $page->assertSet('sent', true)->assertSee('Kiểm tra hộp thư')->assertSee('Đã gửi liên kết mới');
    expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US, ForgotPassword::REPLY_FLOOR_US, ForgotPassword::QUEUE_FLOOR_US]);
    Notification::assertNothingSent();

    rnOpen(['token' => Str::random(64), 'email' => $email])->assertSet('resendWait', 10)->assertSee('Gửi lại sau 10 phút');
});

it('sends nothing to someone who may not enter this website, with the same «sent» page', function (): void {
    $stranger = User::factory()->create();
    rnTimebox();

    $page = rnOpen(['token' => Str::random(64), 'email' => $stranger->email]);
    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    $page->assertSet('sent', true)->assertSee('Đã gửi liên kết mới');
    Notification::assertNothingSent();
});

it('counts the new link against the «Quên mật khẩu» hourly cap for the address', function (): void {
    $member = rnMember();
    rnTimebox();

    // five asks on «Quên mật khẩu» fill the address's hourly cap
    foreach (range(1, 5) as $i) {
        app(Tenancy::class)->enter(1, fn () => Livewire::test(ForgotPassword::class)->set('email', $member->email)->call('submit'));
        // past the broker's own one-a-minute throttle, so each ask mails
        $this->travel(config('auth.passwords.users.throttle') + 1)->seconds();
    }
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 5);

    $page = rnOpen(['token' => Str::random(64), 'email' => $member->email]);
    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    // the same reply as ever, and no sixth mail
    $page->assertSet('sent', true);
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 5);
});

it('points a dead invitation to «Quên mật khẩu» and never resends it', function (): void {
    $owner = rnMember();
    $invites = app(OwnerInvites::class);
    $invite = $invites->broker()->createToken($owner);
    $box = rnTimebox();

    $page = rnOpen(['token' => $invite.'x', 'email' => $owner->email, 'invite' => '1'])
        ->assertSet('linkValid', false)
        ->assertSee('Chưa đặt lại được mật khẩu')
        ->assertSee('Thư mời đã hết hạn hoặc đã dùng')
        ->assertSee('Liên kết trong thư mời không còn dùng được.')
        ->assertSee('Quên mật khẩu — nhận liên kết mới')
        ->assertSeeHtml('href="'.app(Tenancy::class)->enter(1, fn () => AdminPlane::route('password.request')).'"')
        ->assertSee('Thư mời chỉ dùng được một lần. Nhập email của bạn ở trang đăng nhập › «Quên mật khẩu» để đặt mật khẩu.')
        ->assertSee('Quay lại đăng nhập')
        ->assertDontSee('Gửi liên kết mới')
        ->assertDontSeeHtml('wire:click="resend"');

    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    $page->assertSet('sent', false);
    Notification::assertNothingSent();
    expect($box->floors)->toBe([ForgotPassword::REPLY_FLOOR_US])
        ->and($invites->broker()->tokenExists($owner, $invite))->toBeTrue();
});

it('offers no new link under a link that holds, or one that carries no address', function (array $query, bool $holds): void {
    $member = rnMember();
    $query = $query === [] ? ['token' => Password::createToken($member), 'email' => $member->email] : $query;

    $page = rnOpen($query)->assertSet('linkValid', $holds)->assertDontSee('Gửi liên kết mới');
    app(Tenancy::class)->enter(1, fn () => $page->call('resend'));
    $page->assertSet('sent', false);
    Notification::assertNothingSent();
})->with([
    'a link that holds' => [[], true],
    'no address' => [['token' => 'abc'], false],
    'an address that is no email' => [['token' => 'abc', 'email' => 'not-an-email'], false],
]);

it('lets the browser change none of what the link fixed, and refuses it as a 419, not a 500', function (string $property, mixed $value): void {
    $member = rnMember();
    $page = rnOpen(['token' => Str::random(64), 'email' => $member->email]);

    try {
        $page->set($property, $value);
        $this->fail('a locked property was changed');
    } catch (CannotUpdateLockedPropertyException $e) {
        config(['app.debug' => false]);
        expect($e->render(request())->getStatusCode())->toBe(419);
    }
    $page->assertSet('email', $member->email);
})->with([
    'the address, with a NUL byte' => ['email', "a\0@example.test"],
    'the address, someone else\'s' => ['email', 'victim@example.test'],
    'the token' => ['token', 'forged'],
    'the invitation mark' => ['invite', true],
    'the sent mark' => ['sent', true],
    'the finished mark' => ['done', true],
    'the linked providers' => ['stillLinked', ['google' => '01/2020']],
    'one linked provider' => ['stillLinked.google', '01/2020'],
    'the staff mark' => ['staff', true],
    'the wait' => ['resendWait', 0],
    'the reason' => ['deadReason', 'expired'],
]);

it('cleans the address again on submit, so a broken one never reaches the lookup', function (): void {
    $member = rnMember();
    rnTimebox();
    $page = rnOpen(['token' => Password::createToken($member), 'email' => $member->email])->assertSet('linkValid', true);

    // past the lock (which the browser cannot pass): the submit itself still refuses it
    $component = $page->instance();
    $component->email = "a\0@example.test";
    $component->password = 'a-fresh-secure-pass';
    $component->password_confirmation = 'a-fresh-secure-pass';

    expect(fn () => app(Tenancy::class)->enter(1, fn () => $component->resetPassword()))->toThrow(ValidationException::class)
        ->and($component->email)->toBe('');
});

/** $user's link to a provider, made on 01/02/2026 at 01:00 in Vietnam, with an address and an id the reset page must never show. */
function rnLinked(User $user, string $provider): void
{
    SocialIdentity::query()->create(['user_id' => $user->id, 'provider' => $provider, 'sub' => 'sub-'.$provider.'-'.$user->ulid, 'email' => $provider.'-rieng@hop-thu.test'])
        ->forceFill(['created_at' => '2026-01-31 18:00:00'])->save();
}

/** The reset page of $user after a new password was set on it. */
function rnReset(User $user): Testable
{
    $page = rnOpen(['token' => Password::createToken($user), 'email' => $user->email]);

    return app(Tenancy::class)->enter(1, fn () => $page->set('password', 'mat-khau-moi-2026')->set('password_confirmation', 'mat-khau-moi-2026')->call('resetPassword'));
}

it('ends a reset on «Đã đặt mật khẩu mới», with the providers still linked and where to unlink them', function (array $linked, ?string $head): void {
    $member = rnMember();
    foreach ($linked as $provider) {
        rnLinked($member, $provider);
    }
    // someone else's link never shows here
    rnLinked(rnMember('nguoikhac'), 'microsoft');

    $page = rnReset($member)->assertHasNoErrors()->assertNoRedirect()->assertSet('done', true)
        ->assertSet('stillLinked', array_fill_keys($linked, '02/2026'))
        ->assertSeeHtml('id="rp-h" tabindex="-1"')->assertSee('Đã đặt mật khẩu mới')->assertDispatched('auth-focus', field: 'rp-h')
        ->assertSee('Mật khẩu đã được đặt lại.')->assertSee('Vui lòng đăng nhập.')
        ->assertSeeHtml('href="'.route('admin.login').'" class="auth-submit"')
        ->assertDontSeeHtml('id="password"')->assertDontSee('Microsoft')->assertDontSeeHtml('class="rp-sub"')
        // a reload goes to the sign-in page, not to the link just spent
        ->assertSeeHtml('x-init="history.replaceState(history.state, \'\', '.e(Js::from(route('admin.login'))).')"');

    $drawn = (string) preg_replace('/<!--.*?-->/s', '', $page->html());
    foreach (['google' => 'Google', 'facebook' => 'Facebook'] as $key => $name) {
        expect(substr_count($drawn, '<span>'.$name.'<small>Liên kết từ 02/2026</small></span>'))->toBe(in_array($key, $linked, true) ? 1 : 0);
    }
    if ($head === null) {
        $page->assertDontSeeHtml('class="rp-box"')->assertDontSee('Đặt lại mật khẩu không gỡ liên kết');
    } else {
        $page->assertSee($head)->assertSee('hãy đăng nhập rồi ngắt liên kết không phải của bạn ở')
            ->assertSeeHtml('<span class="rp-path">Tài khoản của tôi › Tài khoản liên kết</span>.');
    }

    // no day, address or id of a link, and nothing of the spent link or the password, in the page or its state
    $state = json_encode($page->snapshot, JSON_THROW_ON_ERROR);
    foreach (['2026-01-31', '2026-02-01', '01/02/2026', 'hop-thu.test', 'sub-', 'mat-khau-moi-2026', $member->email] as $secret) {
        expect($page->html())->not->toContain($secret)->and($state)->not->toContain($secret);
    }
    $page->assertSet('token', '')->assertSet('email', '');
    expect($member->socialIdentities()->count())->toBe(count($linked));
})->with([
    'none' => [[], null],
    'one' => [['google'], 'Tài khoản này vẫn đăng nhập được vào tài khoản của bạn:'],
    'two' => [['google', 'facebook'], 'Các tài khoản này vẫn đăng nhập được vào tài khoản của bạn:'],
]);

it('words the month of a link in the language of the page', function (string $locale, string $line): void {
    $member = rnMember();
    rnLinked($member, 'google');
    app()->setLocale($locale);
    rnReset($member)->assertSet('done', true)->assertSee($line);
})->with([['vi', 'Liên kết từ 02/2026'], ['en', 'Linked since 02/2026'], ['ja', '02/2026 から連携'], ['zh', '自 02/2026 起关联']]);

it('says nothing of signing in by a linked account to platform staff', function (): void {
    $staff = rnMember();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole(Role::findOrCreate('super_admin', PermissionRegistry::GUARD)));
    app(PlatformAccess::class)->forgetMemo();
    rnLinked($staff, 'google');

    rnReset($staff)->assertSet('done', true)
        ->assertSee('Tài khoản vẫn liên kết với:')->assertSee('Muốn bỏ, đăng nhập rồi vào')
        ->assertDontSee('vẫn đăng nhập được vào tài khoản của bạn');
});

it('tells a customer who resets on the platform\'s address that the linked account still signs in', function (): void {
    $member = rnMember();
    rnLinked($member, 'google');
    app()->instance('request', Request::create('https://'.config('tenancy.platform_host').'/reset-password'));
    expect(AdminPlane::isPlatform())->toBeTrue();

    Livewire::withQueryParams(['token' => Password::createToken($member), 'email' => $member->email])->test(ResetPassword::class)
        ->set('password', 'mat-khau-moi-2026')->set('password_confirmation', 'mat-khau-moi-2026')->call('resetPassword')
        ->assertSet('done', true)->assertSet('staff', false)
        ->assertSee('Tài khoản này vẫn đăng nhập được vào tài khoản của bạn:');
});

it('shows the linked providers once: not on opening the link again, nor before the reset or for a refused one', function (): void {
    $member = rnMember();
    rnLinked($member, 'google');
    $token = Password::createToken($member);
    $link = ['token' => $token, 'email' => $member->email];

    $early = rnOpen($link)->assertSet('stillLinked', [])->assertDontSee('Google');
    $late = rnOpen($link);
    app(Tenancy::class)->enter(1, fn () => $early->set('password', 'mat-khau-moi-2026')->set('password_confirmation', 'mat-khau-moi-2026')->call('resetPassword'));
    $early->assertSet('stillLinked', ['google' => '02/2026'])->assertSee('Google');

    // another tab with the same link, and the link opened again: spent, so no list
    app(Tenancy::class)->enter(1, fn () => $late->set('password', 'mat-khau-khac-2026')->set('password_confirmation', 'mat-khau-khac-2026')->call('resetPassword'));
    $late->assertSet('done', false)->assertSet('stillLinked', [])->assertDontSee('Google')->assertSee('Chưa đặt lại được mật khẩu');
    rnOpen($link)->assertSet('done', false)->assertSet('stillLinked', [])->assertDontSee('Google')->assertSee('Chưa đặt lại được mật khẩu');

    // a wrong token for the same account, and an address with no account: the same answer, no list
    foreach ([$member->email, 'khong-co-'.Str::lower(Str::random(6)).'@anvinh.test'] as $email) {
        rnOpen(['token' => Str::random(64), 'email' => $email])->assertSet('stillLinked', [])->assertDontSee('Google');
    }
});

it('does nothing more once the password is set', function (): void {
    $member = rnMember();
    $page = rnReset($member);
    $hash = $member->fresh()?->password;

    app(Tenancy::class)->enter(1, fn () => $page->set('password', 'mat-khau-ba-2026')->set('password_confirmation', 'mat-khau-ba-2026')->call('resetPassword')->assertHasNoErrors());
    app(Tenancy::class)->enter(1, fn () => $page->call('resend')->assertSet('sent', false)->assertSee('Đã đặt mật khẩu mới'));
    Notification::assertNothingSent();
    expect($member->fresh()?->password)->toBe($hash);
});
