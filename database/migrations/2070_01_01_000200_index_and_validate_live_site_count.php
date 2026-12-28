<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of `tenants.live_site_count` (2070_01_01_000100, which added the column, its trigger
 * and the fill):
 *  - VALIDATE the CHECK (live_site_count >= 0) added NOT VALID there. It takes SHARE UPDATE EXCLUSIVE:
 *    reads and writes of tenants go on while it reads the rows (every one was filled with a count, so it
 *    passes). In its own short transaction with a 5 s lock wait.
 *  - The customer list's «Nhiều website trước» order (board 03): most live websites first, then the
 *    name A → Z in the Vietnamese alphabet, then id, on the customers not in the trash (the model's
 *    soft-delete scope). A btree on exactly those three, in that direction, partial on deleted_at IS NULL,
 *    gives a page straight from the index; the keyset (CustomerDirectory) seeks on it in two branches,
 *    the rest of the anchor's count and then the lower counts. `tenants` is platform-wide (D6): the index
 *    leads with the ordered column, the exception the migration rules allow for D6 tables. The order
 *    must stay word for word what CustomerDirectory writes (pinned, with the plan of the screen's real
 *    query, in tests/Feature/Admin/Platform/NameOrderIndexesTest.php). Measured on 10,000 customers × 20,000
 *    websites (half of them on 50 large customers), EXPLAIN ANALYZE of the page statement the screen
 *    sends (each row's owner and website count included), median of three, without → with the index:
 *    the first page 6.2 → 1.0 ms, a page after the 6,000th customer 3.8 → 0.21 ms.
 *
 * No column change in this file, so it may run outside a transaction (CONCURRENTLY requires it). A
 * mid-run failure is safely re-runnable: VALIDATE again is a no-op, and an index an interrupted build
 * left INVALID is dropped and built again. down() drops the index; the CHECK stays validated (it goes
 * with the column in 000100's down()).
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const string INDEX = 'tenants_live_site_count_order_index';

    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('ALTER TABLE public.tenants VALIDATE CONSTRAINT tenants_live_site_count_check');
        });

        $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', [self::INDEX]);
        if ($invalid !== null) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX
            .' ON tenants (live_site_count DESC, name COLLATE "vi-VN-x-icu", id) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
};
