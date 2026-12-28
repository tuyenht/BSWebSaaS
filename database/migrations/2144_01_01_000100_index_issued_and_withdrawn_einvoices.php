<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of 2144_01_01_000000, run outside any transaction: its constraints are validated, and the
 * staff lists of issued invoices and of withdrawn requests get their indexes.
 *
 *   einvoices_issued_index (issued_at DESC, id DESC), the issued — the issued invoices, newest first.
 *   einvoices_issued_number_index (number), the issued — an issued invoice searched by its number, whatever
 *       its series: the UNIQUE (provider, series, number) has the series in the way.
 *   einvoices_withdrawn_index (withdrawn_at DESC, id DESC), the withdrawn not issued since — the withdrawn
 *       requests, newest first.
 *
 * einvoices is platform-wide (no site_id, list D6), so an index leads with what its list is read by. Both lists
 * are read in index order, no further than the page needs. Measured on 26/12/2026 with 200 000 issued invoices and
 * 200 000 withdrawn requests, one page of 20, without the index and with it: the issued 89 ms and 0.24 ms, a later
 * page 76 ms and 0.17 ms, the withdrawn 86 ms and 0.21 ms, a search by number 9.2 ms and 0.18 ms.
 * tests/Feature/Billing/InvoiceRecordsTest.php pins the definitions and plans the screen's own queries.
 *
 * VALIDATE CONSTRAINT and CREATE INDEX CONCURRENTLY block neither reads nor writes of einvoices. A run that
 * stopped half way is safely repeated: a valid constraint is validated again for nothing, and an index an
 * interrupted build left INVALID is dropped and built again. No column changes in this file. down() drops the
 * indexes; the constraints go with 2144_01_01_000000's down().
 */
return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction block. */
    public $withinTransaction = false;

    private const array CONSTRAINTS = [
        'einvoices_withdrawn_by_fkey', 'einvoices_withdrawn_check', 'einvoices_withdrawn_original_check', 'einvoices_withdrawn_reason_check',
    ];

    /** @var array<string, string> index name => what it is built on */
    private const array INDEXES = [
        'einvoices_issued_index' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS einvoices_issued_index ON public.einvoices (issued_at DESC, id DESC) WHERE status = 'issued'",
        'einvoices_issued_number_index' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS einvoices_issued_number_index ON public.einvoices (number) WHERE status = 'issued'",
        'einvoices_withdrawn_index' => "CREATE INDEX CONCURRENTLY IF NOT EXISTS einvoices_withdrawn_index ON public.einvoices (withdrawn_at DESC, id DESC) WHERE status = 'failed' AND withdrawn_at IS NOT NULL",
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CONSTRAINTS as $constraint) {
            DB::statement('ALTER TABLE public.einvoices VALIDATE CONSTRAINT '.$constraint);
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
