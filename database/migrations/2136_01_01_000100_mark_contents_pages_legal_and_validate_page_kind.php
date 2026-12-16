<?php

declare(strict_types=1);

use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The second half of 2136_01_01_000000 (entries.page_kind). No column change here.
 *
 *  1. Every page that already draws the layout with a table of contents (template_override =
 *     'page-toc', set before the kind existed) becomes a legal text, the kind whose layout that is,
 *     so it looks the same once the layout follows the kind. Pages in the trash too: a restore keeps
 *     the layout. template_override is left as it is (code from before this release reads it), and so
 *     is updated_at: a mapping is not an edit. The rows are walked by id in chunks, each chunk its own
 *     short transaction, so no long-held row locks; `page_kind IS NULL` makes a repeated run a no-op.
 *     Today this matches a handful of pages; the walk reads entries once.
 *  2. VALIDATE CONSTRAINT entries_page_kind_check: reads entries once under SHARE UPDATE EXCLUSIVE,
 *     which lets reads and writes through. Every row is NULL or a page marked in step 1, so nothing
 *     can fail. Validating a validated constraint does nothing.
 *
 * Outside a transaction (each chunk and the VALIDATE commit on their own); each step gives up on a
 * lock after 3s rather than queue requests behind it. down() puts no kind back to NULL on its own:
 * the column and the CHECK go with 2136_01_01_000000's down(), which keeps the legal pages' layout.
 */
return new class extends Migration
{
    /** Each chunk and the VALIDATE run in their own short transaction. */
    public $withinTransaction = false;

    private const int CHUNK = 1000;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->assertSeesEveryRow();

        $after = 0;
        do {
            $ids = [];
            foreach (DB::select(
                "SELECT id FROM entries WHERE id > ? AND type = 'page' AND template_override = 'page-toc' AND page_kind IS NULL ORDER BY id LIMIT ".self::CHUNK,
                [$after],
            ) as $row) {
                $ids[] = Cast::int(((array) $row)['id'] ?? 0);
            }
            if ($ids !== []) {
                $this->briefly(fn () => DB::update(
                    "UPDATE entries SET page_kind = 'legal' WHERE id = ANY(?::bigint[]) AND type = 'page' AND template_override = 'page-toc' AND page_kind IS NULL",
                    ['{'.implode(',', $ids).'}'],
                ));
                $after = (int) end($ids);
            }
        } while (count($ids) === self::CHUNK);

        $this->briefly(fn () => DB::statement('ALTER TABLE entries VALIDATE CONSTRAINT entries_page_kind_check'));
    }

    public function down(): void
    {
        // Nothing to undo here: 2136_01_01_000000's down() drops the column and the CHECK.
    }

    /**
     * Row-level security would hide every website's pages from a restricted role: the walk would find
     * nothing, VALIDATE would still pass, and every page with a table of contents would quietly lose it.
     */
    private function assertSeesEveryRow(): void
    {
        $role = DB::selectOne('SELECT rolsuper OR rolbypassrls AS sees_all FROM pg_roles WHERE rolname = current_user');

        if (! is_object($role) || ! property_exists($role, 'sees_all') || ($role->sees_all !== true && $role->sees_all !== 't')) {
            throw new RuntimeException(
                'Run this migration as the privileged role (php artisan migrate --database=pgsql_admin): '.
                'it must read every website\'s pages, which row-level security hides from other roles.'
            );
        }
    }

    /** One short transaction that gives up on a lock after 3s instead of queueing requests. */
    private function briefly(Closure $step): void
    {
        DB::transaction(function () use ($step): void {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            $step();
        });
    }
};
