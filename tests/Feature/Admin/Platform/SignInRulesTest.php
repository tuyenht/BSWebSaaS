<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\LoginSecuritySettings;
use App\Modules\Admin\Livewire\Platform\Staff\Accept;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Admin\Support\Staff\PlatformStaffInvitationMail;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Livewire\Livewire;

/*
 * The platform's three sign-in numbers: how long a new password is at least, how many wrong tries come
 * before the wait, and how many minutes a session may go unused (what ends there: SessionIdleTest). Here: what is stored and read, the console's card, and every admin page that sets a
 * password. The wrong tries at the sign-in itself: LoginGuardTest; the sign-up form: SignupPagesTest.
 */

/** Thirteen and fourteen characters. */
const SIR_13 = 'mua-ca-phe-13';

const SIR_14 = 'mua-ca-phe-014';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    Notification::fake();
    Cache::forget('security:password-min');
    Cache::forget('security:idle-minutes');
    app()->setLocale('vi');
});

// later files of the lane must not find the platform's settings changed
afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    Cache::forget('security:password-min');
    Cache::forget('security:idle-minutes');
});

/** @param  array<string, mixed>  $value */
function sirStore(array $value): void
{
    app(PlatformSettings::class)->put('security', 'sign_in_rules', $value);
}

/** @return array<string, mixed>|null */
function sirStored(): ?array
{
    return app(PlatformSettings::class)->get('security', 'sign_in_rules');
}

function sirSuperAdmin(): User
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

/** @return list<array{int|null, array<string, mixed>}> who changed the numbers and from what to what, oldest first */
function sirAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'platform.security.sign_in_rules')->orderBy('id')->get()
        ->map(fn (object $row): array => [$row->actor_id, json_decode((string) $row->meta, true)])->all();
}

/** What the page says about the password's length, in the words of $key. */
function sirHint(int $min): string
{
    return __($min > 20 ? 'signup.page.field.password_hint' : 'auth.reset_password_hint', ['min' => $min]);
}

// ── what is read ──────────────────────────────────────────────────────────────────────

it('asks for ten characters and stops after five tries while nothing is stored', function (): void {
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 10, 'tries' => 5, 'idle_minutes' => 120])
        ->and(app(SignInRules::class)->passwordMin())->toBe(10)
        ->and(app(SignInRules::class)->tries())->toBe(5)
        ->and(PasswordRule::defaults()->appliedRules())->toMatchArray(['min' => 10, 'uncompromised' => true]);
});

it('follows the stored numbers from the next read on, the breach check kept', function (): void {
    sirStore(['password_min' => 14, 'tries' => 3]);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 14, 'tries' => 3, 'idle_minutes' => 120])
        ->and(PasswordRule::defaults()->appliedRules())->toMatchArray(['min' => 14, 'uncompromised' => true]);

    sirStore(['password_min' => 64, 'tries' => 10]);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 64, 'tries' => 10, 'idle_minutes' => 120])
        ->and(PasswordRule::defaults()->appliedRules()['min'])->toBe(64);
});

it('reads a stored number that is no whole number in its range as the default, and keeps the other one', function (mixed $broken): void {
    sirStore(['password_min' => $broken, 'tries' => 3]);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 10, 'tries' => 3, 'idle_minutes' => 120]);

    sirStore(['password_min' => 14, 'tries' => $broken]);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 14, 'tries' => 5, 'idle_minutes' => 120]);
})->with([
    'too low' => [2], 'negative' => [-1], 'too high' => [65], 'text' => ['14'], 'a decimal' => [12.5],
    'nothing' => [null], 'yes' => [true], 'a list' => [[14]],
]);

it('reads the defaults from a row that holds none of the numbers', function (): void {
    sirStore([]);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 10, 'tries' => 5, 'idle_minutes' => 120]);
    sirStore([14, 3]);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 10, 'tries' => 5, 'idle_minutes' => 120]);
});

it('takes a kept copy of the length only when it is a length the setting allows', function (mixed $kept, int $min): void {
    sirStore(['password_min' => 14]);
    Cache::put('security:password-min', $kept, 60);
    expect(app(SignInRules::class)->sharedPasswordMin())->toBe($min);
})->with([
    'a length' => [12, 12], 'as Valkey gives it back' => ['12', 12], 'nothing' => [0, 14], 'too low' => [9, 14], 'too high' => ['500', 14],
    'text' => ['x', 14], 'empty' => ['', 14], 'no' => [false, 14], 'a list' => [[12], 14],
]);

