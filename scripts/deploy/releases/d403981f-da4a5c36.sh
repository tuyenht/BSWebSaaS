# Release file: prod d403981f → da4a5c36 (main on 23/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/d403981f-da4a5c36.sh
# Runs after da130b88-d403981f.sh. Range (release 70; 66 commits, `git log d403981f..da4a5c36`). What touches prod
# beyond code, views, texts and assets:
#
# !! INDEXNOW IS ON BY DEFAULT IN PRODUCTION (config/services.php: INDEXNOW_ENABLED, else APP_ENV = production).
#   After the reload, a change of what a website shows queues a job 10 minutes later (IndexNowNotices::WAIT) that posts
#   the changed addresses to api.indexnow.org (AnnounceSitePages). Only a running website whose primary is its own
#   domain, with HTTPS on and open to search engines, is announced; its first announcement sends every page of its
#   sitemap. INDEXNOW_ENABLED=false in prod .env turns it off. The release itself announces nothing: its only write to
#   a table a public page reads is the slider one-off, which runs with the switch off in its own process (a write
#   there counts as a change: StorefrontServiceProvider's query listener, EdgeCachePurges::TABLES). The plan and the
#   last line of step 8 say all this to the owner.
#
# Leads, from the reload: on every website a lead past the hourly ceiling goes to «Thư rác» as «Bị giữ lại» instead of
#   the inbox; it still sends no mail of its own, only the hour's digest (SubmitForm, LeadMailCeiling). A website on the
#   free plan mails its lead notices only to verified members, for 50 leads a month (NotifyRecipients::narrow,
#   TrialLeadMails); step 0 prints how many websites that is, ${HOST} included or not.
# «Gợi ý tiêu đề & mô tả» spends the website's AI words once an Anthropic key is set in prod .env.
#
# !! AFTER STEP 7 ROLL FORWARD, NEVER BACK. `cms:slider-slide-buttons` moves every slider's buttons from the band onto
#   each slide, and so does saving a slider in the new editor. Code before this release reads the band's only, so its
#   sliders would show no buttons; the command has no reverse. The engine offers no switch that refuses its "rollback"
#   word, and its plan always prints it: this file warns in the plan and before every later step (release_guard), in
#   the one-off, at the end of step 8 and after a rollback (release_rollback, which also names the way forward again
#   and lets step 7 repeat what the old code left behind). The one-off is the last of step 7, so that a stop before it
#   leaves the way back open unless someone saved a slider since the reload.
#
# Migrations (each file's name in MIG_OK says what it does), run by name order; prod's newest is 2139, above the 2070s
#   and 2138: the engine allows that (deploy.sh, s7). PgBouncer restarts after each file that adds a column or a table;
#   PGB_SKIP names the two files that only build indexes or validate. An index build waits for open transactions.
#   2023_…_create_entry_revisions_table is a comment-only edit of a file prod already ran: MIG_EDIT_OK pins it.
# Old code on the new schema (steps 4–7): it names none of the new tables and columns, the three new columns are
#   nullable or have a default, and the trigger keeps tenants.live_site_count whichever code writes `sites` (app_user
#   needs UPDATE on tenants for it: step 0).
# Schedule: +customers:reconcile-site-counts, daily 20:35 UTC = 03:35 VN (routes/console.php).
# Env: ten new keys, all with defaults (ENV_DEFAULT_OK). config/horizon.php and config/forms.php: comments only.
# Content pack an-vinh/pages.json: reported, not loaded. Page templates and block presets (class data): the editor
#   reads the files (PageTemplateLibrary), no command. deploy/media-worker: a test only, no Worker deploy.
# No docker, compose, composer or npm change in the range.
# One-offs (step 7, after the reload): site_counts, consent_choices, slider_buttons.
#   consent:reconcile-choices asks for a quiet hour because it locks a website's tally rows while it counts; the tally
#   is new and empty here and the consent records are few or none (step 0 prints how many): no hour is imposed.
# Do not run near 03:15–03:35 VN (the nightly re-counts).
# Dropped from release 69's file: everything proved by its smoke that this range does not touch (legal documents, the
#   bot-check rule, plan values, counters fill, billing commands, sign-up hand-off, page kinds). Quick search did
#   change here (what each group answers, the results page): its two addresses are asked again as a guest.
# shellcheck shell=bash disable=SC2034
OLD=d403981fcaba50e6e550325c9766ef36a0d3ca4b
TARGET=da4a5c36e7b1f950f9e10cc359865f3500acdbe3
HOST=ckanvinh.vn
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule content-pack data worker)

