# Release file: prod da130b88 → d403981f (main on 18/12, the merge of #1735). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/da130b88-d403981f.sh
# Runs after af61f4d6-80fbc362.sh AND after the Caddy-only step plans/tools/deploy-caddy-rel69-261218.sh, which
# moves prod 80fbc362 → da130b88 (#1747: docker/caddy/Caddyfile, a server-class path the engine stops on,
# deploy.sh:176, :192; runbook docs/runbooks/prod-deploy.md:175) and recreates only Caddy. Step 0 stops unless
# prod is at da130b88. The same window: the Caddy step first, then this file (#1747's note: it ships with #1748).
# Range (release 69; 21 commits, `git log da130b88..d403981f`):
#   feat(cms): legal documents carry their number, dates, issuer and validity (#1729): migration 2139 (below);
#     the «Văn bản» section is content_sections key legal_documents (LegalDocumentSection.php:21), turned on by
#     sections.legal_documents; a published post of the section must be complete (LegalDocumentPublication.php:33).
#   fix(bot-check): Turnstile only on the platform's own hosts, with per-site ceilings (#1748): the sign-in page
#     (LoginTurnstile.php:31) and the lead form (FormComponent.php:91) ask TurnstileHosts::covers (TurnstileHosts.php:19),
#     so a customer's own domain prints no widget (class="cf-turnstile": turnstile-field.blade.php:26,
#     sections/form.blade.php:285). The per-site ceilings give back counts through LimiterGiveBack, atomic only on the
#     Redis store (LimiterGiveBack.php:14-18, :46-48; cache.limiter is not set in config/cache.php, so the default
#     store): step 0 stops unless cache.default is redis.
#   fix(tracking,forms): the free trial cannot use tracking tools or mail form notices to strangers (#1766):
#     catalog key tracking.integrations (FeatureRegistry.php:151, default false; billing-catalog.json trial_overrides
#     false); three one-offs before the reload, as the PR's release notes give them (below). New config keys with
#     defaults (config/forms.php:46, :47, :51): ENV_DEFAULT_OK, no prod .env change.
#   feat(admin): Tổng quan figure cards on per-site counters (#1736): new site_counters metrics entries.pages,
#     entries.pages_public, entries.posts, entries.posts_public (EntryCounts.php:41-47), products.total, products.public
#     (ProductCounts.php:39-41), forms.leads_day (LeadCounts.php:40); no migration (site_counters_metric_check, 2103:45,
#     takes any dotted name). Kept by observers from the reload on; the existing rows are filled by the one-off
#     counters:reconcile (ONEOFFS, PR's own release note), scheduled nightly at 20:20 UTC (routes/console.php:88).
#   feat(media-worker): serve an svg picture as itself (#1745): deploy/media-worker/ (class worker, deploy.sh:175),
#     deployed apart by the owner with wrangler (docs/runbooks/media-worker-deploy.md); not this engine.
#   feat(members): members screen locked off-plan (#1786); a long category list folds (#1774); fix(auth): unreadable
#     two-factor values refused (#1772); feat(admin): list tools on one row (#1770), domain-state filter (#1738),
#     smaller loading layer (#1640), «Dịch lại» note (#1777), mail swatch note (#1781), a support session saves no
#     column choice (#1789); fix(storefront): kept refusal «Đã lưu» (#1757), no caption in the phone menu (#1681);
#     feat(builder): «Soạn thảo» view (#1735). chore(deps-dev): @lhci/cli 0.16.1 → 0.17.0 (#1579, dev only).
#   ci, docs and the release 68 file: #1773 #1751 #1782.
# Migration (raw SQL, so it has its MIG_OK line; Laravel's transaction, SET LOCAL lock_timeout 5 s at 2139:63):
#   - 2139_000000: CREATE TABLE IF NOT EXISTS legal_document_details (:65-79: entry_id PK → entries CASCADE, site_id
#     → sites CASCADE, citext doc_number and issuer, issuer_key stored generated, validity varchar + CHECK, three
#     CHECKs), three indexes IF NOT EXISTS (:81-83), ENABLE + FORCE RLS (:84-85), DROP POLICY IF EXISTS then CREATE
#     POLICY legal_document_details_site_isolation FOR ALL on app.current_site_id (:86-92), app_user SELECT, INSERT,
#     UPDATE, DELETE (:94-100). IF NOT EXISTS would skip silently, so steps 0 and 3 stop unless the table is absent.
#   PgBouncer restarts after it (raw SQL: the engine counts it as touching a table). PGB_SKIP stays empty (a new table
#   adds col| lines). No MIG_NOTX_OK: it does not set $withinTransaction.
# Schema snapshot: step 4 only adds lines (the new table's columns, indexes and constraints). The engine's shrink
#   pattern matches 2139's DROP POLICY IF EXISTS (:86) on its own new table; the snapshot holds no policy: reason in
#   SCHEMA_REMOVED_NONE.
# Old code on the new schema (steps 4–7 and a rollback): it never names legal_document_details (`git grep` at
#   da130b88: nothing in app/), nor the new site_counters metrics, nor tracking.integrations' grant on the trial item.
# Schedule: unchanged. Routes: unchanged (no routes/ path). Env: three new keys with defaults (above). Config:
#   forms.lead_ceilings, services.cloudflare.edge_ranges (a constant list), a tenancy.php comment; bootstrap/app.php
#   a comment. Docker and composer: unchanged (no server or composer class in da130b88..d403981f).
# Npm: package.json + pnpm-lock.yaml (@lhci/cli, a devDependency); declared: npm (the build is redone at step 6).
# Worker: deploy/media-worker (#1745); declared: worker.
# Assets: app.js (list tools, «Soạn thảo» areas), admin-builder.css and the builder chunk, admin-list.css, sf-consent.js;
#   BUILD_MARKERS: the bs-prose-areas event in app.js and the pb-pv__card class in admin-builder.css (both seen in a
#   local build of d403981f; neither in resources/ at da130b88). No new lazy chunk (admin-rich-editor.js was one).
# Step 0: release 68's standing checks (both switches, no website paused, the page_kind column and constraint,
#   Horizon running, the billing gates, the AI writing guide, the platform outbox; av1's privacy page contents,
#   robots.txt, home page noindex, consent tools, domain kind, an unpublished address that answers 404 to a guest;
#   ${HOST} primary with HTTPS and av1.baoson.net answering 301 to it). Dropped as proved by release 68's smoke: the
#   2137 absence and ledger shapes, the per-page robots lines. New:
#   - cache.default is redis (artisan config:show, read-only, as for the two switches);
#   - legal_document_details absent, citext installed, the role app_user; entries' own policy printed as the
#     step 4 check expects it (2000_01_01_000000:118-121 has the same USING and WITH CHECK text as 2139:88-91);
#   - no site_counters row of the seven new metrics (no code at da130b88 writes them);
#   - #1766's gates: no paid website at risk (TRACKING_PAID_AT_RISK_SQL), the trial item's missing grant is the one
#     the command adds (TRIAL_GRANT_DUE_SQL mirrors FillCatalogDefaults.php:155-161 and PlanComposition.php:47-49),
#     the old fill-catalog-defaults has nothing else to fill and the old rederive-plans nothing to write, plan.shop's known line aside (so the
#     one-offs at step 7 see only this release's change); printed: TRIAL_TOOLS_ON_SQL, keep-existing --dry-run;
#   - printed: the widget count on ${HOST}/admin/login and ${REL_CONSOLE}/login and on the storefront pages (old code),
#     and content_sections rows keyed legal_documents.
# Step 3 (release_check): the table still absent; no paid website at risk.
# Step 4 (release_schema, old code serving): legal_document_details with RLS on and forced, its one policy (FOR ALL,
#   permissive, USING and WITH CHECK on app.current_site_id), app_user SELECT, INSERT, UPDATE, DELETE, PUBLIC none,
#   its four indexes, its CHECKs and two CASCADE foreign keys, issuer_key generated, no row.
# One-offs before the reload (ONEOFFS_PRE, #1766's release notes, in order): tracking_keep, trial_grant,
#   trial_rederive. After the reload (ONEOFFS): site_counters (#1736).
# Smoke also: release 68's standing checks (as at step 0, plus the quick-search routes and results page behind their
#   stacks, /admin/signup/enter 303, POST /_consent 422, the cookie bar and its config, the console's customer list
#   and website search by tinker, billing:roll/renew/expire with nothing to do, 2135's index, the cached
#   noindex_platform_subdomains). Dropped (one-time, proved by release 68): the 2137 facts and the pool tinker, the
#   speculation header and rules address, the unsigned verify 403s, the robots lines, the consent boot script and
#   its CSP, auth.css?v=17, webauthn-lib 5.3.19, the bs-swal-note. New:
#   - #1729: the step 4 facts again; the table read through the app as app_user in ${HOST}'s context (READ ONLY,
#     rolled back);
#   - #1748: cache.default still redis; the widget is on each sign-in page exactly when the new code's rule says
#     (TurnstileVerifier configured, the switch on, TurnstileHosts::covers), and on no storefront page of ${HOST}
#     when ${HOST} is not covered; forms.lead_ceilings printed;
#   - #1766: no trial website with the tools, no paid website at risk, no plan-less website without a value;
#   - #1736: the one-off's verify (a second counters:reconcile corrects 0) and the rows per new metric printed;
#   - «chưa kiểm» lines for what needs a real form post, a sign-in or a browser.
# Release notes:
#   - Order in the window: plans/tools/deploy-caddy-rel69-261218.sh (Caddy recreate, a few seconds of refused
#     connections), then this file's owner line (the Caddy script prints it at its end).
#   - #1745: the media Worker deploy is a separate owner step (wrangler, docs/runbooks/media-worker-deploy.md,
#     plans/tools/deploy-media-worker.sh); the app still refuses SVG uploads, so it can follow at any time.
#   - #1766: on a trial, a form that holds a non-member notify address refuses saves until it is removed; pages
#     kept at the Cloudflare edge keep old tags until the engine's purge after the reload.
#   - Run outside 09:15–09:50 VN and not near 03:20 VN (counters:reconcile at 20:20 UTC, and 07:00 VN = 00:00 UTC).
# Rollback: code only. The table, the counters' rows, the trial's grant and plan values stay; the old code never
#   reads them (above). The release writes no row outside 2139 (a new empty table) and the one-offs: #1766's catalog
#   values (one audit line, a catalog version bump) and #1736's counter rows.
# shellcheck shell=bash disable=SC2034
OLD=da130b881365b65745808de73bf7f2f960b9b27c
TARGET=d403981fcaba50e6e550325c9766ef36a0d3ca4b
# An Vinh's primary domain since 16/12: av1.baoson.net answers 301 to it (ServeOnPrimaryDomain), so pages and the
# av1-* checks below go through this host; the SQL reads the website by ${HOST} too
HOST=ckanvinh.vn
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration npm worker)

