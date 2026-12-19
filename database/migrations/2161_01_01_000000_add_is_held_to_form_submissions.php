<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Bị giữ lại» on «Khách liên hệ»: a lead that passed every check but came in past the website's hourly
 * ceiling. It is stored in «Thư rác» (status 'spam', is_spam true) with this mark, so the screen can
 * tell it from what the filter judged and a member can release it into the inbox.
 *
 *   is_held — true only from the moment SubmitForm holds the lead until any status change (a release
 *       included); the Trash keeps it, and «Hoàn tác» of a release sets it again.
 *
 * Expand-only: a constant default, so Postgres changes the catalog and rewrites no row, and the code
 * running before this deploy keeps working (it never names the column). Leads held before it exist as
 * 'new' with is_spam true and stay so: no backfill. No index: the mark is only read on the newest leads
 * of «Thư rác», already bounded on the status index. app_user's rights are on the whole table, so
 * nothing is granted here; RLS stays on site_id.
 *
 * The ALTER takes the table lock for an instant and gives up after 5s rather than queue the visitors'
 * form submissions behind it. A new column leaves PgBouncer holding plans of `select *`: restart it
 * after this runs (docs/runbooks/prod-deploy.md).
 *
 * down() drops the column: leads still held read as ordinary spam afterwards; none is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE form_submissions ADD COLUMN IF NOT EXISTS is_held boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE form_submissions DROP COLUMN IF EXISTS is_held');
    }
};