MIGRATIONS=(
    2070_01_01_000000_add_vietnamese_name_order_indexes_to_tenants_and_sites
    2070_01_01_000100_add_live_site_count_to_tenants
    2070_01_01_000200_index_and_validate_live_site_count
    2138_01_01_000000_create_import_tables
    2150_01_01_000000_create_consent_choice_daily_table
    2151_01_01_000000_add_published_by_to_consent_notices
    2160_01_01_000000_create_lead_spam_seen
    2161_01_01_000000_add_is_held_to_form_submissions
)
declare -gA MIG_OK=(
    [2070_01_01_000000_add_vietnamese_name_order_indexes_to_tenants_and_sites]="two indexes built CONCURRENTLY (tenants and sites by Vietnamese name); its only DROP INDEX is of its own index left INVALID by a cut-off build"
    [2070_01_01_000100_add_live_site_count_to_tenants]="one transaction, lock_timeout 5s: locks sites against writes, adds tenants.live_site_count (integer NOT NULL DEFAULT 0, no rewrite) with a CHECK >= 0 NOT VALID, the function and trigger that keep it, then fills it (one UPDATE of the customers whose count differs)"
    [2070_01_01_000200_index_and_validate_live_site_count]="VALIDATE of the CHECK the file before added (lock_timeout 5s), then one index built CONCURRENTLY; its only DROP INDEX is of its own INVALID index"
    [2138_01_01_000000_create_import_tables]="two new empty website tables import_runs and import_items, RLS enabled and forced with one policy each, app_user SELECT, INSERT, UPDATE, DELETE; lock_timeout 5s; no existing row written"
    [2150_01_01_000000_create_consent_choice_daily_table]="new empty website table, RLS enabled and forced with one policy, app_user SELECT, INSERT, UPDATE, DELETE only (REVOKE ALL first); lock_timeout 5s"
    [2151_01_01_000000_add_published_by_to_consent_notices]="nullable bigint column with a foreign key to users ON DELETE SET NULL, app_user INSERT on that column only; lock_timeout 5s; no row written"
    [2160_01_01_000000_create_lead_spam_seen]="new empty website table, RLS enabled and forced with one policy, app_user SELECT, INSERT, UPDATE, DELETE; lock_timeout 5s"
    [2161_01_01_000000_add_is_held_to_form_submissions]="boolean column NOT NULL DEFAULT false (no rewrite); lock_timeout 5s; no row written"
)
declare -gA MIG_NOTX_OK=(
    [2070_01_01_000000_add_vietnamese_name_order_indexes_to_tenants_and_sites]="chỉ tạo hai chỉ mục CONCURRENTLY, không đổi cột nào; chạy lại được sau khi bị ngắt"
    [2070_01_01_000200_index_and_validate_live_site_count]="VALIDATE rồi tạo một chỉ mục CONCURRENTLY, không đổi cột nào (cột thêm ở tệp trước); chạy lại được sau khi bị ngắt"
)
declare -gA MIG_EDIT_OK=(
    [2023_01_01_000000_create_entry_revisions_table]="2f7f18bbb2ab317161aaa2b2bf77ae11432ee5c235d89d1ccf890cc07ecf3c38 · one sentence of the file's comment (who may reshape a stored snapshot); up() and down() are unchanged"
)
declare -gA PGB_SKIP=(
    [2070_01_01_000000_add_vietnamese_name_order_indexes_to_tenants_and_sites]="indexes only, no column change"
    [2070_01_01_000200_index_and_validate_live_site_count]="a constraint validated and an index, no column change"
)
SCHEDULE_ADDED=(customers:reconcile-site-counts)
SCHEDULE_REMOVED=()
# config/bs-ai.php (seo_pair) and config/services.php (indexnow): each has its default
ENV_DEFAULT_OK=(AI_SEO_PROVIDER AI_SEO_MODEL AI_SEO_TIMEOUT AI_SEO_BUDGET AI_SEO_REPAIR AI_SEO_CONCURRENT AI_SEO_PLATFORM AI_SEO_SOURCE_WORDS AI_SEO_UNITS INDEXNOW_ENABLED)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="step 4 compares the schema before the first file with the schema after the last one: the CHECK that 2070_000200 validates is added by 2070_000100, so it only appears, already validated; the DROP INDEX lines act on an INVALID index of the same file and the DROP POLICY lines on the new tables' own policies (steps 0 and 3 stop unless all of them are absent)"
# lazy parts new in this range, and one string each that resources/ at d403981f does not have
BUILD_DYNAMIC=(resources/js/admin-consent-notice.js resources/js/media-picker-camera.js)
BUILD_MARKERS=("resources/js/app.js X-Bs-Exit" "resources/css/storefront.css sf-bar__phone" "resources/js/sf-map.js data-sf-map")
ONEOFFS_PRE=()
ONEOFFS=(site_counts consent_choices slider_buttons)

REL_CONSOLE=website.baoson.net     # the console's host
REL_OLD_HOST=av1.baoson.net        # An Vinh's platform subdomain, 301 to ${HOST}
REL_INDEXNOW="khi một website đổi nội dung công khai, khoảng 10 phút sau hệ thống tự báo cho Bing, Yandex và vài công cụ tìm kiếm khác (không có Google). Chỉ báo cho website đang chạy bằng tên miền riêng, đã bật HTTPS và cho phép công cụ tìm kiếm; lần đầu báo mọi trang trong sơ đồ trang. Muốn tắt: đặt INDEXNOW_ENABLED=false trong .env của prod rồi nhắn AI nạp lại cấu hình."
REL_FORWARD='KHÔNG lùi code về bản cũ (đừng thêm "rollback" vào dòng tmux): nút của băng chuyển ảnh đã nằm trong từng ảnh, code cũ không đọc nên băng chuyển ảnh sẽ mất nút. Có lỗi thì sửa bằng bản mới. Nhắn AI trước.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what this release creates and already exists (none = nothing): IF NOT EXISTS would skip silently
REL_PRESENT_SQL="select coalesce(string_agg(x, ',' order by x), 'none') from (
    select c.relname::text as x from pg_class c where c.relnamespace = 'public'::regnamespace and c.relname in ('import_runs', 'import_items', 'consent_choice_daily', 'lead_spam_seen', 'tenants_name_vi_order_index', 'sites_name_vi_order_index', 'tenants_live_site_count_order_index')
    union all select c.relname || '.' || a.attname from pg_attribute a join pg_class c on c.oid = a.attrelid where c.relnamespace = 'public'::regnamespace and not a.attisdropped and (c.relname, a.attname) in (('tenants', 'live_site_count'), ('consent_notices', 'published_by'), ('form_submissions', 'is_held'))
    union all select t.tgname::text from pg_trigger t where t.tgname = 'sites_live_site_count'
    union all select p.proname::text from pg_proc p where p.proname = 'sites_count_live_per_tenant') a"
