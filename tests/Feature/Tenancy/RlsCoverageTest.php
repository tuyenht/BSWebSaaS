<?php

use Illuminate\Support\Facades\DB;

/*
 * Gate #1 — self-maintaining RLS guardrail (design.md §5 / D6). The invariant: ANY
 * table with a site_id column IS a tenant table and therefore MUST have RLS enabled
 * + FORCE + at least one policy. This is data-driven, so every future content/commerce
 * table is covered automatically — a forgotten RLS on a new tenant table fails CI here.
 */

/*
 * GLOBAL tables that legitimately carry a site_id column but are NOT RLS-protected
 * (documented exceptions, design.md §17 D6). One list for both checks below, so they cannot drift:
 *   • domains — the host resolver reads it BEFORE any tenant context exists.
 *   • roles / model_has_roles / model_has_permissions — RBAC authz metadata
 *     resolved during auth (outside any tenant tx), scoped IN-APP by the
 *     spatie team key (= site_id); platform rows use sentinel site_id 0.
 *   • audit_logs — append-only platform trail; best-effort writes may have
 *     no tenant context, operators need cross-site visibility. Its monthly
 *     tables (partitions of it) are the same table.
 *   • reserved_site_codes — the platform's list of names no website code may be;
 *     site_id only records which website owned an old media folder, read by the
 *     media key trigger; the application role may only read it.
 *   • subscriptions — what a customer pays for (signed by the owner 08/12/2026 16:11, the audit_logs
 *     pattern, billing-pricing-spec §12.7 c): written by Billing on the platform host with no website
 *     context, site_id NULL for an account's AI pack. Only the Billing module names the table
 *     (tests/Arch/BillingMoneyTablesChokepointTest.php); the website-side reader filters site_id
 *     itself; no endpoint takes its bigint id.
 *   • billing_checkouts — each collection of money (the same signed exception and compensations as
 *     subscriptions): written by Billing on the platform host, site_id NULL for an account's top-up;
 *     endpoints take its ulid or order code, never its bigint id.
 *   • trial_claims — one free trial per person, platform-wide (issue #1312): written by the sign-up on
 *     the platform's sign-up host with no website context; site_id only records which trial website a
 *     claim started (SET NULL when it is deleted). A row holds an HMAC, never an email or phone. Only
 *     the Billing module names the table (BillingMoneyTablesChokepointTest), through
 *     Billing\Support\TrialClaims; no endpoint takes its id. Its companion trial_claim_keys (one check
 *     value per key version, created by the same migration) has no site_id, so neither check reads it.
 *   • abuse_reports — what visitors reported about a free-trial website: the platform's data, written on the
 *     sign-up host with no website context; site_id only records which website it is about (SET NULL when
 *     it is deleted). A tenant policy would let the website's owner read who reported it. Only the
 *     Signup module names the table (tests/Arch/AbuseReportsTableTest.php); no endpoint takes its id.
 *   • ai_topup_requests — customers' requests for more AI words or images: the staff read and close every
 *     website's on the console with no website context. Only the Billing module names the table
 *     (BillingMoneyTablesChokepointTest); the customer's side is read by Billing\Support\AiTopupRequests, which
 *     takes the website from the context and asks for settings.manage and billing.manage there; endpoints take its
 *     ulid, never its bigint id.
 */
const RLS_EXEMPT_SITE_ID_TABLES = [
    'domains', 'roles', 'model_has_roles', 'model_has_permissions', 'audit_logs', 'reserved_site_codes',
    'subscriptions', 'billing_checkouts', 'trial_claims', 'abuse_reports',
    'ai_topup_requests',
];

/** The tables with a site_id column, outside the exceptions, that match $condition (SQL on pg_class c). */
function siteIdTablesWhere(string $condition): array
{
    $exempt = implode(', ', array_fill(0, count(RLS_EXEMPT_SITE_ID_TABLES), '?'));

    return array_map(fn ($r) => $r->relname, DB::select(<<<SQL
        select c.relname
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace
        where n.nspname = 'public'
          and c.relkind = 'r'
          and c.relname not in ({$exempt})
          and not exists (select 1 from pg_inherits i where i.inhrelid = c.oid and i.inhparent = to_regclass('public.audit_logs'))
          and exists (
            select 1 from information_schema.columns col
            where col.table_schema = 'public'
              and col.table_name = c.relname
              and col.column_name = 'site_id'
          )
          and ({$condition})
        order by c.relname
    SQL, RLS_EXEMPT_SITE_ID_TABLES));
}

it('enforces RLS + FORCE on every table that has a site_id column', function (): void {
    expect(siteIdTablesWhere('c.relrowsecurity = false or c.relforcerowsecurity = false'))->toBe([]);
});

it('has at least one isolation policy on every tenant table', function (): void {
    expect(siteIdTablesWhere('not exists (select 1 from pg_policy p where p.polrelid = c.oid)'))->toBe([]);
});

it('still sees the tables it checks, and each exception exists', function (): void {
    $tables = DB::table('pg_tables')->where('schemaname', 'public')->whereIn('tablename', RLS_EXEMPT_SITE_ID_TABLES)->pluck('tablename')->all();
    sort($tables);
    $listed = RLS_EXEMPT_SITE_ID_TABLES;
    sort($listed);

    expect(siteIdTablesWhere('true'))->toContain('entries', 'media')
        ->and($tables)->toBe($listed);
});
