<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Platform\Staff\Accept;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The field for a new password on the pages outside the sign-in (board c-dat-lai-mat-khau): the reset
 * page and both invitation pages say the length in force under it, and what is wrong right after.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, invitations, invitation_roles, audit_logs, users, site_settings, platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    app()->setLocale('vi');
});

// later files of the lane must not find the platform's settings changed
afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    Cache::forget('security:password-min');
});

/** The page with its form open, on website 1 (the console's own page needs none), handed to $use. */
function npfOn(string $page, Closure $use): void
{
    if ($page === 'staff') {
        $admin = User::factory()->create();
        app(PlatformStaffRoster::class)->setRole($admin, 'super_admin');
        $token = app(InvitePlatformStaff::class)->handle($admin, 'nhung@example.test', 'support', 'Võ Nhung')->token;
        $use(Livewire::test(Accept::class, ['token' => $token]), 'createAccount');

        return;
    }
    app(Tenancy::class)->enter(1, function () use ($page, $use): void {
        $person = User::factory()->create();
        if ($page === 'reset') {
            grantRole($person, 'editor', []);
            app(TeamContext::class)->forget();
            $use(Livewire::withQueryParams(['token' => Password::createToken($person), 'email' => $person->email])->test(ResetPassword::class), 'resetPassword');

            return;
        }
        foreach (['owner', 'viewer'] as $name) {
            $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
            $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
            $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
            $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        }
        $person->assignRole('owner');
        $token = app(InviteMember::class)->handle($person->fresh(), 'moi@example.test', [Role::findByName('viewer', PermissionRegistry::GUARD)])->token;
        $use(Livewire::test(AcceptInvitation::class, ['token' => $token])->set('name', 'Nguyễn Văn An'), 'createAccount');
    });
}

/**
 * Counts how often a password is looked up among the leaked ones from here on.
 *
 * @return UncompromisedVerifier&object{count: int}
 */
function npfCountLookups(): UncompromisedVerifier
{
    $counter = new class implements UncompromisedVerifier
    {
        public int $count = 0;

        /** @param  array<string, mixed>  $data */
        public function verify($data): bool
        {
            $this->count++;

            return true;
        }
    };
    app()->instance(UncompromisedVerifier::class, $counter);

    return $counter;
}

/** The start tag of the input $id. */
function npfInput(string $html, string $id): string
{
    preg_match('/<input\b[^>]*\bid="'.$id.'"[^>]*>/s', $html, $m);

    return $m[0] ?? '';
}

it('says the length in force under the first field, and nothing is wrong yet', function (string $page, ?int $stored, string $hint): void {
    if ($stored !== null) {
        app(PlatformSettings::class)->put('security', 'sign_in_rules', ['password_min' => $stored]);
    }
    npfOn($page, function (Testable $form) use ($hint): void {
        $html = $form->html();
        expect($html)->toContain('<p class="rp-hint" id="password-hint">'.$hint.'</p>')->not->toContain('id="password-error"')
            ->and(npfInput($html, 'password'))->toContain('aria-describedby="password-hint"')->toContain('aria-invalid="false"')
            ->and(npfInput($html, 'password_confirmation'))->not->toBe('')->not->toContain('aria-describedby')
            ->and(substr_count($html, 'class="rp-hint" id="password'))->toBe(1);
    });
})->with(['reset', 'member', 'staff'])->with([
    'as shipped' => [null, 'Ít nhất 10 ký tự. Dễ nhớ mà khó đoán: ghép 3–4 từ.'],
    'fourteen' => [14, 'Ít nhất 14 ký tự. Dễ nhớ mà khó đoán: ghép 3–4 từ.'],
    'longer than four words' => [21, 'Ít nhất 21 ký tự. Có thể dùng một câu dễ nhớ.'],
]);

it('says what is wrong right under the length, which stays, and puts the cursor there', function (string $page): void {
    npfOn($page, function (Testable $form, string $send): void {
        $form->set('password', 'ngan')->set('password_confirmation', 'ngan')->call($send)
            ->assertHasErrors('password')->assertDispatched('auth-focus', field: 'password');
        $html = $form->html();
        expect($html)->toMatch('#id="password-hint">Ít nhất 10 ký tự\.[^<]*</p>(?:\s|<!--.*?-->)*<p class="rp-ferr" role="alert" id="password-error">.*?<span>Mật khẩu cần tối thiểu 10 ký tự\.</span></p>#su')
            ->and(npfInput($html, 'password'))->toContain('aria-describedby="password-hint password-error"')->toContain('aria-invalid="true"')
            ->and($html)->not->toContain('#ef4444');
    });
})->with(['reset', 'member', 'staff']);

it('names a missing name under its own field on both invitation pages, the cursor there first', function (string $page): void {
    npfOn($page, function (Testable $form, string $send): void {
        $form->set('name', '')->set('password', 'ngan')->set('password_confirmation', 'ngan')->call($send)
            ->assertHasErrors(['name', 'password'])->assertDispatched('auth-focus', field: 'name');
        expect($form->html())->toContain('id="name-error"')
            ->and(npfInput($form->html(), 'name'))->toContain('aria-describedby="name-error"')->toContain('aria-invalid="true"');
    });
})->with(['member', 'staff']);

