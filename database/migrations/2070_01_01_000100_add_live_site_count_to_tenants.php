<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `tenants.live_site_count`: how many websites of the customer are not in the trash (sites.deleted_at
 * IS NULL), for the customer list's «Nhiều website trước» (board 03), which sorts on it with an index
 * (next migration). Counting live on each page would read every website (ADR-18 forbids a live COUNT on
 * a big table), so the count is kept beside the customer.
 *
 * Kept by a trigger, not by the application: `sites` is written by several modules (provisioning, the
 * console, the trash), and a missed path would leave the count wrong. The trigger runs in the writer's
 * own transaction and sees every path:
 *  - sites_live_site_count, AFTER INSERT OR DELETE OR UPDATE OF tenant_id, deleted_at, FOR EACH ROW
 *    (a column list rules out transition tables, so it is per row; a statement changing many websites
 *    adds them one at a time to the same row, which it already holds);
 *  - the row counted before (OLD, when it was live) and after (NEW, when it is live) are compared: the
 *    customer the website left loses one, the customer it now counts for gains one; nothing when both
 *    are the same customer (a rename, or a change of deleted_at between two trash times). Create, move
 *    to the trash, restore, hand over to another customer and hard delete are all such pairs;
 *  - of two customers (a hand-over), the lower id is updated first, the order the nightly reconcile
 *    (customers:reconcile-site-counts) locks them in, so the two never wait on each other in a cycle;
 *  - lock order: the trigger holds the website row and then the customer row. An action that trashes,
 *    restores, moves or deletes a single website (none exists yet) must lock the customer first, as
 *    ChangeCustomerPlan does (the customer, then its websites), or it can deadlock with a plan change
 *    on the same customer (40P01);
 *  - a decrement stops at 0: a count that drifted low (a row written while the trigger was off) must
 *    never make a website delete fail on the CHECK below; the reconcile corrects it.
 * SECURITY INVOKER, like the other triggers here: the writer is app_user, which holds UPDATE on tenants
 * (the default privileges of the migration role), so the update runs with its rights. A customer deleted
 * for good takes its websites with it (ON DELETE CASCADE): their delete finds no row left to update.
 * TRUNCATE fires no delete trigger; nothing in the application truncates (the tests truncate tenants
 * and sites together).
 *
 * In one transaction, short (about 10,000 customers at the target):
 *  1. sites is locked SHARE ROW EXCLUSIVE first (what creating its trigger takes anyway: reads go on,
 *     website writes wait), so no website changes between the fill and the trigger; then tenants, by the
 *     column add (ACCESS EXCLUSIVE, metadata only on PostgreSQL 17: a constant default writes no row).
 *     Sites before tenants: a website write holds sites, then touches tenants (its foreign key check), so
 *     this order removes the foreign-key direction of the cycle. A deadlock is still possible with a
 *     concurrent reader of tenants that then writes sites; the deploy engine retries 40P01 as it does a
 *     lock timeout. Each lock waits at most 5 s; a wait that runs out (or a deadlock) rolls everything
 *     back, and the migration can be run again;
 *  2. the column, integer NOT NULL DEFAULT 0, and its CHECK (>= 0) NOT VALID: it holds every new row at
 *     once, the next migration validates the old ones outside this lock;
 *  3. the function and the trigger;
 *  4. the fill, on exactly the trigger's rule (sites with deleted_at IS NULL, per tenant_id, every
 *     customer, trashed ones too); a correlated count per customer on sites_tenant_id_live_index (2035).
 *     Only rows that differ are written, so a second run writes nothing.
 *
 * Expand-only. down() drops the trigger, the function, the CHECK and the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE public.sites IN SHARE ROW EXCLUSIVE MODE');
            DB::statement('ALTER TABLE public.tenants ADD COLUMN IF NOT EXISTS live_site_count integer NOT NULL DEFAULT 0');

            $check = DB::selectOne("SELECT 1 FROM pg_constraint WHERE conrelid = 'public.tenants'::regclass AND conname = 'tenants_live_site_count_check'");
            if ($check === null) {
                DB::statement('ALTER TABLE public.tenants ADD CONSTRAINT tenants_live_site_count_check CHECK (live_site_count >= 0) NOT VALID');
            }

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.sites_count_live_per_tenant() RETURNS trigger
                    LANGUAGE plpgsql
                    SET search_path = pg_catalog, pg_temp
                AS $fn$
                DECLARE
                    left_tenant bigint;  -- the customer the row counted for before (NULL: none)
                    came_tenant bigint;  -- the customer it counts for now (NULL: none)
                BEGIN
                    IF TG_OP <> 'INSERT' AND OLD.deleted_at IS NULL THEN
                        left_tenant := OLD.tenant_id;
                    END IF;
                    IF TG_OP <> 'DELETE' AND NEW.deleted_at IS NULL THEN
                        came_tenant := NEW.tenant_id;
                    END IF;
                    IF left_tenant IS NOT DISTINCT FROM came_tenant THEN
                        RETURN NULL;
                    END IF;
                    -- the lower customer id first, the order the reconcile locks them in
                    IF came_tenant IS NULL OR (left_tenant IS NOT NULL AND left_tenant < came_tenant) THEN
                        UPDATE public.tenants SET live_site_count = greatest(live_site_count - 1, 0) WHERE id = left_tenant;
                        IF came_tenant IS NOT NULL THEN
                            UPDATE public.tenants SET live_site_count = live_site_count + 1 WHERE id = came_tenant;
                        END IF;
                    ELSE
                        UPDATE public.tenants SET live_site_count = live_site_count + 1 WHERE id = came_tenant;
                        IF left_tenant IS NOT NULL THEN
                            UPDATE public.tenants SET live_site_count = greatest(live_site_count - 1, 0) WHERE id = left_tenant;
                        END IF;
                    END IF;
                    RETURN NULL;
                END
                $fn$;

                CREATE OR REPLACE TRIGGER sites_live_site_count
                    AFTER INSERT OR DELETE OR UPDATE OF tenant_id, deleted_at ON public.sites
                    FOR EACH ROW
                    EXECUTE FUNCTION public.sites_count_live_per_tenant();
                SQL);

            DB::update(<<<'SQL'
                UPDATE public.tenants t
                SET live_site_count = c.n
                FROM (
                    SELECT t2.id, (SELECT count(*)::int FROM public.sites s WHERE s.tenant_id = t2.id AND s.deleted_at IS NULL) AS n
                    FROM public.tenants t2
                ) c
                WHERE c.id = t.id AND t.live_site_count <> c.n
                SQL);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE public.sites IN SHARE ROW EXCLUSIVE MODE');
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS sites_live_site_count ON public.sites;
                DROP FUNCTION IF EXISTS public.sites_count_live_per_tenant();
                ALTER TABLE public.tenants DROP CONSTRAINT IF EXISTS tenants_live_site_count_check;
                ALTER TABLE public.tenants DROP COLUMN IF EXISTS live_site_count;
                SQL);
        });
    }
};
