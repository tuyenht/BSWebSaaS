<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The day the customer of a past due plan is told it ends unless its renewal is paid, kept on the
 * subscription so that a plan never ends unpaid before a day its customer was told
 * (Billing\Actions\RollPeriod):
 *
 *   ends_unpaid_at     — the day promised when the customer was told the plan is past due, whatever
 *                        config/billing.php says later; a reminder that goes out late moves it later. The plan
 *                        ends some days after it, once staff have had the time to confirm a transfer made
 *                        before it. When the customer cannot pay from that day on it is taken back (NULL), and
 *                        a new one is promised once they can; NULL on a past due plan: no day is promised, and
 *                        it does not end unpaid.
 *   ending_reminded_at — when the mail that gives the notice of that day was put on the queue: the reminder,
 *                        or the first mail when that one is close enough to the day to stand for it. NULL: that
 *                        mail is still to come, and the plan does not end before it.
 *
 * The CHECK holds both to a past due plan, the reminder only beside a promised day: a plan renewed, stopped
 * or ended carries neither, so a day promised for one period can never end a later one. Every write that
 * takes a plan out of past due clears them in the same UPDATE. A promised plan can then only be moved by
 * code that knows the columns: rolling the release back runs down() too, or the code before it could not
 * renew a plan already promised a day.
 *
 * Expand-only: two nullable columns with no default, so Postgres changes the catalog and rewrites no row;
 * the CHECK is added with them and reads the table once (one row per paying website) under the same lock.
 * The guard of 2121/2127 (billing_subscription_guard) lets both be written while the plan runs and, by its
 * rule for ended subscriptions, never after. No index: billing:roll walks subscriptions_renewal_index
 * (running plans whose period is over) and reads the two columns on the rows it meets.
 *
 * app_user may UPDATE named columns of this table only, so the two are granted here. The ALTER gives up
 * after 5 s rather than queue the billing writers behind it. New columns leave PgBouncer holding plans of
 * `select *`: restart it after this runs (docs/runbooks/prod-deploy.md).
 *
 * down() drops both columns, and with them the CHECK and the grant: promised days are lost (their Audit
 * lines stay), the plans stay past due.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::unprepared(<<<'SQL'
            ALTER TABLE public.subscriptions
                ADD COLUMN ends_unpaid_at timestamptz NULL,
                ADD COLUMN ending_reminded_at timestamptz NULL,
                ADD CONSTRAINT subscriptions_unpaid_end_check CHECK (
                    (ends_unpaid_at IS NULL AND ending_reminded_at IS NULL) OR (status = 'past_due' AND ends_unpaid_at IS NOT NULL)
                );
            DO $do$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
                    GRANT UPDATE (ends_unpaid_at, ending_reminded_at) ON public.subscriptions TO app_user;
                END IF;
            END
            $do$;
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            ALTER TABLE public.subscriptions
                DROP CONSTRAINT IF EXISTS subscriptions_unpaid_end_check,
                DROP COLUMN IF EXISTS ending_reminded_at,
                DROP COLUMN IF EXISTS ends_unpaid_at
            SQL);
    }
};
