<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of 2132_01_01_000000: VALIDATE CONSTRAINT users_terms_accepted_check. It reads
 * users once under SHARE UPDATE EXCLUSIVE, which lets reads and writes of users through (sign-ins
 * never wait on it). Every row holds NULL in the new columns, so nothing can fail.
 *
 * Its own file, after the column change, so the scan never runs while the column change is still
 * waiting for PgBouncer's restart (.claude/rules/migrations.md). No column change here. Validating a
 * validated constraint does nothing, so it can be run again. down() has nothing to undo: the
 * constraint goes with 2132_01_01_000000's down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE users VALIDATE CONSTRAINT users_terms_accepted_check');
    }

    public function down(): void
    {
        // Nothing to undo: a validated constraint is dropped with its columns by 2132_01_01_000000.
    }
};
