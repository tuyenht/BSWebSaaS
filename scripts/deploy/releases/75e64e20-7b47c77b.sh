# Release file: prod 75e64e20 → 7b47c77b (main on 13/12, the merge of #1573). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/75e64e20-7b47c77b.sh
# Runs after d62fc1a7-75e64e20.sh (step 0 stops unless prod is at 75e64e20).
# Range (release 64):
#   perf(platform): trigram index on website addresses and a bounded console website lookup (#1573):
#     - migration 2135_01_01_000000 ($withinTransaction = false): when an index of that name is there but not
#       valid it runs DROP INDEX CONCURRENTLY IF EXISTS, then CREATE INDEX CONCURRENTLY IF NOT EXISTS
#       domains_hostname_lower_trgm_index ON domains USING gin ((lower(hostname::text)) gin_trgm_ops). No column,
#       no data. #1573 measured the build at 2.1 s on 200,000 addresses; step 0 prints prod's count.
#     - Admin\Support\Sites\SiteDirectory::matches() and ::matchCountUpTo() (the console's website search,
#       platform.search.quick) read the same websites in bounded statements (SELECTs only).
#   Tests (AuditLogIndexesTest, WebsiteSearchShapesTest). chore(deploy): the release 63 file (#1572).
# Migrations: 2135 only. Schedule: unchanged. Env: no new key. Config, routes, assets (resources/): unchanged.
# Step 0: release 63's standing checks: both switches (trial idle pause, sign-up), no website paused, the billing
#   gates, the AI writing guide check, the platform outbox gate; av1's noindex, robots.txt and home page noindex
#   (the smoke compares them); av1's consent tools and domain kind; the queued jobs of the four encrypted mails
#   (read-only, printed, not gated); an unpublished av1 address that answers 404 to a guest. Release 63's transition
#   checks (website limit prints, pending first plans the new guard would pause, the TRIAL_CLAIM_KEY read) are
#   dropped: that code serves prod since 13/12 11:53, nothing in this range touches billing, and the billing gates
#   (no running, past-due or pending subscription, no live checkout) stay. New:
#   - a stop unless pg_trgm is installed and no relation named domains_hostname_lower_trgm_index exists (an INVALID
#     leftover would be dropped and rebuilt, and step 4's snapshot would then lose its INVALID line, which
#     SCHEMA_REMOVED_OK does not list);
#   - printed only: the number of domains rows (the build time), and the live websites the smoke's search finds by
#     address («baoson.net»), av1 among them or not.
# Step 4 (release_schema): the index's definition is the one AuditLogIndexesTest pins, and it is valid.
# Smoke also: release 63's standing checks (the 2134 facts, the trial idle pause switch and dry run, sign-up off,
#   both quick-search routes behind Authenticate with a guest's 302 to its host's sign-in, POST /_consent 422, the
#   bar and its config with the domain kind, robots.txt as at step 0, /admin/login's app.js with the top-bar quick
#   search and its chunk served, av1's cookie dialog naming no «Facebook Messenger Chat», the console's customer
#   list and the website limit count by tinker, billing:roll/renew/expire with nothing to do). Release 63's
#   «chưa kiểm» line for the customer page is dropped. #1573: the index again (definition, valid); printed only:
#   the plan Postgres picks for the address lookup when it may not read the whole table, and the index's scan
#   count; SiteDirectory::matches("baoson.net", 5) and ::matchCountUpTo("baoson.net", 100) by tinker in a READ
#   ONLY transaction that is rolled back, each at least what the live websites found by address at that moment
#   give (none found: printed as «chưa kiểm»). The signed-in console search is printed as «chưa kiểm».
# Rollback: code only; the index may stay (nothing at 75e64e20 depends on its absence). The release writes no row.
# shellcheck shell=bash disable=SC2034
OLD=75e64e20f404dc8d8bf6dadefc8b11e77e514d36
TARGET=7b47c77b53c0c00ae72463cf4e8b0f8d758e7105
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2135_01_01_000000_add_hostname_search_index_to_domains)
declare -gA MIG_OK=(
    [2135_01_01_000000_add_hostname_search_index_to_domains]="hand-written SQL: one trigram GIN index on domains, built CONCURRENTLY (drops only an INVALID leftover of itself first); no column or data change; reviewed in #1573 (Opus 5.5, Fable 5.2)"
)
declare -gA MIG_NOTX_OK=(
    [2135_01_01_000000_add_hostname_search_index_to_domains]="only CREATE INDEX CONCURRENTLY (and DROP INDEX CONCURRENTLY of its own INVALID leftover); no column change before or after the long step"
)
declare -gA PGB_SKIP=(
    [2135_01_01_000000_add_hostname_search_index_to_domains]="index only, no column change: no cached plan goes stale"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2135's up() drops only an INVALID leftover of the index it builds; step 0 stops unless no relation of that name exists, so the snapshot only gains idx|domains|domains_hostname_lower_trgm_index|valid"
# nothing under resources/ changes in this range (git diff --name-status 75e64e20 7b47c77b); release 61's marker
# (quickText) is already in OLD, which the engine refuses as proof of a new build. The smoke still fetches app.js.
BUILD_DYNAMIC=()
BUILD_MARKERS=()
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

# #1573, migration 2135: the index's state by name (none = no relation of that name; a table or other relation of
# that name would make CREATE INDEX … IF NOT EXISTS skip), and its definition with its state after step 4
REL_IDX=domains_hostname_lower_trgm_index
REL_IDX_DEF="CREATE INDEX ${REL_IDX} ON public.domains USING gin (lower((hostname)::text) gin_trgm_ops)"
IDX_STATE_SQL="select coalesce((select case when x.indexrelid is null then 'not-an-index' when x.indisvalid and x.indisready then 'valid' else 'INVALID' end from pg_class c left join pg_index x on x.indexrelid = c.oid where c.oid = to_regclass('public.${REL_IDX}')), 'none')"
IDX_DEF_SQL="select coalesce((select pg_get_indexdef(x.indexrelid) || '|' || case when x.indisvalid and x.indisready then 'valid' else 'INVALID' end from pg_index x where x.indexrelid = to_regclass('public.${REL_IDX}')), 'none')"
TRGM_SQL="select count(*) from pg_extension where extname = 'pg_trgm'"
DOMAINS_N_SQL="select count(*) from domains"
# the live websites SiteDirectory's address lookup finds for «baoson.net» (lower(hostname::text) LIKE '%…%', the
# website not in the trash): a lower bound of what matches() and matchCountUpTo() find (they also look in names)
REL_SEARCH=baoson.net
SEARCH_BY_HOST_SQL="select count(distinct s.id) from domains d join sites s on s.id = d.site_id where s.deleted_at is null and lower(d.hostname::text) like '%${REL_SEARCH}%'"
AV1_LIVE_SQL="select count(*) from domains d join sites s on s.id = d.site_id where d.hostname = 'av1.baoson.net' and s.deleted_at is null"
# the plan of the address lookup when Postgres may not read the whole table (rel_q_noseq)
IDX_PLAN_SQL="explain (costs off) select d.id from domains d where lower(d.hostname::text) like '%${REL_SEARCH}%'"
IDX_SCANS_SQL="select coalesce((select idx_scan from pg_stat_user_indexes where indexrelid = to_regclass('public.${REL_IDX}')), -1)"

# #1548: a value is falsy as FeatureRegistry::read reads a boolean ((bool) of the decoded jsonb); a website's
# own override first, else its plan (the website's, else its customer's), else the registry default (true)
FALSY_JSONB="('false', '0', '\"\"', '\"0\"', 'null', '[]', '{}')"
INDEXABLE_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'seo.indexable'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'seo.indexable'))"
AV1_NOINDEX_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id join domains d on d.site_id = s.id where d.hostname = 'av1.baoson.net' and s.deleted_at is null and ${INDEXABLE_OF_SITE} in ${FALSY_JSONB}"

