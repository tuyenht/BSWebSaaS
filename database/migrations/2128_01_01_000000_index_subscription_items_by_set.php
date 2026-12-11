<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The indexes subscription_items needs now that its rows are lines of a set (2127), run outside any
 * transaction:
 *
 *   subscription_items_set_unique (set_id, feature_item_id), UNIQUE — a set holds a feature once; it
 *       also serves the set's CASCADE and every read of a set's lines. 2129 turns it into the table's
 *       UNIQUE constraint in place of (subscription_id, feature_item_id): one subscription now holds the
 *       same feature in several sets.
 *   subscription_items_subscription_index (subscription_id) — the subscription's CASCADE, which the old
 *       UNIQUE served until 2129 drops it.
 *   subscription_items_price_index (price_id) — the held-price guard (a price a line holds is never
 *       cancelled) and the customers a price change reaches.
 *
 * Built CONCURRENTLY, as the project builds every index of an existing table, even this one (production
 * has no row in it: the release_check of 2127 proves it). CONCURRENTLY forbids a transaction, so a
 * mid-run failure must be safely re-runnable: an index an interrupted build left INVALID is dropped and
 * built again (IF NOT EXISTS alone would keep it). Only index builds, no column change. down() drops the
 * three indexes (2129's down() puts the old UNIQUE back first).
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    /** @var array<string, string> index name => what it is built on */
    private const array INDEXES = [
        'subscription_items_set_unique' => 'CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS subscription_items_set_unique ON public.subscription_items (set_id, feature_item_id)',
        'subscription_items_subscription_index' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS subscription_items_subscription_index ON public.subscription_items (subscription_id)',
        'subscription_items_price_index' => 'CREATE INDEX CONCURRENTLY IF NOT EXISTS subscription_items_price_index ON public.subscription_items (price_id)',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::INDEXES as $index => $create) {
            $invalid = DB::selectOne('SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND NOT indisvalid', ['public.'.$index]);
            if ($invalid !== null) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public.'.$index);
            }
            DB::statement($create);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_keys(self::INDEXES) as $index) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public.'.$index);
        }
    }
};
