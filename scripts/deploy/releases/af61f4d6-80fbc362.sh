# Release file: prod af61f4d6 → 80fbc362 (main on 18/12, the merge of #1765). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/af61f4d6-80fbc362.sh
# Runs after 36c9d557-af61f4d6.sh (step 0 stops unless prod is at af61f4d6).
# Range (release 68; 46 commits, `git log af61f4d6..80fbc362`):
#   feat(ai): AI credit lots, spent after the month's allowance (#1652): migrations 2137 (below); AiQuotaBook settles
#     a hold at the larger of its own and the current allowance (AiQuotaBook.php:93). Nothing in app/ calls
#     ai_credit_grant or names ai_credit_lots yet, so no lot is written by this release.
#   perf(admin): admin and console pages name their own empty speculation rules (#1617): OwnSpeculationRules sets
#     Speculation-Rules: "/_speculation.json" on HTML answers (OwnSpeculationRules.php:24, :37-38), in the five
#     admin/console groups (routes/web.php:132, :193, :204, :309, :390); the route admin.speculation-rules answers
#     {} as application/speculationrules+json with no session (routes/web.php:601-607).
#   feat(storefront): a page without its own robots line prints max-image-preview:large (#1705):
#     themes/default/partials/head.blade.php:28-32 (a page's own line, always a noindex one, wins).
#   fix(auth): email-verification links name the account by its ulid (#1693): both /email/verify/{id}/{hash} routes
#     check the signature first (routes/web.php:146, :359), then User::fromVerifyLink (User.php:129-136); the link
#     carries the ulid (AdminServiceProvider.php:315).
#   perf(storefront): the consent bar is printed hidden right after the skip link with a fixed boot script that
#     shows it before the first paint (#1667): themes/default/partials/consent-bar.blade.php:13, :24 (included by every
#     layout with a skip link, e.g. layouts/page.blade.php:11); its CSP hash (StorefrontCsp.php:71,
#     StorefrontChrome.php:821); sf-consent.js marks <html> data-sf-consent-ready (sf-consent.js:461).
#   feat(admin): AI re-translates a language version that has text, once confirmed (#1644): the confirm dialog's
#     note line (resources/js/sweet-confirm.js:51, inside app.js: app.js:8).
#   feat(admin): post editor offers only its own section's categories (#1647).
#   fix(mail): readable buttons, phone fit and the platform's name in every mail (#1653): resources/views/vendor/mail.
#   feat(auth): text size, focus rings, borders, card width on the sign-in pages (#1706), step two shows one way at
#     a time (#1639), footer contrast (#1635), the reset page says why a link fails (#1741) and checks it as the
#     page opens (#1648): public/assets/css/auth.css, linked as ?v=17 (layouts/auth.blade.php:15,
#     platform-intro.blade.php:20); feat(admin): a text size picked there carries into the admin (#1765).
#   feat(account): a quiet security reminder in the shell and a security check on «Bảo mật» (#1684).
#   fix(signup): one verify at a time per session, tighter step 3/4 gates (#1616); a proved sign-up is never swapped
#     for a newer one (#1701). Sign-up stays off on prod.
#   fix(admin): support sessions save no look to the customer's account (#1767); the security dot (#1769);
#     neutral «Ví dụ:» examples (#1651); domains screen texts (#1682).
#   feat(cms): CreateEntryDraft (#1715), an action no route, command or job calls yet.
#   chore(deps): webauthn-lib 5.3.18 → 5.3.19 (the one production package), larastan, phpstan, rector (dev) and type
#     fixes (#1621); chore(deps-dev): vite 8.4.1 → 8.4.2 (#1581). test(admin) (#1625).
#   ci, docs and the release 67 file: #1756 #1755 #1749 #1692 #1656 #1678 #1650 #1649 #1646 #1645 #1629 #1638 #1637
#     #1636 #1630 #1623 #1619 #1620 #1615 #1614 #1613.
# Migrations (raw SQL, so each has its MIG_OK line; each runs in Laravel's transaction with SET LOCAL lock_timeout 5 s):
#   - 2137_000000: returns at once when ai_credit_lots exists (:40), so step 0 stops unless it does not; else CREATE
#     TABLE ai_credit_lots (:46, platform-wide D6, keyed by tenant_id, no site_id and no RLS: design.md:511), its
#     index (:63), the guard trigger (:82), ai_usage_monthly gains words_from_lots / images_from_lots bigint NOT NULL
#     DEFAULT 0 (:86-87, metadata only) and ai_usage_monthly_from_lots_check added NOT VALID then VALIDATEd (:92);
#     grants: ai_owner SELECT, INSERT, UPDATE; app_user SELECT (:94-101).
#   - 2137_000100: returns at once when ai_credit_grant(text) exists (:673); creates ai_credit_lots_left and
#     ai_credit_grant, replaces ai_usage_hold (same signature, CREATE OR REPLACE), and DROPs then re-creates
#     ai_usage_pool(date, text) (two more OUT columns) and ai_usage_settle(…) (same 23 arguments, two more result
#     columns) (:678-684); column grants on billing_checkouts, billing_checkout_lines, billing_items to ai_owner,
#     owners ai_owner, EXECUTE to app_user (:686-703).
#   PgBouncer restarts after each file (both are raw SQL, so the engine counts them as touching a table; PGB_SKIP is
#   empty: a new table adds col| lines). No MIG_NOTX_OK: neither sets $withinTransaction.
# Schema snapshot: step 4 only adds lines (ai_credit_lots's columns, indexes and constraints; the two
#   ai_usage_monthly columns and ai_usage_monthly_from_lots_check validated). The engine's shrink pattern matches
#   2137_000000's VALIDATE CONSTRAINT (of the constraint the same file adds) and 2137_000100's DROP FUNCTION (the
#   snapshot holds no function): reason in SCHEMA_REMOVED_NONE.
# Old code on the new functions (steps 4–7 and a rollback): it reads `used, held` and `outcome, used, held` by name
#   (AiUsageLedger.php:63, :71 and AiWordQuota.php:60 at af61f4d6), passes the same arguments, and handles a
#   `clamped` answer (AiSettlement.php:28); with no lot the hold counts as before (2137_000100:10-11). The settle
#   does not quite: it caps the charge at the limit it is given (2137_000100:319), and old code passes the hold's own
#   limit (the larger of hold and now only at TARGET, AiQuotaBook.php:93). So if the allowance is raised while a hold
#   is open in steps 4–7 or after a rollback, that settle answers `clamped` and charges less than in full; never more.
# Schedule: unchanged. Env: no new key in config/ or bootstrap/. Config, bootstrap, docker: unchanged.
#   Routes: admin.speculation-rules and the middleware above.
# Composer: composer.lock changes webauthn-lib (production) and three dev packages; declared: composer-lock.
# Npm: package.json + pnpm-lock.yaml (vite); declared: npm (the build is redone at step 6 anyway).
# Assets: app.js (sweet-confirm), sf-consent.js and CSS; BUILD_MARKERS: the confirm note's class in app.js and the
#   module's ready mark in sf-consent.js (both seen in a local build of 80fbc362). No new lazy chunk.
# Step 0: release 67's standing checks (both switches, no website paused, the page_kind column and constraint,
#   Horizon running, the billing gates, the AI writing guide, the platform outbox; av1's privacy page contents,
#   noindex, robots.txt, home page noindex, consent tools, domain kind, an unpublished address that answers 404 to a
#   guest; ${HOST} primary with HTTPS and av1.baoson.net answering 301 to it). Dropped as proved by release 67's smoke:
#   the NOINDEX_PLATFORM_SUBDOMAINS .env line and process checks, the HTTPS state and pending prints, the own-host
#   absolute links. New:
#   - a stop unless ai_credit_lots, ai_credit_grant, ai_credit_lots_left, ai_credit_lots_guard, the two new columns
#     and the new constraint are all absent; the ledger functions as 2108 left them (results, owner ai_owner,
#     SECURITY DEFINER); the roles ai_owner and app_user; the 16 columns the new grants name;
#   - kept for the smoke: the robots line of each storefront page of PAGES (through the app).
# Step 4 (release_schema, old code serving): the table (no RLS, no policy, app_user SELECT only, ai_owner SELECT,
#   INSERT, UPDATE), its guard trigger, no lot, the two columns and the validated constraint, every ledger function's
#   result, owner and grants, none executable by PUBLIC.
# Smoke also: release 67's standing checks (the 2134 and 2136 facts, both switches and the dry run, sign-up off,
#   both quick-search routes and the results page behind their stacks with a guest's 302, /admin/signup/enter 303,
#   POST /_consent 422, the cookie bar and its config, robots.txt and home page noindex as at step 0, /admin/login's
#   app.js with its quick-search, page builder and results page chunks, Horizon running and loading the sign-up job,
#   the console's customer list and website search by tinker, billing:roll/renew/expire with nothing to do, 2135's
#   index, av1's privacy page contents, ${HOST} primary and the 301, the cached noindex_platform_subdomains with no
#   X-Robots-Tag on ${HOST}). Dropped (one-time, proved by release 67): the nav-warm markers and KeepFlashOnNavWarm
#   routes, the Livewire bar switch, the authoritative DNS tinker, site:domain, the netdns2 class loads, the
#   every-minute schedule lines, the web server's certificate orders, a platform subdomain's X-Robots-Tag, the
#   own-host links. New:
#   - #1652: the 2137 facts again, still no lot, and the pool read through the app (AiUsageLedger::pool and the new
#     columns, as app_user in a website's context, READ ONLY, rolled back); a settle itself writes, so «chưa kiểm»;
#   - #1617: the speculation header on /admin/login and the console's /login, none on the home page; the rules
#     address answers 200, its exact type, body {} (through the app; the public answers printed);
#   - #1705: every storefront page without a robots line at step 0 prints exactly max-image-preview:large, every
#     noindex page keeps its noindex and gains no max-image-preview;
#   - #1693: unsigned verify links answer 403 on ${HOST}'s admin and on the console;
#   - #1667: when av1 asks for consent, the bar right after the skip link, its boot script, and the home page's CSP
#     allowing that script (its hash, or 'unsafe-inline' where the website's embed code is printed);
#   - #1706: /admin/login links auth.css?v=17; webauthn-lib 5.3.19 installed;
#   - «chưa kiểm» lines for what needs a signed-in member or a browser, and the owner's try of row 174 («Dịch lại»).
# Release notes:
#   - #1693: while old workers still serve during the reload, a verify link made by the new code (a ulid) gives a 500
#     on an old worker (User::find of a ulid); the window is the reload's few seconds. The numeric-id fallback
#     (User.php:135) is dropped in the NEXT release, not this one.
#   - #1644 + #1647: after the smoke passes the owner tries row 174 («Dịch lại») in the admin.
#   - Run outside 09:15–09:50 VN and not near 07:00 VN (00:00 UTC).
# Rollback: code only. The table, columns, constraint and functions stay; the old code runs on them (above) and never
#   names the lots or the new columns. The release writes no row outside 2137 (which writes none: a new empty table, a
#   constant default); 2137's own down() refuses while a lot exists.
# shellcheck shell=bash disable=SC2034
OLD=af61f4d65b00080774acc52c63ef9d4bfc344819
TARGET=80fbc362752c5276dbb6bd1c58c138626f55c76e
# An Vinh's primary domain since 16/12: av1.baoson.net answers 301 to it (ServeOnPrimaryDomain), so pages and the
# av1-* checks below go through this host; the SQL reads the website by ${HOST} too
HOST=ckanvinh.vn
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(composer-lock migration npm)

