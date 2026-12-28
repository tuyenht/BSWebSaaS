<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The account that owns a customer, tenants.owner_user_id (migration 2133_01_01_000000). Two
 * triggers hold it like a foreign key (a key would make the suite's TRUNCATE users CASCADE empty
 * every customer): it must name an account, and deleting the account clears it. The migration gives
 * a customer with no owner the owner of its first website in use only when that account is beyond
 * doubt (the one owner there who is a member of the customer, alone or among several), and never
 * changes an owner already set.
 */

function customerOwnerMigration(): Migration
{
    return require database_path('migrations/2133_01_01_000000_keep_customer_owners_on_real_accounts.php');
}

/** Runs the migration's up() on the privileged connection, as migrations run. */
function runCustomerOwnerMigration(): void
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        customerOwnerMigration()->up();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** A customer and its websites (ids given), written on the privileged connection. */
function ownerTestCustomer(int $id, array $sites, ?int $owner = null): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert([
        'id' => $id, 'ulid' => sprintf('TENANTOWN%017d', $id), 'name' => "Khách {$id}", 'settings' => '{}',
        'owner_user_id' => $owner, 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($sites as $site => $trashed) {
        $admin->table('sites')->insert([
            'id' => $site, 'ulid' => sprintf('SITEOWN%019d', $site), 'tenant_id' => $id, 'code' => sprintf('xyz%03d', $site),
            'name' => "Web {$site}", 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            'deleted_at' => $trashed ? now() : null,
        ]);
    }
}

/** Gives $user the website role $role on $site (the role made when missing). */
function ownerTestRole(User $user, int $site, string $role = 'owner'): void
{
    $admin = DB::connection('pgsql_admin');
    $roleId = $admin->table('roles')->where('site_id', $site)->where('name', $role)->value('id')
        ?? $admin->table('roles')->insertGetId([
            'site_id' => $site, 'name' => $role, 'guard_name' => PermissionRegistry::GUARD, 'level' => $role === 'owner' ? 90 : 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    $admin->table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => User::class, 'model_id' => $user->id, 'site_id' => $site]);
}

/** Makes $user a member of customer $tenant (tenant_users), as provisioning does for the owner it names. */
function ownerTestMember(User $user, int $tenant): void
{
    DB::connection('pgsql_admin')->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array<int, int|null> customer id => owner account id */
function customerOwners(): array
{
    return DB::connection('pgsql_admin')->table('tenants')->orderBy('id')->pluck('owner_user_id', 'id')
        ->map(static fn (mixed $owner): ?int => $owner === null ? null : (int) $owner)->all();
}

beforeEach(function (): void {
    seedTenancy();
    truncateRbac();
});

afterEach(function (): void {
    truncateRbac();
    DB::connection('pgsql_admin')->table('users')->where('email', 'like', 'owner-acct-%@example.test')->delete();
    // the customers and websites above carry ids written by hand, which the sequences know nothing of
    seedTenancy();
});

it('refuses an owner that is not an account, on insert and on update', function (): void {
    $admin = DB::connection('pgsql_admin');

    expect(fn () => ownerTestCustomer(2, [], 987654321))->toThrow(QueryException::class, 'there is no account 987654321')
        ->and(fn () => $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => 987654321]))
        ->toThrow(QueryException::class, 'tenants_owner_user_exists');

    try {
        $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => 987654321]);
    } catch (QueryException $e) {
        expect($e->errorInfo[0] ?? null)->toBe('23503');
    }

    $owner = User::factory()->create(['email' => 'owner-acct-1@example.test']);
    $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    expect(customerOwners()[1])->toBe($owner->id);
});

it('clears the owner of every customer whose account is deleted, and only theirs', function (): void {
    $gone = User::factory()->create(['email' => 'owner-acct-1@example.test']);
    $stays = User::factory()->create(['email' => 'owner-acct-2@example.test']);
    ownerTestCustomer(2, [], $gone->id);
    ownerTestCustomer(3, [], $stays->id);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $gone->id]);

    DB::connection('pgsql_admin')->table('users')->where('id', $gone->id)->delete();

    expect(customerOwners())->toBe([1 => null, 2 => null, 3 => $stays->id]);
});

