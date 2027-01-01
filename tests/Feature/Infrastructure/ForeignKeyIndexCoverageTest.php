<?php

use Illuminate\Support\Facades\DB;

/*
 * Deleting a parent row makes Postgres find its children with `WHERE <fk column> = $1`:
 * CASCADE deletes them, SET NULL updates them. That lookup carries no site_id and bypasses RLS,
 * so only an index LEADING with the foreign-key column serves it. With the column second, as in
 * our site_id-first `(site_id, fk)` indexes, it scans every site's rows inside the deleting
 * request's transaction (measured 28/09 on 5M rows: 316 ms per lookup, 0.06 ms with the index).
 * Data-driven like RlsCoverageTest, so every future foreign key is checked.
 *
 * An index counts when it is a valid btree or hash index (a BRIN one still reads most of the table)
 * that leads with a key column other than site_id, or with all of the key's columns: for a
 * composite `(site_id, x)` key, `(site_id, x, …)` counts while `(site_id, y)` would scan the whole
 * site. It is either not partial or partial on exactly `<first column> IS NOT NULL`, which the
 * lookup's `=` implies.
 */

it('gives every foreign key an index that its parent-delete lookup can use', function (): void {
    // Parents that are never hard-deleted, so Postgres never looks up their children: keys never
    // change, and only deleting the parent row triggers the lookup. Checked 28/09: no forceDelete,
    // delete() or DELETE FROM in app/ reaches these tables. Giving one of them a hard-delete path
    // means indexing its children and removing them here.
    $neverHardDeleted = [
        // Accounts are never deleted; an account-erasure flow must index these first.
        'users' => [
            'entries.assigned_to', 'entries.author_id', 'entry_drafts.assigned_to',
            'entry_drafts.created_by', 'entry_drafts.updated_by', 'entry_revisions.created_by',
            'invitations.accepted_user_id', 'invitations.invited_by', 'media.deleted_by', 'site_notifications.user_id',
            'site_features.set_by', 'site_profiles.updated_by', 'site_settings.updated_by',
            'tenant_history.actor_user_id', 'tenant_users.user_id', 'workflow_log.actor_id',
            'workflow_log.assigned_to',
            // who made an AI platform row (a staff account; the audit log holds the same)
            'ai_eval_runs.approved_by', 'ai_eval_runs.run_by', 'ai_fx_rates.created_by',
            'ai_model_prices.created_by', 'ai_plan_economics.created_by', 'ai_providers.second_org_ack_by',
            // who set or cancelled a catalog price, cost or discount, or approved a catalog text (staff)
            'billing_discount_rules.cancelled_by', 'billing_discount_rules.created_by', 'billing_item_costs.created_by',
            'billing_item_prices.cancelled_by', 'billing_item_prices.created_by', 'billing_item_translations.approved_by',
            // who opened a checkout and who resolved its item in the staff queue of money to handle by hand
            'billing_checkouts.attention_resolved_by', 'billing_checkouts.created_by',
            // who created, last changed, submitted, decided or stopped a promotion, listed a customer or gave a use back (staff)
            'billing_promotion_accounts.added_by', 'billing_promotion_reversals.created_by', 'billing_promotions.created_by',
            'billing_promotions.decided_by', 'billing_promotions.stopped_by', 'billing_promotions.submitted_by', 'billing_promotions.terms_by',
            // who marked an e-invoice issued, who corrected what was typed, and who withdrew a request (staff)
            'einvoices.corrected_by', 'einvoices.issued_by', 'einvoices.withdrawn_by',
            // who recorded and who resolved a payment to handle by hand (staff)
            'billing_attention_items.created_by', 'billing_attention_items.resolved_by',
            // who published a cookie notice version (staff)
            'consent_notices.published_by',
            // who asked for more AI words or images, and the staff who handled it
            'ai_topup_requests.handled_by', 'ai_topup_requests.requested_by',
            // whose content an earlier version of the header and footer is
            'site_chrome_versions.saved_by',
            // who started an import run
            'import_runs.started_by_id',
            // who let an outside application work in a website, and who stopped it; whose one-time code it is
            // (minutes long, purged)
            'mcp_grants.revoked_by_id', 'mcp_grants.user_id', 'oauth_auth_codes.user_id',
        ],
        // Soft-deleted only.
        'sites' => ['form_fields.site_id', 'form_submission_files.site_id', 'mediables.site_id', 'site_profile_translations.site_id'],
        'tenants' => ['ai_topup_requests.tenant_id', 'sites.tenant_id'],
        // Dated prices are append-only: app_user has no DELETE on billing_item_prices, no code in app/
        // deletes one (checked 11/12), and their item cannot be deleted while it has one (RESTRICT).
        'billing_item_prices' => ['subscriptions.price_id'],
        // Reference catalogs: synced or imported, never deleted.
        'permissions' => ['model_has_permissions.permission_id'],
        'provinces' => ['site_profiles.province_id'],
        'wards' => ['site_profiles.ward_id'],
        // InstantiateWorkflow replaces a workflow's states and transitions, never the workflow.
        'workflows' => ['workflow_log.workflow_id'],
    ];

    // Hard-deleted parents whose children are a handful of rows per site, so an index led by
    // site_id already bounds the lookup: unique (site_id, region_key, locale) allows one menu
    // assignment per theme region and locale.
    $fewRowsPerSite = [
        'menus' => ['menu_assignments.site_id,menu_id'],
    ];

    $expected = [];
    foreach (array_merge_recursive($neverHardDeleted, $fewRowsPerSite) as $parent => $children) {
        foreach ($children as $child) {
            $expected[] = "{$child} -> {$parent}";
        }
    }

    $uncovered = array_map(fn ($row) => $row->fk, DB::select(<<<'SQL'
        select c.relname || '.' || (
                   select string_agg(a.attname, ',' order by k.ord)
                   from unnest(con.conkey) with ordinality as k(attnum, ord)
                   join pg_attribute a on a.attrelid = con.conrelid and a.attnum = k.attnum
               ) || ' -> ' || p.relname as fk
        from pg_constraint con
        join pg_class c on c.oid = con.conrelid
        join pg_class p on p.oid = con.confrelid
        join pg_namespace n on n.oid = c.relnamespace
        where con.contype = 'f'
          and n.nspname = 'public'
          and not exists (
              select 1
              from pg_index i
              join pg_class ic on ic.oid = i.indexrelid
              join pg_am am on am.oid = ic.relam
              join pg_attribute lc on lc.attrelid = i.indrelid and lc.attnum = i.indkey[0]
              where i.indrelid = con.conrelid
                and i.indisvalid
                and am.amname in ('btree', 'hash')
                and i.indkey[0] = any (con.conkey)
                and (lc.attname <> 'site_id'
                     or (i.indnkeyatts >= cardinality(con.conkey)
                         and (i.indkey::int2[])[0:cardinality(con.conkey) - 1] @> con.conkey))
                and (i.indpred is null
                     or pg_get_expr(i.indpred, i.indrelid) = format('(%s IS NOT NULL)', quote_ident(lc.attname)))
          )
    SQL));

    sort($expected);
    sort($uncovered);

    expect($uncovered)->toBe(
        $expected,
        'Index each new foreign key (lead with its columns; partial IS NOT NULL when nullable), '
        .'or list it above with the reason it needs none.',
    );
});
