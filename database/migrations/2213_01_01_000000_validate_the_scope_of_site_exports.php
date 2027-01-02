<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Checks the rows already in `site_exports` against the wider CHECK on `scope` the migration before this one
 * put in place. Each passed a narrower one when it was written, so none fails. A file of its own: VALIDATE
 * reads the whole table, and here it does so without keeping anyone from reading or writing it. Nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE site_exports VALIDATE CONSTRAINT site_exports_scope_check');
    }

    public function down(): void {}
};