# what the migrations and the trigger need: the ICU collation | media's unique (site_id, id), which import_items
# references | the trigger's UPDATE runs as the writer (app_user) and no row security hides a customer from it
REL_NEEDS_SQL="select (select count(*) from pg_collation where collname = 'vi-VN-x-icu' and collnamespace = 'pg_catalog'::regnamespace) || '|' || (select count(*) from pg_index x where x.indrelid = 'public.media'::regclass and x.indisunique and x.indisvalid and x.indpred is null and pg_get_indexdef(x.indexrelid) like '%(site_id, id)') || '|' || has_table_privilege('app_user', 'public.tenants', 'UPDATE')::int || (select relrowsecurity::int from pg_class where oid = 'public.tenants'::regclass)"
# a policy as the catalog prints it: name | command (* = ALL) | permissive | USING | WITH CHECK
rel_policy_sql() { printf '%s' "select coalesce((select string_agg(p.polname || '|' || p.polcmd::text || '|' || p.polpermissive::text || '|' || pg_get_expr(p.polqual, p.polrelid) || '|' || pg_get_expr(p.polwithcheck, p.polrelid), ',' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.$1')), 'none')"; }
REL_POLICY_EXPR="(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)"
REL_TABLES=(consent_choice_daily import_items import_runs lead_spam_seen)
REL_TABLES_IN="'consent_choice_daily', 'import_items', 'import_runs', 'lead_spam_seen'"
# per new table: RLS on, forced | app_user SELECT, INSERT, UPDATE, DELETE, TRUNCATE (it skips RLS) | PUBLIC SELECT
REL_TABLES_SQL="select coalesce(string_agg(c.relname || '=' || c.relrowsecurity::int || c.relforcerowsecurity::int || '|' || has_table_privilege('app_user', c.oid, 'SELECT')::int || has_table_privilege('app_user', c.oid, 'INSERT')::int || has_table_privilege('app_user', c.oid, 'UPDATE')::int || has_table_privilege('app_user', c.oid, 'DELETE')::int || has_table_privilege('app_user', c.oid, 'TRUNCATE')::int || '|' || has_table_privilege('public', c.oid, 'SELECT')::int, ' ' order by c.relname), 'none') from pg_class c where c.relnamespace = 'public'::regnamespace and c.relname in (${REL_TABLES_IN})"
REL_TABLES_WANT="consent_choice_daily=11|11110|0 import_items=11|11110|0 import_runs=11|11110|0 lead_spam_seen=11|11110|0"
# the new tables' indexes, by name; one that is not valid shows as INVALID
REL_INDEXES_SQL="select coalesce(string_agg(i.relname || case when x.indisvalid and x.indisready then '' else ':INVALID' end, ' ' order by i.relname::text collate \"C\"), 'none') from pg_index x join pg_class i on i.oid = x.indexrelid join pg_class c on c.oid = x.indrelid where c.relnamespace = 'public'::regnamespace and c.relname in (${REL_TABLES_IN})"
REL_INDEXES_WANT="consent_choice_daily_pkey consent_choice_daily_site_day_unique import_items_dedup_unique import_items_entry_id_index import_items_first_run_id_index import_items_last_run_id_index import_items_media_id_index import_items_pkey import_items_ulid_unique import_runs_pkey import_runs_site_id_created_at_id_index import_runs_site_id_id_unique import_runs_ulid_unique lead_spam_seen_pkey lead_spam_seen_site_user_unique lead_spam_seen_user_id_idx"
# the foreign keys of the new tables and of consent_notices.published_by: columns > table : ON DELETE (c CASCADE,
# n SET NULL); :nv = not validated
REL_FKS_SQL="select coalesce(string_agg(x, ' ' order by x collate \"C\"), 'none') from (select k.conrelid::regclass::text || '(' || (select string_agg(a.attname, ',' order by u.n) from unnest(k.conkey) with ordinality u(att, n) join pg_attribute a on a.attrelid = k.conrelid and a.attnum = u.att) || ')>' || k.confrelid::regclass::text || ':' || k.confdeltype::text || case when k.convalidated then '' else ':nv' end as x from pg_constraint k where k.contype = 'f' and (k.conrelid in (select c.oid from pg_class c where c.relnamespace = 'public'::regnamespace and c.relname in (${REL_TABLES_IN})) or k.conname = 'consent_notices_published_by_fk')) a"
REL_FKS_WANT="consent_choice_daily(site_id)>sites:c consent_notices(published_by)>users:n import_items(entry_id)>entries:n import_items(site_id)>sites:c import_items(site_id,first_run_id)>import_runs:n import_items(site_id,last_run_id)>import_runs:n import_items(site_id,media_id)>media:n import_runs(site_id)>sites:c import_runs(started_by_id)>users:n lead_spam_seen(site_id)>sites:c lead_spam_seen(user_id)>users:c"
# the CHECKs: how many each new table has, tenants' new one, and how many are not validated
REL_CHECKS_SQL="select coalesce(string_agg(t || '=' || n || '/' || nv, ' ' order by t), 'none') from (select k.conrelid::regclass::text as t, count(*) as n, count(*) filter (where not k.convalidated) as nv from pg_constraint k where k.contype = 'c' and (k.conrelid in (select c.oid from pg_class c where c.relnamespace = 'public'::regnamespace and c.relname in (${REL_TABLES_IN})) or k.conname = 'tenants_live_site_count_check') group by 1) a"
REL_CHECKS_WANT="consent_choice_daily=4/0 import_items=5/0 import_runs=3/0 lead_spam_seen=1/0 tenants=1/0"
# the three new columns of existing tables: type | null or notnull | default
REL_COLUMNS_SQL="select coalesce(string_agg(c.relname || '.' || a.attname || '=' || format_type(a.atttypid, a.atttypmod) || '|' || case when a.attnotnull then 'notnull' else 'null' end || '|' || coalesce(pg_get_expr(d.adbin, d.adrelid), '-'), ' ' order by c.relname), 'none') from pg_attribute a join pg_class c on c.oid = a.attrelid left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum where c.relnamespace = 'public'::regnamespace and not a.attisdropped and (c.relname, a.attname) in (('tenants', 'live_site_count'), ('consent_notices', 'published_by'), ('form_submissions', 'is_held'))"
REL_COLUMNS_WANT="consent_notices.published_by=bigint|null|- form_submissions.is_held=boolean|notnull|false tenants.live_site_count=integer|notnull|0"
# app_user on consent_notices: INSERT of published_by | INSERT of id | UPDATE of published_by
REL_PUBLISHED_BY_SQL="select has_column_privilege('app_user', 'public.consent_notices', 'published_by', 'INSERT')::int || '|' || has_column_privilege('app_user', 'public.consent_notices', 'id', 'INSERT')::int || '|' || has_column_privilege('app_user', 'public.consent_notices', 'published_by', 'UPDATE')::int"
rel_index_sql() { printf '%s' "select coalesce((select pg_get_indexdef(x.indexrelid) || '|' || case when x.indisvalid and x.indisready then 'valid' else 'INVALID' end from pg_index x where x.indexrelid = to_regclass('public.$1')), 'none')"; }
REL_TRIGGER_SQL="select coalesce((select t.tgenabled::text || '|' || pg_get_triggerdef(t.oid) || '|' || p.prosecdef::int || '|' || coalesce(array_to_string(p.proconfig, ';'), '-') from pg_trigger t join pg_proc p on p.oid = t.tgfoid where t.tgrelid = 'public.sites'::regclass and t.tgname = 'sites_live_site_count'), 'none')"
REL_TRIGGER_WANT="O|CREATE TRIGGER sites_live_site_count AFTER INSERT OR DELETE OR UPDATE OF tenant_id, deleted_at ON public.sites FOR EACH ROW EXECUTE FUNCTION sites_count_live_per_tenant()|0|search_path=pg_catalog, pg_temp"
# customers whose stored count differs from their websites out of the trash
REL_DRIFT_SQL="select count(*) from tenants t where t.live_site_count <> (select count(*) from sites s where s.tenant_id = t.id and s.deleted_at is null)"
# rows the old code cannot have written (step 4 only): the four new tables, held leads, named publishers
REL_ROWS_SQL="select (select count(*) from import_runs) + (select count(*) from import_items) + (select count(*) from consent_choice_daily) + (select count(*) from lead_spam_seen) + (select count(*) from form_submissions where is_held) + (select count(*) from consent_notices where published_by is not null)"
REL_CONSENT_ROWS_SQL="select count(*) from consent_records"
# ${HOST} as ServeOnPrimaryDomain reads it
REL_PRIMARY_SQL="select coalesce((select case when is_primary then 'primary' else 'not-primary' end || '|' || coalesce(ssl_status, 'null') || '|' || case when verified_at is null then 'waiting' else 'verified' end || '|' || case when failing_since is null then 'ok' else 'failing' end from domains where hostname = '${HOST}' order by verified_at nulls last limit 1), 'none')"
REL_SITE_SQL="select coalesce((select site_id::text from domains where hostname = '${HOST}' and verified_at is not null), 'none')"

