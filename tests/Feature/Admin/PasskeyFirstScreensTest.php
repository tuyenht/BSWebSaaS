<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\LoginSecuritySettings;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\PasskeyFirstResult;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * The screens of signing in with a passkey instead of the password: the button and its lines on the sign-in
 * card, the switch on a website's «Bảo mật & Nâng cao» and on the console's «Bảo mật đăng nhập», and the
 * words that say what a passkey is for. The calls behind the button: PasskeyFirstSignInTest.
 */

const PFS_CONSOLE = 'website.baoson.net';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config([
        'services.turnstile.site_key' => '',
        'services.turnstile.secret_key' => '',
        'tenancy.base_domains' => ['baoson.net'],
        'tenancy.primary_base' => 'baoson.net',
        'tenancy.platform_host' => PFS_CONSOLE,
    ]);
    app()->setLocale('vi');
});

// later files of the lane must not find the platform's settings changed
afterEach(fn () => DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade'));

function pfsOn(string $host, Closure $work): mixed
{
    URL::forceRootUrl('https://'.$host);
    app()->instance('request', Request::create('https://'.$host.'/admin/login'));

    return $host === PFS_CONSOLE ? $work() : app(Tenancy::class)->enter($host === 'b.test' ? 2 : 1, $work);
}

function pfsStore(bool $on, string $host = 'a.test'): void
{
    pfsOn($host, fn () => $host === PFS_CONSOLE
        ? app(PlatformSettings::class)->put('security', 'passkey_first', ['enabled' => $on])
        : app(SettingsRepository::class)->put('admin_access', 'passkey_first', ['enabled' => $on]));
}

/** @return list<array{action: string, actor: int|null, meta: array<string, mixed>}> the switches turned, on record */
function pfsAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', '%passkey_first%')->orderBy('id')->get()
        ->map(fn (object $row): array => ['action' => $row->action, 'actor' => $row->actor_id, 'meta' => json_decode($row->meta, true)])->all();
}

function pfsSuperAdmin(): User
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

// ── the sign-in card ──────────────────────────────────────────────────────────────────

it('shows the button, the browser’s own offer and every line where the switch is on', function (string $host): void {
    pfsStore(true, $host);
    $html = pfsOn($host, fn (): string => Livewire::test(Login::class)->html());

    preg_match_all('/data-pk-line="([a-z_]+)"/', $html, $lines);
    // each answer of the server has its line, but the ones that show none
    $silent = ['ready', 'signed_in', 'removed_key', ...($host === PFS_CONSOLE ? [] : ['synced_key'])];
    $expected = array_diff(array_column(PasskeyFirstResult::cases(), 'value'), $silent);

    expect($lines[1])->toEqualCanonicalizing(['cancel', ...$expected])
        ->and($html)->toContain('autocomplete="username webauthn"')->toContain('data-bs-lazy="bsPasskeyFirst"')
        ->toContain('Đăng nhập bằng khóa truy cập')->toContain('Đang chờ khóa truy cập…')->toContain(e(__('auth.step2_pk_hint_wait')))
        ->toContain('Khóa vừa chọn không dùng được cho tài khoản này trên '.$host.'.')
        ->and(substr_count($html, 'Nhập mật khẩu</button>'))->toBe($host === PFS_CONSOLE ? 5 : 4);
})->with(['a website' => ['a.test'], 'the console' => [PFS_CONSOLE]]);

