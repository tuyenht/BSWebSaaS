<?php

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/*
 * The page behind «Không phải tôi» in the notice of a changed sign-in email: opening it changes nothing,
 * its button takes the account back, and every end of it says what happened and what to do next.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals, audit_logs, password_reset_tokens restart identity cascade');
    DB::table('users')->where('email', 'like', '%@notme.example.com')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    config(['support.mailbox' => 'hotro@nentang.test']);
    Notification::fake();
    $this->freezeSecond();
});

/** @return array{0: User, 1: string} an account moved from quan@ to nguoila@, and the token that undoes it */
function nmMoved(?string $role = null): array
{
    $user = User::factory()->create(['email' => 'quan@notme.example.com', 'password' => Hash::make('old-password-123')]);
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
        app(PlatformAccess::class)->forgetMemo();
    }
    $token = DB::transaction(function () use ($user): ?string {
        $user->forceFill(['email' => 'nguoila@notme.example.com'])->save();

        return app(EmailChangeReversals::class)->issue($user, 'quan@notme.example.com', $user->email);
    });

    return [$user->fresh(), (string) $token];
}

function nmOpen(string $token): mixed
{
    return Livewire::withQueryParams(['token' => $token])->test(NotMe::class);
}

/** The page without the comments Livewire puts around a condition or a loop. */
function nmPlain(mixed $page): string
{
    return (string) preg_replace('/<!--.*?-->/s', '', (string) $page->html());
}

it('only reads when the link opens, and says what the button will do', function (): void {
    [$user, $token] = nmMoved();

    nmOpen($token)->assertSet('state', 'ask')
        ->assertSee('Không phải bạn đổi email?')
        ->assertSee('ng***@notme.example.com')->assertSee('qu***@notme.example.com')
        ->assertDontSee('nguoila@notme.example.com')->assertDontSee('quan@notme.example.com')
        ->assertSee('Chặn và lấy lại tài khoản')->assertSee('Đúng là tôi đổi — đóng trang này')
        ->assertDispatched('auth-focus', field: 'rp-h');

    expect($user->fresh()->only(['email', 'password']))->toBe($user->only(['email', 'password']))
        ->and(EmailChangeReversal::query()->whereNull('used_at')->count())->toBe(1);
});

it('serves the page to nobody signed in, on both planes, kept from caches, indexes and other sites', function (string $url): void {
    [, $token] = nmMoved();

    $response = $this->get($url.'?token='.$token)->assertOk()->assertSeeLivewire(NotMe::class)->assertSee('ng***@notme.example.com');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex');
})->with([
    'the console' => fn (): string => 'http://'.config('tenancy.platform_host').'/email/not-me',
    'a website' => fn (): string => 'http://a.test/admin/email/not-me',
]);

it('takes the account back and goes on to the reset page, where the new password is set', function (): void {
    [$user, $token] = nmMoved();

    $page = nmOpen($token)->call('block');
    $to = (string) ($page->effects['redirect'] ?? '');
    parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
    expect($user->fresh()->email)->toBe('quan@notme.example.com')
        ->and($query['email'] ?? null)->toBe('quan@notme.example.com');

    $reset = Livewire::withQueryParams($query)->test(ResetPassword::class)
        ->assertSet('linkValid', true)
        ->assertSee('Đã chặn xong')->assertSee('Đặt mật khẩu mới');
    $reset->set('password', 'Mot-mat-khau-moi-2468')->set('password_confirmation', 'Mot-mat-khau-moi-2468')
        ->call('resetPassword')->assertHasNoErrors()->assertNoRedirect()
        // the page ends as after any reset: one green box, the one for the password
        ->assertSet('done', true)->assertSee('Đã đặt mật khẩu mới')->assertSee('Mật khẩu đã được đặt lại.')
        ->assertDontSee('Đã chặn xong');
    expect(Hash::check('Mot-mat-khau-moi-2468', (string) $user->fresh()->password))->toBeTrue();

    // said once: an ordinary reset link opened later in this browser says nothing of it
    Livewire::withQueryParams($query)->test(ResetPassword::class)->assertDontSee('Đã chặn xong');
});

