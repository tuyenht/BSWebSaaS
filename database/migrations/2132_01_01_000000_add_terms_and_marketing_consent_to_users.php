<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What an account agreed to when it was made through the public sign-up (issue #1312, the customer
 * sign-up boards). users is a platform-wide table (D6): one account, one record of consent.
 *
 *  - users.terms_version varchar(32): which version of the terms of use and privacy policy the
 *    person accepted (the version the sign-up page showed, e.g. `2026-12-13`);
 *  - users.terms_accepted_at timestamptz: when they accepted it;
 *  - users.marketing_opt_in_at timestamptz: when they asked for news and offers by email; NULL when
 *    they did not (or withdrew).
 *
 * users_terms_accepted_check: the version and the time come together (both or neither) and a version
 * is never blank. Added NOT VALID here, in the step that adds the columns: they are new, so every
 * row is NULL and nothing can fail, but a plain ADD CONSTRAINT would scan users under the ACCESS
 * EXCLUSIVE lock every sign-in waits behind. 2132_01_01_000100 validates it, under a lock that lets
 * reads and writes through.
 *
 * Accounts made by staff or by invitation keep NULL: they accepted nothing through this page. No
 * index: nothing filters or sorts on these yet; they are read with the account's own row.
 *
 * Expand-only: nullable columns with no default are a catalog change, no row is rewritten and nothing
 * is backfilled. Grants: the app role's rights are on whole tables (0000_01_01_000100), and a column
 * added to a table carries them. The User model keeps the three out of mass assignment.
 *
 * Locks: one short transaction that gives up after 5s rather than queue sign-ins behind it. Guarded
 * (IF [NOT] EXISTS, the constraint looked up first), so it can be run again.
 *
 * down() never drops a record of consent: while any row holds one it refuses, naming the count, and
 * drops nothing. Clear those values on purpose first, then roll back.
 */
return new class extends Migration
{
    private const string CHECK = 'users_terms_accepted_check';

    /** column => type */
    private const array COLUMNS = [
        'terms_version' => 'varchar(32)',
        'terms_accepted_at' => 'timestamptz',
        'marketing_opt_in_at' => 'timestamptz',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            foreach (self::COLUMNS as $column => $type) {
                DB::statement("ALTER TABLE users ADD COLUMN IF NOT EXISTS {$column} {$type} NULL");
            }
            if (! $this->hasConstraint()) {
                DB::statement('ALTER TABLE users ADD CONSTRAINT '.self::CHECK
                    ." CHECK ((terms_version IS NULL) = (terms_accepted_at IS NULL) AND btrim(terms_version) <> '') NOT VALID");
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            // Hold the table, so no value can be written between the count and the drop.
            DB::statement('LOCK TABLE users IN ACCESS EXCLUSIVE MODE');
            $held = [];
            foreach (array_keys(self::COLUMNS) as $column) {
                if (! $this->hasColumn($column)) {
                    continue;
                }
                $count = DB::table('users')->whereNotNull($column)->count();
                if ($count > 0) {
                    $held[] = "{$count} row(s) of users.{$column}";
                }
            }
            if ($held !== []) {
                throw new RuntimeException(
                    'Refused: '.implode(' and ', $held).' still record what a person agreed to. '
                    .'Clear those values on purpose first (set them to NULL), then roll back.'
                );
            }

            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS '.self::CHECK);
            foreach (array_keys(self::COLUMNS) as $column) {
                DB::statement("ALTER TABLE users DROP COLUMN IF EXISTS {$column}");
            }
        });
    }

    private function hasColumn(string $column): bool
    {
        return DB::selectOne(
            "select 1 as found from information_schema.columns where table_schema = current_schema() and table_name = 'users' and column_name = ?",
            [$column],
        ) !== null;
    }

    private function hasConstraint(): bool
    {
        return DB::selectOne(
            "select 1 as found from pg_constraint where conname = ? and conrelid = 'users'::regclass",
            [self::CHECK],
        ) !== null;
    }
};