it('sends nobody to a password field that is paused too, and says why when the button goes away', function (string $host, string $off): void {
    pfsStore(true, $host);
    $html = pfsOn($host, fn (): string => Livewire::test(Login::class)->html());
    $line = fn (string $name): string => (string) preg_replace('/^.*(<div [^>]*data-pk-line="'.$name.'".*?<\/div>).*$/s', '$1', $html);
    $drawn = fn (string $name, string $tone, string $text): string => '<div class="auth-alert auth-alert--'.$tone.'" role="alert" x-show="pk.msg === \''.$name.'\'" x-cloak data-pk-line="'.$name.'"><span>'.$text.'</span></div>';
    $squeeze = fn (string $markup): string => (string) preg_replace('/<!--.*?-->/s', '', $markup);

    expect($squeeze($line('too_many_tries')))->toBe($drawn('too_many_tries', 'error', 'Đã thử sai quá nhiều lần nên tạm khóa đăng nhập bằng khóa truy cập. Đợi một lát rồi thử lại. Nếu không phải bạn thử, hãy đổi mật khẩu ngay khi vào được.'))
        ->and($squeeze($line('expired')))->toBe($drawn('expired', 'info', 'Lượt hỏi khóa đã hết hạn. Bấm lại nút để thử lần nữa.'))
        ->and($squeeze($line('switched_off')))->toBe($drawn('switched_off', 'info', $off))
        ->and($line('needs_password'))->toContain('Khóa này chưa dùng thay mật khẩu được. Đăng nhập bằng mật khẩu và dùng khóa này ở bước 2 một lần, có vân tay, khuôn mặt hoặc mã PIN; lần sau chỉ cần khóa.')
        // «Thử lại khóa truy cập» only after a passkey that did not work
        ->and(substr_count($html, "['cancel', 'refused'].includes(pk.msg)"))->toBe(2);
})->with([
    'a website' => ['a.test', 'Website này vừa tắt đăng nhập bằng khóa. Hãy nhập mật khẩu.'],
    'the console' => [PFS_CONSOLE, 'Bảng điều khiển vừa tắt đăng nhập bằng khóa. Hãy nhập mật khẩu.'],
]);

it('shows none of it where the switch is off, whatever the other switches say', function (): void {
    pfsStore(true, PFS_CONSOLE);
    pfsStore(true, 'b.test');
    $html = pfsOn('a.test', fn (): string => Livewire::test(Login::class)->html());

    expect($html)->not->toMatch('/pk\.|asskey|webauthn|auth-note/')->toContain('autocomplete="username"')->toContain('<form wire:submit="login" class="auth-form">');
});

it('tells the script how long the session lives, and lets the button go when the script cannot load', function (): void {
    pfsStore(true);
    config(['session.lifetime' => 90]);
    $html = pfsOn('a.test', fn (): string => Livewire::test(Login::class)->html());

    expect($html)->toContain('x-data="bsPasskeyFirst(5400)"')
        ->toMatch('/<form [^>]*x-on:bs-lazy-failed="[^"]*pk\.on = pk\.busy = pk\.want = false"/');
});

it('keeps one message at a time: the password form’s own line gives way to the passkey’s', function (): void {
    pfsStore(true);
    $html = pfsOn('a.test', fn (): string => Livewire::test(Login::class)->set('email', 'nobody@example.test')->set('password', 'wrong')->call('login')->html());

    expect($html)->toMatch('/<div class="auth-alert auth-alert--error" x-show="! \(pk\.msg \|\| pk\.busy \|\| pk\.tried\)">'.preg_quote(e(__('auth.invalid_credentials')), '/').'/');
});

it('draws the same card whoever’s address was typed', function (): void {
    pfsStore(true);
    $known = User::factory()->create();
    $card = fn (string $email): string => (string) preg_replace('/ wire:(snapshot|effects|id)="[^"]*"/', '', pfsOn('a.test', fn (): string => Livewire::test(Login::class)->set('email', $email)->html()));

    expect($card($known->email))->toBe($card('nobody@example.test'));
});

it('has every sentence in the four languages', function (): void {
    $texts = array_map(fn (string $locale): array => array_filter(
        json_decode((string) file_get_contents(lang_path($locale.'.json')), true),
        fn (string $key): bool => preg_match('/^(auth\.pk_first_|admin\.adv\.pw\.|admin\.passkey_console\.|.*_intro_first(_console)?$|admin\.adv\.help\.[qa]5$)/', $key) === 1,
        ARRAY_FILTER_USE_KEY,
    ), ['vi' => 'vi', 'en' => 'en', 'ja' => 'ja', 'zh' => 'zh']);

    expect($texts['vi'])->toHaveCount(32);
    foreach ($texts['vi'] as $key => $vi) {
        $all = array_column($texts, $key);
        expect(array_unique($all))->toHaveCount(4, $key);
        foreach ($all as $text) {
            expect(substr_count($text, ':host'))->toBe(substr_count($vi, ':host'));
        }
    }
});

