<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The platform's customer and website lists sort by name A → Z (boards 03 «Tên A → Z», 04 «Tên A → Z»
 * and «Theo khách hàng (A → Z)»). `tenants.name` and `sites.name` carry the database's default
 * collation (en_US.utf8), which does not sort Vietnamese letters in the Vietnamese alphabet (D12:
 * "Đặng" must come after every "D…", and "Dũng" before "Dương"). The lists order by the name under the
 * ICU Vietnamese collation, `name COLLATE "vi-VN-x-icu"`, then id (a keyset, never OFFSET), and these
 * two btrees hold exactly that pair, so a page is read straight from the index instead of sorting
 * every customer or website:
 *
 *  - tenants_name_vi_order_index: every customer, trashed ones too. The customer list reads it with its
 *    soft-delete filter; the website list's «Theo khách hàng» walks the customers on it and reaches each
 *    one's websites through sites_tenant_id_live_index (2035), and a website of a customer in the trash
 *    still belongs in that list.
 *  - sites_name_vi_order_index: the live websites (partial on deleted_at IS NULL, the model's
 *    soft-delete scope, as the list reads them).
 *
 * `tenants` and `sites` are platform-wide (D6), so the indexes lead with the ordered expression, the
 * exception the migration rules allow for D6 tables. The expression must stay word for word what
 * CustomerDirectory and SiteDirectory order by, or the planner stops using it; the definitions and the
 * plans of the screens' real queries are pinned in tests/Feature/Admin/Platform/NameOrderIndexesTest.php.
 * Measured on 10,000 customers × 20,000 websites (half of them on 50 large customers), EXPLAIN ANALYZE
 * of the page statement each screen sends, median of three, without → with the index:
 *  - customers by name: first page 7.4 → 0.38 ms, a page after the 6,000th customer 5.3 → 0.21 ms (the
 *    statement includes each row's owner and website count);
 *  - websites by name: first page 9.2 → 0.03 ms, a later page 10.4 → 0.04 ms;
 *  - websites «Theo khách hàng» (tenants_name_vi_order_index + sites_tenant_id_live_index, then each
 *    customer's few websites sorted): first page 16.2 → 0.14 ms, a later page 8.4 → 0.10 ms.
 *
 * A collation change in a future ICU version means a REINDEX of both (as for every collated index).
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * Expand-only, no column changes; down() drops what up() added.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const array INDEXES = [
        'tenants_name_vi_order_index' => 'ON tenants (name COLLATE "vi-VN-x-icu", id)',
        'sites_name_vi_order_index' => 'ON sites (name COLLATE "vi-VN-x-icu", id) WHERE deleted_at IS NULL',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [$name]);
            if ($invalid !== null) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
            }
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.$name.' '.$definition);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
        }
    }
};
