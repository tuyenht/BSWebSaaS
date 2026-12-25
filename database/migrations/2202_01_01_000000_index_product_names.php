<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The names of a website's products in one language, in the order of the Vietnamese alphabet, for a product block
 * ordered by name (ProductGridComponent). Without it every name of the language is read and sorted for a few rows.
 * The page's language is bound, and the product's id breaks ties, so the block walks the index and stops when it is
 * full. The titles of posts have the same index (entry_translations_title_icu_idx).
 *
 * Measured on PostgreSQL 17 as app_user under RLS, best of 4 (ms), 7 rows, on a website of 50,000 published
 * products, 5% of them out of stock, beside 120 websites of 500; without the index -> with it:
 *
 *   the whole website                            91 -> 0.3
 *   the whole website, out of stock last        151 -> 0.6
 *   the whole website, past the first 20         69 -> 0.4
 *   a category of 20,000                         70 -> 0.4
 *   a category of 20,000, out of stock last      78 -> 30
 *   a category of 5,000                          24 -> 19
 *   a category of 5,000, out of stock last       45 -> 48
 *   a category of 37                            0.8 -> 0.7
 *
 * In a category of 5,000 the planner may read the category and sort it instead: 14 to 72 with the index, and 17 to
 * 93 past the first 20, where the run without it took 31.
 *
 * "Featured first" and "out of stock last" walk the indexes that were there. "Featured first" takes up to 38 ms on
 * the whole website and up to 113 in a category; slowest is a category of 5,000 with those out of stock last and the
 * first 20 skipped. Two more indexes were tried and left out, because each makes other lists slower:
 *
 *   featured products by date, without -> with it (two runs each)
 *     whole website, none featured                                    8-19 -> 0.2-1.2
 *     the slowest list above, none featured, 5% out of stock         54-80 -> 35-41
 *     a category of 20,000, last, past 20, 5% featured, 5% out       54-61 -> 39-42
 *     the same list, 90% featured, 90% out                           42-46 -> 105-149
 *     a category of 5,000, 90% featured, 90% out                       1-2 -> 34-36
 *   out of stock by date, without -> with it
 *     a category of 5,000, last, 5% out of stock                        27 -> 8
 *     the same list, 90% out of stock                                  1-2 -> 38
 *     a category of 20,000, last, 5% out of stock                        1 -> 13
 *
 * Size (110,000 names, table 12 MB): 7 MB. Write cost: one entry for each name saved; a product edited without its
 * name writes nothing here.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * Expand-only; down() drops what up() added.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'product_translations_name_icu_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON product_translations (site_id, locale, name COLLATE "vi-VN-x-icu", product_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