it('refuses two different passwords and a leaked one on both invitation pages, and never writes a typed one into the page', function (string $page): void {
    npfOn($page, function (Testable $form, string $send): void {
        $form->set('name', 'Võ Nhung')->set('password', 'mot-cau-rat-dai-1')->set('password_confirmation', 'mot-cau-rat-dai-2')->call($send)
            ->assertHasErrors(['password' => 'confirmed']);
        expect($form->html())->not->toContain('mot-cau-rat-dai');

        fakePwnedVerifier(compromised: true);
        $form->set('password_confirmation', 'mot-cau-rat-dai-1')->call($send)->assertHasErrors('password')->assertNoRedirect();
        expect($form->html())->not->toContain('mot-cau-rat-dai')
            ->and(User::query()->whereIn('email', ['moi@example.test', 'nhung@example.test'])->exists())->toBeFalse();
    });
})->with(['member', 'staff']);

it('takes ten sends a minute from one place, then says only how long to wait and looks at no password', function (string $page, string $field): void {
    npfOn($page, function (Testable $form, string $send) use ($page, $field): void {
        if ($page !== 'reset') {
            $form->set('name', 'Võ Nhung');
        }
        $form->set('password', 'ngan')->set('password_confirmation', 'ngan');
        for ($i = 0; $i < 10; $i++) {
            $form->call($send)->assertHasErrors('password');
        }
        $asked = npfCountLookups();
        $form->set('password', 'mot-cau-rat-dai-1')->set('password_confirmation', 'mot-cau-rat-dai-1')->call($send)
            ->assertHasErrors($field)->assertHasNoErrors('password')->assertNoRedirect();
        expect($form->html())->toMatch('/Quá nhiều lần thử[^<]*\d+ giây/u')->and($asked->count)->toBe(0);

        $this->travel(61)->seconds();
        $form->call($send)->assertHasNoErrors();
        expect($asked->count)->toBe(1);
    });
})->with([['reset', 'email'], ['member', 'invitation'], ['staff', 'invitation']]);

it('counts a send before it looks the link up, and apart from the reset page\'s sends', function (string $page, string $table): void {
    npfOn($page, function (Testable $form, string $send) use ($table): void {
        for ($i = 0; $i < 10; $i++) {
            ForgotPassword::tooFast('admin-reset-ip-minute:');
        }
        expect(ForgotPassword::tooFast('admin-reset-ip-minute:'))->toBeTrue()
            ->and(DB::table($table)->update(['expires_at' => now()->subMinute()]))->toBe(1);

        $said = function () use ($form, $send): string {
            $form->call($send)->assertHasErrors('invitation');

            return (string) $form->errors()->first('invitation');
        };
        $closed = $said();   // the first send is taken, however many the reset page had
        expect($closed)->not->toMatch('/\d+ giây/u');
        for ($i = 0; $i < 9; $i++) {
            expect($said())->toBe($closed);
        }
        expect($said())->toMatch('/Quá nhiều lần thử.*\d+ giây/u');
    });
})->with([['member', 'invitations'], ['staff', 'platform_invitations']]);

it('says a link that no longer holds before it looks at a password, on both invitation pages', function (string $page, string $table): void {
    npfOn($page, function (Testable $form, string $send) use ($table): void {
        // on the page's own connection: the website's invitation is not committed yet
        expect(DB::table($table)->update(['expires_at' => now()->subMinute()]))->toBe(1);
        $asked = npfCountLookups();
        $form->set('name', 'Võ Nhung')->set('password', 'mot-cau-rat-dai-1')->set('password_confirmation', 'mot-cau-rat-dai-1')->call($send)
            ->assertHasErrors('invitation')->assertHasNoErrors('password')->assertSet('password', '');
        expect($asked->count)->toBe(0);
    });
})->with([['member', 'invitations'], ['staff', 'platform_invitations']]);

it('names the invited address to a password manager, out of sight', function (string $page, string $email): void {
    npfOn($page, fn (Testable $form) => expect($form->html())
        ->toContain('<input id="username" type="email" autocomplete="username" value="'.$email.'" readonly hidden>'));
})->with([['member', 'moi@example.test'], ['staff', 'nhung@example.test']]);

it('keeps the invitation in the address out of the browser\'s hands on both pages', function (string $page): void {
    npfOn($page, fn (Testable $form) => expect(fn () => $form->set('token', 'x'))->toThrow(CannotUpdateLockedPropertyException::class));
})->with(['member', 'staff']);

it('counts ten sends from one place whoever asks at the same moment, and frees a full count whose minute is gone', function (): void {
    $key = ForgotPassword::fastKey('npf-limit:');
    $passed = 0;
    for ($i = 0; $i < 12; $i++) {
        $passed += ForgotPassword::tooFast('npf-limit:') ? 0 : 1;
    }
    expect($passed)->toBe(10)->and(RateLimiter::availableIn($key))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

    Cache::forget($key.':timer');   // a count left behind without its minute
    expect(ForgotPassword::fastWait('npf-limit:'))->toBe(1)   // never "0 seconds"
        ->and(ForgotPassword::tooFast('npf-limit:'))->toBeFalse();

    // another send reached ten between this one's question and its count
    RateLimiter::shouldReceive('tooManyAttempts')->once()->andReturnFalse();
    RateLimiter::shouldReceive('hit')->once()->andReturn(11);
    expect(ForgotPassword::tooFast('npf-limit:'))->toBeTrue();
});
