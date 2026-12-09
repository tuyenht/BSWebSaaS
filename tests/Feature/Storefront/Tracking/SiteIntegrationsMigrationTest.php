<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * site_integrations: a website's tracking tools. Row-level security forced, the one policy reading
 * app.current_site_id, the app role's four rights, and CHECKs that hold the table to what the page
 * can write. down() drops the table; up() builds it again on top of that, and twice in a row, as
 * after a half-finished deploy.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array{exists: bool, rls: ?object, policies: list<string>, grants: list<string>, checks: list<string>} */
function trkMigShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'exists' => $db->selectOne("select to_regclass('public.site_integrations') is not null as e")->e,
        'rls' => $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'site_integrations' and relkind = 'r'"),
        'policies' => array_map(fn ($r): string => $r->policyname, $db->select("select policyname from pg_policies where tablename = 'site_integrations' order by policyname")),
        'grants' => array_map(fn ($r): string => $r->privilege_type, $db->select("select privilege_type from information_schema.role_table_grants where table_name = 'site_integrations' and grantee = 'app_user' order by privilege_type")),
        'checks' => array_map(fn ($r): string => $r->conname, $db->select("select conname from pg_constraint where conrelid = to_regclass('public.site_integrations') and contype in ('c', 'u') order by conname")),
    ];
}

it('rolls site_integrations back and forward on a real database', function (): void {
    $migration = require base_path('database/migrations/2111_01_01_000000_create_site_integrations.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = trkMigShape();
        expect($shape['exists'])->toBeTrue()
            ->and($shape['rls']?->relrowsecurity)->toBeTrue()
            ->and($shape['rls']?->relforcerowsecurity)->toBeTrue()
            ->and($shape['policies'])->toBe(['site_integrations_site_isolation'])
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE'])
            ->and($shape['checks'])->toBe([
                'site_integrations_load_strategy_check', 'site_integrations_provider_check', 'site_integrations_public_id_line_check',
                'site_integrations_sample_rate_check', 'site_integrations_secret_last4_check', 'site_integrations_secret_length_check',
                'site_integrations_site_provider_unique', 'site_integrations_tag_scope_check',
            ]);

        $migration->down();
        expect(trkMigShape()['exists'])->toBeFalse();
        $migration->down();     // twice is harmless

        $migration->up();
        $migration->up();       // twice is harmless too
        expect(trkMigShape())->toEqual($shape);
    } finally {
        DB::setDefaultConnection($previous);
    }
});

it('refuses a tool, id, token, strategy, scope or share the page would never write', function (): void {
    $db = DB::connection('pgsql_admin');
    $row = ['site_id' => 1, 'provider' => 'ga4', 'public_id' => 'G-ABC1234'];

    foreach ([
        ['provider' => 'GA4'], ['provider' => 'ga4;drop'], ['provider' => 'a'],
        ['public_id' => ''], ['public_id' => "G-ABC\nx"],
        ['secret_enc' => 'x'],                                  // a token with no last four
        ['secret_last4' => 'abcd'],                             // last four with no token
        ['secret_enc' => str_repeat('a', 8001), 'secret_last4' => 'aaaa'],
        ['load_strategy' => 'later'], ['tag_scope' => 'some'], ['sample_rate' => 33],
    ] as $bad) {
        expect(fn () => $db->table('site_integrations')->insert([...$row, ...$bad]))->toThrow(QueryException::class);
    }

    $db->table('site_integrations')->insert([...$row, 'secret_enc' => 'payload', 'secret_last4' => 'cret', 'load_strategy' => 'idle', 'tag_scope' => 'all', 'sample_rate' => 25]);
    expect(fn () => $db->table('site_integrations')->insert($row))->toThrow(QueryException::class);   // one row per website and tool
    $db->table('site_integrations')->insert([...$row, 'site_id' => 2]);                                // the same tool on another website

    $db->table('sites')->where('id', 2)->delete();
    expect($db->table('site_integrations')->where('site_id', 2)->count())->toBe(0);                    // a website removed for good takes its tools
});
