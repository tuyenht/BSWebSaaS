<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Support\Facades\DB;

/*
 * Account numbers restart when a test truncates the accounts, and a role row is tied to its holder by
 * number alone. The test base empties those rows before each test, so an account of the next test never
 * holds what an earlier one was given. The two tests run in this order: the first leaves the rows.
 */
it('leaves a member of the platform staff behind', function (): void {
    $this->artisan('rbac:sync')->assertSuccessful();
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    $staff = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($staff, 'super_admin');

    expect($staff->id)->toBe(1)
        ->and(app(PlatformAccess::class)->isOperator($staff))->toBeTrue();
});

it('gives a new account of the same number none of its roles', function (): void {
    DB::connection('pgsql_admin')->statement('truncate users restart identity cascade');
    $member = User::factory()->create();

    expect($member->id)->toBe(1)
        ->and(app(PlatformAccess::class)->isOperator($member))->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('model_has_permissions')->count())->toBe(0);
});