it('reads the length from the row when the store of its copy fails', function (): void {
    Exceptions::fake();
    sirStore(['password_min' => 14]);
    $store = Cache::getFacadeRoot();
    Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('staged'));
    Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('staged'));
    $min = app(SignInRules::class)->sharedPasswordMin();
    Cache::swap($store);

    expect($min)->toBe(14);
    Exceptions::assertReportedCount(2);
});

it('goes on with ten characters when the length cannot be read, and keeps no copy of that', function (): void {
    Exceptions::fake();
    sirStore(['password_min' => 14]);
    $on = true;
    // PostgreSQL itself raises it, so the transaction it runs in is aborted for real
    DB::beforeExecuting(function (string $query, array $bindings) use (&$on): void {
        if ($on && str_starts_with($query, 'select') && in_array('sign_in_rules', $bindings, true)) {
            DB::unprepared("do \$\$ begin raise exception 'staged' using errcode = '57014'; end \$\$");
        }
    });

    expect(app(SignInRules::class)->sharedPasswordMin())->toBe(10);
    $on = false;

    Exceptions::assertReportedCount(1);
    expect(app(SignInRules::class)->sharedPasswordMin())->toBe(14)
        ->and(countQueries(fn () => app(SignInRules::class)->sharedPasswordMin()))->toBe(0);
});

it('counts two hours without use unless a whole number from 15 to 120 is stored, never more than a session is kept', function (mixed $stored, int $minutes): void {
    if ($stored !== null) {
        sirStore(['idle_minutes' => $stored, 'tries' => 3]);
    }
    expect(app(SignInRules::class)->idleMinutes())->toBe($minutes);

    config(['session.lifetime' => 20]);
    expect(app(SignInRules::class)->idleMinutes())->toBe(min(20, $minutes));
})->with([
    'no row' => [null, 120], 'fifteen' => [15, 15], 'two hours' => [120, 120], 'too low' => [14, 120], 'too high' => [121, 120],
    'text' => ['15', 120], 'a decimal' => [15.5, 120], 'a list' => [[15], 120], 'no' => [false, 120],
]);

it('counts two hours without reading a table when the store of the copy fails', function (): void {
    Exceptions::fake();
    sirStore(['idle_minutes' => 15]);
    $store = Cache::getFacadeRoot();
    Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('staged'));
    $minutes = null;
    $queries = countQueries(function () use (&$minutes): void {
        $minutes = app(SignInRules::class)->idleMinutes();
    });
    Cache::swap($store);

    expect([$minutes, $queries])->toBe([120, 0]);
    Exceptions::assertReportedCount(1);
});

it('counts two hours when the row cannot be read, and keeps no copy of that', function (): void {
    Exceptions::fake();
    sirStore(['idle_minutes' => 15]);
    $on = true;
    DB::beforeExecuting(function (string $query, array $bindings) use (&$on): void {
        if ($on && str_starts_with($query, 'select') && in_array('sign_in_rules', $bindings, true)) {
            DB::unprepared("do \$\$ begin raise exception 'staged' using errcode = '57014'; end \$\$");
        }
    });

    expect(app(SignInRules::class)->idleMinutes())->toBe(120);
    $on = false;

    Exceptions::assertReportedCount(1);
    expect(app(SignInRules::class)->idleMinutes())->toBe(15)
        ->and(countQueries(fn () => app(SignInRules::class)->idleMinutes()))->toBe(0);
});

it('follows a change of the minutes at once', function (): void {
    $admin = sirSuperAdmin();
    expect(app(SignInRules::class)->idleMinutes())->toBe(120);
    app(SignInRules::class)->change($admin, ['idle_minutes' => 45]);
    expect(app(SignInRules::class)->idleMinutes())->toBe(45)
        ->and(fn () => app(SignInRules::class)->change($admin, ['idle_minutes' => 121]))->toThrow(InvalidArgumentException::class);
});

// ── who changes them ──────────────────────────────────────────────────────────────────

