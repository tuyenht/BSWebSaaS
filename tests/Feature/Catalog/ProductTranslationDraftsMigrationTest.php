<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * product_translation_drafts: a product's language versions waiting for «Đăng». Row-level security
 * forced, the one policy reading app.current_site_id, the app role's four rights, one draft per product
 * and language, gone with its product and its website. down() drops the table; up() builds it again on
 * top of that, and twice in a row, as after a half-finished deploy.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array{exists: bool, rls: ?object, policies: list<string>, grants: list<string>, keys: list<string>, indexes: list<string>} */
function ptdMigShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'exists' => $db->selectOne("select to_regclass('public.product_translation_drafts') is not null as e")->e,
        'rls' => $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'product_translation_drafts' and relkind = 'r'"),
        'policies' => array_map(fn ($r): string => $r->policyname, $db->select("select policyname from pg_policies where tablename = 'product_translation_drafts' order by policyname")),
        'grants' => array_map(fn ($r): string => $r->privilege_type, $db->select("select privilege_type from information_schema.role_table_grants where table_name = 'product_translation_drafts' and grantee = 'app_user' order by privilege_type")),
        'keys' => array_map(fn ($r): string => $r->conname, $db->select("select conname from pg_constraint where conrelid = to_regclass('public.product_translation_drafts') and contype in ('u', 'f') order by conname")),
        'indexes' => array_map(fn ($r): string => $r->indexdef, $db->select("select indexdef from pg_indexes where tablename = 'product_translation_drafts' order by indexname")),
    ];
}

it('rolls product_translation_drafts back and forward on a real database', function (): void {
    $migration = require base_path('database/migrations/2118_01_01_000000_create_product_translation_drafts.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = ptdMigShape();
        expect($shape['exists'])->toBeTrue()
            ->and($shape['rls']?->relrowsecurity)->toBeTrue()
            ->and($shape['rls']?->relforcerowsecurity)->toBeTrue()
            ->and($shape['policies'])->toBe(['product_translation_drafts_site_isolation'])
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE'])
            ->and($shape['keys'])->toContain('product_translation_drafts_product_locale_unique')
            ->and(implode("\n", $shape['indexes']))->toContain('(site_id, product_id)')->toContain('(product_id, locale)');

        $migration->down();
        expect(ptdMigShape()['exists'])->toBeFalse();
        $migration->down();     // twice is harmless

        DB::transaction(fn () => $migration->up());
        DB::transaction(fn () => $migration->up());       // twice is harmless too
        expect(ptdMigShape())->toEqual($shape);
    } finally {
        DB::setDefaultConnection($previous);
    }
});

it('keeps one draft per product and language, and lets it go with its product and its website', function (): void {
    $db = DB::connection('pgsql_admin');
    $product = $db->table('products')->insertGetId(['site_id' => 1, 'ulid' => (string) Str::ulid(), 'status' => 'published', 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $other = $db->table('products')->insertGetId(['site_id' => 2, 'ulid' => (string) Str::ulid(), 'status' => 'draft', 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $row = ['site_id' => 1, 'product_id' => $product, 'locale' => 'en', 'name' => 'Drill bit'];

    $db->table('product_translation_drafts')->insert($row);
    expect(fn () => $db->transaction(fn () => $db->table('product_translation_drafts')->insert($row)))->toThrow(QueryException::class, 'product_translation_drafts_product_locale_unique');
    $db->table('product_translation_drafts')->insert([...$row, 'locale' => 'ja']);
    $db->table('product_translation_drafts')->insert(['site_id' => 2, 'product_id' => $other, 'locale' => 'en', 'name' => 'Other']);

    $db->table('products')->where('id', $product)->delete();
    expect($db->table('product_translation_drafts')->where('site_id', 1)->count())->toBe(0);
    $db->table('sites')->where('id', 2)->delete();
    expect($db->table('product_translation_drafts')->count())->toBe(0);
});
