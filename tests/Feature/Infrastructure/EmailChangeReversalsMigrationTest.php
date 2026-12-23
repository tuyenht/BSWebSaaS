<?php

use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The table of requests to undo a sign-in email change: platform-wide, addresses compared without
 * regard to case, hashes and never a token or a secret, and app_user may change nothing of a row but
 * when it was used. The same migration adds when a member's authenticator app was put in place.
 */

/** @return array<string, mixed> a valid row for $userId */
function ecrRow(int $userId, array $changes = []): array
{
    return [
        'user_id' => $userId, 'old_email' => 'Cu@Example.test', 'new_email' => 'moi@example.test',
        'token_hash' => hash('sha256', random_bytes(16)), 'changed_at' => now(), 'expires_at' => now()->addHours(72), ...$changes,
    ];
}

function ecrState(Closure $statement): string
{
    try {
        DB::transaction($statement);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return 'ok';
}

it('has the columns and indexes the lookups need', function (): void {
    $types = DB::connection('pgsql_admin')->table('information_schema.columns')->where('table_name', 'email_change_reversals')
        ->orderBy('ordinal_position')->pluck('udt_name', 'column_name')->all();
    $indexes = DB::connection('pgsql_admin')->table('pg_indexes')->where('tablename', 'email_change_reversals')->pluck('indexdef', 'indexname')->all();

    expect($types)->toBe([
        'id' => 'int8', 'user_id' => 'int8', 'old_email' => 'citext', 'new_email' => 'citext', 'token_hash' => 'varchar',
        'authenticator_hash' => 'varchar', 'changed_at' => 'timestamptz', 'expires_at' => 'timestamptz', 'used_at' => 'timestamptz',
    ])
        ->and($indexes)->toHaveCount(4)
        ->and($indexes['email_change_reversals_token_hash_unique'])->toContain('UNIQUE')->toContain('(token_hash)')
        ->and($indexes['email_change_reversals_user_id_index'])->toContain('(user_id)')
        ->and($indexes['email_change_reversals_expires_at_index'])->toContain('(expires_at)');
});

it('lets app_user add, read and delete a row, and change only when it was used', function (): void {
    $user = User::factory()->create();
    $id = DB::table('email_change_reversals')->insertGetId(ecrRow($user->id));
    $row = fn () => DB::table('email_change_reversals')->where('id', $id);

    expect(ecrState(fn () => $row()->update(['used_at' => now()])))->toBe('ok');
    foreach (['user_id' => $user->id, 'old_email' => 'x@example.test', 'new_email' => 'x@example.test', 'token_hash' => str_repeat('a', 64), 'authenticator_hash' => str_repeat('a', 64), 'changed_at' => now(), 'expires_at' => now()->addYear()] as $column => $value) {
        expect(ecrState(fn () => $row()->update([$column => $value])))->toBe('42501', $column);
    }
    expect(ecrState(fn () => DB::statement('truncate email_change_reversals')))->toBe('42501')
        ->and($row()->where('old_email', 'cu@example.TEST')->exists())->toBeTrue()
        ->and($row()->delete())->toBe(1);
});

it('refuses anything but a sha-256 as the hash, the same hash twice, and a request that ends before it begins', function (): void {
    $user = User::factory()->create();
    $row = ecrRow($user->id);
    DB::table('email_change_reversals')->insert($row);

    expect(ecrState(fn () => DB::table('email_change_reversals')->insert(ecrRow($user->id, ['token_hash' => 'a-plain-token']))))->toBe('23514')
        ->and(ecrState(fn () => DB::table('email_change_reversals')->insert(ecrRow($user->id, ['authenticator_hash' => 'a-plain-secret']))))->toBe('23514')
        ->and(ecrState(fn () => DB::table('email_change_reversals')->insert(ecrRow($user->id, ['authenticator_hash' => str_repeat('a', 64)]))))->toBe('ok')
        ->and(ecrState(fn () => DB::table('email_change_reversals')->insert(ecrRow($user->id, ['token_hash' => $row['token_hash']]))))->toBe('23505')
        ->and(ecrState(fn () => DB::table('email_change_reversals')->insert(ecrRow($user->id, ['expires_at' => now()->subDay()]))))->toBe('23514');
});

it('goes with its account', function (): void {
    $user = User::factory()->create();
    DB::table('email_change_reversals')->insert(ecrRow($user->id));
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->delete();

    expect(DB::table('email_change_reversals')->where('user_id', $user->id)->count())->toBe(0);
});

it('is dropped by down() and made again by up()', function (): void {
    $migration = require database_path('migrations/2152_01_01_000000_create_email_change_reversals_table.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    DB::beginTransaction();
    try {
        $migration->down();
        $dropped = [Schema::hasTable('email_change_reversals'), Schema::hasColumn('users', 'two_factor_secret_set_at')];
        $migration->up();
        $made = [Schema::hasTable('email_change_reversals'), Schema::hasColumn('users', 'two_factor_secret_set_at')];
    } finally {
        DB::rollBack(); // the shared table itself stays as it was
        DB::setDefaultConnection($default);
    }

    expect($dropped)->toBe([false, false])->and($made)->toBe([true, true]);
});

it('adds the time a member\'s authenticator app was put in place, empty and written by app_user', function (): void {
    $column = DB::connection('pgsql_admin')->table('information_schema.columns')
        ->where('table_name', 'users')->where('column_name', 'two_factor_secret_set_at')->sole();
    $user = User::factory()->create();

    expect([$column->udt_name, $column->is_nullable, $column->column_default])->toBe(['timestamptz', 'YES', null])
        ->and($user->fresh()->two_factor_secret_set_at)->toBeNull()
        ->and(ecrState(fn () => DB::table('users')->where('id', $user->id)->update(['two_factor_secret_set_at' => now()])))->toBe('ok');
});