it('gives a customer the owner of its first website in use only when that account is beyond doubt, keeps an owner already set, and a second run changes nothing', function (): void {
    $admin = DB::connection('pgsql_admin');
    // made in this order, so ids rise: $other is the lowest
    $other = User::factory()->create(['email' => 'owner-acct-0@example.test']);
    $first = User::factory()->create(['email' => 'owner-acct-1@example.test']);
    $second = User::factory()->create(['email' => 'owner-acct-2@example.test']);
    $kept = User::factory()->create(['email' => 'owner-acct-3@example.test']);
    $late = User::factory()->create(['email' => 'owner-acct-4@example.test']);

    // customer 1 (sites 1 and 2): site 1's owners are $other (the lowest id, an agency account given the
    // role later) and $first, the one member of the customer; $second owns only site 2 and is an editor
    // on site 1, so neither counts
    ownerTestRole($other, 1);
    ownerTestRole($first, 1);
    ownerTestMember($first, 1);
    ownerTestRole($second, 1, 'editor');
    ownerTestRole($second, 2);
    // customer 2: its only website has no owner
    ownerTestCustomer(2, [10 => false]);
    // customer 3: its first website is in the trash; the next one in use counts
    ownerTestCustomer(3, [11 => true, 12 => false]);
    ownerTestRole($other, 11);
    ownerTestRole($late, 12);
    ownerTestMember($late, 3);
    // customer 4: an owner already set stays, though its website has another
    ownerTestCustomer(4, [13 => false], $kept->id);
    ownerTestRole($first, 13);
    // customer 5: an owner written before the check existed, that is no account
    ownerTestCustomer(5, [14 => false]);
    $admin->transaction(function () use ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('tenants')->where('id', 5)->update(['owner_user_id' => 987654321]);
    });
    ownerTestRole($second, 14);
    ownerTestMember($second, 5);
    // customer 6: no website at all
    ownerTestCustomer(6, []);
    // customer 7: two owners on its website, neither a member: no proof which, so none
    ownerTestCustomer(7, [15 => false]);
    ownerTestRole($first, 15);
    ownerTestRole($second, 15);
    // customer 8: two owners, both members: no proof which, so none
    ownerTestCustomer(8, [16 => false]);
    ownerTestRole($first, 16);
    ownerTestRole($late, 16);
    ownerTestMember($first, 8);
    ownerTestMember($late, 8);
    // customer 9: one owner, not a member of the customer (an agency or staff account): no proof, so none
    ownerTestCustomer(9, [17 => false]);
    ownerTestRole($other, 17);
    // customer 10: one owner, a member: that one
    ownerTestCustomer(10, [18 => false]);
    ownerTestRole($first, 18);
    ownerTestMember($first, 10);

    runCustomerOwnerMigration();

    $expected = [1 => $first->id, 2 => null, 3 => $late->id, 4 => $kept->id, 5 => $second->id, 6 => null, 7 => null, 8 => null, 9 => null, 10 => $first->id];
    expect(customerOwners())->toBe($expected);

    $updatedAt = $admin->table('tenants')->orderBy('id')->pluck('updated_at')->all();
    runCustomerOwnerMigration();
    expect(customerOwners())->toBe($expected)
        ->and($admin->table('tenants')->orderBy('id')->pluck('updated_at')->all())->toBe($updatedAt);
})->skip(getenv('CI') !== 'true', 're-creates the triggers: runs on CI\'s own database only');

it('drops its triggers on the way down, and up() puts them back', function (): void {
    $triggers = static fn (): array => DB::connection('pgsql_admin')->table('pg_trigger')
        ->whereIn('tgname', ['tenants_owner_user_exists', 'users_release_customer_ownership'])->orderBy('tgname')->pluck('tgname')->all();
    expect($triggers())->toBe(['tenants_owner_user_exists', 'users_release_customer_ownership']);

    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        customerOwnerMigration()->down();
        $dropped = $triggers();
    } finally {
        DB::setDefaultConnection($original);
        runCustomerOwnerMigration();
    }

    expect($dropped)->toBe([])->and($triggers())->toBe(['tenants_owner_user_exists', 'users_release_customer_ownership']);
})->skip(getenv('CI') !== 'true', 'drops and re-creates the triggers: runs on CI\'s own database only');
