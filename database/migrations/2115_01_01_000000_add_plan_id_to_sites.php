<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Every website carries the plan it is on, `sites.plan_id`, next to its customer's (`tenants.plan_id`).
 * This is the expand step only: nothing reads the column yet, so behaviour is unchanged. The customer's
 * plan stays the one source of truth; ChangeCustomerPlan writes both in one transaction (every website
 * of the customer, trashed ones included), ProvisionSite gives a new website its customer's plan, and
 * `tenancy:backfill-site-plans` fills the websites that existed before (a release one-off). A later
 * change moves the readers over and then drops what is no longer needed (the contract step).
 *
 *   plan_id — nullable bigint (a customer on no plan has websites on no plan), a foreign key to
 *       plans ON DELETE RESTRICT: deleting a plan must never silently take it away from a paying
 *       website (tenants.plan_id, by contrast, is SET NULL). The only plan delete in the app,
 *       PlatformPlans::discardCopy, already refuses a plan anyone is on, and now looks at websites
 *       too; the key makes the database refuse any other delete (SQLSTATE 23503).
 *
 * `sites` is a platform-wide table (list D6: no site_id, no RLS; it is the tenant key source). No
 * policy is added: who may write the column is held by tests/Arch/SitePlanWriterTest.php (single
 * writers) instead.
 *
 * Grants: the app role's rights are on whole tables (0000_01_01_000100), and a column added to a table
 * carries them, so app_user reads and writes plan_id with nothing granted here.
 *
 * Locks: every request reads `sites` (the domain lookup), and ADD COLUMN takes its ACCESS EXCLUSIVE
 * lock. The column (nullable, no default: metadata only on PG17, no rewrite) and the key (NOT VALID:
 * no scan, it checks every write from now on) go in one short transaction that waits at most
 * $lockWait for its locks, so it never queues requests behind a long query for more than that; a wait
 * that runs out is retried ($attempts in all, $pause apart) and then stops the run, re-runnable (both
 * steps are guarded). The index on the column and VALIDATE come in 2115_01_01_000100, outside any
 * transaction, so no `select *` on sites fails on a cached plan while they run.
 *
 * Expand-only; down() drops the key, then the column (the values are copies of tenants.plan_id, so
 * nothing is lost).
 */
return new class extends Migration
{
    /** Each step opens its own short transaction (with its lock wait), so a lock timeout can be retried. */
    public $withinTransaction = false;

    private const string FOREIGN_KEY = 'sites_plan_id_foreign';

    /** How long a step waits for its table locks. A test may shorten it. */
    public string $lockWait = '3s';

    /** How many times a step that ran out of lock wait is tried in all. */
    public int $attempts = 5;

    /** Microseconds between two tries. */
    public int $pause = 2_000_000;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->briefly('adding sites.plan_id', function (): void {
            DB::statement('ALTER TABLE sites ADD COLUMN IF NOT EXISTS plan_id bigint NULL');

            if (! $this->foreignKeyExists()) {
                DB::statement('ALTER TABLE sites ADD CONSTRAINT '.self::FOREIGN_KEY.' FOREIGN KEY (plan_id) REFERENCES plans (id) ON DELETE RESTRICT NOT VALID');
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->briefly('dropping sites.plan_id', function (): void {
            DB::statement('ALTER TABLE sites DROP CONSTRAINT IF EXISTS '.self::FOREIGN_KEY);
            DB::statement('ALTER TABLE sites DROP COLUMN IF EXISTS plan_id');
        });
    }

    private function foreignKeyExists(): bool
    {
        return DB::selectOne("SELECT 1 FROM pg_constraint WHERE conrelid = 'sites'::regclass AND conname = ?", [self::FOREIGN_KEY]) !== null;
    }

    /**
     * One step in its own transaction with a short lock wait. A wait that runs out (SQLSTATE 55P03)
     * rolls the step back whole and tries again; after the last try the run stops with what to do.
     */
    private function briefly(string $step, Closure $work): void
    {
        for ($try = 1; ; $try++) {
            try {
                DB::transaction(function () use ($work): void {
                    DB::select('SELECT set_config(?, ?, true)', ['lock_timeout', $this->lockWait]);
                    $work();
                });

                return;
            } catch (QueryException $e) {
                if ($e->getCode() !== '55P03') {
                    throw $e;
                }
                if ($try >= $this->attempts) {
                    throw new RuntimeException(sprintf(
                        'sites.plan_id: lock timeout (55P03) while %s, %d time(s) in a row: another transaction held sites or plans for more than %s each time. '
                        .'Nothing was changed by this step. Run the migration again when traffic is quieter; to see what held it: '
                        ."SELECT pid, state, xact_start, left(query, 80) FROM pg_stat_activity WHERE xact_start < now() - interval '3 seconds' ORDER BY xact_start.",
                        $step,
                        $try,
                        $this->lockWait,
                    ), 0, $e);
                }
                usleep($this->pause);
            }
        }
    }
};