# #1553: the tools that make av1 print the banner, as ConsentBanner decides (ConsentNotices::tools(): enabled,
# a public id the tool's pattern accepts, a consent group; TrackingProviders), and the tracking setting stored
# as an object or list whose consent_mode is not off (`messenger` is no tool since d62fc1a7)
AV1_CONSENT_SQL="select count(*) from site_integrations i join domains d on d.site_id = i.site_id where d.hostname = 'av1.baoson.net' and i.enabled and i.public_id is not null and char_length(i.public_id) between 1 and 2048 and case i.provider when 'ga4' then i.public_id ~* '^G-[A-Z0-9]{6,}$' when 'clarity' then i.public_id ~* '^[a-z0-9]{6,}$' when 'meta' then i.public_id ~ '^[0-9]{10,20}$' when 'gads' then i.public_id ~* '^AW-[0-9]{6,}$' when 'tiktok' then i.public_id ~ '^C[A-Z0-9]{10,}$' when 'zalo' then i.public_id ~ '^[0-9]{8,}$' when 'gtm' then i.public_id ~* '^GTM-[A-Z0-9]{5,}$' when 'pinterest' then i.public_id ~ '^[0-9]{6,}$' when 'linkedin' then i.public_id ~ '^[0-9]{4,}$' when 'x_ads' then i.public_id ~* '^[a-z0-9]{5,}$' when 'snapchat' then i.public_id ~* '^[a-z0-9-]{8,}$' when 'reddit' then i.public_id ~* '^[at]2_[a-z0-9]+$' else false end and exists (select 1 from site_settings ss where ss.site_id = i.site_id and ss.group_name = 'tracking' and ss.key = 'config' and jsonb_typeof(ss.value) in ('object', 'array') and coalesce(ss.value->>'consent_mode', '') <> 'off')"
# #1559: the kind of av1's domain as SiteResolver reads it (a verified row; `subdomain` = a platform subdomain)
AV1_KIND_SQL="select coalesce((select kind from domains where hostname = 'av1.baoson.net' and verified_at is not null), 'none')"
# #1549: av1 addresses (default language) of pages and posts that exist but are not published
AV1_UNPUBLISHED_SQL="select r.path from routes r join entries e on e.id = r.entry_id join site_locales l on l.site_id = r.site_id and l.locale = r.locale and l.is_default join domains d on d.site_id = r.site_id where d.hostname = 'av1.baoson.net' and e.status in ('draft', 'pending', 'archived') and e.deleted_at is null order by r.id limit 5"

