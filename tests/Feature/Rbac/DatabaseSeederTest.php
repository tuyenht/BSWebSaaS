<?php

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
 * Genesis: running the database seeder creates the Bảo Sơn operator as a platform
 * super_admin — the first account, above every tenant.
 *
 * Regression: the seeder used to mute model events, which silenced the ulid auto-fill
 * hook (HasUlidColumn) and made the operator insert fail the `users.ulid` not-null
 * constraint — so the documented genesis path could never actually run.
 */

beforeEach(function (): void {
    truncateRbac();
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    // whatever the machine that runs this has set for its own first account
    config(['admin.super_admin.password' => '']);
    fakePwnedVerifier();
});

it('seeds the platform operator with a ulid and the super_admin role', function (): void {
    $this->seed(DatabaseSeeder::class);

    $operator = User::query()->where('email', 'admin@baoson.net')->firstOrFail();

    expect($operator->ulid)->not->toBeNull()
        ->and(app(PlatformAccess::class)->isSuperAdmin($operator))->toBeTrue();
});

it('holds the password set for the operator to the rule of every new one', function (string $password, bool $leaked, bool $taken): void {
    fakePwnedVerifier($leaked);
    config(['admin.super_admin.password' => $password]);

    if (! $taken) {
        expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, 'SUPER_ADMIN_PASSWORD')
            ->and(User::query()->count())->toBe(0);

        return;
    }
    $this->seed(DatabaseSeeder::class);
    expect(Hash::check($password, User::query()->where('email', 'admin@baoson.net')->firstOrFail()->getAuthPassword()))->toBeTrue();
})->with([
    'too short' => ['ngan-qua9', false, false],
    'leaked elsewhere' => ['mat-khau-da-lo-ra', true, false],
    'a good one' => ['mat-khau-da-chon-2027', false, true],
]);

it('asks the operator for the length the platform set', function (): void {
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['password_min' => 14]);
    config(['admin.super_admin.password' => 'mat-khau-13ky']);

    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, 'SUPER_ADMIN_PASSWORD');

    config(['admin.super_admin.password' => 'mat-khau-14-ky']);
    $this->seed(DatabaseSeeder::class);
    expect(User::query()->where('email', 'admin@baoson.net')->exists())->toBeTrue();
})->after(fn () => DB::connection('pgsql_admin')->table('platform_settings')->where('key', 'sign_in_rules')->delete());

it('refuses an operator address that belongs to a website', function (): void {
    seedTenancy();
    $user = User::factory()->create(['email' => 'admin@baoson.net']);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'viewer', []));

    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, 'set another email')
        ->and(app(PlatformStaffRoster::class)->roleOf($user))->toBeNull();
});