// ── the switch of a website ───────────────────────────────────────────────────────────

it('asks before the owner turns a website’s switch on, saves it with the save bar, and never asks to turn it off', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $on = fn (): bool => app(Tenancy::class)->enter(1, fn (): bool => app(PasskeyFirstSwitch::class)->onWebsite());

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        app(SettingsRepository::class)->put(AdminAddressLimit::GROUP, AdminAddressLimit::KEY, ['on' => false, 'entries' => []]);
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->assertSeeHtml('data-passkey-chip="off"')->assertSee(__('admin.adv.pw.lead'))
            ->assertSee('Khóa đã thêm từ trước, khóa thêm khi máy chưa hỏi vân tay hay mã PIN, hoặc sau khi đổi mật khẩu: đăng nhập bằng mật khẩu và dùng khóa ở bước 2 một lần, rồi mới dùng khóa một mình được. Áp dụng cho trang quản trị của website này')
            ->call('togglePasskey')->assertSet('askPasskey', true)->assertSet('passkeyOn', false)
            ->assertSee(__('admin.adv.pw.ask_title'))->assertSeeHtmlInOrder([
                'Thành viên có khóa truy cập sẽ vào trang quản trị chỉ bằng vân tay, khuôn mặt hoặc mã PIN trên máy của họ.',
                'Ai mở được máy của thành viên thì vào được tài khoản đó.',
                'Khóa đã thêm từ trước, khóa thêm khi máy chưa hỏi vân tay hay mã PIN, hoặc sau khi đổi mật khẩu: thành viên đăng nhập bằng mật khẩu và dùng khóa ở bước 2 một lần, rồi mới dùng khóa một mình được.',
                'Tắt công tắc này bất cứ lúc nào: khóa trở về chỉ dùng ở bước 2.',
            ])->assertDontSee(__('admin.passkey_console.ask_synced'))
            ->set('askPasskey', false)->assertSet('passkeyOn', false) // «Hủy»
            ->call('togglePasskey')->call('allowPasskey')->assertSet('askPasskey', false)->assertSet('passkeyOn', true)
            ->assertSeeHtml('data-passkey-chip="off"'); // nothing is saved yet
    });
    expect($on())->toBeFalse()->and(pfsAudit())->toBe([]);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('togglePasskey')->call('allowPasskey')->call('save')->assertHasNoErrors()
            ->assertSeeHtml('data-passkey-chip="on"')->assertSet('passkeySavedOn', true);
    });
    expect($on())->toBeTrue()
        ->and(app(Tenancy::class)->enter(2, fn (): bool => app(PasskeyFirstSwitch::class)->onWebsite()))->toBeFalse()
        ->and(app(Tenancy::class)->enter(1, fn (): ?array => app(SettingsRepository::class)->get(AdminAddressLimit::GROUP, AdminAddressLimit::KEY)))->toBe(['on' => false, 'entries' => []]);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('togglePasskey')
            ->assertSet('askPasskey', false)->assertSet('passkeyOn', false)->call('save')->assertSeeHtml('data-passkey-chip="off"');
    });
    $row = fn (bool $enabled): array => ['action' => 'settings.passkey_first.changed', 'actor' => $owner->id, 'meta' => ['enabled' => $enabled, 'was' => ! $enabled]];
    expect($on())->toBeFalse()->and(pfsAudit())->toEqual([$row(true), $row(false)]);
});

it('leaves the passkey switch alone when another part is saved', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        app(SettingsRepository::class)->put('admin_access', 'passkey_first', ['enabled' => true]); // another tab
        $page->call('toggleSupport')->call('save')->assertHasNoErrors();
        expect(app(PasskeyFirstSwitch::class)->onWebsite())->toBeTrue();
    });
    expect(pfsAudit())->toBe([]);
});

