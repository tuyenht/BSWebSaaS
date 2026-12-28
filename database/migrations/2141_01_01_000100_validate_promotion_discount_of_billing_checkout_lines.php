<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of 2141_01_01_000000: VALIDATE CONSTRAINT billing_checkout_lines_promotion_discount_check. It
 * reads billing_checkout_lines (platform-wide, no RLS) once under SHARE UPDATE EXCLUSIVE, which lets orders be
 * read and written meanwhile. Every older line passes: its promotion discount is 0 and its tiers' part is within
 * its discount already (billing_checkout_lines_tier_saving_check).
 *
 * Its own file, after the column change, so the scan never runs under the exclusive lock of that change
 * (.claude/rules/migrations.md). No column change here. Validating a validated constraint does nothing, so it can
 * be run again. down() has nothing to undo: the constraint goes with 2141_01_01_000000's down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE public.billing_checkout_lines VALIDATE CONSTRAINT billing_checkout_lines_promotion_discount_check');
    }

    public function down(): void
    {
        // Nothing to undo: a validated constraint is dropped with its column by 2141_01_01_000000.
    }
};
