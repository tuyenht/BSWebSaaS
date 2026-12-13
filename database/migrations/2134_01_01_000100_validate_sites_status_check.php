<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of adding `paused` to sites_status_check (2134_01_01_000000): checks the rows
 * written before the new CHECK existed. VALIDATE CONSTRAINT holds a SHARE UPDATE EXCLUSIVE lock on
 * `sites`, which blocks neither its reads nor its writes, while it reads the table once (about 10,000
 * websites, estimated: well under a second). Its own transaction; the wait for the lock gives up after
 * 3 s (SET LOCAL), and validating a validated CHECK does nothing, so a run is safely repeated.
 *
 * No column changes in this file (no PgBouncer restart needed for it). down() does nothing: the
 * CHECK itself goes back with 2134_01_01_000000's down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('ALTER TABLE sites VALIDATE CONSTRAINT sites_status_check');
    }

    public function down(): void
    {
        // nothing: a validated CHECK has no "not validated" step to return to
    }
};