// inside a support session: SupportSignInTest
it('shows the switch locked to whoever is not the owner, and refuses the browser that says otherwise', function (): void {
    $admin = blockLibraryUser(1, 'admin');

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(AdvancedSettings::class);
        expect($page->html())->toMatch('/aria-labelledby="pw-first-h" aria-describedby="pw-first-d"\s+disabled aria-disabled="true"/')->not->toContain('togglePasskey');
        $page->call('togglePasskey')->assertForbidden();
        Livewire::actingAs($admin)->test(AdvancedSettings::class)->call('allowPasskey')->assertForbidden();
        expect(fn () => Livewire::actingAs($admin)->test(AdvancedSettings::class)->set('passkeyOn', true))->toThrow(CannotUpdateLockedPropertyException::class);
    });
    expect(pfsAudit())->toBe([]);
});

// ── the switch of the console ─────────────────────────────────────────────────────────

it('asks before a super admin turns the console’s switch on, and records only the switch that changed', function (): void {
    $admin = pfsSuperAdmin();

    pfsOn(PFS_CONSOLE, function () use ($admin): void {
        Livewire::actingAs($admin)->test(LoginSecuritySettings::class)
            ->assertSee(__('admin.passkey_console.lead'))->assertSeeHtml('data-passkey-chip="off"')
            ->call('togglePasskey')->assertSet('askPasskey', true)->assertSet('passkeyOn', false)->assertSeeHtmlInOrder([
                'Nhân viên nền tảng có khóa lưu trên chính máy hoặc khóa bảo mật USB sẽ vào bảng điều khiển chỉ bằng vân tay, khuôn mặt hoặc mã PIN.',
                'Ai mở được máy của nhân viên nền tảng thì vào được bảng điều khiển bằng tài khoản đó. Nhắc nhân viên khóa máy khi rời đi.',
                'Khóa đã thêm từ trước, khóa thêm khi máy chưa hỏi vân tay hay mã PIN, hoặc sau khi đổi mật khẩu: nhân viên đăng nhập bằng mật khẩu và dùng khóa ở bước 2 một lần, rồi mới dùng khóa một mình được.',
                'Khóa đồng bộ qua tài khoản Google hay Apple vẫn chỉ dùng ở bước 2.',
                'Tắt công tắc này bất cứ lúc nào: khóa trở về chỉ dùng ở bước 2.',
            ])
            ->call('allowPasskey')->assertSet('passkeyOn', true)->assertSeeHtml('data-passkey-chip="off"')
            ->call('save')->assertHasNoErrors()->assertSeeHtml('data-passkey-chip="on"');
        expect(app(PasskeyFirstSwitch::class)->onConsole())->toBeTrue()
            ->and(app(PlatformSettings::class)->get('security'))->toBeNull(); // the bot check's row is not written

        Livewire::actingAs($admin)->test(LoginSecuritySettings::class)->set('turnstileLogin', false)->call('save');
        expect(app(PasskeyFirstSwitch::class)->onConsole())->toBeTrue();

        Livewire::actingAs($admin)->test(LoginSecuritySettings::class)->call('togglePasskey')->assertSet('askPasskey', false)
            ->call('resetChanges')->assertSet('passkeyOn', true)->call('togglePasskey')->call('save');
        expect(app(PasskeyFirstSwitch::class)->onConsole())->toBeFalse();
    });

    $row = fn (bool $enabled): array => ['action' => 'platform.security.passkey_first', 'actor' => $admin->id, 'meta' => ['enabled' => $enabled, 'was' => ! $enabled]];
    expect(pfsAudit())->toEqual([$row(true), $row(false)])
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'platform.security.turnstile_login')->count())->toBe(1);
});

it('refuses the console’s switch to anyone but a super admin, on every call', function (): void {
    $admin = pfsSuperAdmin();
    pfsOn(PFS_CONSOLE, function () use ($admin): void {
        foreach (['togglePasskey', 'allowPasskey', 'save'] as $call) {
            $page = Livewire::actingAs($admin)->test(LoginSecuritySettings::class);
            Livewire::actingAs(User::factory()->create());
            app(PlatformAccess::class)->forgetMemo();
            $page->call($call)->assertForbidden();
            app(PlatformAccess::class)->forgetMemo();
        }
        expect(fn () => Livewire::actingAs($admin)->test(LoginSecuritySettings::class)->set('passkeyOn', true))->toThrow(CannotUpdateLockedPropertyException::class);
    });
    expect(pfsAudit())->toBe([]);
});

