<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Reminding a member to make their account safer without getting in their way (boards 01 and 23):
 * - the admin shell: a dot on the avatar (amber while the account leans on the emailed code or runs
 *   out of recovery codes, blue when only a passkey is left), one «Bảo mật tài khoản» row in the
 *   account menu naming the next task, and the account button saying so; nothing in a support session;
 * - «Tài khoản của tôi › Bảo mật»: the «Kiểm tra bảo mật» card, safest first, done tasks «Đã xong».
 * The tasks come from one source (AccountSecurity / SecurityCheck, AccountSecurityTest).
 */

const SRM_UA = 'Mozilla/5.0 (security reminder)';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Notification::fake();
    Mail::fake();
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
});

/** An editor of site 1: with or without the authenticator app ($codes left), with or without a passkey on a.test. */
function srmMember(bool $passkey, bool $app, int $codes = 8, string $name = 'Ngọc Anh'): User
{
    $user = User::factory()->create(['name' => $name, 'password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    app(TeamContext::class)->forget();
    if ($app) {
        $user->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => array_map(fn (int $i): string => 'CODE-'.$i, $codes > 0 ? range(1, $codes) : []),
        ])->save();
    }
    if ($passkey) {
        Passkey::query()->create(['user_id' => $user->id, 'rp_id' => 'a.test', 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Máy']);
    }

    return $user->fresh();
}

/** The user area of the website admin's top bar, as $user sees it. */
function srmShell(mixed $test, User $user): string
{
    return $test->actingAs($user)->get('http://a.test/admin/content')->assertOk()->getContent();
}

// ───────────────────────────── the shell ─────────────────────────────

it('names the next task in the account menu, safest first, with the dot and the button label', function (bool $passkey, bool $app, int $codes, string $label, string $tone, string $anchor): void {
    $html = srmShell($this, srmMember($passkey, $app, $codes));
    expect($html)->toContain('data-sec-dot="'.$tone.'"')
        ->toContain(' · 1 việc bảo mật nên làm"')
        ->toContain('data-sec-row')
        ->toContain('Bảo mật tài khoản')
        ->toContain('>'.$label.'</span>')
        ->toContain('/admin/account?tab=security'.$anchor.'"')
        ->toContain($tone === 'warn' ? 'text-warning-text' : 'text-info-text');
})->with([
    'emailed code, no passkey: the passkey first, amber' => [false, false, 8, 'Thêm khóa truy cập', 'warn', '#ac-h-pk'],
    'emailed code, a passkey: the app, amber' => [true, false, 8, 'Bật ứng dụng xác thực', 'warn', '#ac-h-tfa'],
    'app, no passkey: a passkey, blue' => [false, true, 8, 'Thêm khóa truy cập', 'info', '#ac-h-pk'],
    'app, no passkey, 2 codes: the passkey first, amber' => [false, true, 2, 'Thêm khóa truy cập', 'warn', '#ac-h-pk'],
    'app, a passkey, 2 codes: the codes, amber' => [true, true, 2, 'Còn 2 mã khôi phục', 'warn', '#ac-h-tfa'],
]);

it('lists every task for the browser, so one without passkeys moves on to the next', function (): void {
    $html = srmShell($this, srmMember(false, false));

    // the passkey task is skipped by Alpine (secTask) where the browser makes no passkeys
    expect($html)->toContain('secTask')
        ->toContain('PublicKeyCredential')
        ->toContain('Bật ứng dụng xác thực');
});

it('shows nothing when every task is done', function (bool $codesAtThree): void {
    $html = srmShell($this, srmMember(true, true, $codesAtThree ? 3 : 8));

    expect($html)->not->toContain('data-sec-dot')
        ->not->toContain('data-sec-row')
        ->not->toContain('Bảo mật tài khoản')
        ->not->toContain('việc bảo mật nên làm')
        ->toContain('aria-label="Ngọc Anh');
})->with(['8 codes' => false, '3 codes' => true]);

it('shows no dot, row or label while staff are signed in as the member', function (): void {
    $member = srmMember(false, false);
    $staff = User::factory()->create(['name' => 'Lê Hoàng Phúc']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $member, 'Khách nhờ sửa trình đơn', 30, SRM_UA);
    $this->withHeader('User-Agent', SRM_UA)->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);

    $html = $this->withHeader('User-Agent', SRM_UA)->get('http://a.test/admin/content')->assertOk()->getContent();

    expect($html)->not->toContain('data-sec-dot')
        ->not->toContain('data-sec-row')
        ->not->toContain('việc bảo mật nên làm');
});

it('adds one passkey lookup to the page and nothing per row', function (): void {
    $user = srmMember(false, false);
    $this->actingAs($user)->get('http://a.test/admin/content')->assertOk(); // warm the once-a-day visit note and caches

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($user)->get('http://a.test/admin/content')->assertOk();
    $passkeyQueries = array_values(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'user_passkeys')));
    DB::disableQueryLog();

    expect($passkeyQueries)->toHaveCount(1)
        ->and($passkeyQueries[0]['query'])->toContain('exists');
});