MIGRATIONS=(
    2139_01_01_000000_create_legal_document_details
)
declare -gA MIG_OK=(
    [2139_01_01_000000_create_legal_document_details]="new empty website table legal_document_details (entry_id PK → entries CASCADE, site_id → sites CASCADE, citext columns, a stored generated issuer_key, CHECKs, three indexes built with the table), RLS enabled and forced with one FOR ALL policy on app.current_site_id (DROP POLICY IF EXISTS of its own policy first), app_user SELECT, INSERT, UPDATE, DELETE; raw SQL in the migrator's transaction, lock_timeout 5s; no existing row written; IF NOT EXISTS skips when the table exists (steps 0 and 3 stop then); reviewed in #1729"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
# config/forms.php:46, :47, :51: each has its default (60, 30, 20 a site an hour or a form a minute)
ENV_DEFAULT_OK=(FORMS_SUBMISSIONS_PER_SITE_PER_HOUR FORMS_OWNER_MAILS_PER_SITE_PER_HOUR FORMS_ADDRESS_UNKNOWN_PER_FORM_PER_MINUTE)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2139 drops only the policy legal_document_details_site_isolation of its own new table (DROP POLICY IF EXISTS before CREATE POLICY, :86-92; step 0 stops unless the table is absent); the snapshot holds no policy and only gains lines (legal_document_details' columns, indexes and constraints)"
BUILD_DYNAMIC=()
# #1735's event that asks app.js for the «Soạn thảo» writing areas (app.js:148) and the builder's prose view card
# (admin-builder.css); neither string is in resources/ at da130b88
BUILD_MARKERS=("resources/js/app.js bs-prose-areas" "resources/css/admin-builder.css pb-pv__card")
ONEOFFS_PRE=(tracking_keep trial_grant trial_rederive)
ONEOFFS=(site_counters)

# the console host (tenancy.platform_host on prod; earlier release files curl its /login and expect 200)
REL_CONSOLE=website.baoson.net
REL_CONSOLE_RE='website\.baoson\.net'

PLATFORM_MAIL_SQL="select count(*) from platform_settings p cross join lateral (select p.value as v) c where p.group_name = 'email' and p.key = 'config' and jsonb_typeof(c.v) = 'object' and coalesce(c.v->>'provider', '') <> 'platform' and case when coalesce(c.v->>'method', 'smtp_password') = 'smtp_password' then coalesce(c.v->'smtp'->>'password', '') <> '' and case when c.v->>'relay' in ('sendgrid', 'postmark', 'resend', 'mailtrap') then true when c.v->>'relay' = 'brevo' then coalesce(c.v->'smtp'->>'username', '') <> '' when c.v->>'relay' = 'mailgun' then coalesce(c.v->'smtp'->>'username', '') <> '' and coalesce(c.v->>'relay_region', '') in ('us', 'eu') when c.v->>'relay' = 'ses' then coalesce(c.v->'smtp'->>'username', '') <> '' and coalesce(c.v->>'relay_region', '') in ('us-east-1', 'us-east-2', 'us-west-2', 'eu-west-1', 'eu-central-1', 'ap-southeast-1', 'ap-southeast-2', 'ap-northeast-1', 'ap-south-1') else coalesce(c.v->'smtp'->>'host', '') <> '' and coalesce(c.v->'smtp'->>'username', '') <> '' end else coalesce(c.v->'oauth'->>'provider', '') <> '' and coalesce(c.v->'oauth'->>'refresh_token', '') <> '' end"
PLATFORM_SENT_SQL="select coalesce(sum(sent), 0) || ' gửi được, ' || coalesce(sum(failed), 0) || ' không gửi được' from mail_daily where via = 'platform' and day >= current_date - 30"
GUIDE_VERSION=8df0806854d6
GUIDE_OTHER_SQL="select count(*) from platform_settings where group_name = 'ai' and key = 'writing_guide' and value->>'version' not like '${GUIDE_VERSION}-%'"

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
# the smoke expects the release 50 jobs to find nothing: step 0 checks there is nothing (any row would be news,
# since nothing on prod can open a checkout or a subscription yet)
RUNNING_SUBS_SQL="select count(*) from subscriptions where status in ('active', 'past_due', 'pending')"
LIVE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
PAID_WAITING_INVOICES_SQL="select count(*) from einvoices e join billing_checkouts c on c.id = e.checkout_id where e.status in ('requested', 'failed') and c.status = 'paid'"
PAID_WITHOUT_ISSUED_SQL="select count(*) from billing_checkouts c where c.status = 'paid' and not exists (select 1 from einvoices e where e.checkout_id = c.id and e.kind = 'original' and e.status = 'issued')"
EINVOICES_BY_KIND_SQL="select coalesce(string_agg(kind || ':' || status || '=' || n, ',' order by kind, status), 'none') from (select kind, status, count(*) as n from einvoices group by kind, status) a"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

# #1556, migrations 2134 (on prod since release 60): the column (type|null) and the CHECK (t/f validated, p when it allows paused)
SEEN_COL_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || '|' || case when a.attnotnull then 'notnull' else 'null' end from pg_attribute a where a.attrelid = 'public.sites'::regclass and a.attname = 'last_admin_seen_at' and not a.attisdropped), 'none')"
STATUS_CHECK_SQL="select coalesce((select case when k.convalidated then 't' else 'f' end || case when pg_get_constraintdef(k.oid) like '%''paused''%' then 'p' else '-' end from pg_constraint k where k.conname = 'sites_status_check' and k.conrelid = 'public.sites'::regclass), 'none')"
PAUSED_SQL="select count(*) from sites where status = 'paused'"

# #1573 (since release 64): the index's definition and state (none = no index of that name)
REL_IDX=domains_hostname_lower_trgm_index
REL_IDX_DEF="CREATE INDEX ${REL_IDX} ON public.domains USING gin (lower((hostname)::text) gin_trgm_ops)"
IDX_DEF_SQL="select coalesce((select pg_get_indexdef(x.indexrelid) || '|' || case when x.indisvalid and x.indisready then 'valid' else 'INVALID' end from pg_index x where x.indexrelid = to_regclass('public.${REL_IDX}')), 'none')"
# the live websites SiteDirectory's address lookup finds for «baoson.net» (lower(hostname::text) LIKE '%…%', the
# website not in the trash): a lower bound of what matches() and matchCountUpTo() find (they also look in names)
REL_SEARCH=baoson.net
SEARCH_BY_HOST_SQL="select count(distinct s.id) from domains d join sites s on s.id = d.site_id where s.deleted_at is null and lower(d.hostname::text) like '%${REL_SEARCH}%'"

# #1582, migrations 2136 (on prod since release 65): the column (type|null), the constraint (validated or NOT-VALID;
# none = absent), the page-toc pages without a kind, and the legal pages
KIND_COL_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || '|' || case when a.attnotnull then 'notnull' else 'null' end from pg_attribute a where a.attrelid = 'public.entries'::regclass and a.attname = 'page_kind' and not a.attisdropped), 'none')"
KIND_CHECK_SQL="select coalesce((select case when k.convalidated then 'validated' else 'NOT-VALID' end from pg_constraint k where k.conname = 'entries_page_kind_check' and k.conrelid = 'public.entries'::regclass), 'none')"
TOC_UNKINDED_SQL="select count(*) from entries where type = 'page' and template_override = 'page-toc' and page_kind is null"
LEGAL_SQL="select count(*) from entries where type = 'page' and page_kind = 'legal'"
# av1's privacy page and one link of its contents list (themes/default/layouts/page-toc.blade.php:42)
REL_TOC_PATH=/chinh-sach-bao-mat
REL_TOC_LINK='<a class="sf-doc__toc-link" href="#'

# #1575: the queued job that makes a sign-up's first website (Horizon runs it once sign-up is switched on)
REL_SIGNUP_JOB='App\Modules\Signup\Jobs\ProvisionSignupWebsite'
# Horizon's own answer (vendor/laravel/horizon/src/Console/StatusCommand.php:48), read in its container; a master
# supervisor registers a few seconds after a restart, so it is asked up to 15 times, 4 s apart
rel_horizon_running() {
    local i out
    for i in $(seq 1 15); do
        out=$(docker exec "${PREFIX}horizon" php artisan horizon:status 2>&1 || true)
        if grep -qF 'Horizon is running.' <<<"$out"; then echo 1; return 0; fi
        [ "$i" = 15 ] || sleep 4
    done
    printf '%s\n' "$out" | tail -2 | tr '\n' ' ' >&2
    echo 0
}
# route:list --json (one fresh artisan process, the code on disk): the names of the routes whose name contains $1
rel_route_names() {
    local out
    out=$(art route:list --name="$1" --json 2>&1) || { echo "route:list lỗi: $(tail -2 <<<"$out" | tr '\n' ' ')"; return 0; }
    jq -r '.[].name' <<<"$out" 2>&1 | LC_ALL=C sort | paste -sd' ' - || true
}
# route:list --json: one middleware per line of the route named exactly $1
rel_route_mw() {
    local out
    out=$(art route:list --name="$1" --json 2>&1) || { echo "route:list lỗi"; return 0; }
    jq -r --arg n "$1" '.[] | select(.name == $n) | .method + " " + .uri, .middleware[]' <<<"$out" 2>&1 || true
}

