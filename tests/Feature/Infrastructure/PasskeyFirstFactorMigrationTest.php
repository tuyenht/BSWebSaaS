<?php

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The mark of a passkey that may replace the password: never empty, false for every passkey there was
 * before it, added without rewriting the table, and written by app_user.
 */

it('is a boolean that is never empty and starts at false', function (): void {
    $column = DB::connection('pgsql_admin')->table('information_schema.columns')
        ->where('table_name', 'user_passkeys')->where('column_name', 'is_first_factor')->sole();

    expect([$column->udt_name, $column->is_nullable, $column->column_default])->toBe(['bool', 'NO', 'false']);
});

it('is dropped by down() and added again by up(), at false for the passkeys there are and without rewriting them', function (): void {
    $migration = require database_path('migrations/2155_01_01_000000_add_is_first_factor_to_user_passkeys.php');
    $user = User::factory()->create();
    $id = DB::table('user_passkeys')->insertGetId([
        'ulid' => (string) Str::ulid(), 'user_id' => $user->id, 'rp_id' => 'a.test', 'credential_id' => Str::random(22), 'credential' => '{}',
    ]);
    // app_user may write it
    expect(DB::table('user_passkeys')->where('id', $id)->update(['is_first_factor' => true]))->toBe(1);

    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    DB::beginTransaction();
    try {
        $file = fn (): string => (string) DB::selectOne("select pg_relation_filenode('user_passkeys') as f")->f;
        $before = $file();
        $migration->down();
        $dropped = Schema::hasColumn('user_passkeys', 'is_first_factor');
        $kept = DB::table('user_passkeys')->where('id', $id)->exists();
        $migration->up();
        $migration->up(); // running it twice is harmless
        $mark = DB::table('user_passkeys')->where('id', $id)->value('is_first_factor');
        $after = $file();
    } finally {
        DB::rollBack(); // the shared table itself stays as it was
        DB::setDefaultConnection($default);
    }

    expect($dropped)->toBeFalse()->and($kept)->toBeTrue()->and($mark)->toBeFalse()->and($after)->toBe($before);
});