MIGRATIONS=(
    2137_01_01_000000_create_ai_credit_lots
    2137_01_01_000100_spend_ai_credit_lots_in_the_ledger
)
declare -gA MIG_OK=(
    [2137_01_01_000000_create_ai_credit_lots]="new empty platform table ai_credit_lots (FKs to tenants and billing_checkouts ON DELETE RESTRICT, UNIQUE ulid and checkout_id, CHECKs, index (tenant_id, book, expires_at, id), guard trigger), two bigint NOT NULL DEFAULT 0 columns on ai_usage_monthly (metadata only) and a CHECK added NOT VALID then VALIDATEd; grants; raw SQL in the migrator's transaction, lock_timeout 5s; no existing row written; does nothing when the table exists (step 0 stops then); reviewed in #1652"
    [2137_01_01_000100_spend_ai_credit_lots_in_the_ledger]="functions only: new ai_credit_lots_left and ai_credit_grant, ai_usage_hold replaced in place, ai_usage_pool and ai_usage_settle dropped and re-created with the same arguments and more result columns (callers read by name); the INSERT/UPDATE/DELETE the scan sees are inside function bodies, not run here; column grants to ai_owner, owners, EXECUTE to app_user; one transaction, lock_timeout 5s; does nothing when ai_credit_grant(text) exists (step 0 stops then); reviewed in #1652"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2137_000000 validates ai_usage_monthly_from_lots_check, which the same file adds NOT VALID (step 0 stops unless it is absent); 2137_000100 drops and re-creates the functions ai_usage_pool and ai_usage_settle, which the snapshot does not hold: the snapshot only gains lines (ai_credit_lots, the two ai_usage_monthly columns, the validated CHECK)"
BUILD_DYNAMIC=()
# #1644's note line in the confirm dialog (sweet-confirm.js:51, bundled into app.js) and #1667's ready mark
# (sf-consent.js:461); neither string is in resources/ at af61f4d6
BUILD_MARKERS=("resources/js/app.js bs-swal-note" "resources/js/sf-consent.js data-sf-consent-ready")
ONEOFFS_PRE=()
ONEOFFS=()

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

# #1652, migrations 2137. Step 0: what 2137 creates must not exist yet (both files return at once when their first
# object exists: 2137_000000:40, 2137_000100:673): the table, the functions, the two columns, the constraint
REL_LOTS_ABSENT_SQL="select coalesce(to_regclass('public.ai_credit_lots')::text, 'none') || '|' || coalesce(to_regprocedure('public.ai_credit_grant(text)')::text, 'none') || '|' || coalesce(to_regprocedure('public.ai_credit_lots_left(bigint, text, timestamptz)')::text, 'none') || '|' || coalesce(to_regprocedure('public.ai_credit_lots_guard()')::text, 'none') || '|' || (select count(*) from pg_attribute a where a.attrelid = 'public.ai_usage_monthly'::regclass and a.attname in ('words_from_lots', 'images_from_lots') and not a.attisdropped) || '|' || (select count(*) from pg_constraint k where k.conname = 'ai_usage_monthly_from_lots_check')"
# the ledger functions by signature (2108_01_01_000200 and 2137_000100: ai_usage_settle keeps its 23 arguments,
# SETTLE_ARGS at 2137_000100:63-64)
REL_SETTLE='public.ai_usage_settle(text, text, smallint, smallint, text, bigint, bigint, text, text, integer, integer, integer, integer, smallint, smallint, bigint, text, integer, text, bigint, date, integer, bigint)'
REL_POOL='public.ai_usage_pool(date, text)'
REL_HOLD='public.ai_usage_hold(text, date, text, bigint, bigint, integer)'
REL_GRANT='public.ai_credit_grant(text)'
REL_LOTS_LEFT='public.ai_credit_lots_left(bigint, text, timestamptz)'
rel_fn() { # rel_fn <signature> [args]: "<result, or with args the argument list> / <owner> / definer|invoker"; none = missing
    local what='pg_get_function_result(p.oid)'
    [ "${2:-}" != args ] || what='pg_get_function_arguments(p.oid)'
    q "select coalesce((select ${what} || ' / ' || r.rolname || ' / ' || case when p.prosecdef then 'definer' else 'invoker' end from pg_proc p join pg_roles r on r.oid = p.proowner where p.oid = to_regprocedure('$1')), 'none')"
}
rel_exec() { # rel_exec <role|public> <signature>: 1 when the role may EXECUTE it, 0 when not; none = missing
    q "select coalesce((select has_function_privilege('$1', p.oid, 'EXECUTE')::int::text from pg_proc p where p.oid = to_regprocedure('$2')), 'none')"
}
# the roles 2137 grants to, and the 16 columns 2137_000100 grants to ai_owner (:688-690): a missing one fails the file
REL_ROLES_SQL="select count(*) from pg_roles where rolname in ('ai_owner', 'app_user')"
REL_GRANT_COLS_SQL="select count(*) from pg_attribute a where a.attnum > 0 and not a.attisdropped and ((a.attrelid = 'public.billing_checkouts'::regclass and a.attname in ('id', 'ulid', 'tenant_id', 'purpose', 'status', 'applied_at')) or (a.attrelid = 'public.billing_checkout_lines'::regclass and a.attname in ('checkout_id', 'item_id', 'quantity')) or (a.attrelid = 'public.billing_items'::regclass and a.attname in ('id', 'kind', 'book', 'units', 'recurrence', 'valid_months', 'scope')))"
# after 2137: RLS on|forced (none: a platform table, design.md:511) | policies | app_user SELECT, INSERT, UPDATE, DELETE |
# ai_owner SELECT, INSERT, UPDATE | PUBLIC SELECT (2137_000000:94-101)
REL_LOTS_TABLE_SQL="select coalesce((select c.relrowsecurity::int::text || c.relforcerowsecurity::int::text || '|' || (select count(*) from pg_policy p where p.polrelid = c.oid) || '|' || has_table_privilege('app_user', c.oid, 'SELECT')::int::text || has_table_privilege('app_user', c.oid, 'INSERT')::int::text || has_table_privilege('app_user', c.oid, 'UPDATE')::int::text || has_table_privilege('app_user', c.oid, 'DELETE')::int::text || '|' || has_table_privilege('ai_owner', c.oid, 'SELECT')::int::text || has_table_privilege('ai_owner', c.oid, 'INSERT')::int::text || has_table_privilege('ai_owner', c.oid, 'UPDATE')::int::text || '|' || has_table_privilege('public', c.oid, 'SELECT')::int::text from pg_class c where c.oid = to_regclass('public.ai_credit_lots')), 'none')"
REL_LOTS_TRIGGER_SQL="select coalesce((select string_agg(tgname || '|' || tgenabled::text, ',') from pg_trigger where tgrelid = to_regclass('public.ai_credit_lots') and not tgisinternal), 'none')"
REL_LOTS_COUNT_SQL="select count(*) from ai_credit_lots"
REL_FROM_LOTS_COLS_SQL="select coalesce(string_agg(a.attname || ' ' || format_type(a.atttypid, a.atttypmod) || ' ' || case when a.attnotnull then 'notnull' else 'null' end || ' ' || coalesce(pg_get_expr(d.adbin, d.adrelid), '-'), ',' order by a.attname), 'none') from pg_attribute a left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum where a.attrelid = 'public.ai_usage_monthly'::regclass and a.attname in ('words_from_lots', 'images_from_lots') and not a.attisdropped"
REL_FROM_LOTS_CHECK_SQL="select coalesce((select case when k.convalidated then 'validated' else 'NOT-VALID' end from pg_constraint k where k.conname = 'ai_usage_monthly_from_lots_check' and k.conrelid = 'public.ai_usage_monthly'::regclass), 'none')"
# the 2137 facts after the migrations (step 4, old code serving) and again in the smoke
rel_lots_after() {
    expect "bảng ai_credit_lots: không RLS (bảng nền tảng) | 0 policy | app_user chỉ SELECT | ai_owner SELECT, INSERT, UPDATE | PUBLIC không đọc" "$(q "$REL_LOTS_TABLE_SQL")" "00|0|1000|111|0"
    expect "trigger giữ lô (ai_credit_lots_guard) có và đang bật" "$(q "$REL_LOTS_TRIGGER_SQL")" "ai_credit_lots_guard|O"
    expect "chưa có lô AI nào (2137 không ghi dòng, app chưa gọi ai_credit_grant)" "$(q "$REL_LOTS_COUNT_SQL")" "0"
    expect "ai_usage_monthly có words_from_lots, images_from_lots (bigint, NOT NULL, mặc định 0)" "$(q "$REL_FROM_LOTS_COLS_SQL")" "images_from_lots bigint notnull 0,words_from_lots bigint notnull 0"
    expect "ràng buộc ai_usage_monthly_from_lots_check đã VALIDATE" "$(q "$REL_FROM_LOTS_CHECK_SQL")" "validated"
    expect "ai_usage_settle trả thêm from_lots, lots_left (chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_SETTLE")" "TABLE(outcome text, used bigint, held bigint, from_lots bigint, lots_left bigint) / ai_owner / definer"
    expect "ai_usage_pool có thêm OUT from_lots, lots_left (chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_POOL" args)" "p_period date, p_book text, OUT used bigint, OUT held bigint, OUT from_lots bigint, OUT lots_left bigint / ai_owner / definer"
    expect "ai_usage_hold vẫn trả bigint (chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_HOLD")" "bigint / ai_owner / definer"
    expect "ai_credit_grant có (trả text, chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_GRANT")" "text / ai_owner / definer"
    expect "ai_credit_lots_left có (trả bigint, chủ ai_owner)" "$(rel_fn "$REL_LOTS_LEFT")" "bigint / ai_owner / invoker"
    local f
    for f in "$REL_SETTLE" "$REL_POOL" "$REL_GRANT"; do
        expect "app_user được gọi ${f%%(*}" "$(rel_exec app_user "$f")" "1"
    done
    expect "app_user không được gọi public.ai_credit_lots_left" "$(rel_exec app_user "$REL_LOTS_LEFT")" "0"
    for f in "$REL_SETTLE" "$REL_POOL" "$REL_HOLD" "$REL_GRANT" "$REL_LOTS_LEFT"; do
        expect "PUBLIC không được gọi ${f%%(*}" "$(rel_exec public "$f")" "0"
    done
}