# #1548: a value is falsy as FeatureRegistry::read reads a boolean ((bool) of the decoded jsonb); a website's
# own override first, else its plan (the website's, else its customer's), else the registry default (true)
FALSY_JSONB="('false', '0', '\"\"', '\"0\"', 'null', '[]', '{}')"
INDEXABLE_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'seo.indexable'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'seo.indexable'))"
AV1_NOINDEX_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id join domains d on d.site_id = s.id where d.hostname = '${HOST}' and s.deleted_at is null and ${INDEXABLE_OF_SITE} in ${FALSY_JSONB}"

# #1553: the tools that make av1 print the banner, as ConsentBanner decides (ConsentNotices::tools(): enabled,
# a public id the tool's pattern accepts, a consent group; TrackingProviders), and the tracking setting stored
# as an object or list whose consent_mode is not off (`messenger` is no tool since d62fc1a7)
AV1_CONSENT_SQL="select count(*) from site_integrations i join domains d on d.site_id = i.site_id where d.hostname = '${HOST}' and i.enabled and i.public_id is not null and char_length(i.public_id) between 1 and 2048 and case i.provider when 'ga4' then i.public_id ~* '^G-[A-Z0-9]{6,}$' when 'clarity' then i.public_id ~* '^[a-z0-9]{6,}$' when 'meta' then i.public_id ~ '^[0-9]{10,20}$' when 'gads' then i.public_id ~* '^AW-[0-9]{6,}$' when 'tiktok' then i.public_id ~ '^C[A-Z0-9]{10,}$' when 'zalo' then i.public_id ~ '^[0-9]{8,}$' when 'gtm' then i.public_id ~* '^GTM-[A-Z0-9]{5,}$' when 'pinterest' then i.public_id ~ '^[0-9]{6,}$' when 'linkedin' then i.public_id ~ '^[0-9]{4,}$' when 'x_ads' then i.public_id ~* '^[a-z0-9]{5,}$' when 'snapchat' then i.public_id ~* '^[a-z0-9-]{8,}$' when 'reddit' then i.public_id ~* '^[at]2_[a-z0-9]+$' else false end and exists (select 1 from site_settings ss where ss.site_id = i.site_id and ss.group_name = 'tracking' and ss.key = 'config' and jsonb_typeof(ss.value) in ('object', 'array') and coalesce(ss.value->>'consent_mode', '') <> 'off')"
# #1559: the kind of av1's domain as SiteResolver reads it (a verified row; `subdomain` = a platform subdomain)
AV1_KIND_SQL="select coalesce((select kind from domains where hostname = '${HOST}' and verified_at is not null), 'none')"
# #1549: av1 addresses (default language) of pages and posts that exist but are not published
AV1_UNPUBLISHED_SQL="select r.path from routes r join entries e on e.id = r.entry_id join site_locales l on l.site_id = r.site_id and l.locale = r.locale and l.is_default join domains d on d.site_id = r.site_id where d.hostname = '${HOST}' and e.status in ('draft', 'pending', 'archived') and e.deleted_at is null order by r.id limit 5"

rel_count() { # rel_count <text> <string>: how many times the string occurs (not lines)
    { grep -oF -- "$2" <<< "$1" || true; } | grep -c . || true
}
rel_consent_post() { # rel_consent_post <body>: POST /_consent on av1 through the app, the final status code
    docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" \
        -H 'Content-Type: text/plain' --data-binary "$1" "http://localhost:80/_consent"
}
# #1605 (since release 67): ${HOST}'s row as SiteResolver and ServeOnPrimaryDomain read it: primary, HTTPS state,
# verified, not failing
REL_PRIMARY_SQL="select coalesce((select case when is_primary then 'primary' else 'not-primary' end || '|' || coalesce(ssl_status, 'null') || '|' || case when verified_at is null then 'waiting' else 'verified' end || '|' || case when failing_since is null then 'ok' else 'failing' end from domains where hostname = '${HOST}'), 'none')"
# av1's platform subdomain, which answers 301 to ${HOST} (ServeOnPrimaryDomain.php:54-59)
REL_OLD_HOST=av1.baoson.net
# a request through the app (no edge) for any host: the headers only
rel_head() { docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -D - -H "Host: $1" "http://localhost:80$2"; }
# #1566 (since release 62): how many times the cookie dialog's «Đang dùng» lines (themes/default/partials/consent.blade.php:44) name
# the Messenger tool; 0 when av1 prints no banner
rel_dialog_messenger() {
    { grep -oE 'class="sf-cookie-dlg__use">[^<]*' <<< "$1" || true; } | grep -cF 'Facebook Messenger Chat' || true
}
# #1560: the guest login page's app.js (a guest page: no session, nothing written)
REL_UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
rel_get() { curl -s --compressed -m 15 --retry 2 --retry-delay 3 -A "$REL_UA" "$@"; }

# #1729, migration 2139. Steps 0 and 3: the table must not exist yet (CREATE TABLE IF NOT EXISTS, :65, would skip
# silently), and what it needs is there: citext (its columns, :68, :71) and the role it grants to (:96)
REL_LDD_ABSENT_SQL="select coalesce(to_regclass('public.legal_document_details')::text, 'none') || '|' || (select count(*) from pg_extension where extname = 'citext') || '|' || (select count(*) from pg_roles where rolname = 'app_user')"
# a policy as the catalog prints it: name | command (* = ALL) | permissive | USING | WITH CHECK; none = no policy
rel_policy() { q "select coalesce((select string_agg(p.polname || '|' || p.polcmd::text || '|' || p.polpermissive::text || '|' || pg_get_expr(p.polqual, p.polrelid) || '|' || pg_get_expr(p.polwithcheck, p.polrelid), ',' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.$1')), 'none')"; }
# the USING and WITH CHECK text of 2139:90-91, as PostgreSQL prints it back; entries' policy is written the same way
# (2000_01_01_000000:120-121), so step 0 checks this text on entries first
REL_POLICY_EXPR="(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)"
# after 2139: RLS on|forced | policies | app_user SELECT, INSERT, UPDATE, DELETE | PUBLIC SELECT
REL_LDD_TABLE_SQL="select coalesce((select c.relrowsecurity::int::text || c.relforcerowsecurity::int::text || '|' || (select count(*) from pg_policy p where p.polrelid = c.oid) || '|' || has_table_privilege('app_user', c.oid, 'SELECT')::int::text || has_table_privilege('app_user', c.oid, 'INSERT')::int::text || has_table_privilege('app_user', c.oid, 'UPDATE')::int::text || has_table_privilege('app_user', c.oid, 'DELETE')::int::text || '|' || has_table_privilege('public', c.oid, 'SELECT')::int::text from pg_class c where c.oid = to_regclass('public.legal_document_details')), 'none')"
# its indexes (2139:66 the primary key, :81-83) and whether each is valid
REL_LDD_INDEXES_SQL="select coalesce(string_agg(c.relname || ':' || case when x.indisvalid and x.indisready then 'valid' else 'INVALID' end, ',' order by c.relname), 'none') from pg_index x join pg_class c on c.oid = x.indexrelid where x.indrelid = to_regclass('public.legal_document_details')"
REL_LDD_INDEXES="legal_document_details_number_unique:valid,legal_document_details_pkey:valid,legal_document_details_site_issued_idx:valid,legal_document_details_site_issuer_issued_idx:valid"
# its constraints (2139:66-67, :76-78): name:type:validated, and for a foreign key its ON DELETE (c = CASCADE) and
# the table it points at; not-null entries left out
REL_LDD_CONS_SQL="select coalesce(string_agg(k.conname || ':' || k.contype::text || ':' || case when k.convalidated then 'v' else 'nv' end || case when k.contype = 'f' then ':' || k.confdeltype::text || ':' || k.confrelid::regclass::text else '' end, ',' order by k.conname), 'none') from pg_constraint k where k.conrelid = to_regclass('public.legal_document_details') and k.contype <> 'n'"
REL_LDD_CONS="legal_document_details_doc_number_check:c:v,legal_document_details_entry_id_fkey:f:v:c:entries,legal_document_details_issuer_check:c:v,legal_document_details_pkey:p:v,legal_document_details_site_id_fkey:f:v:c:sites,legal_document_details_validity_check:c:v"
# issuer_key: a stored generated column (s) of type text (2139:72)
REL_LDD_GEN_SQL="select coalesce((select a.attgenerated::text || '|' || format_type(a.atttypid, a.atttypmod) from pg_attribute a where a.attrelid = to_regclass('public.legal_document_details') and a.attname = 'issuer_key' and not a.attisdropped), 'none')"
REL_LDD_ROWS_SQL="select count(*) from legal_document_details"
REL_LEGAL_SECTIONS_SQL="select count(*) from content_sections where key = 'legal_documents'"
rel_ldd_after() { # the 2139 facts (step 4 and the smoke)
    expect "bảng legal_document_details: bật và ép RLS | 1 policy | app_user SELECT, INSERT, UPDATE, DELETE | PUBLIC không đọc" "$(q "$REL_LDD_TABLE_SQL")" "11|1|1111|0"
    expect "policy của legal_document_details: FOR ALL, permissive, USING và WITH CHECK theo app.current_site_id" "$(rel_policy legal_document_details)" "legal_document_details_site_isolation|*|true|${REL_POLICY_EXPR}|${REL_POLICY_EXPR}"
    expect "chỉ mục của legal_document_details (đủ bốn, hợp lệ)" "$(q "$REL_LDD_INDEXES_SQL")" "$REL_LDD_INDEXES"
    expect "ràng buộc của legal_document_details (ba CHECK, khoá chính, hai khoá ngoài CASCADE tới entries và sites)" "$(q "$REL_LDD_CONS_SQL")" "$REL_LDD_CONS"
    expect "issuer_key là cột sinh tự động, lưu sẵn, kiểu text" "$(q "$REL_LDD_GEN_SQL")" "s|text"
}

# #1736: the new site_counters metrics (EntryCounts.php:41-47, ProductCounts.php:39-41, LeadCounts.php:40)
REL_METRICS="'entries.pages', 'entries.pages_public', 'entries.posts', 'entries.posts_public', 'products.total', 'products.public', 'forms.leads_day'"
REL_METRIC_ROWS_SQL="select count(*) from site_counters where metric in (${REL_METRICS})"
REL_METRIC_BY_NAME_SQL="select coalesce(string_agg(metric || '=' || n, ',' order by metric), 'none') from (select metric, count(*) as n from site_counters where metric in (${REL_METRICS}) group by metric) a"

