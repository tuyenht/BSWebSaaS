<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The trial_claims table (migration 2131_01_01_000000): one claimed value per row, as a 32-byte HMAC,
 * with the version of its key and of its normalisation. The database itself takes only the two kinds,
 * one row per value under one key, a verified_at exactly when verified, and keeps a claim when its
 * website row is deleted (SET NULL). Platform-wide with no row-level security (listed in
 * RlsCoverageTest); app_user reads, adds and turns a claim verified, and never deletes one or
 * rewrites when it was made. up() and down() wait at most 5s for a lock (the key to sites locks
 * sites). down() refuses while a claim is stored. Beside it, trial_claim_keys: one 32-byte check value
 * per key version, which app_user reads and adds and never changes.
 */

function trialClaimsMigration(): Migration
{
    return require database_path('migrations/2131_01_01_000000_create_trial_claims.php');
}

/** Runs $step on the privileged connection, as migrations run. */
function asTrialClaimsMigrator(Closure $step): mixed
{
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        return $step();
    } finally {
        DB::setDefaultConnection($original);
    }
}

/** @param  array<string, mixed>  $overrides */
function insertTrialClaim(array $overrides = []): void
{
    $row = array_merge(['kind' => 'email', 'hmac' => str_repeat('ab', 32), 'key_version' => 1, 'norm_version' => 1, 'site_id' => 1, 'verified' => true], $overrides);
    $row['verified_at'] = array_key_exists('verified_at', $overrides) ? $overrides['verified_at'] : ($row['verified'] ? now() : null);
    DB::connection('pgsql_admin')->insert(
        "insert into trial_claims (kind, value_hmac, key_version, norm_version, site_id, verified, verified_at) values (?, decode(?, 'hex'), ?, ?, ?, ?, ?)",
        [$row['kind'], $row['hmac'], $row['key_version'], $row['norm_version'], $row['site_id'], $row['verified'], $row['verified_at']],
    );
}

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
});

it('has its columns, keys, index and grants, and no row-level security', function (): void {
    $admin = DB::connection('pgsql_admin');

    $columns = array_map(
        static fn (object $c): array => [$c->column_name, $c->data_type, $c->is_nullable],
        $admin->select("select column_name, data_type, is_nullable from information_schema.columns where table_schema = 'public' and table_name = 'trial_claims' order by ordinal_position"),
    );
    expect($columns)->toBe([
        ['id', 'bigint', 'NO'],
        ['kind', 'character varying', 'NO'],
        ['value_hmac', 'bytea', 'NO'],
        ['key_version', 'smallint', 'NO'],
        ['norm_version', 'smallint', 'NO'],
        ['site_id', 'bigint', 'YES'],
        ['verified', 'boolean', 'NO'],
        ['verified_at', 'timestamp with time zone', 'YES'],
        ['created_at', 'timestamp with time zone', 'NO'],
    ]);

    $constraints = collect($admin->select("select conname, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'trial_claims'::regclass and contype <> 'p' order by conname"))
        ->mapWithKeys(static fn (object $c): array => [$c->conname => $c->def])->all();
    expect($constraints)->toBe([
        'trial_claims_key_version_check' => 'CHECK ((key_version >= 1))',
        'trial_claims_kind_check' => "CHECK (((kind)::text = ANY ((ARRAY['email'::character varying, 'phone'::character varying])::text[])))",
        'trial_claims_norm_version_check' => 'CHECK ((norm_version >= 1))',
        'trial_claims_site_id_foreign' => 'FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE SET NULL',
        'trial_claims_value_hmac_check' => 'CHECK ((octet_length(value_hmac) = 32))',
        'trial_claims_value_unique' => 'UNIQUE (kind, value_hmac, key_version)',
        'trial_claims_verified_at_check' => 'CHECK ((verified = (verified_at IS NOT NULL)))',
    ]);

    $index = $admin->selectOne("select pg_get_indexdef(indexrelid) as def from pg_index where indexrelid = to_regclass('trial_claims_site_id_index')");
    expect($index?->def)->toBe('CREATE INDEX trial_claims_site_id_index ON public.trial_claims USING btree (site_id) WHERE (site_id IS NOT NULL)');

    $rls = $admin->selectOne("select relrowsecurity from pg_class where oid = 'trial_claims'::regclass");
    expect($rls?->relrowsecurity)->toBeFalse();

    $can = $admin->selectOne(<<<'SQL'
        select has_table_privilege('app_user', 'trial_claims', 'SELECT') as reads,
               has_table_privilege('app_user', 'trial_claims', 'INSERT') as adds,
               has_table_privilege('app_user', 'trial_claims', 'DELETE') as deletes,
               has_table_privilege('app_user', 'trial_claims', 'TRUNCATE') as truncates,
               has_column_privilege('app_user', 'trial_claims', 'verified', 'UPDATE') as verifies,
               has_column_privilege('app_user', 'trial_claims', 'verified_at', 'UPDATE') as stamps,
               has_column_privilege('app_user', 'trial_claims', 'site_id', 'UPDATE') as moves,
               has_column_privilege('app_user', 'trial_claims', 'created_at', 'UPDATE') as dates,
               has_column_privilege('app_user', 'trial_claims', 'value_hmac', 'UPDATE') as rewrites,
               has_column_privilege('app_user', 'trial_claims', 'kind', 'UPDATE') as rekinds,
               has_column_privilege('app_user', 'trial_claims', 'key_version', 'UPDATE') as rekeys
        SQL);
    expect((array) $can)->toBe([
        'reads' => true, 'adds' => true, 'deletes' => false, 'truncates' => false,
        'verifies' => true, 'stamps' => true, 'moves' => true, 'dates' => false,
        'rewrites' => false, 'rekinds' => false, 'rekeys' => false,
    ]);
});

