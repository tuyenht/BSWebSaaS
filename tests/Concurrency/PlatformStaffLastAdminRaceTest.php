<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\ManagePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Two administrators remove each other at the same moment. The first removal runs on pgsql_admin
 * and stays uncommitted while the second runs on the app connection with a short lock_timeout:
 * without the shared staff lock the second would not see the first and nobody would be left.
 */
it('never lets two administrators remove each other', function (): void {
    truncateRbac();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    [$a, $b] = User::factory()->count(2)->create()->all();
    foreach ([$a, $b] as $user) {
        app(PlatformStaffRoster::class)->setRole($user, 'super_admin');
    }
    $manage = app(ManagePlatformStaff::class);

    $second = function () use ($manage, $a, $b): string {
        try {
            DB::transaction(function () use ($manage, $a, $b): void {
                DB::statement("set local lock_timeout = '300ms'");
                $manage->remove(User::query()->findOrFail($b->id), User::query()->findOrFail($a->id), 'super_admin');
            });
        } catch (QueryException $e) {
            return (string) $e->getCode();
        } catch (AuthorizationException) {
            return 'forbidden';
        }

        return 'removed';
    };

    $app = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        $during = DB::transaction(function () use ($manage, $a, $b, $app, $second): string {
            $manage->remove(User::query()->findOrFail($a->id), User::query()->findOrFail($b->id), 'super_admin');
            DB::setDefaultConnection($app);
            try {
                return $second();
            } finally {
                DB::setDefaultConnection('pgsql_admin');
            }
        });
    } finally {
        DB::setDefaultConnection($app);
    }

    expect($during)->toBe('55P03')              // waited for the first, gave up
        ->and($second())->toBe('forbidden')     // the first is committed: no longer an administrator
        ->and(app(PlatformStaffRoster::class)->roleOf($a))->toBe('super_admin')
        ->and(app(PlatformStaffRoster::class)->roleOf($b))->toBeNull();
});
