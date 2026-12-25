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
 * products beside 120 websites of 500; without the index -> with it, none out of stock (the usual state of a
 * website) and 5% out of stock:
 *
 *                                                    none         5%
 *   the whole website                           58 -> 0.2  55 -> 0.2
 *   the whole website, out of stock last        64 -> 0.3  57 -> 0.3
 *   the whole website, past the first 20        58 -> 0.7  61 -> 0.4
 *   a category of 20,000                        52 -> 0.5  51 -> 0.4
 *   a category of 20,000, out of stock last     49 -> 0.5  59 -> 0.5
 *   a category of 20,000, past the first 20      49 -> 13   52 -> 14
 *   a category of 5,000                          42 -> 15   47 -> 13
 *   a category of 5,000, out of stock last       28 -> 16   25 -> 15
 *   a category of 5,000, past the first 20       48 -> 56   41 -> 51
 *   a category of 37                           0.8 -> 1.4 1.3 -> 1.1
 *
 * "Out of stock last" costs what the list costs without it because the block reads those products only when the
 * others leave room (ProductGridComponent::inParts); read each time, they took 67 on the whole website with none out
 * of stock, since a read that finds nothing never fills up. In a category of 5,000 the planner may read the category
 * and sort it instead of walking the names.
 *
 * "Featured first" and "out of stock last" walk the indexes that were there. "Featured first" with none featured
 * takes 8 to 15 on the whole website, and 46 to 56 in the slowest category (one of 5,000, those out of stock last,
 * past the first 20). An index of the featured products by date, (site_id, status, published_at, id) where
 * is_featured, was left out on these measurements: it helps a few rare lists, each website would pay for it at every
 * write, and a category of a website with most products featured gets slower. Without it -> with it, percent featured / out:
 *
 *   the whole website, 0 / 0                                      8 -> 0.3
 *   a category of 5,000, 0 / 0                                   11 -> 0.9
 *   a category of 5,000, last, past the first 20, 0 / 0          46 -> 21
 *   the same list, 0 / 5                                         46 -> 39
 *   a category of 20,000, last, past the first 20, 5 / 5         21 -> 14
 *   a category of 5,000, 90 / 90                                0.9 -> 29
 *   the same category, last, 90 / 90                            0.7 -> 15
 *
 * Size (110,000 names, table 12 MB): 7 MB. Write cost: one entry for each name saved; a product edited without its
 * name writes nothing here.
 *
 * The new index starts with (site_id, locale), so the plain (site_id, locale) index is dropped once it stands: every
 * lookup that one served, the longer one serves, and each index is a write cost. down() builds it again first. The
 * same was done for the titles of posts.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * No table or column changes.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'product_translations_name_icu_idx';

    /** Covered by the index above, which starts with the same two columns. */
    private const string COVERED = 'product_translations_site_id_locale_index';

    public function up(): void
    {
        $this->dropIfInvalid(self::INDEX);
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON product_translations (site_id, locale, name COLLATE "vi-VN-x-icu", product_id)');

        // only once the longer index is built and valid, so lookups by website and language always have one of the two
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::COVERED);
    }

    public function down(): void
    {
        $this->dropIfInvalid(self::COVERED);
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::COVERED.' ON product_translations (site_id, locale)');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }

    private function dropIfInvalid(string $index): void
    {
        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [$index]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.$index);
        }
    }
};