it('changes nothing for anyone but a super admin, and takes no number out of range', function (): void {
    $rules = app(SignInRules::class);
    expect(fn () => $rules->change(User::factory()->create(), ['tries' => 3]))->toThrow(AuthorizationException::class)
        ->and(fn () => $rules->change(sirSuperAdmin(), ['tries' => 2]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $rules->change(sirSuperAdmin(), ['password_min' => 9]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $rules->change(sirSuperAdmin(), ['password_min' => 14, 'tries' => 11]))->toThrow(InvalidArgumentException::class)
        ->and(sirStored())->toBeNull()
        ->and(sirAudit())->toBe([]);
});

// ── the console's card ────────────────────────────────────────────────────────────────

it('shows the numbers with their unit and what they do, and saves what was typed', function (): void {
    $admin = sirSuperAdmin();
    $page = Livewire::actingAs($admin)->test(LoginSecuritySettings::class)
        ->assertSet('passwordMin', 10)->assertSet('tries', 5)
        ->assertSeeInOrder(['Mật khẩu & phiên đăng nhập', 'Độ dài mật khẩu tối thiểu', 'ký tự', 'Từ 10 đến 64.', 'Khóa tài khoản sau', 'lần sai', 'Từ 3 đến 10.', 'Tài khoản không bị khóa', 'Tự đăng xuất khi không dùng', 'phút', 'Từ 15 đến 120.', '«Phiên làm việc sắp hết»'])
        ->assertSeeHtml('aria-describedby="ls-pw-min-u ls-pw-min-h"')->assertSeeHtml('aria-describedby="ls-tries-u ls-tries-h"')
        ->assertSet('idleMinutes', 120)->assertSeeHtml('min="15" max="120"')->assertSeeHtml('aria-describedby="ls-idle-u ls-idle-h"');

    // a browser sends a number field as a number or as text
    $page->set('passwordMin', '14')->set('tries', 3)->set('idleMinutes', '30')->assertViewHas('changes', 3)
        ->call('save')->assertHasNoErrors()->assertReturned(true)
        ->assertSet('passwordMin', 14)->assertSet('tries', 3)->assertSet('idleMinutes', 30)->assertViewHas('changes', 0);

    expect(sirStored())->toEqual(['password_min' => 14, 'tries' => 3, 'idle_minutes' => 30])
        ->and(sirAudit())->toEqual([[$admin->id, ['password_min' => ['from' => 10, 'to' => 14], 'tries' => ['from' => 5, 'to' => 3], 'idle_minutes' => ['from' => 120, 'to' => 30]]]])
        // the card's other settings are not written with them
        ->and(app(PlatformSettings::class)->get('security'))->toBeNull();
});

it('says in the log what each changed number was and is, with its unit', function (): void {
    app(SignInRules::class)->change(sirSuperAdmin(), ['password_min' => 14, 'tries' => 5, 'idle_minutes' => 30]);
    $row = AuditLog::query()->where('action', 'platform.security.sign_in_rules')->sole();
    $details = fn (): array => (new AuditEntryView([], 'Nền tảng'))->details($row);

    // the number of tries stayed as it was and is not named
    expect($details())->toBe([
        ['label' => 'Độ dài mật khẩu tối thiểu', 'value' => 'từ 10 thành 14 ký tự'],
        ['label' => 'Tự đăng xuất khi không dùng', 'value' => 'từ 120 thành 30 phút'],
    ]);
    app()->setLocale('en');
    expect(array_column($details(), 'value'))->toBe(['from 10 to 14 characters', 'from 120 to 30 minutes']);
    app()->setLocale('vi');

    // another action that uses these words, or a row written otherwise, shows none of it
    $row->action = 'auth.login';
    expect($details())->toBe([]);
    $row->action = 'platform.security.sign_in_rules';
    $row->meta = ['password_min' => 14, 'tries' => ['from' => '5', 'to' => null], 'idle_minutes' => []];
    expect($details())->toBe([]);
});

it('writes and records nothing when no number changed', function (): void {
    $page = Livewire::actingAs(sirSuperAdmin())->test(LoginSecuritySettings::class)
        ->set('passwordMin', '10')->set('tries', '5')->assertViewHas('changes', 0)->call('save')->assertReturned(false);
    expect(sirStored())->toBeNull();

    // the numbers in force, asked for again behind the page's back
    expect(app(SignInRules::class)->change(auth()->user(), ['password_min' => 10, 'tries' => 5]))->toBeFalse()
        ->and(sirStored())->toBeNull()
        ->and(sirAudit())->toBe([]);

    $page->set('turnstileLogin', false)->call('save')->assertReturned(true);
    expect(sirStored())->toBeNull()->and(sirAudit())->toBe([]);
});

it('refuses what is no whole number in range with one plain sentence, saves nothing and keeps the input', function (mixed $typed): void {
    $page = Livewire::actingAs(sirSuperAdmin())->test(LoginSecuritySettings::class)
        ->set('tries', 4)->set('passwordMin', $typed)
        ->assertHasErrors('passwordMin')
        // the save bar knows the fields are checked as they are left, so it says so before a save
        ->assertSeeHtml('aria-disabled="true"')
        ->set('turnstileLogin', false)
        ->call('save')
        ->assertHasErrors('passwordMin')->assertHasNoErrors('tries')
        ->assertSet('passwordMin', $typed)->assertSet('tries', 4)->assertSet('turnstileLogin', false)
        ->assertSee('Nhập một số nguyên từ 10 đến 64.')
        ->assertSeeHtml('aria-invalid="true" aria-describedby="ls-pw-min-u ls-pw-min-e ls-pw-min-h"')->assertSeeHtml('id="ls-pw-min-e"');
    expect($page->errors()->get('passwordMin'))->toBe(['Nhập một số nguyên từ 10 đến 64.'])
        ->and(sirStored())->toBeNull()
        ->and(app(PlatformSettings::class)->get('security'))->toBeNull()
        ->and(sirAudit())->toBe([]);

    // the right number clears the sentence, and everything typed is saved together
    $page->set('passwordMin', 12)->assertHasNoErrors()->call('save')->assertReturned(true);
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 12, 'tries' => 4, 'idle_minutes' => 120]);
})->with([
    'nine' => [9], 'sixty-five' => [65], 'empty' => [''], 'null' => [null], 'words' => ['mười'], 'a decimal' => [12.5],
    'a decimal as text' => ['12.5'], 'a list' => [[12]], 'a nested list' => [[['min' => 12]]], 'an empty list' => [[]], 'a huge number' => ['99999999999999999999'],
]);

