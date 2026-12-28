<?php

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * What the browser said of a passkey when it was made: empty for every passkey there was before it was asked,
 * added without rewriting the table, and written by app_user.
 */

it('is a boolean that may be empty and has no default', function (): void {
    $column = DB::connection('pgsql_admin')->table('information_schema.columns')
        ->where('table_name', 'user_passkeys')->where('column_name', 'is_discoverable')->sole();

    expect([$column->udt_name, $column->is_nullable, $column->column_default])->toBe(['bool', 'YES', null]);
});

it('is dropped by down() and added again by up(), empty for the passkeys there are and without rewriting them', function (): void {
    $migration = require database_path('migrations/2157_01_01_000000_add_is_discoverable_to_user_passkeys.php');
    $user = User::factory()->create();
    $id = DB::table('user_passkeys')->insertGetId([
        'ulid' => (string) Str::ulid(), 'user_id' => $user->id, 'rp_id' => 'a.test', 'credential_id' => Str::random(22), 'credential' => '{}',
    ]);
    // app_user may write it
    expect(DB::table('user_passkeys')->where('id', $id)->value('is_discoverable'))->toBeNull()
        ->and(DB::table('user_passkeys')->where('id', $id)->update(['is_discoverable' => true]))->toBe(1);

    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    DB::beginTransaction();
    try {
        $file = fn (): string => (string) DB::selectOne("select pg_relation_filenode('user_passkeys') as f")->f;
        $before = $file();
        $migration->down();
        $dropped = ! Schema::hasColumn('user_passkeys', 'is_discoverable');
        $kept = DB::table('user_passkeys')->where('id', $id)->exists();
        $migration->up();
        $migration->up(); // running it twice is harmless
        $said = DB::table('user_passkeys')->where('id', $id)->value('is_discoverable');
        $after = $file();
    } finally {
        DB::rollBack(); // the shared table itself stays as it was
        DB::setDefaultConnection($default);
    }

    expect($dropped)->toBeTrue()->and($kept)->toBeTrue()->and($said)->toBeNull()->and($after)->toBe($before);
});
