<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a page is («Loại trang», the page editor's board): entries.page_kind varchar(20) NULL, one of
 * home, standard, about, service, contact, legal (App\Modules\Cms\Enums\PageKind). The page's layout
 * follows it (a legal text draws the layout with a table of contents, every other page the plain
 * one); NULL is a plain page, so no existing row needs a value for the code to read it.
 *
 * entries_page_kind_check (D13, varchar + CHECK): a value is one of the six, and only a page carries
 * one. A kind means nothing on a post (its layout comes from its category and its own variant), and
 * nothing turns a post into a page or back, so the CHECK keeps a stray value from ever being read.
 * Added NOT VALID here: the column is new, every row is NULL and nothing can fail, but a plain ADD
 * CONSTRAINT would scan entries under the ACCESS EXCLUSIVE lock every storefront read waits behind.
 * 2136_01_01_000100 marks the pages that already draw the contents layout as legal texts, then
 * validates it under a lock that lets reads and writes through.
 *
 * No index: no list filters or sorts pages by kind yet (the «Trang» list filters by template). One
 * comes, CONCURRENTLY and led by site_id, with the screen that asks for it.
 *
 * Expand-only: a nullable column with no default is a catalog change on PG17, no row is rewritten.
 * RLS is unchanged (same table, policies on site_id); the app role's rights are on the whole table,
 * so app_user reads and writes the column with nothing granted here. template_override stays as it
 * is: code from before this release still reads it.
 *
 * Locks: one short transaction that gives up on the table lock after 5s rather than queue requests
 * behind it. Guarded (IF [NOT] EXISTS, the constraint looked up first), so it can be run again.
 * A column is added: PgBouncer must be restarted after this file (cached `select *` plans).
 *
 * down() gives every legal page that names no layout of its own the contents layout in
 * template_override, so the code from before this release keeps drawing it as before, then drops
 * the CHECK and the column. The other kinds are lost (they changed no layout).
 */
return new class extends Migration
{
    private const string CHECK = 'entries_page_kind_check';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('ALTER TABLE entries ADD COLUMN IF NOT EXISTS page_kind varchar(20) NULL');
            if (! $this->hasConstraint()) {
                DB::statement('ALTER TABLE entries ADD CONSTRAINT '.self::CHECK
                    ." CHECK (page_kind IS NULL OR (type = 'page' AND page_kind IN ('home', 'standard', 'about', 'service', 'contact', 'legal'))) NOT VALID");
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            if ($this->hasColumn()) {
                DB::statement("UPDATE entries SET template_override = 'page-toc' WHERE page_kind = 'legal' AND type = 'page' AND template_override IS NULL");
            }
            DB::statement('ALTER TABLE entries DROP CONSTRAINT IF EXISTS '.self::CHECK);
            DB::statement('ALTER TABLE entries DROP COLUMN IF EXISTS page_kind');
        });
    }

    private function hasColumn(): bool
    {
        return DB::selectOne(
            "select 1 as found from information_schema.columns where table_schema = current_schema() and table_name = 'entries' and column_name = 'page_kind'",
        ) !== null;
    }

    private function hasConstraint(): bool
    {
        return DB::selectOne(
            "select 1 as found from pg_constraint where conname = ? and conrelid = 'entries'::regclass",
            [self::CHECK],
        ) !== null;
    }
};