rel_count() { # rel_count <text> <string>: how many times the string occurs (not lines)
    { grep -oF -- "$2" <<< "$1" || true; } | grep -c . || true
}
rel_consent_post() { # rel_consent_post <body>: POST /_consent on av1 through the app, the final status code
    docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" \
        -H 'Content-Type: text/plain' --data-binary "$1" "http://localhost:80/_consent"
}
# #1563 (since release 60): the four mails queued encrypted, as each queued job's JSON names them (one job per line;
# "displayName" stays plain in an encrypted job too)
REL_MAIL_JOB_RE='"displayName":"App[\\]+Modules[\\]+Admin[\\]+Notifications[\\]+(EmailOtp|EmailChangeCode|ResetPasswordLink|MemberInvitation)Notification"'
# each call is cut off after 20 s, and a queue longer than REL_QUEUE_READ_MAX is never read whole: prod Valkey also holds
# sessions and cache, so step 0 must not stall it
rel_valkey() { timeout 20 docker exec "${PREFIX}valkey" valkey-cli "$@"; }
REL_QUEUE_READ_MAX=5000
rel_queue_len_ok() { # $1 db, $2 key, $3 LLEN|ZCARD: prints «chưa kiểm …» and fails when the queue is too long or unreadable
    local l
    l=$(rel_valkey -n "$1" "$3" "$2" 2>/dev/null) || { echo "chưa kiểm ($3 $2 không đọc được)"; return 1; }
    l=${l//[[:space:]]/}
    [[ "$l" =~ ^[0-9]+$ ]] || { echo "chưa kiểm ($3 $2 = '$l')"; return 1; }
    [ "$l" -le "$REL_QUEUE_READ_MAX" ] || { echo "chưa kiểm ($2 có $l việc, quá ${REL_QUEUE_READ_MAX} nên không đọc)"; return 1; }
}
rel_queued_mails() { # how many jobs of those mails wait in Valkey (ready, delayed or reserved), read-only; «chưa kiểm» on any error
    local err="$STATE/valkey-read.err" dbs db keys k t c n=0
    dbs=$(rel_valkey INFO keyspace 2>"$err") || { echo "chưa kiểm (valkey-cli INFO: $(tr '\n' ' ' < "$err"))"; return 0; }
    for db in $(sed -nE 's/^db([0-9]+):.*/\1/p' <<< "$dbs"); do
        keys=$(rel_valkey -n "$db" --scan --pattern '*queues:*' 2>"$err") || { echo "chưa kiểm (SCAN db $db: $(tr '\n' ' ' < "$err"))"; return 0; }
        while IFS= read -r k; do
            [ -n "$k" ] || continue
            t=$(rel_valkey -n "$db" TYPE "$k" 2>"$err") || { echo "chưa kiểm (TYPE $k: $(tr '\n' ' ' < "$err"))"; return 0; }
            case "${t//[[:space:]]/}" in
                list) rel_queue_len_ok "$db" "$k" LLEN || return 0
                      c=$(rel_valkey -n "$db" LRANGE "$k" 0 -1 2>"$err") || { echo "chưa kiểm (LRANGE $k: $(tr '\n' ' ' < "$err"))"; return 0; } ;;
                zset) rel_queue_len_ok "$db" "$k" ZCARD || return 0
                      c=$(rel_valkey -n "$db" ZRANGE "$k" 0 -1 2>"$err") || { echo "chưa kiểm (ZRANGE $k: $(tr '\n' ' ' < "$err"))"; return 0; } ;;
                *) continue ;;
            esac
            n=$(( n + $(grep -cE -- "$REL_MAIL_JOB_RE" <<< "$c" || true) ))
        done <<< "$keys"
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
# #1573: the engine's q() with enable_seqscan off for this one psql session (its own process, ended with the call)
rel_q_noseq() {
    docker exec -e Q="$1" "${PREFIX}pg" sh -c 'psql -U "$POSTGRES_USER" -d bswebsaas -X -q -tA -v ON_ERROR_STOP=1 -c "SET default_transaction_read_only = on" -c "SET enable_seqscan = off" -c "$Q"'
}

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
    # #1573: 2135 builds the index from nothing; an INVALID leftover would leave step 4's snapshot with a line it does
    # not declare, and anything else of that name would make the build skip
    expect "có pg_trgm (chỉ mục mới dùng gin_trgm_ops)" "$(q "$TRGM_SQL")" "1"
    expect "chưa có gì tên ${REL_IDX} (không chỉ mục dở INVALID)" "$(q "$IDX_STATE_SQL")" "none"
    note "số dòng domains (2135 dựng chỉ mục trên chúng; #1573 đo 2,1 s với 200.000 dòng): $(q "$DOMAINS_N_SQL")"
    note "website đang dùng (không trong thùng rác) có địa chỉ chứa «${REL_SEARCH}»: $(q "$SEARCH_BY_HOST_SQL"); trong đó av1.baoson.net: $(q "$AV1_LIVE_SQL") (bước 8 tìm «${REL_SEARCH}» và đếm lại lúc đó)"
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
    [[ "$s" =~ ^(subdomain|custom)$ ]] || die "loại tên miền av1.baoson.net (đã xác minh) không ra subdomain hay custom: '$s'"
    printf '%s\n' "$s" > "$STATE/av1-domain-kind"
    note "loại tên miền av1.baoson.net: $s (subdomain = cấu hình thanh cookie có s = 1)"
    # #1563: a job of these mails, plain or encrypted, runs on either code (CallQueuedHandler reads `O:` as is, decrypts any other)
    note "việc gửi thư mã đăng nhập, mã đổi email, liên kết đặt lại mật khẩu, lời mời thành viên đang chờ trong hàng đợi (chỉ báo; vẫn chạy sau khi lên): $(rel_queued_mails)"
    # #1549: an av1 address that exists but is not published, 404 now for a guest
    while IFS= read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || continue
        if [ "$(code "$p" '%{http_code}')" = 404 ]; then found=$p; break; fi
    done <<< "$(q "$AV1_UNPUBLISHED_SQL")"
    printf '%s\n' "$found" > "$STATE/av1-unpublished"
    note "địa chỉ av1 chưa công khai, khách nhận 404 lúc này: $found"
}

