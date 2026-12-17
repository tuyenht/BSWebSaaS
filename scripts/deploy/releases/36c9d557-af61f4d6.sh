# Release file: prod 36c9d557 → af61f4d6 (main on 17/12, the merge of #1605). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/36c9d557-af61f4d6.sh
# Runs after 2e864016-36c9d557.sh (step 0 stops unless prod is at 36c9d557).
# Range (release 67):
#   feat(domains): a domain's DNS read from its own name servers, and HTTPS turned on by itself (#1605):
#     AuthoritativeDnsLookup over NetDnsTransport (UDP, TCP when a reply is cut short; mikepultz/netdns2 v2.0.8, MIT,
#     the one composer.lock change), chosen by tenancy.custom_domains.dns_mode (CUSTOM_DOMAIN_DNS_MODE, default
#     authoritative: config/tenancy.php:137, TenancyServiceProvider.php:75). UnsecuredDomains asks HTTPS again for a
#     verified own name of a served website whose certificate was never requested, lost its job or failed and is due
#     (HttpsRetries; the query UnsecuredDomains.php:207, at most PER_RUN = 25 a run, :55);
#     SetPrimaryDomain::overPlatformSubdomain makes a website's only own name its primary once its certificate is on,
#     while the website still goes by its platform subdomain. Schedule: `domains:recheck-waiting --recent` every
#     minute (routes/console.php:187) beside the 15-minute run.
#   feat(storefront): links to the website's own hosts print as site paths (#1604): OwnHostLinks through OwnHosts on
#     rich text, a page's description, buttons, menus, the chrome's typed links and the floating contact; canonical,
#     hreflang, Open Graph and structured data keep their absolute addresses (OwnHostLinks.php:11-12).
#   feat(admin): «Đang mở trang…» while a page opens (#1587): resources/js/admin-nav-loading.js (app.js:48) and
#     <x-bs-admin::nav-loading>; Livewire's own bar is off (config/livewire.php:206).
#   perf(admin): side-menu links fetch their page on hover (#1601) and while a finger is still down (#1606):
#     resources/js/admin-nav-warm.js, imported by admin-nav-loading.js:23 (so inside app.js, no lazy chunk), sends
#     X-Bs-Nav-Warm; the middleware KeepFlashOnNavWarm on both signed-in stacks (routes/web.php:201 the console,
#     :385 a website's admin) keeps a flashed notice for the page the member then opens.
#   perf(admin): each icon drawn once (CompactListHtml) on the products and members lists (#1603), the page and post
#     editors and the menus screen (#1611).
#   feat(editor): «Loại trang» in the page editor; list, drafts and versions by page kind (#1595), on the page_kind
#     column 2136 added (release 65).
#   fix(signup): a run that closes a website reports failed (#1588); feat(signup): the step 3–4 pages (#1590):
#     config/signup.php gains support_phone and support_url (SIGNUP_SUPPORT_PHONE, SIGNUP_SUPPORT_URL, :55 and :57;
#     blank = that link is not shown), and the route signup.address inside the sign-up host's block
#     (routes/web.php:298, registered only when a sign-up host is set: none on prod).
#   fix(admin): the remaining menus close when a page starts opening (#1598); ask before unsaved prices are lost on
#     «Bảng giá» (#1599). ci(pest): eleven shards (#1596); docs(ops-log) (#1607, #1610); fix(deploy): release 66 checks
#     An Vinh through its primary domain (#1609); chore(deploy): the release 66 file (#1592).
# Migrations: none (git diff --name-status 36c9d557 af61f4d6 -- database: empty).
# Schedule: one entry added (routes/console.php:187), but schedule:list names it by its command, the same as the
#   15-minute one (sched_names drops the options), so the engine's before/after compare sees no change and
#   SCHEDULE_ADDED stays empty; the smoke reads the every-minute line itself. Declared: schedule.
# Composer: composer.lock adds mikepultz/netdns2 v2.0.8 and nothing else (composer.json requires ^2.0.8); declared:
#   composer-lock (step 1 prints the package diff, step 5 installs it).
# Config: livewire.navigate.show_progress_bar now false; signup.support_phone, signup.support_url and
#   tenancy.custom_domains.dns_mode are new. Env: SIGNUP_SUPPORT_PHONE, SIGNUP_SUPPORT_URL and CUSTOM_DOMAIN_DNS_MODE
#   may stay unset (ENV_DEFAULT_OK): the support links sit on sign-up pages prod does not serve, and the DNS mode's
#   default is the one this release is for (the smoke reads it).
# Assets: app.js and its imports (nav loading, the warm-up), signup.js and their CSS; no new lazy chunk, so
#   BUILD_DYNAMIC is empty. BUILD_MARKERS: the warm-up's header and the loading bar's start event must be in the new
#   app.js at step 6 (before the reload, resumable), not only at step 8.
# The owner's .env line NOINDEX_PLATFORM_SUBDOMAINS=true (design.md:676, R17), launched with this release:
#   tenancy.noindex_platform_subdomains (config/tenancy.php:119) exists since before 36c9d557, so step 1 does not ask
#   for it. The containers get .env through env_file when they are created (docker-compose.prod.yml:34), and Laravel
#   never overrides a variable the process already has (runbook prod-deploy.md «.env changes and the image»); one the
#   process lacks is read from /app/.env (the checkout, mounted at /app: docker-compose.prod.yml:33) by step 7's
#   optimize (config:cache boots without a cache: ConfigCacheCommand clears it first, LoadEnvironmentVariables then
#   loads .env, immutable). So a NEW line reaches the config cache at step 7 with no recreate; an edited one would not.
#   Step 0 stops unless prod .env has exactly one such line, set to true, and the app, Horizon and scheduler processes
#   lack the variable or hold true (else a recreate is needed first). The smoke reads the cached value and the headers.
# Step 0: release 66's standing checks (both switches, no website paused, the page_kind column and constraint, Horizon
#   running, the billing gates, the AI writing guide, the platform outbox; av1's privacy page contents, noindex,
#   robots.txt, home page noindex, consent tools, domain kind, an unpublished address that answers 404 to a guest).
#   Dropped: the four encrypted mails' queued jobs (a job format change of release 60; nothing in this range queues
#   them differently). New: the .env line above; ${HOST} primary, verified, not failing, HTTPS active, and av1.baoson.net
#   answering 301 to it; printed: the own names of served websites by HTTPS state (what the new sweep may ask HTTPS
#   for), the rows waiting for a certificate, and the absolute links to the website's own hosts on its pages.
# Step 4: no migration, no release_schema.
# Smoke also: release 66's standing checks (the 2134 and 2136 facts, both switches and the dry run, sign-up off with
#   admin.signup.enter the only route named «signup.», both quick-search routes and the results page behind their
#   stacks with a guest's 302, /admin/signup/enter 303, POST /_consent 422, the cookie bar and its config, robots.txt
#   and home page noindex as at step 0, /admin/login's app.js with its quick-search, page builder and results page
#   chunks, Horizon running and loading the sign-up job, the console's customer list and website search by tinker,
#   billing:roll/renew/expire with nothing to do, 2135's index, av1's privacy page contents).
#   New:
#   - #1587/#1601/#1606: livewire.navigate.show_progress_bar false; app.js holds X-Bs-Nav-Warm and bs-nav-start;
#     KeepFlashOnNavWarm on admin.dashboard and platform.tenants.index (route:list --json);
#   - #1604: no page of step 0 gains an absolute <a href>/<img src> to the website's own hosts (0 stays 0);
#   - #1605: the authoritative lookup in a fresh artisan process: a .vn name server answers over UDP and over TCP,
#     ${HOST} points here, dns_mode authoritative; site:domain ${HOST} printed; ${HOST} still primary with HTTPS
#     active, av1.baoson.net still 301 to it; the every-minute schedule line; Horizon and the scheduler load the new
#     classes and netdns2; the web server's certificate orders since the reload and the waiting rows, printed;
#   - NOINDEX_PLATFORM_SUBDOMAINS: the cached value true; ${HOST} (public and through the app) sends no X-Robots-Tag;
#     a platform subdomain that serves its own website sends X-Robots-Tag: noindex (chưa kiểm when there is none);
#   - «chưa kiểm» lines for what needs a signed-in member or a browser.
# Rollback: code only. The release writes no row (a guest request writes only its session and throttle counter). After
#   the reload the scheduler's sweeps may request certificates and make a website's only own name its primary; a code
#   rollback keeps what they wrote (rows a member could have written by hand, on the same constraints). The
#   NOINDEX_PLATFORM_SUBDOMAINS line stays on after a code rollback: the old code reads the same key (config/tenancy.php:119).
# shellcheck shell=bash disable=SC2034
OLD=36c9d55707aa88aef5a9cb4dd75fe6a862d6f91c
TARGET=af61f4d65b00080774acc52c63ef9d4bfc344819
# An Vinh's primary domain since 16/12: av1.baoson.net answers 301 to it (ServeOnPrimaryDomain), so pages and the
# av1-* checks below go through this host; the SQL reads the website by ${HOST} too
HOST=ckanvinh.vn
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(composer-lock schedule)

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(SIGNUP_SUPPORT_PHONE SIGNUP_SUPPORT_URL CUSTOM_DOMAIN_DNS_MODE)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE=
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/js/app.js X-Bs-Nav-Warm" "resources/js/app.js bs-nav-start")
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
# av1's privacy page and one link of its contents list (themes/default/layouts/page-toc.blade.php:41)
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
# #1605: ${HOST}'s row as SiteResolver and ServeOnPrimaryDomain read it: primary, HTTPS state, verified, not failing
REL_PRIMARY_SQL="select coalesce((select case when is_primary then 'primary' else 'not-primary' end || '|' || coalesce(ssl_status, 'null') || '|' || case when verified_at is null then 'waiting' else 'verified' end || '|' || case when failing_since is null then 'ok' else 'failing' end from domains where hostname = '${HOST}'), 'none')"
# av1's platform subdomain, which answers 301 to ${HOST} (ServeOnPrimaryDomain.php:54-59)
REL_OLD_HOST=av1.baoson.net
# the own names UnsecuredDomains looks at (verified, not failing, the website served: UnsecuredDomains.php:207-213), by
# HTTPS state: null, failed and stale pending are what the new sweep may ask HTTPS for, printed only
REL_HTTPS_STATES_SQL="select coalesce(string_agg(st || '=' || n, ',' order by st), 'none') from (select coalesce(d.ssl_status, 'null') as st, count(*) as n from domains d join sites s on s.id = d.site_id where d.kind = 'custom' and d.verified_at is not null and d.failing_since is null and s.status = 'active' group by 1) a"
REL_PENDING_SQL="select count(*) from domains where ssl_status = 'pending'"
# the zone above ${HOST}: its name servers are asked over UDP and over TCP
REL_DNS_ZONE=vn
# one fresh artisan process (the code on disk), DNS only, no row read or written but the target's: up to three of the
# zone's servers asked without recursion for ${HOST}'s NS over UDP and over TCP (NetDnsTransport::ask), then
# Pointing::problem(${HOST}) through the bound lookup within the check's 20 s (CheckDomain::DNS_BUDGET_SECONDS).
# Prints: ok <zone servers> <udp 0/1> <tcp 0/1> <problem or pointed> <dns_mode>
rel_dns_check() {
    art tinker --execute='use App\Modules\Tenancy\Domains\DnsTransport as T; use App\Modules\Tenancy\Domains\Pointing as P; use App\Modules\Tenancy\Domains\DnsDeadline as D; $h = "'"${HOST}"'"; $z = "'"${REL_DNS_ZONE}"'"; try { $t = app(T::class); $s = $t->zoneServers($z, 5.0) ?? []; $u = 0; $c = 0; foreach (array_slice($s, 0, 3) as $ip) { $u = $u ?: (int) ($t->ask($ip, $h, "NS", false, 4.0) !== null); $c = $c ?: (int) ($t->ask($ip, $h, "NS", true, 4.0) !== null); if ($u && $c) { break; } } $p = app(D::class)->within(20.0, fn () => app(P::class)->problem($h)); echo "ok ", count($s), " ", $u, " ", $c, " ", $p ?? "pointed", " ", config("tenancy.custom_domains.dns_mode"); } catch (Throwable $e) { echo "err ", get_class($e), ": ", $e->getMessage(); }' 2>&1 || true
}
# the web server's container (no container_name in docker-compose.prod.yml: compose names it)
rel_caddy() { docker ps -q --filter "label=com.docker.compose.project=${COMPOSE_PROJECT}" --filter label=com.docker.compose.service=caddy | head -1; }
# a class as a container's autoloader finds it (the code and vendor on disk)
rel_class_in() { docker exec -e C="$2" "${PREFIX}$1" php -r 'require "/app/vendor/autoload.php"; echo class_exists(getenv("C")) ? 1 : 0;' 2>&1 || true; }
# a request through the app (no edge) for any host: the headers only
rel_head() { docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -D - -H "Host: $1" "http://localhost:80$2"; }
# a request through the app for any host: the status code and the redirect target
rel_code_to() { docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code} %{redirect_url}' -H "Host: $1" "http://localhost:80$2"; }