# #1766, word for word from its release notes (the first three are IPL_* in IntegrationsPlanLockTest.php:212-218)
# trial websites (trashed too) whose own value, else their plan's, still gives the tools: 0 after the release
TRIAL_TOOLS_ON_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id join plans p on p.id = coalesce(s.plan_id, t.plan_id) where p.is_free and coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'tracking.integrations'), (select pf.value from plan_features pf where pf.plan_id = p.id and pf.feature_key = 'tracking.integrations')) = 'true'::jsonb"
# websites not on the trial with a tool or the embed code switched on whose value is not true: 0 at step 0, step 3 and after one-off 1
TRACKING_PAID_AT_RISK_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id left join plans p on p.id = coalesce(s.plan_id, t.plan_id) where p.is_free is not true and (exists (select 1 from site_integrations i where i.site_id = s.id and i.enabled) or exists (select 1 from site_settings ss where ss.site_id = s.id and ss.group_name = 'storefront' and ss.key = 'embed_code' and ss.value->>'on' = 'true')) and coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'tracking.integrations'), (select pf.value from plan_features pf where pf.plan_id = p.id and pf.feature_key = 'tracking.integrations')) is distinct from 'true'::jsonb"
# websites with no plan (neither their own nor their customer's) holding no value of the key: 0 after one-off 1
TRACKING_PLANLESS_NO_VALUE_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is null and t.plan_id is null and not exists (select 1 from site_features sf where sf.site_id = s.id and sf.feature_key = 'tracking.integrations')"
# The one plan rederive-plans cannot derive on prod before and after this release (seen 18/12 by the owner's dry run
# at da130b88): plan.shop, on no website and no customer (step 0 checks both), was seeded from the catalog with the order keys that no shipped module
# registers yet (billing-catalog.json:479,499). The line is taken as it is printed, its two keys in either order
# (the query that lists them has no order); any other plan left alone or not derived still stops the run.
REDERIVE_KNOWN='plan.shop: cannot be derived yet (unknown_feature: module.orders, orders.coupons).'
REDERIVE_KNOWN_SWAPPED='plan.shop: cannot be derived yet (unknown_feature: orders.coupons, module.orders).'
PLAN_SHOP_SITES_SQL="select (select count(*) from sites s join billing_items b on b.plan_id = s.plan_id where b.code = 'plan.shop') + (select count(*) from tenants t join billing_items b on b.plan_id = t.plan_id where b.code = 'plan.shop')"
rederive_left() { grep -E 'left as it is|cannot be derived' | grep -vxF -e "$REDERIVE_KNOWN" -e "$REDERIVE_KNOWN_SWAPPED" || true; }
# the trial item without its own tracking.integrations grant: 1 before one-off 2, 0 after
TRIAL_GRANT_MISSING_SQL="select count(*) from billing_items i where i.code = 'plan.free' and not exists (select 1 from billing_item_grants g where g.item_id = i.id and g.feature_key = 'tracking.integrations')"
# the same item as the command finds it (FillCatalogDefaults.php:155-161: kind plan with a plan, composed as
# PlanComposition::isComposed reads it, PlanComposition.php:47-49): step 0 stops unless it equals the line above,
# so the verify of one-off 2 can be reached
TRIAL_GRANT_DUE_SQL="select count(*) from billing_items i where i.code = 'plan.free' and i.kind = 'plan' and i.plan_id is not null and (exists (select 1 from billing_plan_items pi where pi.plan_item_id = i.id) or exists (select 1 from billing_item_grants g where g.item_id = i.id)) and not exists (select 1 from billing_item_grants g where g.item_id = i.id and g.feature_key = 'tracking.integrations')"

# #1748: a page's body through the app (no edge) for any host, and the widget's mark on it (turnstile-field.blade.php:26,
# sections/form.blade.php:285)
rel_body() { docker exec "${PREFIX}app" curl -s -m 10 -H "Host: $1" "http://localhost:80$2"; }
REL_WIDGET='class="cf-turnstile'
rel_store_widgets() { # how many widget marks the storefront pages of PAGES print now, summed
    local p s c=0
    for p in "${PAGES[@]}"; do
        case "$p" in /admin*) continue ;; esac
        s=$(page "$p") || die "không gọi được $p của ${HOST}"
        c=$((c + $(rel_count "$s" "$REL_WIDGET")))
    done
    echo "$c"
}

# #1766's one-offs, in its release notes' order, before the reload (old workers serving, the new code on disk)
oneoff_tracking_keep() { # 1: plans from before the catalog and websites with no plan keep tracking.integrations
    local out
    case "$1" in
        preview) out=$(art billing:keep-existing-features --dry-run --key=tracking.integrations 2>&1) || die "billing:keep-existing-features --dry-run lỗi: $(tail -2 <<< "$out")"
            tail -2 <<< "$out" | head -1 >&2
            tail -1 <<< "$out" ;;
        apply) out=$(art billing:keep-existing-features --key=tracking.integrations 2>&1) || die "billing:keep-existing-features lỗi: $(tail -2 <<< "$out")"
            echo "     $(tail -2 <<< "$out" | head -1)"
            expect "billing:keep-existing-features thêm đúng số giá trị xem trước" "$(tail -1 <<< "$out")" "$2" ;;
        verify) expect "website không gói nào thiếu giá trị tracking.integrations" "$(q "$TRACKING_PLANLESS_NO_VALUE_SQL")" "0"
            expect "website không ở gói Dùng thử đang bật công cụ theo dõi hoặc mã nhúng mà khóa không bật" "$(q "$TRACKING_PAID_AT_RISK_SQL")" "0" ;;
    esac
}
oneoff_trial_grant() { # 2: the trial item's own grant tracking.integrations = false (FillCatalogDefaults::TRIAL_GRANTS)
    local out n
    case "$1" in
        preview) out=$(art billing:fill-catalog-defaults --preview 2>&1) || die "billing:fill-catalog-defaults --preview lỗi: $(tail -2 <<< "$out")"
            out=$(tail -1 <<< "$out")
            n=$(sed -nE 's/^Rows to change: ([0-9]+) .*$/\1/p' <<< "$out")
            [ "$out" = "Rows to change: ${n} (feature roles to set: 0; AI costing to add: 0; custom plan to add: 0; trial grants to add: ${n})" ] \
                || die "billing:fill-catalog-defaults --preview in dòng khác dự kiến: '$out'"
            [ "$n" = "$(q "$TRIAL_GRANT_MISSING_SQL")" ] || die "fill-catalog-defaults sẽ thêm $n quyền nhưng TRIAL_GRANT_MISSING_SQL đếm $(q "$TRIAL_GRANT_MISSING_SQL")"
            echo "$n" ;;
        apply) [ "$2" = 1 ] || die "chỉ có một gói dùng thử và một khóa: xem trước phải là 1, được $2"
            out=$(art billing:fill-catalog-defaults 2>&1) || die "billing:fill-catalog-defaults lỗi: $(tail -2 <<< "$out")"
            expect "billing:fill-catalog-defaults chỉ thêm quyền tracking.integrations của gói dùng thử" "$(tail -1 <<< "$out")" "Changed: 1 (feature roles set: 0; AI costing added: 0; custom plan added: 0; trial grants added: 1 — plan.free tracking.integrations)" ;;
        verify) expect "gói dùng thử có quyền tracking.integrations của riêng nó" "$(q "$TRIAL_GRANT_MISSING_SQL")" "0" ;;
    esac
}
oneoff_trial_rederive() { # 3: the trial plan's table follows its new grant (the only key allowed to go down)
    local out n
    case "$1" in
        preview) out=$(art billing:rederive-plans --dry-run --lower=tracking.integrations 2>&1) || die "billing:rederive-plans --dry-run lỗi: $(tail -2 <<< "$out")"
            [ -z "$(rederive_left <<< "$out")" ] || die "billing:rederive-plans --dry-run có gói để nguyên hoặc chưa suy ra được: $(rederive_left <<< "$out" | head -3 | tr '\n' ' ')"
            n=$(tail -1 <<< "$out")
            case "$n" in
                0) [ "$(tail -2 <<< "$out" | head -1)" = "Would write 0 plan(s): none." ] || die "billing:rederive-plans --dry-run: '$(tail -2 <<< "$out" | head -1)'" ;;
                1) [ "$(tail -2 <<< "$out" | head -1)" = "Would write 1 plan(s): plan.free." ] || die "billing:rederive-plans --dry-run nêu gói khác plan.free: '$(tail -2 <<< "$out" | head -1)'" ;;
                *) die "billing:rederive-plans --dry-run sẽ ghi $n gói (chỉ plan.free được phép)" ;;
            esac
            echo "$n" ;;
        apply) out=$(art billing:rederive-plans --lower=tracking.integrations 2>&1) || die "billing:rederive-plans lỗi: $(tail -2 <<< "$out")"
            expect "billing:rederive-plans ghi đúng số gói xem trước, không từ chối gói nào" "$(tail -2 <<< "$out" | head -1)" "Wrote $2 plan(s); refused 0." ;;
        verify) expect "website dùng thử còn công cụ theo dõi" "$(q "$TRIAL_TOOLS_ON_SQL")" "0" ;;
    esac
}
# #1736, after the reload: fill the new totals of every website once; the observers keep them from the reload on and
# the nightly run after that. Safe to re-run: only totals that differ are written, so a second run corrects 0
# (ReconcileCounters.php:76 prints «…; corrected N.»). No dry run: the mark stands for it (release 41's way).
oneoff_site_counters() {
    local out
    case "$1" in
        preview) if [ -s "$STATE/site-counters-filled" ]; then echo 0; else echo 1; fi ;;
        apply) out=$(art counters:reconcile 2>&1) || die "counters:reconcile thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")"
            date '+%F %T' > "$STATE/site-counters-filled" ;;
        verify) out=$(art counters:reconcile 2>&1 | tail -1)
            note "lần chạy lại: $out"
            expect "chạy lại counters:reconcile không còn gì để sửa" "$(grep -c 'corrected 0\.' <<< "$out" || true)" "1"
            note "số dòng site_counters của các số đếm mới: $(q "$REL_METRIC_BY_NAME_SQL")" ;;
    esac
}