// ───────────────────────────── «Kiểm tra bảo mật» ─────────────────────────────

/** «Tài khoản của tôi › Bảo mật» on a.test, site 1. */
function srmCard(User $user, Closure $assert): void
{
    app()->instance('request', Request::create('https://a.test/admin/account'));
    app(Tenancy::class)->enter(1, fn () => $assert(Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')));
}

it('heads the security tab with the tasks safest first and the devices last', function (): void {
    srmCard(srmMember(false, false), fn ($page) => $page
        ->assertSeeHtmlInOrder(['Kiểm tra bảo mật', '2 việc nên làm', 'Xếp từ cách an toàn nhất xuống.',
            'data-chk="passkey"', 'Khóa truy cập', 'Cách đăng nhập nhanh và an toàn nhất: trang giả không lấy được khóa này.', 'Thêm khóa truy cập',
            'data-chk="app"', 'Ứng dụng xác thực', 'Bước 2 đang dùng mã qua email: ai chiếm được hộp thư là vào được. Mã trên điện thoại an toàn hơn.', 'Bật ứng dụng xác thực',
            'data-chk="devices"', 'Thiết bị đang đăng nhập', 'Xem và đăng xuất máy lạ.', 'Xem thiết bị',
            'Đổi mật khẩu'])
        ->assertSeeHtml('data-t="warn" data-chk="passkey"')
        ->assertDontSeeHtml('data-chk="codes"')
        ->assertDontSee('Đã xong'));
});

it('marks done tasks «Đã xong», shows the codes only with the app, and counts what is left', function (bool $passkey, int $codes, array $done, string $chip): void {
    srmCard(srmMember($passkey, true, $codes), function ($page) use ($done, $chip, $codes): void {
        $page->assertSee($chip)->assertSeeHtml('data-chk="codes"');
        foreach (['passkey', 'app', 'codes'] as $key) {
            $page->assertSeeHtml('data-t="'.(in_array($key, $done, true) ? 'ok' : ($key === 'passkey' ? 'info' : 'warn')).'" data-chk="'.$key.'"');
        }
        $page->assertSee($codes < 3 ? 'Chỉ còn '.$codes.'/8 mã. Tạo bộ mới để không bị khóa ngoài khi mất điện thoại.' : 'Còn '.$codes.'/8 mã chưa dùng.');
    });
})->with([
    'all done' => [true, 8, ['passkey', 'app', 'codes'], 'Tài khoản an toàn'],
    'no passkey (a tip)' => [false, 8, ['app', 'codes'], '1 việc nên làm'],
    'two codes left' => [true, 2, ['passkey', 'app'], '1 việc nên làm'],
    'no passkey, two codes' => [false, 2, ['app'], '2 việc nên làm'],
]);

it('says how many passkeys and since when the app is on', function (): void {
    $user = srmMember(true, true);
    Passkey::query()->create(['user_id' => $user->id, 'rp_id' => 'a.test', 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Máy 2']);

    srmCard($user, fn ($page) => $page
        ->assertSee('2 khóa trên địa chỉ này. Đăng nhập bằng vân tay, khuôn mặt hoặc mã PIN.')
        ->assertSee('Bước 2 bằng mã trên điện thoại, bật từ '.now('Asia/Ho_Chi_Minh')->format('d/m/Y').'.'));
});

it('opens the same steps as the cards below, and «Xem thiết bị» goes to the devices tab', function (): void {
    srmCard(srmMember(false, false), fn ($page) => $page
        ->call('openDialog', 'enable')->assertSet('dialog', 'enable')->call('closeDialog')
        ->call('openPasskeyAdd')->assertSet('dialog', 'pkAdd')->call('closeDialog')
        ->set('tab', 'sessions')->assertDontSee('Kiểm tra bảo mật'));
});

it('keeps only «Xem thiết bị» while staff are signed in as the member', function (): void {
    $user = srmMember(false, false);
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    srmCard($user, fn ($page) => $page
        ->assertSee('2 việc nên làm')
        ->assertSee('Xem thiết bị')
        ->assertSeeHtml('data-chk-btn="devices"')
        ->assertDontSeeHtml('data-chk-btn="passkey"')
        ->assertDontSeeHtml('data-chk-btn="app"')
        ->call('openDialog', 'enable')->assertForbidden());
});