# the owner's .env line launched with this release (design.md:676, R17); read as step 1 reads prod .env: that key's
# line only, counted, never printed
REL_NOINDEX_KEY=NOINDEX_PLATFORM_SUBDOMAINS
# a platform subdomain that serves its own website (no redirect: primary, or its website has no verified, working
# primary; SiteResolver.php:73, :219-224), of a served website; none = the header check is «chưa kiểm»
REL_SELF_SUBDOMAIN_SQL="select d.hostname from domains d join sites s on s.id = d.site_id where d.kind = 'subdomain' and d.verified_at is not null and not d.is_redirect and s.status = 'active' and s.deleted_at is null and (d.is_primary or not exists (select 1 from domains p where p.site_id = d.site_id and p.is_primary and p.verified_at is not null and p.failing_since is null)) order by d.id limit 1"
# how many live websites a platform subdomain still serves: NOINDEX_PLATFORM_SUBDOMAINS hides each of them, printed at step 0
REL_SELF_SUBDOMAIN_COUNT_SQL="select count(*) from (${REL_SELF_SUBDOMAIN_SQL% limit 1}) x"

# #1604: the website's verified hosts, and how many <a href>/<img src> name one of them with an absolute http(s)
# address (what OwnHostLinks prints as a site path: OwnHostLinks.php:11)
REL_OWN_HOSTS_SQL="select lower(d2.hostname::text) from domains d join domains d2 on d2.site_id = d.site_id where d.hostname = '${HOST}' and d2.verified_at is not null order by d2.id"
rel_own_hosts_re() { # the hosts as one ERE alternation, dots escaped; empty when any name is not a plain host name
    local h
    h=$(q "$REL_OWN_HOSTS_SQL")
    [ -n "$h" ] && ! grep -qvE '^[a-z0-9.-]+$' <<<"$h" || return 0
    sed 's/\./\\./g' <<<"$h" | paste -sd'|' -
}
rel_own_links() { # rel_own_links <hosts ERE>: the sum over the storefront PAGES, through the app (no edge)
    local p s n=0
    for p in "${PAGES[@]}"; do
        case "$p" in /admin*) continue ;; esac
        s=$(page "$p") || { echo "lỗi $p"; return 0; }
        n=$(( n + $({ grep -oiE "<(a|img)([[:space:]][^>]*)?[[:space:]](href|src|srcset)=[\"']https?://(${1})[/?#\"' ]" <<<"$s" || true; } | grep -c . || true) ))
    done
    echo "$n"
}
# #1566 (since release 62): how many times the cookie dialog's «Đang dùng» lines (themes/default/partials/consent.blade.php:54) name
# the Messenger tool; 0 when av1 prints no banner
rel_dialog_messenger() {
    { grep -oE 'class="sf-cookie-dlg__use">[^<]*' <<< "$1" || true; } | grep -cF 'Facebook Messenger Chat' || true
}
# #1560: the guest login page's app.js (a guest page: no session, nothing written)
REL_UA='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
rel_get() { curl -s --compressed -m 15 --retry 2 --retry-delay 3 -A "$REL_UA" "$@"; }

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
    # NOINDEX_PLATFORM_SUBDOMAINS, launched with this release: the line is in prod .env once and set to true (counted
    # like step 1's key scan, nothing printed), and no process holds another value: a variable the process has wins
    # over .env, so only a recreate would change it, while one it lacks reaches the config cache at step 7's optimize
    expect "prod .env có đúng một dòng ${REL_NOINDEX_KEY}=" "$(grep -cE "^${REL_NOINDEX_KEY}=" "$PROD/.env" || true)" "1"
    expect "dòng đó là ${REL_NOINDEX_KEY}=true" "$(grep -cxE "${REL_NOINDEX_KEY}=(true|\"true\")[[:space:]]*" "$PROD/.env" || true)" "1"
    local c envs=
    for c in app horizon scheduler; do
        s=$(docker exec "${PREFIX}${c}" sh -c 'if [ -z "${NOINDEX_PLATFORM_SUBDOMAINS+x}" ]; then echo unset; elif [ "$NOINDEX_PLATFORM_SUBDOMAINS" = true ]; then echo true; else echo other; fi' 2>&1 || true)
        [[ "$s" =~ ^(unset|true)$ ]] || die "tiến trình ${PREFIX}${c} đã giữ ${REL_NOINDEX_KEY} khác true ('${s}'): bước 7 không đổi được giá trị này; tạo lại container trước (cd ${PROD} && docker compose up -d app horizon scheduler) rồi chạy lại"
        envs="${envs} ${c}=${s}"
    done
    note "${REL_NOINDEX_KEY} trong tiến trình (unset = bước 7 đọc từ .env):${envs}"
    note "website đang chạy trên tên miền phụ của nền tảng (sẽ bị ẩn khỏi công cụ tìm kiếm): $(q "$REL_SELF_SUBDOMAIN_COUNT_SQL")"
    s=$(art config:show tenancy.noindex_platform_subdomains 2>&1) || die "config:show lỗi: ${s}"
    note "tenancy.noindex_platform_subdomains trong cấu hình lưu sẵn lúc này: $(grep -oE '(true|false) *$' <<<"$s" | tr -d ' ' || true) (bước 8 cần true)"
    # #1605: ${HOST} is the primary with HTTPS on, and av1's subdomain sends visitors to it; the smoke checks both again
    expect "${HOST}: tên miền chính, HTTPS đang bật, đã xác minh, không hỏng" "$(q "$REL_PRIMARY_SQL")" "primary|active|verified|ok"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${REL_OLD_HOST}/gioi-thieu" || true)
    expect "https://${REL_OLD_HOST}/gioi-thieu trả 301" "${n%% *}" "301"
    p=${n#* }
    expect "https://${REL_OLD_HOST}/gioi-thieu chuyển sang ${HOST}" "${p#http*://}" "${HOST}/gioi-thieu"
    note "tên miền riêng đã xác minh, không hỏng, của website đang chạy, theo trạng thái HTTPS (null và failed: lượt quét mới có thể xin HTTPS, mỗi lượt tối đa 25): $(q "$REL_HTTPS_STATES_SQL")"
    note "dòng đang chờ chứng chỉ (pending) lúc này: $(q "$REL_PENDING_SQL")"
    # #1604: what the smoke compares the website's absolute links to its own hosts with
    s=$(rel_own_hosts_re)
    [ -n "$s" ] || die "không đọc được các tên miền đã xác minh của website ${HOST} (hoặc có tên lạ)"
    printf '%s\n' "$s" > "$STATE/av1-own-hosts"
    n=$(rel_own_links "$s")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm liên kết tuyệt đối tới tên miền của website không ra số: '$n'"
    printf '%s\n' "$n" > "$STATE/av1-own-links"
    note "thẻ <a href>/<img src> ghi địa chỉ tuyệt đối tới tên miền của website (${s//\\/}) trên các trang của bước 0 lúc này: $n (bước 8 không được nhiều hơn)"
    # #1549: an av1 address that exists but is not published, 404 now for a guest
    while IFS= read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || continue
        if [ "$(code "$p" '%{http_code}')" = 404 ]; then found=$p; break; fi
    done <<< "$(q "$AV1_UNPUBLISHED_SQL")"
    printf '%s\n' "$found" > "$STATE/av1-unpublished"
    note "địa chỉ av1 chưa công khai, khách nhận 404 lúc này: $found"
}

