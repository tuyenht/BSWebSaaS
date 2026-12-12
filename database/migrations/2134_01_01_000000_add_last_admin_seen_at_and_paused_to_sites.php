<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A free-trial website nobody has looked after for a while is paused (customer sign-up, decision H):
 *
 *   last_admin_seen_at — timestamptz, nullable, no default: when a member of the website last opened
 *       its admin, written at most once a day per website (Admin\Http\Middleware\RecordAdminVisit).
 *       Every website that exists when this runs gets now() (one UPDATE of every row, same
 *       transaction): nobody has been counted as visiting before this release, so counting from a
 *       website's creation would pause every free trial older than the idle days on the first night.
 *       NULL only for a website made later that no member has opened yet; the pause job then counts
 *       from its creation. No index: the daily job walks `sites` by id (keyset) and filters each batch;
 *       an index comes only if a measurement asks for one.
 *   sites_status_check — gains `paused`: a trial website idle past `trial.idle_pause_days`, set by the
 *       daily job (billing:pause-idle-trials) and lifted when its owner or an admin signs in. Separate
 *       from `suspended`, which only staff set and lift.
 *
 * `sites` is a platform-wide table (list D6: no site_id, no RLS). The app role's rights are on whole
 * tables, so app_user reads and writes the new column with nothing granted here.
 *
 * Locks: every request reads `sites` (the domain lookup), and both ALTERs take its ACCESS EXCLUSIVE
 * lock. The column add (nullable, no default: metadata only on PG17, no rewrite) and the CHECK swap
 * run in this migration's one short transaction; the CHECK is added NOT VALID (no scan: it checks every
 * write from now on). The backfill UPDATE then writes each row once (about 10,000 rows today) while
 * that lock is still held, so requests wait for the length of that one write. The wait for the lock gives up
 * after 3 s (SET LOCAL: this transaction only) rather than queue every request behind it; a run that
 * gives up changed nothing and is re-runnable (IF NOT EXISTS / DROP IF EXISTS). VALIDATE comes in
 * 2134_01_01_000100, in its own transaction, under a lock that blocks neither reads nor writes.
 *
 * A column is added: PgBouncer must be restarted after this file (cached `select *` plans).
 *
 * down() refuses while a website is paused (it says how many): that row would break the old CHECK.
 * It puts the old CHECK back (validated: no paused row is left) and drops the column, whose values
 * are only visit times.
 */
return new class extends Migration
{
    private const array STATUSES = ['provisioning', 'active', 'suspended', 'archived'];

    private const string ADDED = 'paused';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('ALTER TABLE sites ADD COLUMN IF NOT EXISTS last_admin_seen_at timestamptz NULL');
        $this->listStatuses([...self::STATUSES, self::ADDED]);
        // every website already here starts its idle days at this release, not at its creation
        DB::statement('UPDATE sites SET last_admin_seen_at = now() WHERE last_admin_seen_at IS NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $left = DB::table('sites')->where('status', self::ADDED)->count();
        if ($left > 0) {
            throw new RuntimeException("{$left} websites are paused: let their owners sign in, or set them back to active, then roll back.");
        }

        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->listStatuses(self::STATUSES);
        DB::statement('ALTER TABLE sites VALIDATE CONSTRAINT sites_status_check');
        DB::statement('ALTER TABLE sites DROP COLUMN IF EXISTS last_admin_seen_at');
    }

    /** @param list<string> $statuses */
    private function listStatuses(array $statuses): void
    {
        $list = implode(',', array_map(fn (string $status): string => "'{$status}'", $statuses));

        DB::statement('ALTER TABLE sites DROP CONSTRAINT IF EXISTS sites_status_check');
        DB::statement("ALTER TABLE sites ADD CONSTRAINT sites_status_check CHECK (status IN ({$list})) NOT VALID");
    }
};