// ── the words ─────────────────────────────────────────────────────────────────────────

it('says on the account page and in the mail what a passkey is for, by the website’s switch', function (bool $on): void {
    Notification::fake();
    $member = blockLibraryUser(1, 'owner');
    pfsStore($on);
    pfsStore(true, 'b.test');

    pfsOn('a.test', function () use ($member, $on): void {
        [$shown, $not] = $on ? ['pk_intro_first', 'pk_intro'] : ['pk_intro', 'pk_intro_first'];
        Livewire::actingAs($member)->test(Account::class)->set('tab', 'security')->assertSee(__('admin.account.'.$shown))->assertDontSee(__('admin.account.'.$not));

        $key = new SoftPasskey('a.test');
        app(AccountPasskeys::class)->add($member, $key->create((string) app(AccountPasskeys::class)->options($member, 'password')), 'Điện thoại', discoverable: true);
    });

    Notification::assertSentTo($member, function (TwoFactorDisabledNotification $notice) use ($member, $on): bool {
        $lines = $notice->toMail($member)->introLines;

        return str_ends_with($lines[0], $on ? 'Từ nay khóa này đăng nhập thẳng trên a.test, không cần mật khẩu.' : 'Từ nay khóa này dùng được ở bước 2 khi đăng nhập trên a.test.')
            && substr_count(implode(' ', $lines), 'Nếu không phải bạn') === 1;
    });
})->with(['switched on' => [true], 'switched off' => [false]]);

it('does not write that a key signs in alone when it asked for no fingerprint, face or PIN', function (string $host): void {
    Notification::fake();
    $member = $host === PFS_CONSOLE ? pfsSuperAdmin() : blockLibraryUser(1, 'owner');
    pfsStore(true, $host);

    pfsOn($host, function () use ($member, $host): void {
        $key = new SoftPasskey($host);
        $answer = $key->create((string) app(AccountPasskeys::class)->options($member, 'password'), userVerified: false);
        expect(app(AccountPasskeys::class)->add($member, $answer, 'Khóa USB', discoverable: true))->not->toBeNull();
    });

    Notification::assertSentTo($member, fn (TwoFactorDisabledNotification $notice): bool => str_ends_with(
        $notice->toMail($member)->introLines[0],
        'Từ nay khóa này dùng được ở bước 2 khi đăng nhập trên '.$host.'.',
    ));
})->with(['a website' => ['a.test'], 'the console' => [PFS_CONSOLE]]);

it('lets a press on the passkey button go when the password form is sent, also before the part has arrived', function (): void {
    pfsStore(true);

    $this->get('http://a.test/admin/login')->assertOk()
        ->assertSee('x-on:submit="pk.msg = \'\'; pk.busy = pk.want = false; $dispatch(\'passkey-first-stop\')"', false);
});