release_schema() { # step 4, right after the migration (old code serving)
    expect "chỉ mục ${REL_IDX} có, đúng định nghĩa, hợp lệ" "$(q "$IDX_DEF_SQL")" "${REL_IDX_DEF}|valid"
}

release_smoke() {
    local n out h p v sx r c w
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    # #1560: /admin/login is a guest page on layouts.auth (Login.php:32: no top bar, so no search field to look for);
    # the app.js it links holds the new top-bar code and names the quick-results chunk, served like every build file
    h=$(rel_get "https://${HOST}/admin/login" || true)
    p=$({ grep -oE '/build/assets/app-[A-Za-z0-9_-]+\.js' <<<"$h" || true; } | head -1)
    [ -n "$p" ] || die "trang đăng nhập quản trị av1 không gắn tệp app-….js của bản build"
    out=$(rel_get "https://${HOST}${p}" || true)
    expect "app.js của trang đăng nhập (${p}) có mã ô tìm kiếm mới (quickText)" "$([ "$(rel_count "$out" 'quickText')" -ge 1 ] && echo 1 || echo 0)" "1"
    v=$({ grep -oE 'admin-search-quick-[A-Za-z0-9_-]+\.js' <<<"$out" || true; } | head -1)
    [ -n "$v" ] || die "app.js (${p}) không gọi phần «Kết quả nhanh» (admin-search-quick-….js)"
    n=$(rel_get -o /dev/null -w '%{http_code}' "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» tải được (/build/assets/${v})" "${n}" "200"
    out=$(rel_get "https://${HOST}/build/assets/${v}" || true)
    expect "phần «Kết quả nhanh» gửi yêu cầu kèm X-Requested-With" "$([ "$(rel_count "$out" 'X-Requested-With')" -ge 1 ] && echo 1 || echo 0)" "1"
    note "chưa kiểm: tìm khi đã đăng nhập (gõ «Gi» ở ô tìm trên thanh trên cùng → danh sách «Kết quả nhanh», /admin/search/quick trả 200 JSON) cần một phiên quản trị; anh thử tay trên av1 sau khi lên"
    # #1565: the console's customer list (Platform\Tenants\Index → CustomerDirectory::page, first page, no search: SELECTs
    # only) and, for each customer on it, the new count and the limit the customer page, the site wizard and
    # ProvisionSite read (SiteLimit::counted(), ::max(): SELECTs). One fresh artisan process (the code on disk), in a
    # READ ONLY transaction that is rolled back. Prints: Billing's count bound (1), rows, customers, the rows' counts
    out=$(art tinker --execute='use App\Modules\Admin\Support\Customers\CustomerDirectory as D; use App\Modules\Tenancy\Entitlement\SiteLimit as L; use App\Modules\Shared\Contracts\SitePlanHolder as H; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $p = app(D::class)->page("", "", [], 10, "", ""); $l = app(L::class); $c = 0; foreach ($p["rows"] as $t) { $c += $l->counted((int) $t->id); $l->max((int) $t->id); } echo "ok ", (int) app()->bound(H::class), " ", count($p["rows"]), " ", $p["counts"]["groups"]["all"], " ", $c; } finally { DB::rollBack(); }' 2>&1 | tail -1 || true)
    # printed before the check so that a stop here shows what tinker said (a step-8 stop cannot be rerun with an edited file)
    note "tinker (danh sách khách hàng): $(tail -3 <<<"$out" | tr '\n' ' ')"
    expect "danh sách khách hàng của trang điều hành và số website tính vào giới hạn của từng khách đọc được (chỉ đọc)" "$(grep -cE '^ok 1 ([0-9]|10) [0-9]+ [0-9]+ *$' <<<"$out" || true)" "1"
    note "trang đầu danh sách khách hàng: ${out#ok 1 } (dòng, tổng khách, tổng website tính vào giới hạn của các dòng)"
    # #1573: the index as step 4 left it; then what Postgres does with it (printed only: on a small table it reads the
    # whole table even with the index there, so neither line can be a stop)
    expect "chỉ mục ${REL_IDX} có, đúng định nghĩa, hợp lệ" "$(q "$IDX_DEF_SQL")" "${REL_IDX_DEF}|valid"
    note "kế hoạch tìm địa chỉ khi Postgres không được đọc thẳng bảng: $(rel_q_noseq "$IDX_PLAN_SQL" | tr '\n' ' ')"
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
    note "số lần Postgres đọc chỉ mục ${REL_IDX} từ lúc dựng (chỉ báo; bảng nhỏ thì Postgres đọc thẳng bảng): $(q "$IDX_SCANS_SQL")"
    note "chưa kiểm: tìm trên trang điều hành khi đã đăng nhập (gõ «${REL_SEARCH}» ở ô tìm → nhóm «Website» có website, số đếm) cần một phiên nhân viên nền tảng; anh thử tay sau khi lên"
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
    # #1552/#1557: sign-up stays shut (SIGNUP_HOST blank, SIGNUP_ENABLED false): the new routes are inside the same host block
    out=$(art route:list --name=signup. 2>&1) || die "route:list lỗi: ${out}"
    expect "không có đường nào của trang đăng ký khách hàng" "$(grep -cF "doesn't have any routes matching" <<<"$out" || true)" "1"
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
        # #1555 + #1559: the dialog's config as consent.blade.php encodes it: l, v, p, g, no `c` (av1.baoson.net is
        # not `www.` + a domain of av1's own), and `s` = 1 exactly when av1's domain is a platform subdomain
        sx=
        [ "$(cat "$STATE/av1-domain-kind")" != subdomain ] || sx=',&quot;s&quot;:1'
        v=$(grep -oE 'data-sf-consent="[^"]*"' <<<"$h" || true)
        expect "hộp thoại có đúng một cấu hình data-sf-consent" "$(grep -c . <<<"$v" || true)" "1"
        expect "cấu hình có l, v, p = /_consent, g, không có c${sx:+, có s = 1}" "$(grep -cE '^data-sf-consent="\{&quot;l&quot;:&quot;[a-z]{2,3}(-[A-Za-z0-9]{2,8})?&quot;,&quot;v&quot;:&quot;[A-Za-z0-9._-]{1,64}&quot;,&quot;p&quot;:&quot;/_consent&quot;,&quot;g&quot;:\[[^]]*\]'"${sx}"'\}"$' <<<"$v" || true)" "1"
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
}
