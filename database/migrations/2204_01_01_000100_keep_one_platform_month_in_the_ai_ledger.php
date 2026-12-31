<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One row per month for the platform's own AI calls: UNIQUE (tenant_id, period) lets any number of rows
 * with no customer in, so a partial unique index keeps the platform's month single (and is what
 * ai_usage_settle_platform() names in its ON CONFLICT). Then the two CHECKs of 2204_01_01_000000 are
 * validated against the rows already there.
 *
 * Outside a transaction (CREATE INDEX CONCURRENTLY); changes no column. Re-runnable: an index an interrupted
 * build left INVALID is dropped first, and validating a valid constraint does nothing.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX = 'ai_usage_monthly_platform_period_unique';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $valid = DB::scalar('SELECT i.indisvalid FROM pg_index i WHERE i.indexrelid = to_regclass(?)', ['public.'.self::INDEX]);
        if ($valid === false) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public.'.self::INDEX);
        }
        DB::statement('CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON public.ai_usage_monthly (period) WHERE tenant_id IS NULL');
        DB::statement('ALTER TABLE public.ai_usage_events VALIDATE CONSTRAINT ai_usage_events_platform_check');
        DB::statement('ALTER TABLE public.ai_usage_monthly VALIDATE CONSTRAINT ai_usage_monthly_platform_check');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public.'.self::INDEX);
        }
    }
};