# websites out of the trash on the free plan (TrialRules::ON_FREE_PLAN) | ${HOST}'s among them
REL_FREE_SQL="select count(*) || '|' || count(*) filter (where s.id = (select site_id from domains where hostname = '${HOST}' and verified_at is not null)) from sites s where s.deleted_at is null and exists (select 1 from tenants t join plans p on p.id = coalesce(s.plan_id, t.plan_id) where t.id = s.tenant_id and p.is_free)"

# ----------------------------------------------------------------------------------------------------- helpers
# A value that comes from a function that can stop is always assigned first: inside another command's argument the stop
# would end the "$(…)" only, and the run would go on with an empty value.
rel_is() { # rel_is <label> <sql> <wanted>
    local got
    got=$(q "$2") || die "$1: không đọc được cơ sở dữ liệu"
    expect "$1" "$got" "$3"
}
rel_get() { # rel_get <host> <path>: the body as the app serves it (no edge); anything but a 200 stops
    local s
    s=$(docker exec "${PREFIX}app" curl -s -m 10 -w '\n%{http_code}' -H "Host: $1" "http://localhost:80$2") || die "không gọi được $1$2"
    [ "${s##*$'\n'}" = 200 ] || die "$1$2 trả ${s##*$'\n'}, cần 200"
    printf '%s\n' "${s%$'\n'*}"
}
rel_same() { # rel_same <label> <now> <step 0>: a difference is said, not a stop (the owner may edit during the run)
    if [ "$2" = "$3" ]; then printf 'OK   %s\n' "$1: không đổi"; else printf 'LƯU Ý %s: khác trước khi lên. Anh hoặc ai đó vừa sửa thì đúng; nếu không, nhắn AI xem.\n' "$1"; fi
}
rel_robots() { local s; s=$(rel_get "$HOST" /robots.txt) || die "không đọc được /robots.txt của ${HOST}"; sha256sum <<<"$s" | cut -c1-64; }
rel_noindex() { local s; s=$(rel_get "$HOST" /) || die "không đọc được trang chủ ${HOST}"; { grep -oF 'content="noindex' <<<"$s" || true; } | grep -c . || true; }
rel_slider() { # the home page's sliders as a visitor gets them: "<buttons>|<sha256 of the sections>"
    local s
    s=$(rel_get "$HOST" /) || die "không đọc được trang chủ ${HOST}"
    s=$(sed -n '/<section class="sf-slider"/,/<\/section>/p' <<<"$s")
    printf '%s|%s\n' "$({ grep -oE '<a class="sf-slide__cta[ "]' <<<"$s" || true; } | grep -c . || true)" "$(sha256sum <<<"$s" | cut -c1-64)"
}
rel_horizon_running() { # a supervisor registers a few seconds after a restart: up to 15 tries, 4 s apart
    local i out
    for i in $(seq 1 15); do
        out=$(docker exec "${PREFIX}horizon" php artisan horizon:status 2>&1 || true)
        if grep -qF 'Horizon is running.' <<<"$out"; then echo 1; return 0; fi
        [ "$i" = 15 ] || sleep 4
    done
    echo 0
}
rel_route_mw() { # method and address (without the host), then one middleware a line, of the route named exactly $1
    local out
    out=$(art route:list --name="$1" --json 2>&1) || { echo "route:list lỗi"; return 0; }
    jq -r --arg n "$1" '.[] | select(.name == $n) | .method + " " + .uri, .middleware[]' <<<"$out" 2>&1 || true
}
rel_absent() { rel_is "chưa có bảng, cột, chỉ mục, trigger nào của bản này" "$REL_PRESENT_SQL" "none"; }
rel_domains() {
    local n
    rel_is "${HOST}: tên miền chính, HTTPS đang bật, đã xác minh, không hỏng" "$REL_PRIMARY_SQL" "primary|active|verified|ok"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://${REL_OLD_HOST}/lien-he" || true)
    expect "https://${REL_OLD_HOST}/lien-he chuyển sang ${HOST}" "$n" "301 https://${HOST}/lien-he"
}
rel_facts() { # what the eight files leave (step 4, and again in the smoke)
    local t
    rel_is "bốn bảng mới: bật và ép RLS | app_user đọc, thêm, sửa, xoá, không TRUNCATE | PUBLIC không đọc" "$REL_TABLES_SQL" "$REL_TABLES_WANT"
    for t in "${REL_TABLES[@]}"; do
        rel_is "policy của $t (một policy, FOR ALL, theo app.current_site_id)" "$(rel_policy_sql "$t")" "${t}_site_isolation|*|true|${REL_POLICY_EXPR}|${REL_POLICY_EXPR}"
    done
    rel_is "chỉ mục của bốn bảng mới (đủ, hợp lệ)" "$REL_INDEXES_SQL" "$REL_INDEXES_WANT"
    rel_is "khoá ngoại mới (đủ, đã VALIDATE)" "$REL_FKS_SQL" "$REL_FKS_WANT"
    rel_is "CHECK mới theo bảng (số CHECK/số chưa VALIDATE)" "$REL_CHECKS_SQL" "$REL_CHECKS_WANT"
    rel_is "ba cột mới của bảng cũ" "$REL_COLUMNS_SQL" "$REL_COLUMNS_WANT"
    rel_is "app_user trên consent_notices: thêm published_by | thêm id | sửa published_by" "$REL_PUBLISHED_BY_SQL" "1|0|0"
    rel_is "chỉ mục tên khách hàng" "$(rel_index_sql tenants_name_vi_order_index)" 'CREATE INDEX tenants_name_vi_order_index ON public.tenants USING btree (name COLLATE "vi-VN-x-icu", id)|valid'
    rel_is "chỉ mục tên website" "$(rel_index_sql sites_name_vi_order_index)" 'CREATE INDEX sites_name_vi_order_index ON public.sites USING btree (name COLLATE "vi-VN-x-icu", id) WHERE (deleted_at IS NULL)|valid'
    rel_is "chỉ mục số website của khách hàng" "$(rel_index_sql tenants_live_site_count_order_index)" 'CREATE INDEX tenants_live_site_count_order_index ON public.tenants USING btree (live_site_count DESC, name COLLATE "vi-VN-x-icu", id) WHERE (deleted_at IS NULL)|valid'
    rel_is "trigger đếm website: đang bật, đúng định nghĩa, chạy bằng quyền người ghi" "$REL_TRIGGER_SQL" "$REL_TRIGGER_WANT"
    rel_is "khách hàng có live_site_count khác số website thật" "$REL_DRIFT_SQL" "0"
}

# -------------------------------------------------------------------------------- one-offs (step 7, new code serving)
oneoff_site_counts() { # 2070_000100 filled the count and the trigger keeps it: the command must find nothing
    local out
    case "$1" in
        preview) q "$REL_DRIFT_SQL" ;;
        apply) out=$(art customers:reconcile-site-counts 2>&1) || die "customers:reconcile-site-counts lỗi: $(tail -2 <<<"$out")"
            note "LƯU Ý số website của $2 khách hàng đã lệch và vừa được sửa: $(tail -1 <<<"$out")" ;;
        verify) out=$(art customers:reconcile-site-counts 2>&1) || die "customers:reconcile-site-counts lỗi: $(tail -2 <<<"$out")"
            note "$(tail -1 <<<"$out")"
            expect "customers:reconcile-site-counts không còn gì để sửa (corrected 0)" "$(tail -1 <<<"$out" | grep -cE '^Checked [0-9]+ customer\(s\); corrected 0\.$' || true)" "1" ;;
    esac
}
oneoff_consent_choices() { # fills the daily tally from the consent records; with no record it prints «0 day(s) differed»
    local out n i
    case "$1" in
        preview) out=$(art consent:reconcile-choices --dry-run 2>&1) || die "consent:reconcile-choices --dry-run lỗi: $(tail -2 <<<"$out")"
            tail -1 <<<"$out" >&2
            n=$(sed -nE 's/^Checked [0-9]+ site\(s\): ([0-9]+) day\(s\) differed, 0 failed; nothing changed \(dry run\)\..*$/\1/p' <<<"$out")
            [ -n "$n" ] || die "consent:reconcile-choices --dry-run in dòng khác dự kiến"
            echo "$n" ;;
        apply) # a choice saved while today's first row is being filled can be missed: the next pass counts it
            for i in 1 2 3; do
                out=$(art consent:reconcile-choices 2>&1) || die "consent:reconcile-choices lỗi: $(tail -2 <<<"$out")"
                note "lần $i: $(tail -1 <<<"$out")"
                n=$(oneoff_consent_choices preview) || die "không xem lại được bảng đếm lượt chọn cookie"
                [ "$n" != 0 ] || break
            done ;;
        verify) note "bảng đếm lượt chọn cookie khớp với các lượt đã lưu" ;;
    esac
}
# Nothing left reads «would have moved the buttons of 0 slider(s) in 0 row(s)»: the dry run counts only sliders it can
# move, so what it cannot change is never in the count. A row whose save fails is named by the real run, which then
# ends as failed: the stop shows it, the others are already moved, and a resume at 7 tries that row again.
oneoff_slider_buttons() {
    local out n
    case "$1" in
        preview) out=$(art cms:slider-slide-buttons --dry-run 2>&1) || die "cms:slider-slide-buttons --dry-run lỗi: $(tail -2 <<<"$out")"
            tail -1 <<<"$out" >&2
            n=$(sed -nE 's/^Checked [0-9]+ site\(s\); would have moved the buttons of ([0-9]+) slider\(s\) in [0-9]+ row\(s\)\.$/\1/p' <<<"$out")
            [ -n "$n" ] || die "cms:slider-slide-buttons --dry-run in dòng khác dự kiến"
            [ -s "$STATE/slider-before" ] || rel_slider > "$STATE/slider-before"
            echo "$n" ;;
        apply) echo "     Từ đây: $REL_FORWARD"
            date '+%F %T' > "$STATE/slider-moved"   # before the write: release_guard and release_rollback read it
            # with the IndexNow switch off in this one process: the rows it writes would otherwise announce the website
            out=$(art tinker --execute='config(["services.indexnow.enabled" => false]); $c = Illuminate\Support\Facades\Artisan::call("cms:slider-slide-buttons"); echo trim(Illuminate\Support\Facades\Artisan::output()), "\nexit=", $c, "\n";' 2>&1) || die "cms:slider-slide-buttons lỗi: $(tail -2 <<<"$out")"
            sed '/^$/d; s/^/     /' <<<"$out"
            [ "$(grep -cE '^exit=0 *$' <<<"$out" || true)" = 1 ] || die "cms:slider-slide-buttons có hàng chưa chuyển được (nêu ở trên). Website vẫn hiện đủ nút. $REL_FORWARD" ;;
        verify) n=$(rel_slider)
            note "nút trên băng chuyển ảnh của trang chủ: ${n%%|*}"
            # noted by the preview, after the reload: this compares before and after the move, not old and new code
            if [ "$n" = "$(cat "$STATE/slider-before")" ]; then printf 'OK   băng chuyển ảnh của trang chủ %s: không đổi sau khi chuyển nút\n' "$HOST"
            else printf 'LƯU Ý băng chuyển ảnh của trang chủ %s: khác lúc ngay trước khi chuyển nút. Mở trang chủ xem lại; nếu không phải ai đó vừa sửa, nhắn AI.\n' "$HOST"; fi
            echo "     $REL_FORWARD" ;;
    esac
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # a line in the plan; then, before every step, the mark step 4 reads and a reminder once the slider one-off began to write
    if [ "$MODE" = plan ]; then
        note "!! Từ lúc bước 7 chạy slider_buttons: KHÔNG dùng \"rollback\" của bản này nữa, dù dòng cuối kế hoạch có nhắc; có lỗi thì sửa bằng bản mới"
        note "!! Từ bước 7: $REL_INDEXNOW"
        return 0
    fi
    # Step 5 puts the new code on disk: from there a worker that restarts and the scheduler run it, before step 7
    # reloads. The engine's own t7 comes later, and a rollback that stops in its build never writes it. Without s4-ok
    # step 5 stops before it touches the code, so nothing is marked; the first time stays.
    [ "$CUR" -lt 5 ] || [ ! -s "$STATE/s4-ok" ] || [ -s "$STATE/new-code" ] || date '+%F %T' > "$STATE/new-code"
    [ -s "$STATE/slider-moved" ] || return 0
    printf 'LƯU Ý %s\n' "$REL_FORWARD"
}

