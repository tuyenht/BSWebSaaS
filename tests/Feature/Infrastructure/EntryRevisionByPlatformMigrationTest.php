<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * `entry_revisions.by_platform`: a nullable boolean without a default, so the versions saved before it say
 * nothing they do not know. Down and up run inside one transaction that is rolled back, so the table every
 * other test uses is never without the column.
 */

/** @return array{data_type: string, is_nullable: string, column_default: string|null}|null */
function byPlatformColumn(): ?array
{
    $row = DB::connection('pgsql_admin')->selectOne(
        "select data_type, is_nullable, column_default from information_schema.columns
         where table_schema = 'public' and table_name = 'entry_revisions' and column_name = 'by_platform'"
    );

    return $row === null ? null : (array) $row;
}

it('adds the column as a nullable boolean with no default the app may write, and drops it again', function (): void {
    /** @var Migration $migration */
    $migration = require database_path('migrations/2169_01_01_000000_add_by_platform_to_entry_revisions.php');
    $shape = ['data_type' => 'boolean', 'is_nullable' => 'YES', 'column_default' => null];
    expect(byPlatformColumn())->toBe($shape);

    // Migrations run on the privileged connection (ALTER TABLE needs the table's owner).
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    DB::beginTransaction();
    try {
        $migration->down();
        $migration->down();
        $dropped = byPlatformColumn();
        $migration->up();
        $migration->up();
        $added = byPlatformColumn();
        $granted = DB::selectOne("select has_column_privilege('app_user', 'entry_revisions', 'by_platform', 'INSERT') as may");
    } finally {
        DB::rollBack();
        DB::setDefaultConnection($original);
    }

    expect($dropped)->toBeNull()
        ->and($added)->toBe($shape)
        ->and($granted?->may)->toBeTrue()
        ->and(byPlatformColumn())->toBe($shape);
});