it('tells platform staff what a passkey is for by the console’s switch and the passkey they added', function (bool $on, bool $synced): void {
    Notification::fake();
    $staff = pfsSuperAdmin();
    pfsStore($on, PFS_CONSOLE);
    pfsStore(true); // a website's switch says nothing about the console
    $key = new SoftPasskey(PFS_CONSOLE, backupEligible: $synced);

    pfsOn(PFS_CONSOLE, function () use ($staff, $on, $key): void {
        $direct = 'Đăng nhập thẳng bảng điều khiển bằng vân tay, khuôn mặt hoặc mã PIN của máy, không cần mật khẩu hay mã 6 số: bấm «Đăng nhập bằng khóa truy cập» ở trang đăng nhập. '
            .'Khóa đồng bộ qua tài khoản Google hay Apple chỉ dùng ở bước 2. Khóa đã thêm từ trước, khóa thêm khi máy chưa hỏi vân tay hay mã PIN, hoặc sau khi đổi mật khẩu: đăng nhập bằng mật khẩu và dùng khóa ở bước 2 một lần, rồi mới dùng khóa một mình được.';
        [$shown, $not] = $on ? [$direct, __('admin.account.pk_intro')] : [__('admin.account.pk_intro'), $direct];
        Livewire::actingAs($staff)->test(Account::class)->set('tab', 'security')
            ->assertSee($shown)->assertDontSee($not)->assertDontSee(__('admin.account.pk_intro_first'))->assertSee(__('admin.account.pk_plat_rule'));

        expect(app(AccountPasskeys::class)->add($staff, $key->create((string) app(AccountPasskeys::class)->options($staff, 'password')), 'Máy bàn', discoverable: true))->not->toBeNull();
    });

    Notification::assertSentTo($staff, function (TwoFactorDisabledNotification $notice) use ($staff, $on, $synced): bool {
        $lines = unserialize(serialize($notice))->toMail($staff)->introLines; // as the worker reads it, on no host

        return str_ends_with($lines[0], $on && ! $synced ? 'Từ nay khóa này đăng nhập thẳng bảng điều khiển, không cần mật khẩu.' : 'Từ nay khóa này dùng được ở bước 2 khi đăng nhập trên '.PFS_CONSOLE.'.')
            && substr_count(implode(' ', $lines), 'Nếu không phải bạn') === 1;
    });

    // what the mail said is what the sign-in does
    pfsOn(PFS_CONSOLE, function () use ($on, $synced, $key): void {
        Auth::logout();
        $got = Livewire::test(Login::class)->call('passkeyFirstOptions')->effects['returns'][0];
        expect($got['result'])->toBe($on ? 'ready' : 'switched_off');
        if ($on) {
            $answer = Livewire::test(Login::class)->call('passkeyFirstVerify', $key->get($got['options']))->effects['returns'][0];
            expect($answer['result'])->toBe($synced ? 'synced_key' : 'signed_in');
        }
    });
})->with(['on, kept on the device' => [true, false], 'on, synced' => [true, true], 'off, kept on the device' => [false, false]]);

it('says by mail that a new passkey signs in without the password whatever the browser said of it, and denies it on the account page only when the browser did', function (string $host, mixed $said, ?bool $kept): void {
    Notification::fake();
    $member = $host === PFS_CONSOLE ? pfsSuperAdmin() : blockLibraryUser(1, 'owner');
    pfsStore(true, $host);
    $first = __('admin.account.pk_intro_first'.($host === PFS_CONSOLE ? '_console' : ''));
    [$shown, $not] = $kept !== false ? [$first, __('admin.account.pk_intro')] : [__('admin.account.pk_intro'), $first];

    pfsOn($host, function () use ($member, $host, $said, $first, $shown, $not): void {
        $page = Livewire::actingAs($member)->test(Account::class)->set('tab', 'security')->assertSee($first) // no passkey yet
            ->call('openPasskeyAdd')->set('confirmPassword', 'password')->call('passkeyOptions')->assertHasNoErrors();
        $options = $page->get('pkOptions');
        expect(json_decode($options, true)['extensions'])->toBe(['credProps' => true]);

        $page->call('passkeyCreated', (new SoftPasskey($host))->create($options), $said)
            ->assertSet('pkStep', 'name')->assertSet('pkError', '')->assertSee($shown)->assertDontSee($not);
    });

    expect(Passkey::query()->where('user_id', $member->id)->sole()->is_discoverable)->toBe($kept);
    Notification::assertSentTo($member, fn (TwoFactorDisabledNotification $notice): bool => str_ends_with(
        $notice->toMail($member)->introLines[0],
        $host === PFS_CONSOLE
            ? 'Từ nay khóa này đăng nhập thẳng bảng điều khiển, không cần mật khẩu.'
            : 'Từ nay khóa này đăng nhập thẳng trên '.$host.', không cần mật khẩu.',
    ) && $notice->toSiteDatabase($member)['data']['sentence'] === 'passkey_added');
})->with(['a website' => ['a.test'], 'the console' => [PFS_CONSOLE]])->with([
    'yes' => [true, true],
    'no' => [false, false],
    'no answer' => [null, null],
    'a word' => ['true', null],
    'a number' => [1, null],
    'a list' => [['rk' => true], null],
]);

