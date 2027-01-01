<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Checks the rows already in `block_usages` against the three CHECKs the migration before this one put in
 * place for new rows. Each row passed a narrower one when it was written, so none fails. A file of its own:
 * VALIDATE reads the whole table, and here it does so without keeping anyone from reading or writing it.
 * Nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (['slot', 'chrome_owner', 'locale'] as $check) {
            DB::statement("ALTER TABLE block_usages VALIDATE CONSTRAINT block_usages_{$check}_check");
        }
    }

    public function down(): void {}
};