it('keeps one 32-byte check value per key version, which the app reads and adds but never changes', function (): void {
    $admin = DB::connection('pgsql_admin');

    $columns = array_map(
        static fn (object $c): array => [$c->column_name, $c->data_type, $c->is_nullable],
        $admin->select("select column_name, data_type, is_nullable from information_schema.columns where table_schema = 'public' and table_name = 'trial_claim_keys' order by ordinal_position"),
    );
    expect($columns)->toBe([
        ['key_version', 'smallint', 'NO'],
        ['check_value', 'bytea', 'NO'],
        ['created_at', 'timestamp with time zone', 'NO'],
    ]);

    $constraints = collect($admin->select("select conname, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'trial_claim_keys'::regclass order by conname"))
        ->mapWithKeys(static fn (object $c): array => [$c->conname => $c->def])->all();
    expect($constraints)->toBe([
        'trial_claim_keys_check_value_check' => 'CHECK ((octet_length(check_value) = 32))',
        'trial_claim_keys_key_version_check' => 'CHECK ((key_version >= 1))',
        'trial_claim_keys_pkey' => 'PRIMARY KEY (key_version)',
    ]);

    $can = $admin->selectOne(<<<'SQL'
        select has_table_privilege('app_user', 'trial_claim_keys', 'SELECT') as reads,
               has_table_privilege('app_user', 'trial_claim_keys', 'INSERT') as adds,
               has_table_privilege('app_user', 'trial_claim_keys', 'UPDATE') as changes,
               has_table_privilege('app_user', 'trial_claim_keys', 'DELETE') as deletes,
               has_table_privilege('app_user', 'trial_claim_keys', 'TRUNCATE') as truncates,
               has_table_privilege('public', 'trial_claim_keys', 'SELECT') as public_reads
        SQL);
    expect((array) $can)->toBe(['reads' => true, 'adds' => true, 'changes' => false, 'deletes' => false, 'truncates' => false, 'public_reads' => false]);

    DB::insert("insert into trial_claim_keys (key_version, check_value) values (1, decode(?, 'hex'))", [str_repeat('ab', 32)]);
    expect(DB::table('trial_claim_keys')->count())->toBe(1)
        ->and(fn () => DB::insert("insert into trial_claim_keys (key_version, check_value) values (2, decode(?, 'hex'))", [str_repeat('ab', 31)]))
        ->toThrow(QueryException::class, 'trial_claim_keys_check_value_check')
        ->and(fn () => DB::insert("insert into trial_claim_keys (key_version, check_value) values (0, decode(?, 'hex'))", [str_repeat('ab', 32)]))
        ->toThrow(QueryException::class, 'trial_claim_keys_key_version_check')
        ->and(fn () => DB::insert("insert into trial_claim_keys (key_version, check_value) values (1, decode(?, 'hex'))", [str_repeat('cd', 32)]))
        ->toThrow(QueryException::class, 'trial_claim_keys_pkey')
        ->and(fn () => DB::table('trial_claim_keys')->update(['created_at' => now()]))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::table('trial_claim_keys')->delete())->toThrow(QueryException::class, 'permission denied');
});