release_before() { # read-only, step 0, old code serving
    local n
    # a resume from step 0 after the migrations finds them there: step 3 passed on their absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"; else rel_absent; fi
    rel_is "có bộ sắp chữ tiếng Việt | khoá (site_id, id) của media | app_user sửa được tenants, tenants không RLS" "$REL_NEEDS_SQL" "1|1|10"
    rel_is "policy của entries in ra đúng chữ bước 4 chờ ở bốn bảng mới" "$(rel_policy_sql entries)" "entries_site_isolation|*|true|${REL_POLICY_EXPR}|${REL_POLICY_EXPR}"
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    rel_domains
    rel_robots > "$STATE/robots-before"
    rel_noindex > "$STATE/noindex-before"
    n=$(q "$REL_CONSENT_ROWS_SQL") || die "không đếm được lượt chọn cookie đã lưu"
    note "lượt chọn cookie đã lưu (một lần chạy consent_choices đếm lại): $n"
    n=$(q "$REL_FREE_SQL") || die "không đếm được website dùng gói miễn phí"
    note "website dùng gói miễn phí (sau khi lên: mail báo khách chỉ tới thành viên đã xác minh, 50 khách một tháng): ${n%%|*}; ${HOST} trong số đó: ${n##*|}"
}

release_check() { rel_absent; }   # step 3, after the dump, before migrate

