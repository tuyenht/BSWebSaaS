<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A subscription's line is unique per set, no longer per subscription: one subscription holds the same
 * feature in its current set, a staged or next set and the retired ones (2127). The UNIQUE constraint
 * subscription_items_set_unique takes over the index 2128 built CONCURRENTLY (no scan, no build), then
 * subscription_items_unique (subscription_id, feature_item_id) is dropped; 2128's
 * subscription_items_subscription_index serves the subscription's CASCADE in its place.
 *
 * Locks: subscription_items ACCESS EXCLUSIVE for a moment (both statements are catalog changes only),
 * lock_timeout 5 s in up() and down(). down() puts the old UNIQUE back, built in the transaction: it fails
 * once one subscription holds a feature in two sets, so it is for a release that wrote none. Dropping the
 * new constraint drops its index with it; 2128's down() drops the other two.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.subscription_items ADD CONSTRAINT subscription_items_set_unique UNIQUE USING INDEX subscription_items_set_unique;
            ALTER TABLE public.subscription_items DROP CONSTRAINT subscription_items_unique;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.subscription_items ADD CONSTRAINT subscription_items_unique UNIQUE (subscription_id, feature_item_id);
            ALTER TABLE public.subscription_items DROP CONSTRAINT subscription_items_set_unique;
            SQL);
    }
};