it('refuses a value the table does not take', function (array $row, string $constraint): void {
    expect(fn () => insertTrialClaim($row))->toThrow(QueryException::class, $constraint);
})->with([
    'another kind' => [['kind' => 'sms'], 'trial_claims_kind_check'],
    'upper-case kind' => [['kind' => 'Email'], 'trial_claims_kind_check'],
    'a short HMAC' => [['hmac' => str_repeat('ab', 31)], 'trial_claims_value_hmac_check'],
    'key version 0' => [['key_version' => 0], 'trial_claims_key_version_check'],
    'normalisation version 0' => [['norm_version' => 0], 'trial_claims_norm_version_check'],
    'a website that does not exist' => [['site_id' => 999999], 'trial_claims_site_id_foreign'],
    'verified with no time' => [['verified_at' => null], 'trial_claims_verified_at_check'],
    'a time but not verified' => [['verified' => false, 'verified_at' => '2026-12-01 00:00:00+00'], 'trial_claims_verified_at_check'],
]);

it('keeps one row per value under one key version', function (): void {
    insertTrialClaim();

    expect(fn () => insertTrialClaim(['site_id' => 2, 'verified' => false]))->toThrow(QueryException::class, 'trial_claims_value_unique');

    // the same value under another key, and the same bytes as another kind, are other rows
    insertTrialClaim(['key_version' => 2]);
    insertTrialClaim(['kind' => 'phone']);

    expect((int) DB::connection('pgsql_admin')->scalar('select count(*) from trial_claims'))->toBe(3);
});

it('keeps a claim when its website row is deleted, without the website', function (): void {
    insertTrialClaim(['site_id' => 2]);
    insertTrialClaim(['hmac' => str_repeat('cd', 32), 'site_id' => 1]);

    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->delete();

    expect(DB::connection('pgsql_admin')->table('trial_claims')->orderBy('id')->pluck('site_id')->all())->toBe([null, 1]);
});

it('lets the app read and add claims but never delete one', function (): void {
    insertTrialClaim();

    expect(DB::table('trial_claims')->count())->toBe(1)
        ->and(fn () => DB::table('trial_claims')->delete())->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::table('trial_claims')->update(['kind' => 'phone']))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::table('trial_claims')->update(['created_at' => now()]))->toThrow(QueryException::class, 'permission denied');
});

it('refuses to roll back while a claim is stored, and drops nothing', function (): void {
    insertTrialClaim();

    expect(fn () => asTrialClaimsMigrator(fn () => trialClaimsMigration()->down()))
        ->toThrow(RuntimeException::class, 'Refused: trial_claims holds 1 claim(s)')
        ->and(DB::connection('pgsql_admin')->scalar("select to_regclass('public.trial_claims') is not null"))->toBeTrue();
});

it('drops the table when it is empty, and up() puts it back the same, twice over', function (): void {
    $migration = trialClaimsMigration();
    $shape = static fn (): array => DB::connection('pgsql_admin')->select(
        "select conname, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'trial_claims'::regclass order by conname"
    );
    $before = $shape();
    // every statement the migration sends, so the lock limit can be seen to come first
    $sent = [];
    DB::connection('pgsql_admin')->listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });
    $limitFirst = static function (array $sent, string $ddl): bool {
        $limit = array_search("SET LOCAL lock_timeout = '5s'", $sent, true);
        $at = array_key_first(array_filter($sent, static fn (string $sql): bool => str_contains($sql, $ddl)));

        return $limit !== false && $at !== null && $limit < $at;
    };

    try {
        asTrialClaimsMigrator(function () use ($migration): void {
            $migration->down();
            $migration->down();
        });
        $dropped = DB::connection('pgsql_admin')->scalar("select to_regclass('public.trial_claims') is null and to_regclass('public.trial_claim_keys') is null");
        $downSent = $sent;
        $sent = [];
    } finally {
        // Whatever failed above, the schema is left as it was found.
        asTrialClaimsMigrator(function () use ($migration): void {
            $migration->up();
            $migration->up();
        });
    }

    expect($dropped)->toBeTrue()->and($shape())->toEqual($before)
        ->and(DB::connection('pgsql_admin')->scalar("select to_regclass('public.trial_claim_keys') is not null"))->toBeTrue()
        ->and(DB::connection('pgsql_admin')->scalar("select has_table_privilege('app_user', 'trial_claim_keys', 'INSERT')"))->toBeTrue()
        ->and($limitFirst($downSent, 'LOCK TABLE public.trial_claims'))->toBeTrue()
        ->and($limitFirst($sent, 'CREATE TABLE IF NOT EXISTS public.trial_claims'))->toBeTrue();
})->skip(getenv('CI') !== 'true', 'drops and re-creates the table: runs on CI\'s own database only');
