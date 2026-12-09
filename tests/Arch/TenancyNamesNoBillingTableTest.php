<?php

use Illuminate\Support\Facades\File;

/*
 * Tenancy is the base module and depends on no other (ModuleBoundariesTest). That rule sees classes
 * only: raw SQL naming another module's table would pass it. This scan closes that gap for Billing,
 * whose tables (the sales catalog: every `billing_*` table its migrations create) Tenancy must never
 * name — not in SQL, not in a query builder call, not anywhere in its files. What Billing decides for
 * Tenancy reaches it through Tenancy's own tables (a plan's plan_features, written by
 * Billing\Support\PlanComposition through SetPlanFeatures).
 */

/** @return list<string> the tables Billing's migrations create */
function billingTables(): array
{
    $tables = [];
    foreach (File::files(base_path('database/migrations')) as $file) {
        preg_match_all("~CREATE\\s+TABLE\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?(?:public\\.)?(billing_[a-z0-9_]+)|Schema::create\\(\\s*'(billing_[a-z0-9_]+)'~i", $file->getContents(), $m);
        $tables = [...$tables, ...array_filter($m[1]), ...array_filter($m[2])];
    }
    $tables = array_values(array_unique(array_map('strtolower', $tables)));
    sort($tables);

    return $tables;
}

/**
 * The Billing tables $source names, as whole words.
 *
 * @param  list<string>  $tables
 * @return list<string>
 */
function billingTablesNamedIn(string $source, array $tables): array
{
    return array_values(array_filter($tables, static fn (string $table): bool => preg_match('~(?<![A-Za-z0-9_])'.preg_quote($table, '~').'(?![A-Za-z0-9_])~i', $source) === 1));
}

it('finds the tables Billing owns', function (): void {
    expect(billingTables())->toContain('billing_items', 'billing_plan_items', 'billing_item_grants', 'billing_item_prices');
});

it('catches a Billing table named in raw SQL, a query builder call or a string', function (string $source): void {
    expect(billingTablesNamedIn($source, billingTables()))->not->toBe([]);
})->with([
    'raw SQL' => ['DB::select("select 1 from billing_items bi where bi.plan_id = ?", [$id]);'],
    'qualified' => ["DB::scalar('select exists (select 1 from public.billing_plan_items)');"],
    'query builder' => ["DB::table('billing_item_grants')->where('item_id', \$id)->exists();"],
    'upper case' => ['$sql = "SELECT * FROM BILLING_ITEMS";'],
]);

it('leaves a table that only starts like one alone', function (): void {
    expect(billingTablesNamedIn('$x = "billing_items_view"; $y = "my_billing_items";', billingTables()))->toBe([]);
});

it('never names a Billing table anywhere in the Tenancy module', function (): void {
    $tables = billingTables();
    $hits = [];
    foreach (File::allFiles(base_path('app/Modules/Tenancy')) as $file) {
        foreach (billingTablesNamedIn($file->getContents(), $tables) as $table) {
            $hits[] = $file->getRelativePathname().': '.$table;
        }
    }

    expect($hits)->toBe([]);
});
