<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The live products of a website in the order of their price, for a product block ordered by price or holding
 * only what is on sale (ProductGridComponent). The price a visitor sees depends on the time (a sale starts and
 * ends), so no index can hold it; the block puts together the first rows of parts that each walk an index:
 *
 *   - products_live_price_idx: the products at their own price, and those without one.
 *   - products_live_sale_price_idx: the products that have a sale price, a small part of most websites. Also
 *     what a list of only products on sale reads, and the search for the next moment a sale starts or ends.
 *
 * Both lead with site_id and carry the status like (site_id, status, published_at, id) does, so a statement
 * that binds the status matches them under a generic plan too. Read backwards they give the highest price first.
 *
 * Measured on PostgreSQL 17 as app_user under RLS, best of 4 (ms), 7 rows, on a website of 50,000 published
 * products in 300 categories of 5 to 20,000, beside 120 websites of 500; the first index alone -> both, with
 * 0.1% and with 90% of the products on sale:
 *
 *   lowest price first                      20 -> 0.4     37 -> 15
 *   highest price first                     25 -> 0.6     48 -> 31
 *   only on sale, lowest price first        26 -> 0.4     41 -> 33
 *   only on sale, newest first              15 -> 6.6     21 -> 20
 *   next start or end of a sale            8.6 -> 0.1     20 -> 19
 *   a category of 20,000, lowest first      30 -> 9.4     62 -> 28
 *   a category of 5,000, lowest first       27 -> 8.5    116 -> 110
 *   a category of 5, lowest first          0.4 -> 0.4    0.5 -> 0.4
 *
 * The category is named by its id: matched by its ulid inside the statement, the one of 20,000 took 410. With most
 * products on sale, the next change reads the whole second index, and in a category of thousands the planner
 * expects few products on sale and sorts them all. That limit is known: about 100 ms, on a page the edge keeps. Look
 * again when a website passes 50,000 published products with most on sale; first idea: walk the second index for
 * large categories only (for small ones it is slower, 32-47 ms against under 1).
 *
 * Size (110,000 products, table 15 MB): 6.4 MB, and 0.4 to 3.1 MB. Write cost: updated_at is indexed too
 * (products_live_updated_idx), so an ordinary edit is no heap-only update and writes a new entry in each of
 * these as well, in the second only for a product with a sale price.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * Expand-only; down() drops what up() added.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    /** @var array<string, string> index name => definition after the table */
    private const array INDEXES = [
        'products_live_price_idx' => '(site_id, status, price, id) WHERE deleted_at IS NULL',
        'products_live_sale_price_idx' => '(site_id, status, sale_price, id) WHERE deleted_at IS NULL AND sale_price IS NOT NULL',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $index => $definition) {
            $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [$index]);
            if ($invalid !== null) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
            }

            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$index} ON products {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::INDEXES)) as $index) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
        }
    }
};
