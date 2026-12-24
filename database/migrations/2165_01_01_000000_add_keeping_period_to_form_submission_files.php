<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * How long a CV sent with a lead is kept. Written once, with the file's row, and never changed after:
 *
 *   keep_months  — the period the visitor was told (1, 3, 6 or 12 months), as it applied to this file;
 *   delete_after — the moment that period ends: from then on the file is out of a member's reach, and
 *       `forms:sweep-files` deletes its object, then its row.
 *
 * Both are NULL for every other file, which stays as long as its lead. The CHECK keeps the two together
 * and the period one of the four; NOT VALID here, validated in 2166_01_01_000000 with no lock on writes.
 *
 * Expand-only: nullable columns with no default, so Postgres changes the catalog and rewrites no row, and
 * the code running before this deploy keeps working (it never names them). No backfill: files kept before
 * had no period to tell their sender. app_user's rights are on the whole table, so nothing is granted
 * here; the policy stays on site_id.
 *
 * The ALTER takes the table lock for an instant and gives up after 5s rather than queue the visitors'
 * form submissions behind it. New columns leave PgBouncer holding plans of `select *`: restart it after
 * this runs (docs/runbooks/prod-deploy.md).
 *
 * down() drops the columns, and the CHECK and the index on them go too: files kept with a period then
 * stay as long as their lead.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE form_submission_files ADD COLUMN IF NOT EXISTS keep_months smallint NULL, ADD COLUMN IF NOT EXISTS delete_after timestamptz NULL');
        DB::statement('ALTER TABLE form_submission_files DROP CONSTRAINT IF EXISTS form_submission_files_keep_check');
        DB::statement(<<<'SQL'
            ALTER TABLE form_submission_files ADD CONSTRAINT form_submission_files_keep_check
                CHECK ((keep_months IS NULL) = (delete_after IS NULL) AND (keep_months IS NULL OR keep_months IN (1, 3, 6, 12))) NOT VALID
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE form_submission_files DROP COLUMN IF EXISTS keep_months, DROP COLUMN IF EXISTS delete_after');
    }
};