release_schema() { # step 4, right after the migrations (old code serving)
    rel_facts
    # after a rollback this step meets rows the new code wrote: they stay, and the old
    # code does not read the new tables and columns
    if [ -s "$STATE/new-code" ]; then note "bỏ qua kiểm «code cũ không ghi»: đã tới bước 5 (đưa code mới lên) lúc $(cat "$STATE/new-code")"
    else rel_is "dòng nào trong bảng mới, liên hệ bị giữ lại, thông báo cookie ghi tên người đăng (code cũ không ghi)" "$REL_ROWS_SQL" "0"; fi
}

release_smoke() {
    local h l n out p r s site u
    need_state robots-before 0
    need_state noindex-before 0
    rel_facts
    # the new tables and column read as the app reads them: one fresh process as app_user through PgBouncer, in
    # ${HOST}'s website context, READ ONLY and rolled back
    site=$(q "$REL_SITE_SQL") || die "không đọc được website của ${HOST}"
    [[ "$site" =~ ^[1-9][0-9]*$ ]] || die "không đọc được website của ${HOST}: '$site'"
    out=$(art tinker --execute='use App\Modules\Tenancy\Context\Tenancy as T; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); echo "ok ", app(T::class)->enter('"$site"', fn () => implode(" ", [DB::table("import_runs")->count(), DB::table("import_items")->count(), DB::table("consent_choice_daily")->count(), DB::table("lead_spam_seen")->count(), DB::table("form_submissions")->where("is_held", true)->count(), DB::table("tenants")->sum("live_site_count")])); } finally { DB::rollBack(); }' 2>&1 || true)
    note "tinker (đợt nhập, mục nhập, ngày đếm cookie, lần xem Thư rác, liên hệ bị giữ, tổng website): $(tail -3 <<<"$out" | tr '\n' ' ')"
    expect "app đọc được bảng và cột mới (app_user, trong website ${HOST}, chỉ đọc)" "$(tail -1 <<<"$out" | grep -cE '^ok( [0-9]+){6} *$' || true)" "1"
    out=$(docker exec "${PREFIX}scheduler" php artisan schedule:list 2>&1) || die "schedule:list lỗi: $(tail -2 <<<"$out")"
    expect "lịch có customers:reconcile-site-counts lúc 20:35 UTC" "$(grep -cE '^ *35 +20 +\* +\* +\* .*artisan customers:reconcile-site-counts' <<<"$out" || true)" "1"
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    expect "container horizon nạp được việc báo công cụ tìm kiếm (AnnounceSitePages)" "$(docker exec "${PREFIX}horizon" php -r 'require "/app/vendor/autoload.php"; echo class_exists("App\\Modules\\Storefront\\IndexNow\\AnnounceSitePages") ? 1 : 0;' 2>&1 || true)" "1"

    rel_domains
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "https://${HOST}/admin/login" "$n" "200"
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${REL_CONSOLE}/login" || true)
    expect "https://${REL_CONSOLE}/login" "$n" "200"
    out=$(curl -sI -m 15 -w '\nstatus=%{http_code}\n' "https://${HOST}/") || die "không gọi được https://${HOST}/"
    expect "https://${HOST}/ (chỉ hỏi phần đầu trả lời)" "$(sed -n 's/^status=//p' <<<"$out")" "200"
    expect "${HOST}/ không gửi X-Robots-Tag" "$(grep -ciE '^x-robots-tag:' <<<"$out" || true)" "0"
    s=$(rel_robots) || die "không so được robots.txt của ${HOST}"
    rel_same "robots.txt của ${HOST}" "$s" "$(cat "$STATE/robots-before")"
    s=$(rel_noindex) || die "không đếm được thẻ noindex của trang chủ ${HOST}"
    rel_same "số thẻ noindex của trang chủ ${HOST}" "$s" "$(cat "$STATE/noindex-before")"

    # new addresses, the same answer whatever the data: the session's state for a guest, the website's own IndexNow
    # key (public by design, not printed), and two routes behind their sign-in and right
    for p in "$HOST /admin/session/state" "$REL_CONSOLE /session/state"; do
        s=$(rel_get "${p% *}" "${p#* }") || die "không đọc được $p"
        expect "$p trả lời khách chưa đăng nhập" "$s" '{"signedIn":false,"token":null}'
    done
    out=$(art tinker --execute='echo "key=", App\Modules\Storefront\IndexNow\IndexNowKey::of('"$site"'), "\n";' 2>&1 || true)
    s=$(sed -nE 's/^key=([0-9a-f]{32}) *$/\1/p' <<<"$out")
    [ -n "$s" ] || die "không tính được mã IndexNow của ${HOST}: $(tail -2 <<<"$out")"
    out=$(page "/$s.txt") || die "không gọi được địa chỉ mã IndexNow của ${HOST}"
    expect "địa chỉ mã IndexNow của ${HOST} trả đúng mã của website" "$([ "$out" = "$s" ] && echo 1 || echo 0)" "1"
    s=$(rel_route_mw admin.settings.integrations.consent-preview)
    expect "đường xem trước thông báo cookie: cần đăng nhập, cần quyền settings.manage" "$(head -1 <<<"$s")|$(grep -cxE 'Illuminate.Auth.Middleware.(Authenticate|Authorize:settings\.manage)' <<<"$s" || true)" "GET|HEAD admin/settings/integrations/consent-preview|2"
    s=$(rel_route_mw platform.audit.export)
    expect "đường tải nhật ký: cần đăng nhập, chỉ người điều hành" "$(head -1 <<<"$s")|$(grep -cxE 'Illuminate.Auth.Middleware.Authenticate|App.Modules.Rbac.Http.Middleware.EnsurePlatformAccess' <<<"$s" || true)" "GET|HEAD audit/export|2"
    # quick search, the admin's and the console's: a guest (no session) is sent to that host's sign-in page
    # (redirectGuestsTo; shouldRenderJsonWhen covers api/* only), never answered with JSON
    for p in "$HOST admin.search.quick admin/search/quick admin/login" "$REL_CONSOLE platform.search.quick search/quick login"; do
        read -r h r u l <<<"$p"
        s=$(rel_route_mw "$r")
        expect "đường tìm nhanh $h/$u: cần đăng nhập" "$(head -1 <<<"$s")|$(grep -cxE 'Illuminate.Auth.Middleware.Authenticate' <<<"$s" || true)" "GET|HEAD $u|1"
        n=$(curl -s -m 15 -H 'Accept: application/json' -w '\n%{http_code} %{redirect_url}' "https://$h/$u?q=ab") || die "không gọi được https://$h/$u"
        n=${n##*$'\n'}   # the line curl adds after the body
        expect "khách gọi tìm nhanh $h/$u (không phiên) nhận chuyển hướng, không có JSON" "${n%% *}" "302"
        n=${n#* }
        expect "khách gọi tìm nhanh $h/$u được chuyển sang trang đăng nhập" "${n#http*://}" "$h/$l"
    done
    # the consent choice route now also counts the choice: a body of the wrong shape is refused, nothing stored
    n=$(docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" -H 'Content-Type: text/plain' --data-binary '{}' "http://localhost:80/_consent")
    expect "POST /_consent với thân rỗng (không ghi gì)" "$n" "422"
    s=$(page /lien-he) || die "không gọi được /lien-he của ${HOST}"
    note "bản đồ chờ khách bấm trên /lien-he (chỉ báo): $({ grep -oF 'data-sf-map ' <<<"$s" || true; } | grep -c . || true)"

    out=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    # only what a wrong schema, right or value gives (42xxx, 0A000, 23502, 23514): a lead insert names is_held whatever
    # makes it fail, a visitor's bad bytes or a connection cut by the PgBouncer restart included
    RESUME=7   # a line already logged stays counted at 8: step 7 reads the log from its own moment
    expect "lỗi SQL về bảng, cột mới trong nhật ký app từ lúc nạp lại" "$(grep -acE 'SQLSTATE\[(42[0-9A-Z]{3}|0A000|23502|23514)\].*(live_site_count|is_held|published_by|lead_spam_seen|consent_choice_daily|import_runs|import_items)' <<<"$out" || true)" "0"
    RESUME=
    note "chưa kiểm (cần phiên quản trị hay trình duyệt): nút riêng từng ảnh trong trình dựng, sửa lời thông báo cookie, «Bị giữ lại», «Chụp ảnh», bản đồ khi bấm, gợi ý tiêu đề Google"
    echo "     $REL_FORWARD"
    out=$(art config:show services.indexnow.enabled 2>&1) || die "config:show lỗi: $(tail -2 <<<"$out")"
    s=$(sed -nE 's/^ *services\.indexnow\.enabled[ .]+(true|false) *$/\1/p' <<<"$out")
    case "$s" in
        true) echo "     Từ bây giờ, $REL_INDEXNOW" ;;
        false) echo "     Việc tự báo cho Bing, Yandex và vài công cụ tìm kiếm khác đang TẮT trên prod (INDEXNOW_ENABLED trong .env)." ;;
        *) die "config:show không cho biết việc báo công cụ tìm kiếm đang bật hay tắt: $(tail -2 <<<"$out")" ;;
    esac
}