release_smoke() {
    local n out h p v sx r c w b t sp
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished av1-toc-links av1-own-hosts av1-own-links; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    # #1560: /admin/login is a guest page on layouts.auth (Login.php:32: no top bar, so no search field to look for);
    # the app.js it links holds the new top-bar code and names the quick-results chunk, served like every build file
    h=$(rel_get "https://${HOST}/admin/login" || true)
    p=$({ grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$h" || true; } | head -1)
    [ -n "$p" ] || die "trang đăng nhập quản trị av1 không gắn tệp app-….js của bản build"
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js của trang đăng nhập (${p}) có mã ô tìm kiếm mới (quickText)" "$([ "$(rel_count "$out" 'quickText')" -ge 1 ] && echo 1 || echo 0)" "1"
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
    # #1587/#1601/#1606: the loading bar and the warm-up are inside app.js (admin-nav-loading.js:23 imports the warm-up),
    # served as the admin frames load it; Livewire's own bar is off
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js (${p}) có mã báo trang bắt đầu mở (bs-nav-start)" "$([ "$(rel_count "$out" 'bs-nav-start')" -ge 1 ] && echo 1 || echo 0)" "1"
    expect "app.js (${p}) có mã mở trước trang khi rê hay chạm liên kết (X-Bs-Nav-Warm)" "$([ "$(rel_count "$out" 'X-Bs-Nav-Warm')" -ge 1 ] && echo 1 || echo 0)" "1"
    out=$(art config:show livewire.navigate.show_progress_bar 2>&1) || die "config:show lỗi: ${out}"
    expect "thanh tiến trình riêng của Livewire đã tắt (livewire.navigate.show_progress_bar)" "$(grep -cE 'livewire\.navigate\.show_progress_bar[ .]+false' <<<"$out" || true)" "1"
    # KeepFlashOnNavWarm on both signed-in stacks (routes/web.php:201, :385), seen on one route of each
    out=$(rel_route_mw admin.dashboard)
    expect "đường admin.dashboard đi qua KeepFlashOnNavWarm" "$(grep -cxF 'App\Modules\Admin\Http\Middleware\KeepFlashOnNavWarm' <<<"$out" || true)" "1"
    out=$(rel_route_mw platform.tenants.index)
    expect "đường platform.tenants.index (trang điều hành) đi qua KeepFlashOnNavWarm" "$(grep -cxF 'App\Modules\Admin\Http\Middleware\KeepFlashOnNavWarm' <<<"$out" || true)" "1"
    note "chưa kiểm (cần phiên quản trị và trình duyệt): rê chuột hay chạm một liên kết ở menu bên → trang mở không có vạch 3px của Livewire, có «Đang mở trang…» khi chậm; lưu một mục rồi được chuyển trang → «Đã lưu…» hiện đúng một lần; biểu tượng hiện đủ ở /admin/catalog, trong trình sửa trang và ở màn Menu, console sạch; ô «Loại trang» trong trình sửa trang; anh thử tay trên ${HOST} sau khi lên"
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
    expect "container horizon nạp được lớp việc ${REL_SIGNUP_JOB}" "$(rel_class_in horizon "$REL_SIGNUP_JOB")" "1"
    # #1605: the certificate job (Horizon) and the sweeps (the scheduler) load the new classes and netdns2 from disk
    for c in horizon scheduler; do
        for t in 'App\Modules\Tenancy\Domains\HttpsRetries' 'App\Modules\Tenancy\Domains\NetDnsTransport' 'NetDNS2\Packet\Request'; do
            expect "container ${c} nạp được lớp ${t}" "$(rel_class_in "$c" "$t")" "1"
        done
    done
    # the every-minute look at the names attached in the last hour (routes/console.php:187), in the scheduler's own list
    out=$(docker exec "${PREFIX}scheduler" php artisan schedule:list 2>&1) || die "schedule:list lỗi: ${out}"
    expect "lịch chạy có domains:recheck-waiting --recent mỗi phút" "$(grep -cE '^ *\* +\* +\* +\* +\* +php artisan domains:recheck-waiting --recent( |$)' <<<"$out" || true)" "1"
    expect "lịch chạy vẫn có domains:recheck-waiting 15 phút một lần" "$(grep -cE '^ *\*/15 +\* +\* +\* +\* +php artisan domains:recheck-waiting( |$)' <<<"$out" || true)" "1"
    # the authoritative lookup from the app's container (Horizon and the scheduler share its image and network):
    # a .vn name server answers over UDP and over TCP, and ${HOST} points here
    out=$(rel_dns_check)
    # printed before the check so that a stop here shows what tinker said
    note "tinker (DNS ${HOST}): $(tail -3 <<<"$out" | tr '\n' ' ')"
    out=$(tail -1 <<<"$out")
    expect "máy chủ tên của .${REL_DNS_ZONE} trả lời qua UDP và TCP cổng 53, ${HOST} trỏ về đây, cách đọc DNS authoritative" "$(grep -cE '^ok [1-9][0-9]* 1 1 pointed authoritative *$' <<<"$out" || true)" "1"
    # the operator's listing of the website's domains (no action: reads only)
    out=$(art site:domain "$HOST" 2>&1) || die "site:domain ${HOST} lỗi: ${out}"
    note "site:domain ${HOST}: $(grep -E "^\| *${HOST//./\\.} " <<<"$out" | tr -s ' ' || true)"
    expect "${HOST} vẫn là tên miền chính, HTTPS đang bật, đã xác minh, không hỏng" "$(q "$REL_PRIMARY_SQL")" "primary|active|verified|ok"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${REL_OLD_HOST}/gioi-thieu" || true)
    expect "https://${REL_OLD_HOST}/gioi-thieu vẫn trả 301" "${n%% *}" "301"
    v=${n#* }
    expect "https://${REL_OLD_HOST}/gioi-thieu vẫn chuyển sang ${HOST}" "${v#http*://}" "${HOST}/gioi-thieu"
    # how many certificates the web server set out to get since the reload (Caddy logs «obtaining certificate» once per
    # order, «renewing certificate» once per renewal), beside the rows waiting for one: printed only
    w=$(rel_caddy)
    if [ -n "$w" ]; then
        out=$(docker logs --since "$(cat "$STATE/t7")" "$w" 2>&1 || true)
        note "máy chủ web từ lúc nạp lại: $(grep -c '"msg":"obtaining certificate"' <<<"$out" || true) lần xin chứng chỉ mới, $(grep -c '"msg":"renewing certificate"' <<<"$out" || true) lần gia hạn; dòng đang chờ chứng chỉ (pending): $(q "$REL_PENDING_SQL")"
    else
        note "không thấy container caddy của ${COMPOSE_PROJECT}: số lần xin chứng chỉ chưa kiểm"
    fi
    note "chưa kiểm: số lần xin chứng chỉ của mỗi lượt dò khi một dòng đang chờ (cần một tên miền đang chờ HTTPS và theo dõi nhật ký caddy qua vài lượt mỗi phút); tên miền riêng theo trạng thái HTTPS lúc này: $(q "$REL_HTTPS_STATES_SQL")"
    # NOINDEX_PLATFORM_SUBDOMAINS: step 7's optimize cached the .env line; the customer's domain never carries the
    # header (ServeOnPrimaryDomain.php:66-67), a platform subdomain serving its own website does
    out=$(art config:show tenancy.noindex_platform_subdomains 2>&1) || die "config:show lỗi: ${out}"
    expect "tenancy.noindex_platform_subdomains = true sau khi nạp lại" "$(grep -cE 'tenancy\.noindex_platform_subdomains[ .]+true' <<<"$out" || true)" "1"
    expect "https://${HOST}/ không gửi X-Robots-Tag" "$(curl -sI -m 15 "https://${HOST}/" | grep -ciE '^x-robots-tag:' || true)" "0"
    expect "${HOST}/ qua app không gửi X-Robots-Tag" "$(rel_head "$HOST" / | grep -ciE '^x-robots-tag:' || true)" "0"
    t=$(q "$REL_SELF_SUBDOMAIN_SQL")
    if [ -n "$t" ] && [[ "$t" =~ ^[a-z0-9.-]+$ ]]; then
        expect "tên miền phụ nền tảng ${t} (tự phục vụ) qua app gửi X-Robots-Tag: noindex" "$(rel_head "$t" / | grep -ciE '^x-robots-tag: *noindex' || true)" "1"
    else
        note "chưa kiểm: không website đang chạy nào tự phục vụ trên tên miền phụ của nền tảng, nên X-Robots-Tag: noindex không đo được"
    fi
    # #1604: no page of step 0 gains an absolute <a href>/<img src> to the website's own hosts (through the app: the
    # edge may still hold the old render)
    n=$(rel_own_links "$(cat "$STATE/av1-own-hosts")")
    c=$(cat "$STATE/av1-own-links")
    note "thẻ <a href>/<img src> ghi địa chỉ tuyệt đối tới tên miền của website: bước 0 ${c}, bây giờ ${n}"
    expect "liên kết tuyệt đối tới tên miền của website không nhiều hơn bước 0 (được ${n}, bước 0: ${c})" "$([[ "$n" =~ ^[0-9]+$ ]] && [ "$n" -le "$c" ] && echo 1 || echo 0)" "1"
    [ "$c" != 0 ] || note "chưa kiểm: không trang nào của bước 0 có liên kết như vậy, nên việc in thành đường dẫn trên site chưa thấy được trên trang thật"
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
    # and .progress are inside the same host block (routes/web.php:279), so no route named signup.… exists. route:list
    # --name filters by «contains»: since #1575 it also lists admin.signup.enter (every admin's hand-off, checked above)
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
        note "chữ trên các nút: $(grep -oE 'data-sf-consent-do="(reject|options|accept)"[^>]*>[^<]*<' <<<"$h" | sed -E 's/.*>([^<]*)<$/«\1»/' | paste -sd' ' - || true)"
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
}
