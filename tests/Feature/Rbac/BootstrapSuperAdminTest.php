<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * P0.3 — genesis: the first Bảo Sơn operator is created as a platform super_admin
 * via a console command, with the password typed at a secret prompt (never an arg).
 */

beforeEach(function (): void {
    truncateRbac();
    fakePwnedVerifier();
});

/**
 * What the log keeps of a role given to $user from the server: its website, its actor, its details.
 *
 * @return list<array{int|null, int|null, array<string, mixed>}>
 */
function operatorAudit(User $user): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')
        ->where('action', 'platform.staff.role_changed')->where('auditable_id', $user->id)->where('meta->email', $user->email)
        ->orderBy('id')->get()
        ->map(function (object $row): array {
            $meta = json_decode($row->meta, true);
            ksort($meta);

            return [$row->site_id, $row->actor_id, $meta];
        })->all();
}

it('creates the first operator as a platform super_admin', function (): void {
    $this->artisan('rbac:bootstrap-super-admin', ['--email' => 'ops@bsweb.vn', '--name' => 'Ops'])
        ->expectsQuestion('Password', 'change-me-strong')
        ->expectsQuestion('Confirm password', 'change-me-strong')
        ->assertSuccessful();

    $user = User::query()->firstWhere('email', 'ops@bsweb.vn');

    expect($user)->not->toBeNull()
        ->and(app(PlatformAccess::class)->isSuperAdmin($user->fresh()))->toBeTrue()
        ->and(operatorAudit($user))->toBe([[null, null, ['email' => 'ops@bsweb.vn', 'from' => null, 'role' => 'super_admin', 'via' => 'console']]]);
});

it('rejects a password mismatch', function (): void {
    $this->artisan('rbac:bootstrap-super-admin', ['--email' => 'ops2@bsweb.vn', '--name' => 'Ops'])
        ->expectsQuestion('Password', 'one-password')
        ->expectsQuestion('Confirm password', 'different')
        ->assertFailed();

    expect(User::query()->where('email', 'ops2@bsweb.vn')->exists())->toBeFalse();
});

it('refuses a password the forms would refuse, and says why', function (string $password, bool $leaked, string $why): void {
    fakePwnedVerifier($leaked);
    $this->artisan('rbac:bootstrap-super-admin', ['--email' => 'ops3@bsweb.vn', '--name' => 'Ops'])
        ->expectsQuestion('Password', $password)
        ->expectsQuestion('Confirm password', $password)
        ->expectsOutputToContain(__($why, ['attribute' => 'password', 'min' => 10]))
        ->assertFailed();

    expect(User::query()->where('email', 'ops3@bsweb.vn')->exists())->toBeFalse();
})->with([
    'too short' => ['ngan-qua9', false, 'validation.min.string'],
    'leaked elsewhere' => ['mat-khau-da-lo-ra', true, 'validation.password.uncompromised'],
]);

it('refuses an account of a website or of a customer', function (string $kind): void {
    seedTenancy();
    $user = User::factory()->create();
    $kind === 'website'
        ? app(Tenancy::class)->enter(1, fn () => grantRole($user, 'viewer', []))
        : DB::connection('pgsql_admin')->table('tenant_users')->insert(['tenant_id' => 1, 'user_id' => $user->id]);

    $this->artisan('rbac:bootstrap-super-admin', ['--email' => $user->email, '--name' => 'Ops'])
        ->expectsOutputToContain('Use another email for the operator.')
        ->assertFailed();

    expect(app(PlatformStaffRoster::class)->roleOf($user))->toBeNull()
        ->and(operatorAudit($user))->toBe([]);
})->with(['website', 'customer']);

it('leaves someone who is a super_admin already as they are, on a website or not', function (): void {
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    $user = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($user, 'super_admin');
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'viewer', []));

    $this->artisan('rbac:bootstrap-super-admin', ['--email' => $user->email, '--name' => 'Ops'])->assertSuccessful();

    expect(DB::table('model_has_roles')->where('model_id', $user->id)->orderBy('site_id')->pluck('site_id')->all())->toBe([0, 1])
        ->and(operatorAudit($user))->toBe([]);
});

it('moves someone on the staff to super_admin, their one platform role', function (): void {
    $this->artisan('rbac:sync')->assertSuccessful();
    $user = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($user, 'support');

    $this->artisan('rbac:bootstrap-super-admin', ['--email' => $user->email, '--name' => 'Ops'])->assertSuccessful();

    expect(app(PlatformStaffRoster::class)->roleOf($user))->toBe('super_admin')
        ->and(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(1)
        ->and(operatorAudit($user))->toBe([[null, null, ['email' => $user->email, 'from' => 'support', 'role' => 'super_admin', 'via' => 'console']]]);
});

it('announces someone who joins the staff, and nobody who was on it already', function (?string $role, int $joined): void {
    $this->artisan('rbac:sync')->assertSuccessful();
    $user = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($user, $role);
    Event::fake([PlatformStaffJoined::class]);

    $this->artisan('rbac:bootstrap-super-admin', ['--email' => $user->email, '--name' => 'Ops'])->assertSuccessful();

    Event::assertDispatchedTimes(PlatformStaffJoined::class, $joined);
})->with(['new to it' => [null, 1], 'on it with another role' => ['support', 0], 'a super_admin' => ['super_admin', 0]]);
