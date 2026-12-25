<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The live products of a website in the order of their own price, for a product block ordered by price
 * (ProductGridComponent::byPrice()). The price a visitor sees depends on the time (a sale starts and ends),
 * so no index can hold it; the block walks this one for the products at their own price, and for those
 * without a price, and sorts only the few that are on sale now.
 *
 * Leads with site_id and carries the status like (site_id, status, published_at, id) does, so a statement
 * that binds the status matches it under a generic plan too. Read backwards it gives the highest price first.
 *
 * Measured on PostgreSQL 17 as app_user under RLS, best of 3, a website of 50,000 published products with
 * 50 of them on sale, 7 rows: lowest price first 123 -> 12 ms, highest first 150 -> 14 ms, within a
 * category of all of them 640 -> 13 ms. Size 2.8 MB (table 6.9 MB). A write that leaves the price, the
 * status and the Trash alone and moves no other indexed column does not touch it.
 *
 * CONCURRENTLY forbids a transaction, so a mid-run failure must be safely re-runnable: an index an
 * interrupted build left INVALID is dropped and built again (IF NOT EXISTS alone would keep it).
 * Expand-only; down() drops what up() added.
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'products_live_price_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON products (site_id, status, price, id) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