# #1705: the robots lines a page prints, as one word: none (no robots line), noindex (a line naming noindex),
# large (exactly the one line max-image-preview:large: head.blade.php:31), other:<the lines>
rel_robots() {
    local m
    m=$({ grep -oE '<meta name="robots" content="[^"]*">' <<<"$1" || true; } | sed -E 's/^<meta name="robots" content="([^"]*)">$/\1/')
    if [ -z "$m" ]; then echo none
    elif grep -qi 'noindex' <<<"$m"; then echo noindex
    elif [ "$m" = 'max-image-preview:large' ]; then echo large
    else echo "other:$(paste -sd'|' - <<<"$m")"; fi
}
# #1617: the empty rules' address (OwnSpeculationRules::PATH, OwnSpeculationRules.php:24) and the header line naming it
REL_SPEC_PATH=/_speculation.json
REL_SPEC_HEADER_RE='^speculation-rules: *"/_speculation\.json"[[:space:]]*$'

release_before() { # read-only, step 0, old code serving
    # the smoke expects both switches still off: read them here too, so a switch turned on since release 60 stops
    # the run before anything changes instead of at step 8 with the new code live
    local sw
    sw=$(art config:show trial.idle_pause_enabled 2>&1) || die "config:show lỗi: ${sw}"
    expect "tạm dừng website dùng thử bỏ không đang tắt trước khi lên" "$(grep -cE 'trial\.idle_pause_enabled[ .]+false' <<<"$sw" || true)" "1"
    sw=$(art config:show signup.enabled 2>&1) || die "config:show lỗi: ${sw}"
    expect "đăng ký khách hàng đang tắt trước khi lên" "$(grep -cE 'signup\.enabled[ .]+false' <<<"$sw" || true)" "1"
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
    # #1652: 2137 meets the ledger as 2108 left it, and nothing of its own exists yet (each file would skip silently)
    expect "chưa có ai_credit_lots, ai_credit_grant, ai_credit_lots_left, ai_credit_lots_guard, hai cột from_lots, ràng buộc from_lots" "$(q "$REL_LOTS_ABSENT_SQL")" "none|none|none|none|0|0"
    expect "ai_usage_settle như 2108 để lại (chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_SETTLE")" "TABLE(outcome text, used bigint, held bigint) / ai_owner / definer"
    expect "ai_usage_pool như 2108 để lại (chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_POOL" args)" "p_period date, p_book text, OUT used bigint, OUT held bigint / ai_owner / definer"
    expect "ai_usage_hold như 2108 để lại (chủ ai_owner, SECURITY DEFINER)" "$(rel_fn "$REL_HOLD")" "bigint / ai_owner / definer"
    expect "vai trò ai_owner và app_user có" "$(q "$REL_ROLES_SQL")" "2"
    expect "16 cột 2137 cấp cho ai_owner có trên billing_checkouts, billing_checkout_lines, billing_items" "$(q "$REL_GRANT_COLS_SQL")" "16"
    local s n p found=-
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
    # #1705: the robots line of each storefront page now (old code, through the app): the smoke expects the new
    # line on each page that has none now, and noindex kept on each noindex page
    : > "$STATE/av1-robots-meta"
    for p in "${PAGES[@]}"; do
        case "$p" in /admin*) continue ;; esac
        s=$(page "$p") || die "không gọi được $p của av1"
        printf '%s %s\n' "$p" "$(rel_robots "$s")" >> "$STATE/av1-robots-meta"
    done
    note "dòng robots của các trang lúc này: $(cut -d' ' -f2 "$STATE/av1-robots-meta" | LC_ALL=C sort | uniq -c | awk '{print $2 "=" $1}' | paste -sd' ' -)"
    # #1549: an av1 address that exists but is not published, 404 now for a guest
    while IFS= read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || continue
        if [ "$(code "$p" '%{http_code}')" = 404 ]; then found=$p; break; fi
    done <<< "$(q "$AV1_UNPUBLISHED_SQL")"
    printf '%s\n' "$found" > "$STATE/av1-unpublished"
    note "địa chỉ av1 chưa công khai, khách nhận 404 lúc này: $found"
}