it('refuses a number of tries out of its range', function (int $typed): void {
    Livewire::actingAs(sirSuperAdmin())->test(LoginSecuritySettings::class)
        ->set('tries', $typed)->call('save')->assertHasErrors('tries')->assertSee('Nhập một số nguyên từ 3 đến 10.');
    expect(sirStored())->toBeNull();
})->with([2, 11, 0, -3]);

it('refuses minutes out of their range, or no number, and keeps the input', function (mixed $typed): void {
    Livewire::actingAs(sirSuperAdmin())->test(LoginSecuritySettings::class)
        ->set('idleMinutes', $typed)->assertHasErrors('idleMinutes')->call('save')->assertHasErrors('idleMinutes')
        ->assertSet('idleMinutes', $typed)->assertSee('Nhập một số nguyên từ 15 đến 120.');
    expect(sirStored())->toBeNull();
})->with([14, 121, 0, '', null, 'x', 15.5, [[15]]]);

it('names what to enter in every language', function (string $locale): void {
    app()->setLocale($locale);
    foreach (['title', 'password_min', 'password_unit', 'password_hint', 'tries', 'tries_unit', 'tries_hint', 'idle', 'idle_unit', 'idle_hint', 'error'] as $key) {
        expect(trans()->hasForLocale('admin.sign_in_rules.'.$key, $locale))->toBeTrue();
    }
    $page = Livewire::actingAs(sirSuperAdmin())->test(LoginSecuritySettings::class)->set('tries', 99);
    expect($page->errors()->get('tries'))->toBe([__('admin.sign_in_rules.error', ['min' => 3, 'max' => 10])])
        ->and($page->errors()->first('tries'))->toContain('3', '10');
})->with(['vi', 'en', 'ja', 'zh']);

it('writes only the number this tab changed over what another tab saved meanwhile', function (): void {
    $admin = sirSuperAdmin();
    $one = Livewire::actingAs($admin)->test(LoginSecuritySettings::class);
    $two = Livewire::actingAs($admin)->test(LoginSecuritySettings::class);

    $one->set('passwordMin', 14)->call('save')->assertHasNoErrors();
    $two->set('tries', 3)->call('save')->assertHasNoErrors()
        // the page now shows what is in force
        ->assertSet('passwordMin', 14);

    expect(sirStored())->toEqual(['password_min' => 14, 'tries' => 3])
        ->and(sirAudit())->toEqual([
            [$admin->id, ['password_min' => ['from' => 10, 'to' => 14]]],
            [$admin->id, ['tries' => ['from' => 5, 'to' => 3]]],
        ]);
});

