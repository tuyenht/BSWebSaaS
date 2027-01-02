<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An export may also take out the website's library of pictures, alone (`media`) or beside its content
 * (`site`). A library is too big for one file, so such an export is several, made one after the other:
 *
 *  - next_media_id: the last picture already packed; the next file begins after it. No foreign key: it is a
 *    place in the order of ids, still right once that picture is deleted, where SET NULL would begin again
 *    from the first one and CASCADE would delete the export.
 *  - last_media_id: the last picture the library held when the first file was begun; the export ends there. One
 *    added while it is made would be counted beyond the total, and could bear the name of one deleted since.
 *    No foreign key, as above.
 *  - files: one entry for each finished file, in order, `{"bytes": …, "pictures": …}`; null for an export of
 *    the content, which is one file. The objects are named by storage_key and a file's place in the list.
 *  - attempt: which try of the next file the export waits for or is at. The word that a worker died may come
 *    after the same file was queued again, and only this tells whose end it is.
 *  - unanswered: how many pictures in a row, up to the last one packed, the store gave no answer for. One that
 *    went down may do so across two files, which are two jobs.
 *  - worked_at: the last sign of work, so the sweep can tell an export that goes on from one that is lost.
 *
 * Columns that are nullable or have a constant default, and a wider CHECK, added NOT VALID: no row is read or
 * rewritten and the lock lasts an instant; lock_timeout keeps it from queueing requests. The next migration validates.
 *
 * down() deletes the rows of the two new scopes: the older CHECK refuses them, and the older code would offer
 * a library as the website's content. Nothing names their objects afterwards, so let them end and be
 * deleted by `exports:sweep` first.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            ALTER TABLE site_exports
                ADD COLUMN IF NOT EXISTS next_media_id bigint NULL,
                ADD COLUMN IF NOT EXISTS last_media_id bigint NULL,
                ADD COLUMN IF NOT EXISTS files jsonb NULL,
                ADD COLUMN IF NOT EXISTS attempt smallint NOT NULL DEFAULT 1,
                ADD COLUMN IF NOT EXISTS unanswered smallint NOT NULL DEFAULT 0,
                ADD COLUMN IF NOT EXISTS worked_at timestamptz NULL,
                DROP CONSTRAINT IF EXISTS site_exports_scope_check,
                ADD CONSTRAINT site_exports_scope_check CHECK (scope IN ('content', 'media', 'site')) NOT VALID
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement("DELETE FROM site_exports WHERE scope <> 'content'");
        DB::statement(<<<'SQL'
            ALTER TABLE site_exports
                DROP CONSTRAINT IF EXISTS site_exports_scope_check,
                ADD CONSTRAINT site_exports_scope_check CHECK (scope IN ('content')),
                DROP COLUMN IF EXISTS next_media_id,
                DROP COLUMN IF EXISTS last_media_id,
                DROP COLUMN IF EXISTS files,
                DROP COLUMN IF EXISTS attempt,
                DROP COLUMN IF EXISTS unanswered,
                DROP COLUMN IF EXISTS worked_at
            SQL);
    }
};