release_before() { # read-only, step 0, old code serving
    # the smoke expects both switches still off: read them here too, so a switch turned on since release 60 stops
    # the run before anything changes instead of at step 8 with the new code live
    local sw
    sw=$(art config:show trial.idle_pause_enabled 2>&1) || die "config:show lỗi: ${sw}"
    expect "tạm dừng website dùng thử bỏ không đang tắt trước khi lên" "$(grep -cE 'trial\.idle_pause_enabled[ .]+false' <<<"$sw" || true)" "1"
    sw=$(art config:show signup.enabled 2>&1) || die "config:show lỗi: ${sw}"
    expect "đăng ký khách hàng đang tắt trước khi lên" "$(grep -cE 'signup\.enabled[ .]+false' <<<"$sw" || true)" "1"
    # #1748: the per-site ceilings give back counts atomically only on the Redis store (LimiterGiveBack.php:46-48)
    sw=$(art config:show cache.default 2>&1) || die "config:show lỗi: ${sw}"
    expect "cache.default là redis (Valkey) trước khi lên" "$(grep -cE '^ *cache\.default[ .]+redis *$' <<<"$sw" || true)" "1"
    # #1565: a paused trial website reopens on sign-in only under the new guard; none is paused (the smoke expects 0)
    expect "không website nào tạm dừng trước khi lên" "$(q "$PAUSED_SQL")" "0"
    # #1582: what release 65's step 4 left (2136); the smoke checks it again
    expect "cột entries.page_kind có, varchar(20), được để trống" "$(q "$KIND_COL_SQL")" "character varying(20)|null"
    expect "ràng buộc entries_page_kind_check đã VALIDATE" "$(q "$KIND_CHECK_SQL")" "validated"
    # #1575: the smoke expects Horizon running after its restart: it must run now
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$(rel_horizon_running)" "1"
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao đang chạy, quá hạn hoặc chờ trả" "$(q "$RUNNING_SUBS_SQL")" "0"
    expect "đơn đang mở hoặc đã hết hạn" "$(q "$LIVE_CHECKOUTS_SQL")" "0"
    expect "hoá đơn điện tử chờ xuất (requested/failed) của đơn đã trả" "$(q "$PAID_WAITING_INVOICES_SQL")" "0"
    expect "đơn đã trả chưa có hoá đơn gốc đã xuất" "$(q "$PAID_WITHOUT_ISSUED_SQL")" "0"
    # the guide release 55 loaded is still the one stored
    expect "không có hướng dẫn viết cho AI của phiên bản khác" "$(q "$GUIDE_OTHER_SQL")" "0"
    # the owner invitation leaves through the platform outbox: with none usable it would end in the mail log
    expect "hộp thư gửi của nền tảng đã cài đủ (máy chủ, tài khoản, mật khẩu hoặc đăng nhập OAuth)" "$(q "$PLATFORM_MAIL_SQL")" "1"
    echo "     thư của các website qua hộp thư nền tảng 30 ngày qua: $(q "$PLATFORM_SENT_SQL")"
    # #1729: 2139 meets no table of its name (it would skip silently) and finds what it uses; the policy text the
    # step 4 check expects, read on entries, whose policy is written the same way
    expect "chưa có legal_document_details; có citext; có vai trò app_user" "$(q "$REL_LDD_ABSENT_SQL")" "none|1|1"
    expect "policy của entries in ra đúng chữ bước 4 chờ ở legal_document_details" "$(rel_policy entries)" "entries_site_isolation|*|true|${REL_POLICY_EXPR}|${REL_POLICY_EXPR}"
    note "mục nội dung có khoá legal_documents lúc này (chỉ báo): $(q "$REL_LEGAL_SECTIONS_SQL")"
    # #1736: no code at da130b88 writes the new metrics
    expect "site_counters chưa có dòng nào của bảy số đếm mới" "$(q "$REL_METRIC_ROWS_SQL")" "0"
    # #1766's gates (its release notes) and what makes its one-offs at step 7 see only this release's change: the old
    # commands, read-only, have nothing of their own to fill or write
    expect "website không ở gói Dùng thử đang bật công cụ theo dõi hoặc mã nhúng mà khóa không bật" "$(q "$TRACKING_PAID_AT_RISK_SQL")" "0"
    note "website dùng thử đang có công cụ theo dõi (chỉ báo; sau bản này phải là 0): $(q "$TRIAL_TOOLS_ON_SQL")"
    note "gói dùng thử thiếu quyền tracking.integrations của riêng nó (một lần chạy số 2 thêm): $(q "$TRIAL_GRANT_MISSING_SQL")"
    expect "gói dùng thử thiếu quyền mà fill-catalog-defaults thêm được = gói thiếu quyền" "$(q "$TRIAL_GRANT_DUE_SQL")" "$(q "$TRIAL_GRANT_MISSING_SQL")"
    sw=$(art billing:fill-catalog-defaults --preview 2>&1) || die "billing:fill-catalog-defaults --preview lỗi: ${sw}"
    expect "billing:fill-catalog-defaults (bản cũ) không có gì để điền" "$(tail -1 <<<"$sw")" "Rows to change: 0 (feature roles to set: 0; AI costing to add: 0; custom plan to add: 0)"
    sw=$(art billing:rederive-plans --dry-run 2>&1) || die "billing:rederive-plans --dry-run lỗi: ${sw}"
    expect "website (hay khách hàng) đang ở gói plan.shop mà rederive-plans bỏ qua" "$(q "$PLAN_SHOP_SITES_SQL")" "0"
    expect "billing:rederive-plans --dry-run (bản cũ) không ghi gói nào, không gói nào để nguyên (trừ plan.shop đã biết)" "$(rederive_left <<<"$sw" | grep -c . || true)|$(tail -2 <<<"$sw" | paste -sd'|' -)" "0|Would write 0 plan(s): none.|0"
    sw=$(art billing:keep-existing-features --dry-run --key=tracking.integrations 2>&1) || die "billing:keep-existing-features --dry-run lỗi: ${sw}"
    note "billing:keep-existing-features --dry-run --key=tracking.integrations (bản cũ): $(tail -2 <<<"$sw" | paste -sd' ' -)"
    local s n p found=- c
    # #1748: the widget on the sign-in pages and the storefront pages with the old code (printed; the smoke checks
    # the new rule)
    s=$(rel_body "$HOST" /admin/login) || die "không gọi được /admin/login của ${HOST}"
    c=$(rel_count "$s" "$REL_WIDGET")
    s=$(rel_body "$REL_CONSOLE" /login) || die "không gọi được /login của ${REL_CONSOLE}"
    note "ô kiểm Turnstile lúc này (bản cũ): ${HOST}/admin/login ${c}, ${REL_CONSOLE}/login $(rel_count "$s" "$REL_WIDGET"), các trang của ${HOST} $(rel_store_widgets)"
    # #1582 (since release 65): what the smoke expects of av1's privacy page (its contents list, drawn by its kind)
    s=$(page "$REL_TOC_PATH") || die "không gọi được ${REL_TOC_PATH} của av1"
    rel_count "$s" "$REL_TOC_LINK" > "$STATE/av1-toc-links"
    note "mục lục của ${REL_TOC_PATH} trên av1 lúc này có $(cat "$STATE/av1-toc-links") mục (bước 8 cần ít nhất 2 khi lúc này có từ 2)"
    s=$(q "$EINVOICES_BY_KIND_SQL")
    [[ -n "$s" ]] || die "đếm hoá đơn điện tử theo loại và trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/einvoices-before"
    echo "     hoá đơn điện tử theo loại:trạng thái trước khi lên: ${s}"
    s=$(q "$BY_STATUS_SQL")
    [[ -n "$s" ]] || die "đếm thuê bao và đơn theo trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/by-status-before"
    echo "     thuê bao | đơn theo trạng thái trước khi lên: ${s}"
    # #1548: what the smoke compares av1's robots.txt and home page noindex with
    n=$(q "$AV1_NOINDEX_SQL")
    [[ "$n" =~ ^[01]$ ]] || die "đọc seo.indexable của av1 không ra 0 hay 1: '$n'"
    printf '%s\n' "$n" > "$STATE/av1-noindex"
    note "gói của av1 ẩn av1 khỏi công cụ tìm kiếm: $n (0 = không; bước 8 so robots.txt với lúc này)"
    s=$(page /robots.txt) || die "không gọi được /robots.txt của av1"
    printf '%s' "$s" | sha256sum | cut -c1-64 > "$STATE/av1-robots"
    s=$(page /) || die "không gọi được trang chủ av1"
    rel_count "$s" 'content="noindex' > "$STATE/av1-home-noindex"
    # #1553: whether av1 asks for consent decides what the smoke expects of its home page
    n=$(q "$AV1_CONSENT_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm công cụ phải hỏi đồng ý của av1 không ra số: '$n'"
    printf '%s\n' "$n" > "$STATE/av1-consent-tools"
    note "công cụ av1 đã bật mà phải hỏi đồng ý (thanh cookie có khi > 0): $n"
    # #1559: a platform subdomain gets `s` in the banner's config
    s=$(q "$AV1_KIND_SQL")
    [[ "$s" =~ ^(subdomain|custom)$ ]] || die "loại tên miền ${HOST} (đã xác minh) không ra subdomain hay custom: '$s'"
    printf '%s\n' "$s" > "$STATE/av1-domain-kind"
    note "loại tên miền ${HOST}: $s (subdomain = cấu hình thanh cookie có s = 1)"
    # #1605 (since release 67): ${HOST} is the primary with HTTPS on, and av1's subdomain sends visitors to it; the
    # smoke checks both again
    expect "${HOST}: tên miền chính, HTTPS đang bật, đã xác minh, không hỏng" "$(q "$REL_PRIMARY_SQL")" "primary|active|verified|ok"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${REL_OLD_HOST}/gioi-thieu" || true)
    expect "https://${REL_OLD_HOST}/gioi-thieu trả 301" "${n%% *}" "301"
    p=${n#* }
    expect "https://${REL_OLD_HOST}/gioi-thieu chuyển sang ${HOST}" "${p#http*://}" "${HOST}/gioi-thieu"
    # #1549: an av1 address that exists but is not published, 404 now for a guest
    while IFS= read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || continue
        if [ "$(code "$p" '%{http_code}')" = 404 ]; then found=$p; break; fi
    done <<< "$(q "$AV1_UNPUBLISHED_SQL")"
    printf '%s\n' "$found" > "$STATE/av1-unpublished"
    note "địa chỉ av1 chưa công khai, khách nhận 404 lúc này: $found"
}

release_check() { # read-only, step 3 (after the dump, before migrate)
    expect "vẫn chưa có legal_document_details; có citext; có vai trò app_user" "$(q "$REL_LDD_ABSENT_SQL")" "none|1|1"
    expect "website không ở gói Dùng thử đang bật công cụ theo dõi hoặc mã nhúng mà khóa không bật" "$(q "$TRACKING_PAID_AT_RISK_SQL")" "0"
}

release_schema() { # step 4, right after the migration (old code serving)
    rel_ldd_after
    expect "legal_document_details chưa có dòng nào (code cũ không ghi bảng này)" "$(q "$REL_LDD_ROWS_SQL")" "0"
}

release_smoke() {
    local n out h p v sx r c w b t sp
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished av1-toc-links; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    # #1560: /admin/login is a guest page on layouts.auth (Login.php:32: no top bar, so no search field to look for);
    # the app.js it links holds the new top-bar code and names the quick-results chunk, served like every build file
    h=$(rel_get "https://${HOST}/admin/login" || true)
    p=$({ grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$h" || true; } | head -1)
    [ -n "$p" ] || die "trang đăng nhập quản trị av1 không gắn tệp app-….js của bản build"
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js của trang đăng nhập (${p}) có mã ô tìm kiếm mới (quickText)" "$([ "$(rel_count "$out" 'quickText')" -ge 1 ] && echo 1 || echo 0)" "1"
    # #1735: app.js answers the builder's «Soạn thảo» request for writing areas (app.js:148)
    expect "app.js (${p}) nghe yêu cầu vùng soạn thảo của trình dựng (bs-prose-areas)" "$([ "$(rel_count "$out" 'bs-prose-areas')" -ge 1 ] && echo 1 || echo 0)" "1"
    # #1577: the page builder chunk app.js names (admin-lazy.js: bsBuilder)
    b=$({ grep -oE 'admin-builder-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    # #1571: the results page's chunk app.js names (admin-lazy.js: bsSearchPage)
    sp=$({ grep -oE 'admin-search-page-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    v=$({ grep -oE 'admin-search-quick-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    [ -n "$v" ] || die "app.js (${p}) không gọi phần «Kết quả nhanh» (admin-search-quick-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» tải được (/build/assets/${v})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» gửi yêu cầu kèm X-Requested-With" "$([ "$(rel_count "$out" 'X-Requested-With')" -ge 1 ] && echo 1 || echo 0)" "1"
    [ -n "$b" ] || die "app.js (${p}) không gọi phần trình dựng trang (admin-builder-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${b}" || true)
    expect "phần trình dựng trang tải được (/build/assets/${b})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${b}" || true)
    expect "phần trình dựng trang có mã giữ băng tiêu đề của trang chỉ có chữ (proseHead)" "$([ "$(rel_count "$out" 'proseHead')" -ge 1 ] && echo 1 || echo 0)" "1"
    [ -n "$sp" ] || die "app.js (${p}) không gọi phần trang «Kết quả tìm kiếm» (admin-search-page-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${sp}" || true)
    expect "phần trang «Kết quả tìm kiếm» tải được (/build/assets/${sp})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${sp}" || true)
    expect "phần trang «Kết quả tìm kiếm» có mã phím lên/xuống giữa các dòng (data-ks-row)" "$([ "$(rel_count "$out" 'data-ks-row')" -ge 1 ] && echo 1 || echo 0)" "1"
    # #1729: what step 4 checked, again with the new code serving, then the table read as the app reads it: one fresh
    # artisan process (the code on disk) as app_user, in ${HOST}'s website context (Tenancy::enter, the model's
    # site scope), in a READ ONLY transaction that is rolled back. Prints: ok <rows of ${HOST}>
    rel_ldd_after
    n=$(q "select coalesce((select site_id::text from domains where hostname = '${HOST}'), 'none')")
    [[ "$n" =~ ^[1-9][0-9]*$ ]] || die "không đọc được website của ${HOST}: '$n'"
    out=$(art tinker --execute='use App\Modules\Cms\Models\LegalDocumentDetail as M; use App\Modules\Tenancy\Context\Tenancy as T; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); echo "ok ", app(T::class)->enter('"${n}"', fn () => M::query()->count()); } finally { DB::rollBack(); }' 2>&1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (văn bản của ${HOST}): $(tail -3 <<<"$out" | tr '\n' ' ')"
    expect "bảng văn bản đọc được qua app (app_user, trong website ${HOST}, chỉ đọc)" "$(tail -1 <<<"$out" | grep -cE '^ok [0-9]+ *$' || true)" "1"
    note "chưa kiểm (cần phiên quản trị): lưu một văn bản và mục «Văn bản» trong trang quản trị (mục có khoá legal_documents lúc này: $(q "$REL_LEGAL_SECTIONS_SQL"))"
    # #1748: the cached config still reads redis; the new code's rule for the widget (LoginTurnstile.php:31,
    # FormComponent.php:91), asked in one fresh artisan process: ok <keys set> <switch on> <covers HOST> <covers console>
    out=$(art config:show cache.default 2>&1) || die "config:show lỗi: ${out}"
    expect "cache.default là redis sau khi nạp lại" "$(grep -cE '^ *cache\.default[ .]+redis *$' <<<"$out" || true)" "1"
    out=$(art tinker --execute='use App\Modules\Shared\Support\TurnstileHosts as H; use App\Modules\Shared\Support\TurnstileVerifier as V; use App\Modules\Admin\Support\LoginTurnstile as L; echo "ok ", (int) app(V::class)->isConfigured(), " ", (int) L::enabled(), " ", (int) H::covers("'"${HOST}"'"), " ", (int) H::covers("'"${REL_CONSOLE}"'");' 2>&1 || true)
    note "tinker (luật ô kiểm Turnstile): $(tail -3 <<<"$out" | tr '\n' ' ')"
    out=$(tail -1 <<<"$out")
    [[ "$out" =~ ^ok\ ([01])\ ([01])\ ([01])\ ([01])\ *$ ]] || die "tinker luật ô kiểm Turnstile không in 'ok a b c d': '$out'"
    c=$(( BASH_REMATCH[1] * BASH_REMATCH[2] * BASH_REMATCH[3] )); w=$(( BASH_REMATCH[1] * BASH_REMATCH[2] * BASH_REMATCH[4] )); t=${BASH_REMATCH[3]}
    h=$(rel_body "$HOST" /admin/login) || die "không gọi được /admin/login của ${HOST}"
    expect "${HOST}/admin/login (qua app) có ô kiểm Turnstile đúng khi luật mới bảo có (${c})" "$(rel_count "$h" "$REL_WIDGET")" "$c"
    h=$(rel_body "$REL_CONSOLE" /login) || die "không gọi được /login của ${REL_CONSOLE}"
    expect "${REL_CONSOLE}/login (qua app) có ô kiểm Turnstile đúng khi luật mới bảo có (${w})" "$(rel_count "$h" "$REL_WIDGET")" "$w"
    if [ "$t" = 0 ]; then
        expect "không trang nào của ${HOST} (tên miền riêng, không có ô kiểm của nền tảng) in ô kiểm Turnstile" "$(rel_store_widgets)" "0"
    else
        note "${HOST} thuộc tên miền nền tảng: ô kiểm trên các trang của nó lúc này $(rel_store_widgets) (chỉ báo)"
    fi
    for p in submissions_per_site_per_hour owner_mails_per_site_per_hour address_unknown_per_form_per_minute; do
        out=$(art config:show "forms.lead_ceilings.${p}" 2>&1) || die "config:show lỗi: ${out}"
        expect "forms.lead_ceilings.${p} là một số dương" "$(grep -cE "^ *forms\.lead_ceilings\.${p}[ .]+[1-9][0-9]* *\$" <<<"$out" || true)" "1"
    done
    note "trần mỗi website: $(art config:show forms.lead_ceilings 2>&1 | grep -oE '(submissions|owner_mails|address_unknown)[a-z_]* [ .]+[0-9]+' | sed -E 's/ [ .]+/=/' | paste -sd' ' - || true)"
    note "chưa kiểm (cần một lần gửi biểu mẫu thật, hay một trình duyệt): trần mỗi giờ của website, địa chỉ không rõ qua Cloudflare của khách, đăng nhập trên ${REL_CONSOLE} qua ô kiểm"
    # #1766: the end state of its three one-offs, again with the new code serving
    expect "website dùng thử còn công cụ theo dõi" "$(q "$TRIAL_TOOLS_ON_SQL")" "0"
    expect "website không ở gói Dùng thử đang bật công cụ theo dõi hoặc mã nhúng mà khóa không bật" "$(q "$TRACKING_PAID_AT_RISK_SQL")" "0"
    expect "website không gói nào thiếu giá trị tracking.integrations" "$(q "$TRACKING_PLANLESS_NO_VALUE_SQL")" "0"
    expect "gói dùng thử có quyền tracking.integrations của riêng nó" "$(q "$TRIAL_GRANT_MISSING_SQL")" "0"
    # #1736: the one-off's verify ran at step 7; the rows now
    note "số dòng site_counters của các số đếm mới: $(q "$REL_METRIC_BY_NAME_SQL")"
    note "chưa kiểm (cần phiên quản trị): các thẻ số của «Tổng quan»"
    # #1575: the sign-up hand-off on av1's admin: with no token SignupHandoffController::enter signs nobody in and
    # sends the browser to the sign-in page (303); nothing else is written than a guest's session and throttle count
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${HOST}/admin/signup/enter" || true)
    expect "khách mở /admin/signup/enter không có mã (không phiên) nhận 303" "${n%% *}" "303"
    v=${n#* }
    expect "khách mở /admin/signup/enter được chuyển sang trang đăng nhập quản trị" "${v#http*://}" "${HOST}/admin/login"
    # #1571: the results page's route, behind the signed-in admin stack; a guest (no session) gets the redirect every
    # admin guest gets (redirectGuestsTo), like /admin/content below
    out=$(rel_route_mw admin.search)
    note "route:list admin.search: $(head -1 <<<"$out")"
    expect "có đường trang «Kết quả tìm kiếm» của quản trị (GET|HEAD admin/search)" "$(head -1 <<<"$out")" "GET|HEAD admin/search"
    expect "đường «Kết quả tìm kiếm» đi qua bước đăng nhập (Authenticate)" "$(grep -cxF 'Illuminate\Auth\Middleware\Authenticate' <<<"$out" || true)" "1"
    expect "đường «Kết quả tìm kiếm» chỉ cho thành viên của website (EnsureTenantMember)" "$(grep -cxF 'App\Modules\Rbac\Http\Middleware\EnsureTenantMember' <<<"$out" || true)" "1"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${HOST}/admin/search?q=gi" || true)
    expect "khách mở /admin/search (không phiên) nhận chuyển hướng" "${n%% *}" "302"
    v=${n#* }
    expect "khách mở /admin/search được chuyển sang trang đăng nhập quản trị" "${v#http*://}" "${HOST}/admin/login"
    # #1575/#1588: Horizon runs after its restart, and its container loads the sign-up job
    expect "Horizon đang chạy sau khi khởi động lại (horizon:status)" "$(rel_horizon_running)" "1"
    expect "container horizon nạp được lớp việc ${REL_SIGNUP_JOB}" "$(docker exec -e C="$REL_SIGNUP_JOB" "${PREFIX}horizon" php -r 'require "/app/vendor/autoload.php"; echo class_exists(getenv("C")) ? 1 : 0;' 2>&1 || true)" "1"
    # #1605 (since release 67): ${HOST} stays the primary, av1's subdomain still sends visitors to it
    expect "${HOST} vẫn là tên miền chính, HTTPS đang bật, đã xác minh, không hỏng" "$(q "$REL_PRIMARY_SQL")" "primary|active|verified|ok"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${REL_OLD_HOST}/gioi-thieu" || true)
    expect "https://${REL_OLD_HOST}/gioi-thieu vẫn trả 301" "${n%% *}" "301"
    v=${n#* }
    expect "https://${REL_OLD_HOST}/gioi-thieu vẫn chuyển sang ${HOST}" "${v#http*://}" "${HOST}/gioi-thieu"
    # NOINDEX_PLATFORM_SUBDOMAINS (since release 67): the cached value, and the customer's domain never carries the
    # header (ServeOnPrimaryDomain.php:66-67)
    out=$(art config:show tenancy.noindex_platform_subdomains 2>&1) || die "config:show lỗi: ${out}"
    expect "tenancy.noindex_platform_subdomains = true sau khi nạp lại" "$(grep -cE 'tenancy\.noindex_platform_subdomains[ .]+true' <<<"$out" || true)" "1"
    expect "https://${HOST}/ không gửi X-Robots-Tag" "$(curl -sI -m 15 "https://${HOST}/" | grep -ciE '^x-robots-tag:' || true)" "0"
    expect "${HOST}/ qua app không gửi X-Robots-Tag" "$(rel_head "$HOST" / | grep -ciE '^x-robots-tag:' || true)" "0"
    # #1565: the console's customer list (Platform\Tenants\Index → CustomerDirectory::page, first page, no search: SELECTs
    # only) and, for each customer on it, the new count and the limit the customer page, the site wizard and
    # ProvisionSite read (SiteLimit::counted(), ::max(): SELECTs). One fresh artisan process (the code on disk), in a
    # READ ONLY transaction that is rolled back. Prints: Billing's count bound (1), rows, customers, the rows' counts
    out=$(art tinker --execute='use App\Modules\Admin\Support\Customers\CustomerDirectory as D; use App\Modules\Tenancy\Entitlement\SiteLimit as L; use App\Modules\Shared\Contracts\SitePlanHolder as H; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $p = app(D::class)->page("", "", [], 10, "", ""); $l = app(L::class); $c = 0; foreach ($p["rows"] as $t) { $c += $l->counted((int) $t->id); $l->max((int) $t->id); } echo "ok ", (int) app()->bound(H::class), " ", count($p["rows"]), " ", $p["counts"]["groups"]["all"], " ", $c; } finally { DB::rollBack(); }' 2>&1 | tail -1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (danh sách khách hàng): $(tail -3 <<<"$out" | tr '\n' ' ')"
    expect "danh sách khách hàng của trang điều hành và số website tính vào giới hạn của từng khách đọc được (chỉ đọc)" "$(grep -cE '^ok 1 ([0-9]|10) [0-9]+ [0-9]+ *$' <<<"$out" || true)" "1"
    note "trang đầu danh sách khách hàng: ${out#ok 1 } (dòng, tổng khách, tổng website tính vào giới hạn của các dòng)"
    # #1573 (since release 64): the index as release 64 left it
    expect "chỉ mục ${REL_IDX} có, đúng định nghĩa, hợp lệ" "$(q "$IDX_DEF_SQL")" "${REL_IDX_DEF}|valid"
    # the console's website search (Platform\Search → WebsiteSource → SiteDirectory::matches(), ::matchCountUpTo() with
    # AdminSearch::CAP = 100; SELECTs only), one fresh artisan process, in a READ ONLY transaction that is rolled back.
    # Prints: rows of the first page (at most 5), the count up to 101
    n=$(q "$SEARCH_BY_HOST_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm website có địa chỉ chứa «${REL_SEARCH}» không ra số: '$n'"
    out=$(art tinker --execute='use App\Modules\Admin\Support\Sites\SiteDirectory as S; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $d = app(S::class); $m = $d->matches("baoson.net", 5); echo "ok ", count($m["rows"]), " ", $d->matchCountUpTo("baoson.net", 100); } finally { DB::rollBack(); }' 2>&1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (tìm website «${REL_SEARCH}»): $(tail -3 <<<"$out" | tr '\n' ' ')"
    out=$(tail -1 <<<"$out")
    expect "tìm website của trang điều hành chạy được (chỉ đọc)" "$(grep -cE '^ok [0-5] [0-9]+ *$' <<<"$out" || true)" "1"
    r=$(cut -d' ' -f2 <<<"$out"); c=$(cut -d' ' -f3 <<<"$out"); c=${c//[[:space:]]/}
    if [ "$n" -ge 1 ]; then
        w=$(( n < 5 ? n : 5 )); v=$(( n < 101 ? n : 101 ))
        expect "tìm «${REL_SEARCH}» ra ít nhất ${w} website ở trang đầu (được ${r})" "$([ "$r" -ge "$w" ] && echo 1 || echo 0)" "1"
        expect "đếm «${REL_SEARCH}» ít nhất ${v} (được ${c})" "$([ "$c" -ge "$v" ] && echo 1 || echo 0)" "1"
    else
        note "chưa kiểm: không website đang dùng nào có địa chỉ chứa «${REL_SEARCH}» lúc này, nên tìm ra ${r} dòng, đếm ${c} không so được với gì"
    fi
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    out=$(art billing:roll 2>&1) || die "billing:roll lỗi: ${out}"
    expect "billing:roll chạy được và không có gì để làm" "$(grep -cF 'Renewed 0 plan(s); ended 0; 0 past due; 0 with a paid renewal staff must settle; 0 failed.' <<<"$out")" "1"
    out=$(art billing:renew 2>&1) || die "billing:renew lỗi: ${out}"
    expect "billing:renew từ chối vì công tắc đang tắt" "$(grep -cF 'Checkout is switched off (checkout_off)' <<<"$out")" "1"
    out=$(art billing:expire 2>&1) || die "billing:expire lỗi: ${out}"
    expect "billing:expire chạy được và không có gì để làm" "$(grep -cF 'Expired 0 checkout(s); cancelled 0 plan change checkout(s) past their days of grace; expired 0 plan(s) never paid; 0 failed.' <<<"$out")" "1"
    expect "thuê bao | đơn theo trạng thái không đổi so với bước 0" "$(q "$BY_STATUS_SQL")" "$(cat "$STATE/by-status-before")"
    expect "hoá đơn điện tử theo loại:trạng thái không đổi so với bước 0" "$(q "$EINVOICES_BY_KIND_SQL")" "$(cat "$STATE/einvoices-before")"
    # #1556: what release 60's step 4 left (2134), and nothing paused since
    expect "sites.last_admin_seen_at có, timestamptz, được để trống" "$(q "$SEEN_COL_SQL")" "timestamp with time zone|null"
    expect "ràng buộc trạng thái website nhận paused và đã VALIDATE" "$(q "$STATUS_CHECK_SQL")" "tp"
    expect "không website nào tạm dừng" "$(q "$PAUSED_SQL")" "0"
    out=$(art config:show trial.idle_pause_enabled 2>&1) || die "config:show lỗi: ${out}"
    expect "tạm dừng website dùng thử bỏ không đang tắt (TRIAL_IDLE_PAUSE_ENABLED)" "$(grep -cE 'trial\.idle_pause_enabled[ .]+false' <<<"$out" || true)" "1"
    # --dry-run only reads (count(): SELECTs); every website counts its idle days from release 60's step 4
    out=$(art billing:pause-idle-trials --dry-run 2>&1) || die "billing:pause-idle-trials --dry-run lỗi: ${out}"
    expect "billing:pause-idle-trials --dry-run chạy được, không website nào sẽ bị tạm dừng" "$(grep -cF 'Dry run: 0 idle trial website(s) would be paused now (pausing is off).' <<<"$out" || true)" "1"
    # #1552/#1557/#1575: sign-up stays shut (SIGNUP_HOST blank, SIGNUP_ENABLED false): signup.website, .retry, .handoff
    # and .progress are inside the same host block, so no route named signup.… exists. route:list --name filters by
    # «contains»: since #1575 it also lists admin.signup.enter (every admin's hand-off, checked above)
    expect "đường có tên chứa «signup.»: chỉ admin.signup.enter, không đường nào của trang đăng ký khách hàng" "$(rel_route_names signup.)" "admin.signup.enter"
    out=$(art config:show signup.enabled 2>&1) || die "config:show lỗi: ${out}"
    expect "đăng ký khách hàng đang tắt" "$(grep -cE 'signup\.enabled[ .]+false' <<<"$out" || true)" "1"
    # #1554: the quick search route is there, behind the admin's sign-in; a guest (no session, no sign-in here)
    # gets the redirect every admin guest gets (redirectGuestsTo; shouldRenderJsonWhen covers api/* only), never JSON
    out=$(art route:list --name=admin.search.quick -v 2>&1) || die "route:list lỗi: ${out}"
    expect "có đường tìm nhanh của quản trị (GET|HEAD admin/search/quick)" "$(grep -cE '^ *GET\|HEAD +admin/search/quick ' <<<"$out" || true)" "1"
    expect "đường tìm nhanh đi qua bước đăng nhập (Authenticate)" "$(grep -cE 'Illuminate\\Auth\\Middleware\\Authenticate *$' <<<"$out" || true)" "1"
    n=$(curl -s -m 15 -o /dev/null -H 'Accept: application/json' -w '%{http_code} %{redirect_url}' "https://${HOST}/admin/search/quick?q=ab" || true)
    expect "khách gọi tìm nhanh (không phiên) nhận chuyển hướng, không có JSON" "${n%% *}" "302"
    v=${n#* }
    expect "khách gọi tìm nhanh được chuyển sang trang đăng nhập quản trị" "${v#http*://}" "${HOST}/admin/login"
    # #1561: the console's quick search, on the console host behind the operator stack; a guest goes to the
    # console's sign-in (redirectGuestsTo: the platform host → platform.login), never JSON
    out=$(art route:list --name=platform.search.quick -v 2>&1) || die "route:list lỗi: ${out}"
    expect "có đường tìm nhanh của trang điều hành (GET|HEAD ${REL_CONSOLE}/search/quick)" "$(grep -cE "^ *GET\\|HEAD +${REL_CONSOLE_RE}/search/quick platform\\.search\\.quick " <<<"$out" || true)" "1"
    expect "đường tìm nhanh của trang điều hành đi qua bước đăng nhập (Authenticate)" "$(grep -cE 'Illuminate\\Auth\\Middleware\\Authenticate *$' <<<"$out" || true)" "1"
    expect "đường tìm nhanh của trang điều hành chỉ cho người điều hành (EnsurePlatformAccess)" "$(grep -cE 'App\\Modules\\Rbac\\Http\\Middleware\\EnsurePlatformAccess *$' <<<"$out" || true)" "1"
    n=$(curl -s -m 15 -o /dev/null -H 'Accept: application/json' -w '%{http_code} %{redirect_url}' "https://${REL_CONSOLE}/search/quick?q=ab" || true)
    expect "khách gọi tìm nhanh trang điều hành (không phiên) nhận chuyển hướng, không có JSON" "${n%% *}" "302"
    v=${n#* }
    expect "khách gọi tìm nhanh trang điều hành được chuyển sang trang đăng nhập của nó" "${v#http*://}" "${REL_CONSOLE}/login"
    # #1549: a guest keeps the 404
    p=$(cat "$STATE/av1-unpublished")
    if [ "$p" != - ]; then
        expect "khách vào địa chỉ chưa công khai $p vẫn nhận 404" "$(code "$p" '%{http_code}')" "404"
    else
        note "av1 không có trang hay bài chưa công khai trả 404 ở bước 0: chưa kiểm 404 của khách"
    fi
    # #1553: the route answers without storing anything for a body of the wrong shape
    expect "POST /_consent với thân rỗng trả 422 (không ghi gì)" "$(rel_consent_post '{}')" "422"
    h=$(page /) || die "không gọi được trang chủ av1"
    # #1566: whatever av1 had on, the dialog names no Messenger tool now
    expect "hộp thoại cookie av1 không nêu «Facebook Messenger Chat»" "$(rel_dialog_messenger "$h")" "0"
    if [ "$(cat "$STATE/av1-consent-tools")" != 0 ]; then
        expect "trang chủ av1 có thanh cookie (ẩn, sf-consent.js mở)" "$(rel_count "$h" 'data-sf-consent-bar hidden>')" "1"
        expect "nút «Từ chối» (thanh và hộp thoại)" "$(rel_count "$h" 'data-sf-consent-do="reject">')" "2"
        expect "nút «Tùy chọn» của thanh" "$(rel_count "$h" 'data-sf-consent-do="options"')" "1"
        expect "nút «Đồng ý tất cả» (thanh và hộp thoại)" "$(rel_count "$h" 'data-sf-consent-do="accept">')" "2"
        expect "chân trang có «Cài đặt cookie»" "$(rel_count "$h" 'data-sf-consent-open')" "1"
        # #1555 + #1559: the dialog's config as consent.blade.php encodes it: l, v, p, g; `c`
        # (ConsentBanner::cleanup(), a list: empty unless the host starts with `www.` and is no platform subdomain; on a `www.`
        # host only when the name without it is a verified domain of the same website, which this file does not
        # read), so for a ${HOST} without `www.` no `c`; and `s` = 1 exactly when ${HOST} is a platform subdomain
        sx= cx= cl=", không có c"
        [ "$(cat "$STATE/av1-domain-kind")" != subdomain ] || sx=',&quot;s&quot;:1'
        if [[ "$HOST" == www.* ]]; then
            cx='(,&quot;c&quot;:\[&quot;[a-z0-9.-]+&quot;\])?'
            cl=", c chưa kiểm"
            note "chưa kiểm: có c hay không trong cấu hình thanh cookie (${HOST} bắt đầu bằng www.: c có khi ${HOST#www.} là tên miền đã xác minh của cùng website)"
        fi
        v=$(grep -oE 'data-sf-consent="[^"]*"' <<<"$h" || true)
        expect "hộp thoại có đúng một cấu hình data-sf-consent" "$(grep -c . <<<"$v" || true)" "1"
        expect "cấu hình có l, v, p = /_consent, g${cl}${sx:+, có s = 1}" "$(grep -cE '^data-sf-consent="\{&quot;l&quot;:&quot;[a-z]{2,3}(-[A-Za-z0-9]{2,8})?&quot;,&quot;v&quot;:&quot;[A-Za-z0-9._-]{1,64}&quot;,&quot;p&quot;:&quot;/_consent&quot;,&quot;g&quot;:\[[^]]*\]'"${cx}${sx}"'\}"$' <<<"$v" || true)" "1"
        note "POST /_consent 204 không chạy ở đây: một lần gọi thật sẽ ghi một dòng đồng ý giả vào dữ liệu thật của av1"
    else
        expect "trang chủ av1 không in thanh cookie (av1 không bật công cụ nào phải hỏi)" "$(rel_count "$h" 'data-sf-consent')" "0"
        note "av1 không hỏi đồng ý: thanh cookie, «Cài đặt cookie» và POST 204 chưa kiểm ở đây"
    fi
    # #1548
    out=$(page /robots.txt) || die "không gọi được /robots.txt của av1"
    if [ "$(cat "$STATE/av1-noindex")" = 0 ]; then
        expect "robots.txt của av1 như trước khi lên" "$(printf '%s' "$out" | sha256sum | cut -c1-64)" "$(cat "$STATE/av1-robots")"
        expect "trang chủ av1 noindex như trước khi lên" "$(rel_count "$h" 'content="noindex')" "$(cat "$STATE/av1-home-noindex")"
    else
        expect "robots.txt của av1 đóng (gói ẩn khỏi công cụ tìm kiếm)" "$(grep -cx 'Disallow: /' <<<"$out" || true)" "1"
    fi
    # #1582 (since release 65): what its step 4 left; printed only: page-toc pages without a kind
    expect "cột entries.page_kind có, varchar(20), được để trống" "$(q "$KIND_COL_SQL")" "character varying(20)|null"
    expect "ràng buộc entries_page_kind_check đã VALIDATE" "$(q "$KIND_CHECK_SQL")" "validated"
    note "trang page-toc chưa có loại lúc này (chỉ báo): $(q "$TOC_UNKINDED_SQL"); trang văn bản pháp lý: $(q "$LEGAL_SQL")"
    # #1582 (since release 65): av1's privacy page keeps its contents list, by its kind: the app's own render, then
    # the public address, printed only
    c=$(cat "$STATE/av1-toc-links")
    if [ "$c" -ge 2 ]; then
        t=$(page "$REL_TOC_PATH") || die "không gọi được ${REL_TOC_PATH} của av1"
        n=$(rel_count "$t" "$REL_TOC_LINK")
        expect "${REL_TOC_PATH} của av1 (qua app) có mục lục, ít nhất 2 mục (được ${n}; bước 0: ${c})" "$([ "$n" -ge 2 ] && echo 1 || echo 0)" "1"
        t=$(rel_get "https://${HOST}${REL_TOC_PATH}" || true)
        note "${REL_TOC_PATH} của av1 qua địa chỉ công khai: $(rel_count "$t" "$REL_TOC_LINK") mục lục"
    else
        note "chưa kiểm: mục lục của ${REL_TOC_PATH} trên av1 có ${c} mục ở bước 0 (dưới 2), không so được"
    fi
    note "chưa kiểm (cần phiên quản trị và trình duyệt): «Soạn thảo» của trình dựng trang, công cụ danh sách một hàng và «Lọc thêm», khoá màn thành viên ngoài gói, thẻ «Tổng quan»; anh thử tay trên ${HOST} sau khi lên"
    note "Bước riêng của anh (không thuộc bản này): deploy Worker ảnh (#1745) bằng wrangler, docs/runbooks/media-worker-deploy.md"
}