release_schema() { # step 4, right after the migrations (old code serving)
    rel_lots_after
}

release_smoke() {
    local n out h p v sx r c w b t sp want
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished av1-toc-links av1-robots-meta; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    # #1560: /admin/login is a guest page on layouts.auth (Login.php:32: no top bar, so no search field to look for);
    # the app.js it links holds the new top-bar code and names the quick-results chunk, served like every build file
    h=$(rel_get "https://${HOST}/admin/login" || true)
    p=$({ grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$h" || true; } | head -1)
    [ -n "$p" ] || die "trang đăng nhập quản trị av1 không gắn tệp app-….js của bản build"
    # #1706: the sign-in pages link the new auth.css (layouts/auth.blade.php:15)
    expect "trang đăng nhập quản trị av1 gắn auth.css?v=17" "$(rel_count "$h" '/assets/css/auth.css?v=17')" "1"
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js của trang đăng nhập (${p}) có mã ô tìm kiếm mới (quickText)" "$([ "$(rel_count "$out" 'quickText')" -ge 1 ] && echo 1 || echo 0)" "1"
    # #1644: the confirm dialog's note line (sweet-confirm.js:51), in the app.js the admin frames load
    expect "app.js (${p}) có dòng ghi chú của hộp xác nhận (bs-swal-note)" "$([ "$(rel_count "$out" 'bs-swal-note')" -ge 1 ] && echo 1 || echo 0)" "1"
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
    # #1652: what step 4 checked, again with the new code serving, then the pool as the app reads it: one fresh artisan
    # process (the code on disk) as app_user, in ${HOST}'s website context (Tenancy::enter), in a READ ONLY
    # transaction that is rolled back: AiUsageLedger::pool (AiUsageLedger.php:63) and the new from_lots / lots_left of
    # both books. Prints: ok <used> <held> <words from_lots> <words lots_left> <images from_lots> <images lots_left>
    rel_lots_after
    n=$(q "select coalesce((select site_id::text from domains where hostname = '${HOST}'), 'none')")
    [[ "$n" =~ ^[1-9][0-9]*$ ]] || die "không đọc được website của ${HOST}: '$n'"
    out=$(art tinker --execute='use App\Modules\Admin\Support\Ai\AiUsageLedger as L; use App\Modules\Tenancy\Context\Tenancy as T; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $p = gmdate("Y-m-01"); $o = app(T::class)->enter('"${n}"', function () use ($p) { $a = app(L::class)->pool($p, "words"); $w = (array) DB::selectOne("select from_lots, lots_left from public.ai_usage_pool(?::date, ?)", [$p, "words"]); $i = (array) DB::selectOne("select from_lots, lots_left from public.ai_usage_pool(?::date, ?)", [$p, "images"]); return [$a["used"], $a["held"], $w["from_lots"], $w["lots_left"], $i["from_lots"], $i["lots_left"]]; }); echo "ok ", implode(" ", $o); } finally { DB::rollBack(); }' 2>&1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (sổ AI của ${HOST}, tháng này): $(tail -3 <<<"$out" | tr '\n' ' ')"
    out=$(tail -1 <<<"$out")
    expect "sổ AI đọc được qua app (chỉ đọc), lô trả 0 và còn 0 ở cả hai sổ" "$(grep -cE '^ok [0-9]+ [0-9]+ 0 0 0 0 *$' <<<"$out" || true)" "1"
    note "chưa kiểm: một lần trừ thật (ai_usage_settle) cần một lần gọi AI thật; anh thử «Dịch lại» (dòng 174) sau khi bước 8 qua"
    # #1617: the speculation header on the guest sign-in pages (OwnSpeculationRules on routes/web.php:309 and :132),
    # through the app, and none on the website's home page; the rules address answers as the browser requires
    expect "/admin/login của ${HOST} (qua app) gửi Speculation-Rules: \"${REL_SPEC_PATH}\"" "$(rel_head "$HOST" /admin/login | grep -ciE "$REL_SPEC_HEADER_RE" || true)" "1"
    expect "/login của ${REL_CONSOLE} (qua app) gửi Speculation-Rules: \"${REL_SPEC_PATH}\"" "$(rel_head "$REL_CONSOLE" /login | grep -ciE "$REL_SPEC_HEADER_RE" || true)" "1"
    expect "trang chủ ${HOST} (qua app) không gửi Speculation-Rules" "$(rel_head "$HOST" / | grep -ciE '^speculation-rules:' || true)" "0"
    n=$(docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code} %{content_type}' -H "Host: $HOST" "http://localhost:80${REL_SPEC_PATH}" || true)
    expect "${REL_SPEC_PATH} (qua app) trả 200, application/speculationrules+json" "$n" "200 application/speculationrules+json"
    out=$(page "$REL_SPEC_PATH") || die "không gọi được ${REL_SPEC_PATH}"
    expect "${REL_SPEC_PATH} (qua app) trả đúng {}" "$out" "{}"
    note "${REL_SPEC_PATH} qua app: $(rel_head "$HOST" "$REL_SPEC_PATH" | grep -ciE '^set-cookie:' || true) dòng Set-Cookie"
    # printed only: the edge may still hold an earlier answer for this address, or answer it its own way
    note "qua địa chỉ công khai: /admin/login: $(curl -s -m 15 -o /dev/null -D - "https://${HOST}/admin/login" | grep -iE '^speculation-rules:' | tr -d '\r' || true); ${REL_SPEC_PATH}: $(curl -s -m 15 -o /dev/null -w '%{http_code} %{content_type}' "https://${HOST}${REL_SPEC_PATH}" || true)"
    # #1693: an unsigned verify link stops at the signature (routes/web.php:359 the admin, :146 the console). A ulid-shaped
    # key tells the code apart: TARGET answers 403 before any lookup; old code looked the key up as a bigint id first
    expect "khách mở /admin/email/verify/01ARZ3NDEKTSV4RRFFQ69G5FAV/x (không chữ ký) trên ${HOST} nhận 403" "$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/email/verify/01ARZ3NDEKTSV4RRFFQ69G5FAV/x" || true)" "403"
    expect "khách mở /email/verify/01ARZ3NDEKTSV4RRFFQ69G5FAV/x (không chữ ký) trên ${REL_CONSOLE} nhận 403" "$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${REL_CONSOLE}/email/verify/01ARZ3NDEKTSV4RRFFQ69G5FAV/x" || true)" "403"
    note "chưa kiểm (cần một thư xác minh thật): liên kết mới mang ulid mở được tài khoản"
    # composer-lock: the production package this range moves
    expect "container app nạp web-auth/webauthn-lib 5.3.19" "$(docker exec "${PREFIX}app" php -r 'require "/app/vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("web-auth/webauthn-lib");' 2>&1 || true)" "5.3.19"
    note "chưa kiểm (cần phiên quản trị và trình duyệt): cỡ chữ chọn ở trang đăng nhập theo vào trang quản trị; bước hai hiện một cách mỗi lần; nhắc bảo mật ở thanh trên và mục «Bảo mật»; hộp xác nhận «Dịch lại» có dòng ghi chú; bài viết chỉ hiện chuyên mục của mục mình; anh thử tay trên ${HOST} sau khi lên"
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
    # #1575: the sign-up hand-off on av1's admin: with no token SignupHandoffController::enter signs nobody in and
    # sends the browser to the sign-in page (303); nothing else is written than a guest's session and throttle count
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${HOST}/admin/signup/enter" || true)
    expect "khách mở /admin/signup/enter không có mã (không phiên) nhận 303" "${n%% *}" "303"
    v=${n#* }
    expect "khách mở /admin/signup/enter được chuyển sang trang đăng nhập quản trị" "${v#http*://}" "${HOST}/admin/login"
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
    # #1705: each storefront page with no robots line at step 0 now prints exactly max-image-preview:large
    # (head.blade.php:31); each noindex page keeps its noindex and gains no such line (head.blade.php:28-29)
    c=0
    while read -r p want; do
        [ -n "$p" ] || continue
        t=$(page "$p") || die "không gọi được $p của av1"
        case "$want" in
            none) expect "$p (bước 0 không có dòng robots) in đúng một dòng robots max-image-preview:large" "$(rel_robots "$t")" "large"; c=$((c + 1)) ;;
            noindex)
                expect "$p (bước 0 noindex) vẫn noindex" "$(rel_robots "$t")" "noindex"
                expect "$p (bước 0 noindex) không in max-image-preview" "$(rel_count "$t" 'max-image-preview')" "0" ;;
            *) expect "$p: dòng robots như bước 0" "$(rel_robots "$t")" "$want" ;;
        esac
    done < "$STATE/av1-robots-meta"
    [ "$c" != 0 ] || note "chưa kiểm: không trang nào của bước 0 thiếu dòng robots, nên dòng max-image-preview:large chưa thấy trên trang thật"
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
        # #1667: the bar is in the page's first HTML right after the skip link (layouts/page.blade.php:10-11,
        # consent-bar.blade.php:13), followed by its boot script (:24), which the page's enforced CSP allows: its
        # sha256 (StorefrontCsp.php:71), or 'unsafe-inline' where the website's embed code is printed (PageCsp)
        expect "thanh cookie in ngay sau liên kết «bỏ qua» ở đầu trang" "$(tr '\n' ' ' <<<"$h" | grep -cE 'class="sf-skip"[^>]*>[^<]*</a>[[:space:]]*<div class="sf-cookie" role="region"' || true)" "1"
        t=$({ grep -oE '<script data-sf-consent-boot="[^"]*"( data-s)?>[^<]*</script>' <<<"$h" || true; } | sed -E 's/^<script[^>]*>//; s#</script>$##')
        expect "trang chủ có đúng một đoạn mã hiện thanh cookie (data-sf-consent-boot)" "$(rel_count "$h" '<script data-sf-consent-boot="')" "1"
        [ -n "$t" ] || die "không đọc được đoạn mã hiện thanh cookie trên trang chủ"
        sx=$(printf '%s' "$t" | docker exec -i "${PREFIX}app" php -r 'echo "sha256-", base64_encode(hash("sha256", stream_get_contents(STDIN), true));' 2>&1 || true)
        out=$(rel_head "$HOST" / | grep -iE '^content-security-policy:' | head -1 | grep -oE "script-src [^;]*" || true)
        note "script-src của trang chủ (qua app): ${out}"
        expect "CSP của trang chủ cho phép đoạn mã hiện thanh cookie (mã băm '${sx}' hoặc 'unsafe-inline')" "$( { grep -qF "'${sx}'" <<<"$out" || grep -qF "'unsafe-inline'" <<<"$out"; } && echo 1 || echo 0)" "1"
        note "chưa kiểm (cần trình duyệt): thanh hiện trước lần vẽ đầu cho khách chưa chọn, ẩn cho khách đã chọn; nút bấm trước khi sf-consent.js chạy vẫn được thực hiện"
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
        note "chữ trên các nút: $(grep -oE 'data-sf-consent-do="(reject|options|accept)"[^>]*>[^<]*<' <<<"$h" | sed -E 's/.*>([^<]*)<$/«\1»/' | paste -sd' ' - || true)"
        note "POST /_consent 204 không chạy ở đây: một lần gọi thật sẽ ghi một dòng đồng ý giả vào dữ liệu thật của av1"
    else
        expect "trang chủ av1 không in thanh cookie (av1 không bật công cụ nào phải hỏi)" "$(rel_count "$h" 'data-sf-consent')" "0"
        note "av1 không hỏi đồng ý: thanh cookie ở đầu trang, đoạn mã hiện nó và CSP của nó, «Cài đặt cookie» và POST 204 chưa kiểm ở đây"
    fi
    # #1548
    out=$(page /robots.txt) || die "không gọi được /robots.txt của av1"
    if [ "$(cat "$STATE/av1-noindex")" = 0 ]; then
        expect "robots.txt của av1 như trước khi lên" "$(printf '%s' "$out" | sha256sum | cut -c1-64)" "$(cat "$STATE/av1-robots")"
        expect "trang chủ av1 noindex như trước khi lên" "$(rel_count "$h" 'content="noindex')" "$(cat "$STATE/av1-home-noindex")"
    else
        expect "robots.txt của av1 đóng (gói ẩn khỏi công cụ tìm kiếm)" "$(grep -cx 'Disallow: /' <<<"$out" || true)" "1"
    fi
    # #1582 (since release 65): what its step 4 left; printed only: page-toc pages without a kind (each draws the plain
    # layout until it is given the legal kind)
    expect "cột entries.page_kind có, varchar(20), được để trống" "$(q "$KIND_COL_SQL")" "character varying(20)|null"
    expect "ràng buộc entries_page_kind_check đã VALIDATE" "$(q "$KIND_CHECK_SQL")" "validated"
    note "trang page-toc chưa có loại lúc này (chỉ báo; mỗi trang như vậy hiện bố cục thường, không mục lục): $(q "$TOC_UNKINDED_SQL"); trang văn bản pháp lý: $(q "$LEGAL_SQL")"
    # #1582 (since release 65): av1's privacy page keeps its contents list, by its kind: the app's own render, then
    # the public address, printed only
    c=$(cat "$STATE/av1-toc-links")
    if [ "$c" -ge 2 ]; then
        t=$(page "$REL_TOC_PATH") || die "không gọi được ${REL_TOC_PATH} của av1"
        n=$(rel_count "$t" "$REL_TOC_LINK")
        expect "${REL_TOC_PATH} của av1 (qua app) có mục lục, ít nhất 2 mục (được ${n}; bước 0: ${c})" "$([ "$n" -ge 2 ] && echo 1 || echo 0)" "1"
        # printed only: the edge may still serve the old render (the purge is queued) or answer this path its own
        # way, so it proves nothing about the new code and step 8 cannot be rerun; the app's render above is the check
        t=$(rel_get "https://${HOST}${REL_TOC_PATH}" || true)
        note "${REL_TOC_PATH} của av1 qua địa chỉ công khai: $(rel_count "$t" "$REL_TOC_LINK") mục lục"
    else
        note "chưa kiểm: mục lục của ${REL_TOC_PATH} trên av1 có ${c} mục ở bước 0 (dưới 2), không so được"
    fi
    note "Bước 8 qua: anh thử «Dịch lại» (dòng 174) trên một bài đã có bản dịch, và chọn chuyên mục trong trình sửa bài (#1644, #1647)"
}
