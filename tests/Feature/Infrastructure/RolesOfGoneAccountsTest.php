<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Support\Facades\DB;

/*
 * Account numbers restart when a test truncates the accounts, and a role row is tied to its holder by
 * number alone. The test base drops the rows of accounts that are gone, so a new account starts with none.
 */
it('gives a new account none of the roles an account of the same number once held', function (): void {
    $this->artisan('rbac:sync')->assertSuccessful();
    $staff = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($staff, 'super_admin');
    $stays = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($stays, 'super_admin');

    // The account goes as a truncate takes it: no model event, so its role row stays.
    $accounts = DB::connection('pgsql_admin')->table('users');
    $row = (array) $accounts->clone()->where('id', $staff->id)->first();
    $accounts->clone()->where('id', $staff->id)->delete();
    $held = fn (int $id): int => DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $id)->count();
    expect($held($staff->id))->toBeGreaterThan(0);

    self::forgetRolesOfGoneAccounts();
    $accounts->clone()->insert($row);

    expect($held($staff->id))->toBe(0)
        ->and($held($stays->id))->toBeGreaterThan(0);
    app()->forgetScopedInstances();
    expect(app(PlatformAccess::class)->isOperator(User::findOrFail($staff->id)))->toBeFalse()
        ->and(app(PlatformAccess::class)->isOperator(User::findOrFail($stays->id)))->toBeTrue();
});