it('leaves the minutes another tab chose when this one saves a different number', function (): void {
    $admin = sirSuperAdmin();
    $one = Livewire::actingAs($admin)->test(LoginSecuritySettings::class);
    $two = Livewire::actingAs($admin)->test(LoginSecuritySettings::class);

    $one->set('idleMinutes', 30)->call('save')->assertHasNoErrors();
    $two->set('tries', 3)->call('save')->assertHasNoErrors()->assertSet('idleMinutes', 30);

    expect(sirStored())->toEqual(['idle_minutes' => 30, 'tries' => 3]);
});

it('puts the saved numbers back when the changes are dropped', function (): void {
    sirStore(['password_min' => 14, 'tries' => 3]);
    Livewire::actingAs(sirSuperAdmin())->test(LoginSecuritySettings::class)
        ->set('passwordMin', 'x')->set('tries', 9)->set('idleMinutes', 20)->call('resetChanges')
        ->assertHasNoErrors()->assertSet('idleMinutes', 120)->assertSet('passwordMin', 14)->assertSet('tries', 3)->assertViewHas('changes', 0);
});

it('refuses the card to anyone but a super admin, on every call', function (): void {
    $admin = sirSuperAdmin();
    $calls = [
        fn ($page) => $page->set('passwordMin', 14),
        fn ($page) => $page->set('tries', 3),
        fn ($page) => $page->set('idleMinutes', 30),
        fn ($page) => $page->call('save'),
        fn ($page) => $page->call('resetChanges'),
    ];
    foreach ($calls as $call) {
        $page = Livewire::actingAs($admin)->test(LoginSecuritySettings::class)->set('tries', 4);
        Livewire::actingAs(User::factory()->create());
        app(PlatformAccess::class)->forgetMemo();
        $call($page)->assertForbidden();
        app(PlatformAccess::class)->forgetMemo();
    }
    expect(sirStored())->toBeNull()->and(sirAudit())->toBe([]);
});

// ── the pages that set a password ─────────────────────────────────────────────────────