release_rollback() { # after the engine has put the old code back: what the next step 7 repeats, then the words to go forward
    local forward='"dump", rồi với "5"'
    # The old code stores cookie choices without the daily count, and its editor writes a slider's buttons on the band
    # again: these two one-offs must run again, and the home page's sliders are noted again before the second.
    # site_counts does not: the trigger counts whichever code writes. slider-moved stays: the moved buttons are still
    # on their slides, and it drives the warnings.
    rm -f "$STATE/oneoff-consent_choices" "$STATE/oneoff-slider_buttons" "$STATE/slider-before"
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    if [ -s "$STATE/slider-moved" ]; then
        printf '!!!!! Nút của băng chuyển ảnh đã chuyển vào từng ảnh: trên code cũ, băng chuyển ảnh đang KHÔNG hiện nút.\n'
        printf '!!!!! Lên lại sớm: chạy dòng tmux với %s; hoặc nhắn AI làm bản sửa.\n' "$forward"
    else
        note "băng chuyển ảnh nào được lưu bằng trình dựng mới từ lúc nạp lại bản mới thì không hiện nút trên code cũ: mở các trang có băng chuyển ảnh xem lại, nhắn AI nếu thiếu"
        note "Lên lại: chạy dòng tmux với $forward"
    fi
}
