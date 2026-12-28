<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * In what capacity a version of a page or a post was saved, kept beside who saved it
 * (`entry_revisions.created_by`), so that the history goes on saying it whatever becomes of that person's
 * roles later (Cms\Support\SitePersonName::ofVersion):
 *
 *   by_platform — false: the author held a role on this website when the version was saved; true: only a
 *                 platform role; NULL: neither, no author (a loader, the scheduler), or not recorded.
 *
 * The versions saved before this column stay NULL: what their authors were at that moment is not known, and
 * their roles of today would be a guess. They are read by those roles, as they were. So is a version
 * saved by the code before it while a release is under way.
 *
 * Expand-only: one nullable column with no default, so Postgres changes the catalog and rewrites no row. The
 * ALTER gives up after 5 s rather than queue the editors' saves behind it. No index: nothing filters or sorts
 * by it. app_user may already write every column of this table. New columns leave PgBouncer holding plans of
 * `select *`: restart it after this runs (docs/runbooks/prod-deploy.md).
 *
 * down() drops the column; the versions and their authors stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE public.entry_revisions ADD COLUMN IF NOT EXISTS by_platform boolean NULL');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE public.entry_revisions DROP COLUMN IF EXISTS by_platform');
    }
};