it('asks the stored length of a new password on the account page, and says it there', function (): void {
    sirStore(['password_min' => 14]);
    $user = User::factory()->create(['password' => Hash::make('ngan-10-ky')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    RateLimiter::clear('account-reauth:'.$user->id);

    $page = Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')
        ->assertSee('Ít nhất 14 ký tự.')->assertSeeHtml('if (p.length < 14) return 1;')->assertDontSee('10 ký tự')
        // the old password is shorter than the new rule and still proves who asks
        ->set('current_password', 'ngan-10-ky')
        ->set('password', SIR_13)->set('password_confirmation', SIR_13)->call('changePassword');
    expect($page->errors()->get('password'))->toBe(['Mật khẩu mới cần ít nhất 14 ký tự — còn thiếu 1 ký tự.']);

    $page->set('password', SIR_14)->set('password_confirmation', SIR_14)->call('changePassword')->assertHasNoErrors();
    expect(Hash::check(SIR_14, (string) $user->fresh()?->password))->toBeTrue();
});

it('decides on the account page by the stored length while an older copy is still shown', function (): void {
    sirStore(['password_min' => 14]);
    Cache::put('security:password-min', 10, 60);
    $user = User::factory()->create(['password' => Hash::make('ngan-10-ky')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    RateLimiter::clear('account-reauth:'.$user->id);

    $page = Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')->assertSee('Ít nhất 10 ký tự.')
        ->set('current_password', 'ngan-10-ky')
        ->set('password', SIR_13)->set('password_confirmation', SIR_13)->call('changePassword');
    expect($page->errors()->get('password'))->toBe(['Mật khẩu mới cần ít nhất 14 ký tự — còn thiếu 1 ký tự.'])
        ->and(Hash::check('ngan-10-ky', (string) $user->fresh()?->password))->toBeTrue();
});

it('names the length, not a leak, when the length is raised while a password is being changed', function (): void {
    $user = User::factory()->create(['password' => Hash::make('ngan-10-ky')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    RateLimiter::clear('account-reauth:'.$user->id);
    PasswordRule::defaults(function (): PasswordRule {
        sirStore(['password_min' => 14]); // saved by someone else between the page's two looks

        return PasswordRule::min(app(SignInRules::class)->passwordMin())->uncompromised();
    });

    $page = Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')
        ->set('current_password', 'ngan-10-ky')
        ->set('password', SIR_13)->set('password_confirmation', SIR_13)->call('changePassword');
    expect($page->errors()->get('password'))->toBe(['Mật khẩu mới cần ít nhất 14 ký tự — còn thiếu 1 ký tự.'])
        ->and(Hash::check('ngan-10-ky', (string) $user->fresh()?->password))->toBeTrue();
});

it('gives no example that is itself too short on the account page', function (int $min, bool $example): void {
    sirStore(['password_min' => $min]);
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    $html = Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')->assertSee("Ít nhất {$min} ký tự.")->html();
    expect(str_contains($html, 'mua-ca-phe-luc-7-gio'))->toBe($example)
        ->and(str_contains($html, 'ghép 3–4 từ'))->toBe($example);
})->with([[20, true], [21, false]]);

it('advises a few words on the reset page only while a few words are long enough', function (int $min, bool $words): void {
    sirStore(['password_min' => $min]);
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', []));
    app(TeamContext::class)->forget();
    $link = ['token' => Password::createToken($user), 'email' => $user->email];

    $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::withQueryParams($link)->test(ResetPassword::class)->assertSee(sirHint($min))->html());
    expect(str_contains($html, 'ghép 3–4 từ'))->toBe($words);
})->with([[20, true], [21, false]]);

it('asks the stored length on the reset page, and says it there', function (): void {
    sirStore(['password_min' => 14]);
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', []));
    app(TeamContext::class)->forget();
    $link = ['token' => Password::createToken($user), 'email' => $user->email];

    app(Tenancy::class)->enter(1, function () use ($link): void {
        $page = Livewire::withQueryParams($link)->test(ResetPassword::class)->assertSee(sirHint(14))
            ->set('password', SIR_13)->set('password_confirmation', SIR_13)->call('resetPassword')->assertHasErrors('password');
        expect($page->errors()->first('password'))->toContain('14');
        $page->set('password', SIR_14)->set('password_confirmation', SIR_14)->call('resetPassword')->assertHasNoErrors();
    });
    expect(Hash::check(SIR_14, (string) $user->fresh()?->password))->toBeTrue();
});

it('asks the stored length of a member invited to a website, and names it in the refusal', function (): void {
    sirStore(['password_min' => 14]);
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles restart identity cascade');
    $owner = User::factory()->create();
    $token = app(Tenancy::class)->enter(1, function () use ($owner): string {
        foreach (['owner', 'viewer'] as $name) {
            $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
            $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
            $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
            $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        }
        $owner->assignRole('owner');

        return app(InviteMember::class)->handle($owner->fresh(), 'sir-moi@example.test', [Role::findByName('viewer', PermissionRegistry::GUARD)])->token;
    });

    app(Tenancy::class)->enter(1, function () use ($token): void {
        $page = Livewire::test(AcceptInvitation::class, ['token' => $token])
            ->set('name', 'Nguyễn Văn An')->set('password', SIR_13)->set('password_confirmation', SIR_13)
            ->call('createAccount')->assertHasErrors('password');
        expect($page->errors()->first('password'))->toContain('14')
            ->and(User::query()->where('email', 'sir-moi@example.test')->exists())->toBeFalse();
        $page->set('password', SIR_14)->set('password_confirmation', SIR_14)->call('createAccount')->assertHasNoErrors();
    });
    expect(User::query()->where('email', 'sir-moi@example.test')->exists())->toBeTrue();
});

it('asks the stored length of a person invited to the platform, and names it in the refusal', function (): void {
    sirStore(['password_min' => 14]);
    DB::connection('pgsql_admin')->statement('truncate platform_invitations restart identity cascade');
    $issued = app(InvitePlatformStaff::class)->handle(sirSuperAdmin(), 'sir-nhung@example.test', 'support', 'Võ Nhung');
    $this->get(PlatformStaffInvitationMail::url($issued->token))->assertOk();

    $page = Livewire::test(Accept::class, ['token' => $issued->token])
        ->set('name', 'Võ Nhung')->set('password', SIR_13)->set('password_confirmation', SIR_13)
        ->call('createAccount')->assertHasErrors('password');
    expect($page->errors()->first('password'))->toContain('14')
        ->and(User::query()->where('email', 'sir-nhung@example.test')->exists())->toBeFalse();
    $page->set('password', SIR_14)->set('password_confirmation', SIR_14)->call('createAccount')->assertHasNoErrors();
    expect(User::query()->where('email', 'sir-nhung@example.test')->exists())->toBeTrue();
});