it('goes by the signed record of a synced passkey, not by what the browser said of it', function (?bool $said): void {
    Notification::fake();
    $member = blockLibraryUser(1, 'owner');
    pfsStore(true);

    pfsOn('a.test', function () use ($member, $said): void {
        $answer = (new SoftPasskey('a.test', backupEligible: true))->create((string) app(AccountPasskeys::class)->options($member, 'password'));
        expect(app(AccountPasskeys::class)->add($member, $answer, discoverable: $said))->not->toBeNull();
        Livewire::actingAs($member)->test(Account::class)->set('tab', 'security')
            ->assertSee(__('admin.account.pk_intro_first'))->assertDontSee(__('admin.account.pk_intro'));
    });

    Notification::assertSentTo($member, fn (TwoFactorDisabledNotification $notice): bool => str_ends_with(
        $notice->toMail($member)->introLines[0],
        'Từ nay khóa này đăng nhập thẳng trên a.test, không cần mật khẩu.',
    ));
})->with(['no' => [false], 'no answer, as Safari' => [null]]);

it('says on the account page that a passkey signs in alone when at least one of the member’s own may', function (string $host, array $rows, bool $alone): void {
    $member = $host === PFS_CONSOLE ? pfsSuperAdmin() : blockLibraryUser(1, 'owner');
    pfsStore(true, $host);
    foreach ($rows as $n => $row) {
        Passkey::query()->forceCreate([
            'user_id' => $member->id, 'rp_id' => $host, 'credential_id' => 'pfs-'.$member->id.'-'.$n, 'name' => 'Khóa '.$n,
            'credential' => ['uvInitialized' => $row['asked'] ?? true, 'backupEligible' => $row['synced'] ?? false],
            'is_first_factor' => $row['first'] ?? true, 'is_discoverable' => $row['said'],
        ]);
    }
    $first = __('admin.account.pk_intro_first'.($host === PFS_CONSOLE ? '_console' : ''));
    [$shown, $not] = $alone ? [$first, __('admin.account.pk_intro')] : [__('admin.account.pk_intro'), $first];

    pfsOn($host, fn () => Livewire::actingAs($member)->test(Account::class)->set('tab', 'security')->assertSee('Khóa 0')->assertSee($shown)->assertDontSee($not));
})->with([
    'one of which the browser said nothing' => ['a.test', [['said' => null]], true],
    'one that is not discoverable' => ['a.test', [['said' => false]], false],
    'one that is not discoverable, one that is' => ['a.test', [['said' => false], ['said' => true]], true],
    'one that must pass step two first' => ['a.test', [['said' => true, 'first' => false]], true], // the text says so
    'one that asks for no fingerprint, face or PIN' => ['a.test', [['said' => true, 'asked' => false]], false],
    'a synced one on a website' => ['a.test', [['said' => true, 'synced' => true]], true],
    'a synced one on the console' => [PFS_CONSOLE, [['said' => true, 'synced' => true]], false],
]);

it('keeps telling on the account page how a passkey signs in alone after the account got another password', function (): void {
    Notification::fake();
    $member = blockLibraryUser(1, 'owner');
    pfsStore(true);

    pfsOn('a.test', function () use ($member): void {
        $made = app(AccountPasskeys::class)->add($member, (new SoftPasskey('a.test'))->create((string) app(AccountPasskeys::class)->options($member, 'password')), discoverable: true);
        expect($made?->is_first_factor)->toBeTrue();
        app(PasskeyService::class)->requirePasswordFirst($member);

        $kept = Passkey::query()->where('user_id', $member->id)->sole();
        expect($kept->is_first_factor)->toBeFalse()->and($kept->canSignInAlone(false))->toBeTrue();
        Livewire::actingAs($member)->test(Account::class)->set('tab', 'security')
            ->assertSee(__('admin.account.pk_intro_first'))->assertDontSee(__('admin.account.pk_intro'));
    });
});
