<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The account that owns a customer, `tenants.owner_user_id` (COUNCIL item J on issue #1312: set at
 * sign-up; customer-wide actions are the owner's). The column and its index (tenants_owner_user_id_index,
 * 2044) already exist; this change makes the database hold it to a real account and gives the
 * customers that exist an owner.
 *
 * A foreign key in all but name, kept by two triggers instead of a FOREIGN KEY constraint. The test
 * suite empties `users` with TRUNCATE … CASCADE after seeding its customers and websites (40-odd
 * files); a key from tenants to users would make that cascade empty tenants, sites and every
 * website's rows too. The same reason keeps reserved_site_codes.site_id a trigger, not a key (2097).
 * TRUNCATE fires no delete trigger; nothing in the application truncates.
 *  - tenants_owner_user_exists (BEFORE INSERT OR UPDATE OF owner_user_id, for a value that is not
 *    NULL): the account must exist. Its row is locked FOR KEY SHARE, as a foreign key check locks
 *    it, so it cannot be deleted before the writer commits. Refused with SQLSTATE 23503.
 *  - users_release_customer_ownership (AFTER DELETE on users, once per statement): the customers
 *    those accounts owned lose their owner (ON DELETE SET NULL). Accounts are never deleted today;
 *    this keeps the rule for the day they are. The lookup uses tenants_owner_user_id_index.
 *
 * Then, in the same transaction:
 *  1. an owner that is not an account (written before the check existed) is cleared, so the step
 *     below can give that customer a real one;
 *  2. a customer with no owner gets one only where the account is beyond doubt. The candidates are the
 *     accounts holding the website role `owner` (a role not in the trash) on the customer's first
 *     website still in use (lowest id, not in the trash): the accounts Provisioning\Support\FirstOwner
 *     reads. The owner is the one candidate who is a member of the customer (tenant_users, which
 *     provisioning writes for the account it gives the website), when exactly one is, whether that
 *     candidate is alone or among several: an agency or staff account given the owner role is no
 *     member, and a sole owner who is no member of the customer is no proof either. Anything else (no
 *     candidate, a sole candidate who is no member, several members, no member among several, no
 *     website in use) keeps NULL: the lowest id is no proof, and a wrong owner set here would never
 *     be corrected by a re-run.
 *     A NULL owner is what the application already handles: the platform's customer list and customer
 *     page show «Chưa có» (admin.customers_none) and search finds the customer by its own name only;
 *     no other code reads the column yet. An owner already set is never changed, so a second run
 *     writes nothing.
 *
 * Size: one row per customer (about 10,000 at the target), so the backfill is one short UPDATE;
 * read the role tables through their site_id indexes.
 *
 * Locks: users, then tenants, in SHARE ROW EXCLUSIVE (what creating their triggers takes anyway):
 * reads of both go on, writes wait until this commits. Waits at most 5s for each; a wait that runs out
 * rolls everything back, and the migration can be run again.
 *
 * Expand-only. down() drops the two triggers and their functions; the owners written stay (the column
 * is older than this change, and they are right).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE public.users IN SHARE ROW EXCLUSIVE MODE');
            DB::statement('LOCK TABLE public.tenants IN SHARE ROW EXCLUSIVE MODE');

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.tenants_owner_user_exists() RETURNS trigger
                LANGUAGE plpgsql AS $fn$
                BEGIN
                    -- locked as a foreign key check locks it: the account cannot be deleted before this commits
                    PERFORM 1 FROM public.users WHERE id = NEW.owner_user_id FOR KEY SHARE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'tenants.owner_user_id: there is no account %', NEW.owner_user_id
                            USING ERRCODE = 'foreign_key_violation', TABLE = 'tenants', COLUMN = 'owner_user_id',
                                  CONSTRAINT = 'tenants_owner_user_exists';
                    END IF;
                    RETURN NEW;
                END
                $fn$;

                CREATE OR REPLACE TRIGGER tenants_owner_user_exists
                    BEFORE INSERT OR UPDATE OF owner_user_id ON public.tenants
                    FOR EACH ROW WHEN (NEW.owner_user_id IS NOT NULL)
                    EXECUTE FUNCTION public.tenants_owner_user_exists();

                CREATE OR REPLACE FUNCTION public.users_release_customer_ownership() RETURNS trigger
                LANGUAGE plpgsql AS $fn$
                BEGIN
                    UPDATE public.tenants SET owner_user_id = NULL WHERE owner_user_id IN (SELECT id FROM gone);
                    RETURN NULL;
                END
                $fn$;

                CREATE OR REPLACE TRIGGER users_release_customer_ownership
                    AFTER DELETE ON public.users
                    REFERENCING OLD TABLE AS gone
                    FOR EACH STATEMENT
                    EXECUTE FUNCTION public.users_release_customer_ownership();

                UPDATE public.tenants t SET owner_user_id = NULL
                WHERE t.owner_user_id IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM public.users u WHERE u.id = t.owner_user_id);
                SQL);

            DB::update(<<<'SQL'
                WITH first_site AS (
                    SELECT DISTINCT ON (s.tenant_id) s.tenant_id, s.id AS site_id
                    FROM public.sites s
                    WHERE s.deleted_at IS NULL
                    ORDER BY s.tenant_id, s.id
                ), candidates AS (
                    SELECT DISTINCT f.tenant_id, m.model_id AS user_id,
                           EXISTS (SELECT 1 FROM public.tenant_users tu WHERE tu.tenant_id = f.tenant_id AND tu.user_id = m.model_id) AS member
                    FROM first_site f
                    JOIN public.model_has_roles m ON m.site_id = f.site_id AND m.model_type = ?
                    JOIN public.roles r ON r.id = m.role_id
                    JOIN public.users u ON u.id = m.model_id
                    WHERE r.site_id = f.site_id
                      AND r.name = 'owner'
                      AND r.deleted_at IS NULL
                ), picked AS (
                    SELECT tenant_id,
                           -- alone or among several, only a member of the customer is proof
                           CASE WHEN count(*) FILTER (WHERE member) = 1 THEN min(user_id) FILTER (WHERE member)
                           END AS user_id
                    FROM candidates
                    GROUP BY tenant_id
                )
                UPDATE public.tenants t SET owner_user_id = p.user_id
                FROM picked p
                WHERE p.tenant_id = t.id
                  AND t.owner_user_id IS NULL
                  AND p.user_id IS NOT NULL
                SQL, [User::class]);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS users_release_customer_ownership ON public.users;
                DROP FUNCTION IF EXISTS public.users_release_customer_ownership();
                DROP TRIGGER IF EXISTS tenants_owner_user_exists ON public.tenants;
                DROP FUNCTION IF EXISTS public.tenants_owner_user_exists();
                SQL);
        });
    }
};