it('goes on to the reset page on the website\'s platform subdomain, and leaves the link unused when it has none', function (): void {
    [$user, $token] = nmMoved();
    $domains = DB::connection('pgsql_admin')->table('domains')->where('site_id', 1);

    (clone $domains)->update(['kind' => 'custom']);
    app(Tenancy::class)->enter(1, fn () => nmOpen($token)->call('block')->assertSet('state', 'dead')->assertNoRedirect());
    expect($user->fresh()->email)->toBe('nguoila@notme.example.com')
        ->and(app(EmailChangeReversals::class)->find($token))->not->toBeNull();

    (clone $domains)->update(['kind' => 'subdomain']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    $to = app(Tenancy::class)->enter(1, fn (): string => (string) (nmOpen($token)->call('block')->effects['redirect'] ?? ''));
    expect(parse_url($to, PHP_URL_HOST))->toBe('a.test')->and($to)->toContain('/admin/reset-password')
        ->and($user->fresh()->email)->toBe('quan@notme.example.com');
});

it('answers a second press of the same link, from a page opened before, like any dead link', function (): void {
    [$user, $token] = nmMoved();
    $first = nmOpen($token);
    $second = nmOpen($token);
    $first->call('block');
    $password = $user->fresh()->password;

    $second->call('block')->assertSet('state', 'dead')->assertNoRedirect()
        ->assertSee('Liên kết này sai, đã được dùng, hoặc đã quá 72 giờ.');
    expect($user->fresh()->password)->toBe($password);
});

it('says the same of a wrong, a used, a late and a missing link: ask for a new password first, then support', function (Closure $link): void {
    nmOpen($link())->assertSet('state', 'dead')->assertSet('token', '')
        ->assertSee('Liên kết này không còn dùng được')->assertSee('Có thể tài khoản đã về địa chỉ cũ')
        ->assertSee('Liên kết này sai, đã được dùng, hoặc đã quá 72 giờ.')
        ->assertSee('rồi mất mạng, hoặc đã mở liên kết ở thẻ khác')
        // first «Quên mật khẩu» with the earlier address, then support
        ->assertSeeInOrder(['Làm tiếp', '<li>Mở trang đăng nhập', '<b>địa chỉ email cũ</b>', '<li>Không nhận được thư', 'href="mailto:hotro@nentang.test"', ', kèm địa chỉ email cũ.</li>'], false)
        ->assertSeeHtml('href="'.route('admin.password.request').'" class="auth-submit"')->assertSee('Quên mật khẩu — nhận liên kết mới')
        ->assertSee('Về trang đăng nhập')
        ->assertDontSee('Liên hệ hỗ trợ')->assertDontSeeHtml('auth-alert--error')
        ->assertDontSee('notme.example.com')
        ->call('block')->assertSet('state', 'dead')->assertNoRedirect();
})->with([
    'wrong' => [fn (): string => str_repeat('a', 64)],
    'not a token' => [fn (): string => "x\x00'\xff"],
    'missing' => [fn (): string => ''],
    'used' => [function (): string {
        [, $token] = nmMoved();
        app(EmailChangeReversals::class)->use($token);

        return $token;
    }],
    'late' => [function (): string {
        [, $token] = nmMoved();
        test()->travel(EmailChangeReversals::TTL_HOURS)->hours();

        return $token;
    }],
]);

it('sends the member to support when another account has the address by now', function (): void {
    [$user, $token] = nmMoved();
    $other = User::factory()->create(['email' => 'quan@notme.example.com']);

    nmOpen($token)->call('block')->assertSet('state', 'address_taken')->assertNoRedirect()
        ->assertSee('Đã chặn tài khoản')->assertSee('vì địa chỉ này đang thuộc một tài khoản khác')->assertSee('hotro@nentang.test');
    expect($user->fresh()->hasNoAddress())->toBeTrue()
        ->and($other->fresh()->password)->toBe($other->password);
});

it('sends platform staff without an authenticator app to support', function (): void {
    [$user, $token] = nmMoved('support');

    nmOpen($token)->call('block')->assertSet('state', 'staff_without_app')->assertNoRedirect()
        ->assertSee('Tài khoản nhân sự nền tảng cần ứng dụng xác thực riêng')->assertSee('hotro@nentang.test');
    expect($user->fresh()->hasNoAddress())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('changes nothing when it was the member after all, and the link still works', function (): void {
    [$user, $token] = nmMoved();

    nmOpen($token)->call('keep')->assertSet('state', 'kept')
        ->assertSee('Không đổi gì cả')
        ->call('block')->assertSet('state', 'kept')->assertNoRedirect();
    expect($user->fresh()->email)->toBe('nguoila@notme.example.com')
        ->and(app(EmailChangeReversals::class)->find($token))->not->toBeNull();
});

it('holds back presses that come too fast, changing nothing', function (): void {
    [$user, $token] = nmMoved();
    $page = nmOpen($token);
    RateLimiter::increment(ForgotPassword::fastKey('admin-not-me-ip-minute:'), 60, ForgotPassword::FLOORS_PER_IP_MINUTE);

    $page->call('block')->assertHasErrors('block')->assertSet('state', 'ask')->assertDispatched('auth-focus', field: 'nm-block');
    expect($user->fresh()->email)->toBe('nguoila@notme.example.com');
    RateLimiter::clear(ForgotPassword::fastKey('admin-not-me-ip-minute:'));
});

it('says one thing to someone who is no longer a member of the website: the account is back, set the password elsewhere', function (): void {
    [$user, $token] = nmMoved();

    app(Tenancy::class)->enter(1, function () use ($token): void {
        nmOpen($token)->call('block')->assertSet('state', 'set_elsewhere')->assertNoRedirect()
            ->assertSee('Đã chặn tài khoản')->assertSee('Đã chặn xong')
            ->assertSee('Email đăng nhập đã về qu***@notme.example.com')->assertSee('«Quên mật khẩu»')
            ->assertDontSee('Liên kết không')->assertDontSee('Gửi liên kết mới')->assertDontSee('Về trang đăng nhập')
            ->assertDispatched('auth-focus', field: 'rp-h');
    });
    expect($user->fresh()->email)->toBe('quan@notme.example.com');
});

it('never puts «Đã chặn xong» over a dead link, nor over a link of another reset', function (): void {
    session()->put(NotMe::TAKEN_BACK, hash('sha256', 'the-token-made-then'));
    Livewire::withQueryParams(['token' => 'the-token-made-then', 'email' => 'quan@notme.example.com'])->test(ResetPassword::class)
        ->assertSet('linkValid', false)->assertDontSee('Đã chặn xong');

    $user = User::factory()->create(['email' => 'quan@notme.example.com']);
    session()->put(NotMe::TAKEN_BACK, hash('sha256', 'the-token-made-then'));
    Livewire::withQueryParams(['token' => Password::broker()->createToken($user), 'email' => $user->email])->test(ResetPassword::class)
        ->assertSet('linkValid', true)->assertDontSee('Đã chặn xong');
});

it('takes «Đã chặn xong» away with the form when the reset link dies while the page is open', function (Closure $dies): void {
    [, $token] = nmMoved();
    parse_str((string) parse_url((string) (nmOpen($token)->call('block')->effects['redirect'] ?? ''), PHP_URL_QUERY), $query);
    $page = Livewire::withQueryParams($query)->test(ResetPassword::class)->assertSet('linkValid', true)->assertSee('Đã chặn xong');
    $dies();

    $page->set('password', 'Mot-mat-khau-moi-2468')->set('password_confirmation', 'Mot-mat-khau-moi-2468')->call('resetPassword')
        ->assertSet('linkValid', false)
        ->assertSee('Chưa đặt lại được mật khẩu')->assertDontSee('Đã chặn xong')
        // nor does it come back above the answer to a new link
        ->call('resend')->assertSet('sent', true)->assertDontSee('Đã chặn xong');
})->with([
    'it ran out' => [fn () => test()->travel((int) config('auth.passwords.users.expire') + 1)->minutes()],
    'it was used in another tab' => [fn () => DB::table('password_reset_tokens')->delete()],
]);

it('does nothing on a second press while the browser is on its way to the reset page', function (): void {
    [$user, $token] = nmMoved();
    $page = nmOpen($token)->call('block')->assertRedirect();
    $password = $user->fresh()->password;

    $page->call('block')->assertSet('state', 'ask')->assertDontSee('Liên kết này không còn dùng được');
    expect($user->fresh()->password)->toBe($password);
});

it('is busy without being disabled while it works, so the focus stays on it', function (): void {
    [, $token] = nmMoved();
    $html = (string) nmOpen($token)->html();

    expect(preg_match('/<button[^>]*id="nm-block"[^>]*>/', $html, $button))->toBe(1)
        ->and($button[0])->toContain('aria-busy="false"')->toContain('wire:loading.attr="aria-busy"')->not->toContain('disabled');
});

it('works on a website for a member and stays inside that website', function (): void {
    [$user, $token] = nmMoved();
    app(Tenancy::class)->enter(1, function () use ($user, $token): void {
        grantRole($user, 'editor', ['entries.view']);
        $to = (string) (nmOpen($token)->call('block')->effects['redirect'] ?? '');
        expect((string) parse_url($to, PHP_URL_PATH))->toBe('/admin/reset-password');
    });
});

it('names each way to reach support in the step, and none when the platform has none', function (): void {
    config(['support.mailbox' => 'hotro@nentang.test', 'support.phone' => '0909 123 456', 'support.zalo' => '0909123456']);
    expect(nmPlain(nmOpen('')))->toContain('liên hệ hỗ trợ <a href="tel:0909123456">0909 123 456</a>, <a href="https://zalo.me/0909123456">Zalo 0909123456</a>, <a href="mailto:hotro@nentang.test">hotro@nentang.test</a>, kèm');

    config(['support.mailbox' => '', 'support.phone' => '', 'support.zalo' => '', 'mail.from.address' => '']);
    expect(nmPlain(nmOpen('')))->toContain('liên hệ hỗ trợ, kèm địa chỉ email cũ.</li>')->not->toContain(':contact');
});
