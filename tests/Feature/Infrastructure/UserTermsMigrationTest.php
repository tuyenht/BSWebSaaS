<?php

use App\Modules\Identity\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * What an account agreed to at sign-up (migrations 2132_01_01_000000 and _000100): the terms version
 * and when it was accepted (both or neither, never a blank version), and when the person opted in to
 * marketing mail. Nullable with no default; kept out of mass assignment; down() never drops a record
 * of consent.
 */

function userTermsMigration(): Migration
{
    return require database_path('migrations/2132_01_01_000000_add_terms_and_marketing_consent_to_users.php');
}

/** Runs $step on the privileged connection, as migrations run. */
function asUserTermsMigrator(Closure $step): mixed
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        return $step();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @return list<array{0: string, 1: string, 2: int|null, 3: string, 4: string|null}> */
function userTermsColumns(): array
{
    return array_map(
        static fn (object $c): array => [$c->column_name, $c->data_type, $c->character_maximum_length, $c->is_nullable, $c->column_default],
        DB::connection('pgsql_admin')->select(
            "select column_name, data_type, character_maximum_length, is_nullable, column_default from information_schema.columns
             where table_schema = current_schema() and table_name = 'users' and column_name in ('terms_version', 'terms_accepted_at', 'marketing_opt_in_at')
             order by column_name"
        ),
    );
}

function clearUserTerms(): void
{
    DB::connection('pgsql_admin')->table('users')->update(['terms_version' => null, 'terms_accepted_at' => null, 'marketing_opt_in_at' => null]);
}

it('adds the three columns, nullable with no default, the app may write, and a validated check', function (): void {
    expect(userTermsColumns())->toBe([
        ['marketing_opt_in_at', 'timestamp with time zone', null, 'YES', null],
        ['terms_accepted_at', 'timestamp with time zone', null, 'YES', null],
        ['terms_version', 'character varying', 32, 'YES', null],
    ]);

    $check = DB::connection('pgsql_admin')->selectOne(
        "select convalidated, pg_get_constraintdef(oid) as def from pg_constraint where conname = 'users_terms_accepted_check' and conrelid = 'users'::regclass"
    );
    expect($check?->convalidated)->toBeTrue()
        ->and($check?->def)->toBe("CHECK ((((terms_version IS NULL) = (terms_accepted_at IS NULL)) AND (btrim((terms_version)::text) <> ''::text)))");

    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['terms_version' => '2026-12-13', 'terms_accepted_at' => now(), 'marketing_opt_in_at' => now()]);
    expect($user->fresh()?->terms_version)->toBe('2026-12-13')
        ->and($user->fresh()?->marketing_opt_in_at)->not->toBeNull();
});

it('refuses a terms version without its time, a time without its version, and a blank version', function (array $values): void {
    $user = User::factory()->create();

    expect(fn () => DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update($values))
        ->toThrow(QueryException::class, 'users_terms_accepted_check');
})->with([
    'version only' => [['terms_version' => '2026-12-13']],
    'time only' => [['terms_accepted_at' => '2026-12-13 10:00:00+07']],
    'blank version' => [['terms_version' => '  ', 'terms_accepted_at' => '2026-12-13 10:00:00+07']],
]);

it('keeps the consent columns out of mass assignment', function (): void {
    $user = (new User)->fill(['name' => 'An', 'terms_version' => 'x', 'terms_accepted_at' => now(), 'marketing_opt_in_at' => now()]);

    expect($user->name)->toBe('An')
        ->and($user->getAttributes())->not->toHaveKeys(['terms_version', 'terms_accepted_at', 'marketing_opt_in_at']);
});

it('refuses to roll back while an account records its consent, and drops nothing', function (string $column): void {
    $user = User::factory()->create();
    clearUserTerms();
    $values = $column === 'marketing_opt_in_at'
        ? ['marketing_opt_in_at' => now()]
        : ['terms_version' => '2026-12-13', 'terms_accepted_at' => now()];
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update($values);

    try {
        expect(fn () => asUserTermsMigrator(fn () => userTermsMigration()->down()))
            ->toThrow(RuntimeException::class, "1 row(s) of users.{$column}")
            ->and(userTermsColumns())->toHaveCount(3);
    } finally {
        clearUserTerms();
    }
})->with(['terms_accepted_at', 'marketing_opt_in_at']);

it('drops the columns and the check when nothing is recorded, and up() puts them back', function (): void {
    clearUserTerms();
    $migration = userTermsMigration();
    $validate = require database_path('migrations/2132_01_01_000100_validate_users_terms_accepted_check.php');
    $before = userTermsColumns();

    try {
        asUserTermsMigrator(function () use ($migration): void {
            $migration->down();
            $migration->down();
        });
        $dropped = userTermsColumns();
        $check = DB::connection('pgsql_admin')->scalar("select count(*) from pg_constraint where conname = 'users_terms_accepted_check'");
    } finally {
        // Whatever failed above, the schema is left as it was found.
        asUserTermsMigrator(function () use ($migration, $validate): void {
            $migration->up();
            $migration->up();
            $validate->up();
        });
    }

    expect($dropped)->toBe([])->and((int) $check)->toBe(0)->and(userTermsColumns())->toBe($before);
})->skip(getenv('CI') !== 'true', 'drops and re-adds columns: runs on CI\'s own database only');
