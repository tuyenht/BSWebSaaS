# Release file: prod b433a916 → 3c023506 (main on 13/12, the merge of #1563). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/b433a916-3c023506.sh
# Runs after 879bc461-b433a916.sh (step 0 stops unless prod is at b433a916).
# Range (release 60):
#   fix(storefront): the plain consent cookie is never read on a platform subdomain or beside a second copy (#1559):
#     the banner's config gains `s` = 1 on a platform subdomain (consent.blade.php:15, ConsentBanner.php:99, :143),
#     so sf-consent.js keeps to `__Host-bs_consent` there even over HTTP. No data step.
#   feat(admin): platform search backend for the console top-bar search (#1561): GET /search/quick on the console
#     host (platform.search.quick, QuickSearchController@platform, routes/web.php:228) inside the operator group
#     (auth, auth.session, platform: routes/web.php:196-197), limiter admin-search. No schema, no env key. No screen
#     calls it yet.
#   feat(billing): a free trial left idle is paused; its owner signing in opens it again (#1556): migrations 2134
#     (release notes in the PR body); the admin plane takes `site.active:paused`, ResumePausedSite and
#     RecordAdminVisit (routes/web.php:294, :365); new daily job billing:pause-idle-trials (routes/console.php:109),
#     off unless TRIAL_IDLE_PAUSE_ENABLED (config/trial.php:23, PauseIdleTrials.php:35-38).
#   feat(signup): sign-up pages, steps 1-2, switched off (#1557): every route stays inside
#     `if (SignupHost::host() !== null)` (routes/web.php:276-288); SIGNUP_HOST is blank on prod, so none is
#     registered. New Vite inputs resources/css/signup.css and resources/js/signup.js.
#   fix(admin): sign-in codes and one-time token links are queued encrypted (#1563): EmailOtpNotification,
#     EmailChangeCodeNotification, ResetPasswordLinkNotification and MemberInvitationNotification implement
#     ShouldBeEncrypted, so their queued job's command is encrypted with the app key (laravel/framework 13.45.0,
#     unchanged in this range: Queue.php:200-202, :299-305; SendQueuedNotifications.php:122). A worker unserializes a
#     command that starts with `O:` as it is and decrypts any other (CallQueuedHandler.php:113-124), so jobs already
#     queued in plain text still run, and old code after a rollback still runs encrypted ones. No data step, no env key.
#   chore(deploy): the release 59 file (#1558).
# Migrations (both inside a transaction; each has raw SQL, so each has its MIG_OK line):
#   - 2134_000000 adds sites.last_admin_seen_at (timestamptz, nullable, no default), swaps sites_status_check for one
#     that also allows `paused` (DROP, then ADD … NOT VALID), and sets last_admin_seen_at = now() on every row of
#     sites (soft-deleted ones too; step 0 prints how many). lock_timeout 3 s (SET LOCAL). The first ALTER takes
#     ACCESS EXCLUSIVE on sites and holds it until commit, the UPDATE included: reads and writes of sites wait for
#     the whole transaction. One lock wait of up to 3 s; while the ALTER waits, new readers of sites queue behind it.
#     No trigger fires on the UPDATE (sites_code_guard is BEFORE UPDATE OF code only).
#   - 2134_000100 validates sites_status_check: SHARE UPDATE EXCLUSIVE on sites (reads and writes go on), lock_timeout
#     3 s: one lock wait of up to 3 s.
#   On a lock timeout the transaction rolls back whole and the engine tries 3 times in all, 20 s apart.
# PgBouncer: restarts after 2134_000000 (new column); 2134_000100 (VALIDATE) changes no column: PGB_SKIP.
# Schema snapshot: sites_status_check keeps its name and type, and is validated both before (created validated in
#   0002, never changed since; step 0 checks it) and after 2134_000100, so its snapshot line
#   `con|sites|sites_status_check|c|validated` is the same before and after step 4; the new column only adds a
#   line (SCHEMA_REMOVED_NONE).
# Env: six new keys, all left to their defaults (ENV_DEFAULT_OK): TRIAL_IDLE_PAUSE_ENABLED false;
#   SIGNUP_MAILS_PER_IP_PER_HOUR 20, SIGNUP_POSTS_PER_IP_PER_MINUTE 20, SIGNUP_TERMS_VERSION 1, SIGNUP_SIGN_IN_URL
#   and SIGNUP_PASSWORD_RESET_URL blank (config/signup.php:40-48).
# Schedule: billing:pause-idle-trials, 02:40 UTC. With the switch off it pauses nothing. Even switched on, the new
#   code reaches the disk only after step 4's backfill, and every website then counts its 60 idle days
#   (config/trial.php:21) from that moment.
# Step 0 also: release 59's billing checks, the AI writing guide check and the platform outbox gate, unchanged; the
#   sites column absent and sites_status_check validated without `paused` (the old shape); the number of sites rows
#   2134_000000 writes, and the highest sites id (step 4 and the smoke check that no row up to it is left NULL);
#   av1's domain kind (a platform subdomain gets `s` in the banner's config); the number of jobs of #1563's four mails
#   waiting in Valkey (read-only: INFO, SCAN, TYPE, LRANGE, ZRANGE; printed, not gated).
# Smoke also: the 2134 schema facts; no website paused; TRIAL_IDLE_PAUSE_ENABLED resolves to false;
#   `billing:pause-idle-trials --dry-run` (SELECTs only: PauseIdleTrials.php:29-33, PauseIdleTrialSites.php:81-123)
#   would pause 0; no sign-up route and sign-up off; admin.search.quick and platform.search.quick are GET|HEAD routes
#   behind Authenticate, and a guest's GET (Accept: JSON, no session) gets a 302 to the sign-in page of its host,
#   never JSON (bootstrap/app.php redirectGuestsTo; shouldRenderJsonWhen covers api/* only); a guest still gets 404
#   on an unpublished av1 address (when av1 has one); POST /_consent answers 422 to an empty body (nothing stored);
#   when av1 asks for consent, the bar, its buttons and the config (l, v, p, g; `s` = 1 exactly when av1's domain is
#   a platform subdomain; no `c`), else no banner; robots.txt of av1 as at step 0 unless its plan hides it.
#   The builds of signup.js and signup.css carry their new strings (BUILD_MARKERS, step 8).
# Rollback: code only. The old code never names last_admin_seen_at or the console's /search/quick; the column and the
#   wider CHECK stay. No website is paused (the smoke checks it), and the old EnsureSiteActive refuses any status but
#   `active` (b433a916 EnsureSiteActive.php:28).
# shellcheck shell=bash disable=SC2034
OLD=b433a916e354ac39d1b75669bf3ae693b4a4b1b4
TARGET=3c023506e0bc1f27678dd74888eaaab2f43499a5
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule)

MIGRATIONS=(
    2134_01_01_000000_add_last_admin_seen_at_and_paused_to_sites
    2134_01_01_000100_validate_sites_status_check
)
declare -gA MIG_OK=(
    [2134_01_01_000000_add_last_admin_seen_at_and_paused_to_sites]="nullable timestamptz column on sites, sites_status_check swapped NOT VALID to allow paused, every sites row backfilled with now() under the same ACCESS EXCLUSIVE lock; one transaction, lock_timeout 3 s; reviewed in #1556 (Opus, Fable)"
    [2134_01_01_000100_validate_sites_status_check]="VALIDATE CONSTRAINT of the check the file before swaps; SHARE UPDATE EXCLUSIVE on sites, lock_timeout 3 s; reviewed in #1556"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=(
    [2134_01_01_000100_validate_sites_status_check]="VALIDATE only, no column changes"
)
SCHEDULE_ADDED=(billing:pause-idle-trials)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(
    TRIAL_IDLE_PAUSE_ENABLED
    SIGNUP_MAILS_PER_IP_PER_HOUR SIGNUP_POSTS_PER_IP_PER_MINUTE SIGNUP_TERMS_VERSION SIGNUP_SIGN_IN_URL SIGNUP_PASSWORD_RESET_URL
)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2134_000000 drops sites_status_check and adds it back NOT VALID under the same name, and 2134_000100 validates it: the snapshot line con|sites|sites_status_check|c|validated is the same before and after step 4 (step 0 checks the old one is validated); the new column only adds a line"
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/js/signup.js [data-su-digit]" "resources/css/signup.css .su-btn--dis")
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

# #1556, migrations 2134: the column (type|null) and the CHECK (t/f validated, p when it allows paused)
SEEN_COL_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || '|' || case when a.attnotnull then 'notnull' else 'null' end from pg_attribute a where a.attrelid = 'public.sites'::regclass and a.attname = 'last_admin_seen_at' and not a.attisdropped), 'none')"
STATUS_CHECK_SQL="select coalesce((select case when k.convalidated then 't' else 'f' end || case when pg_get_constraintdef(k.oid) like '%''paused''%' then 'p' else '-' end from pg_constraint k where k.conname = 'sites_status_check' and k.conrelid = 'public.sites'::regclass), 'none')"
SITES_ROWS_SQL="select count(*) || ' (' || count(*) filter (where deleted_at is null) || ' ngoài thùng rác)' from sites"
SITES_MAX_ID_SQL="select coalesce(max(id), 0) from sites"
SITES_MAX_ID_SUB="(${SITES_MAX_ID_SQL})"
# rows up to the highest id: the checks put step 0's highest id in place of the subquery, so a website made after
# step 0 (NULL until a member opens its admin) is not counted
SEEN_NULL_SQL="select count(*) from sites where last_admin_seen_at is null and id <= ${SITES_MAX_ID_SUB}"
PAUSED_SQL="select count(*) from sites where status = 'paused'"

# #1548: a value is falsy as FeatureRegistry::read reads a boolean ((bool) of the decoded jsonb); a website's
# own override first, else its plan (the website's, else its customer's), else the registry default (true)
FALSY_JSONB="('false', '0', '\"\"', '\"0\"', 'null', '[]', '{}')"
INDEXABLE_OF_SITE="coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'seo.indexable'), (select pf.value from plan_features pf where pf.plan_id = coalesce(s.plan_id, t.plan_id) and pf.feature_key = 'seo.indexable'))"
AV1_NOINDEX_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id join domains d on d.site_id = s.id where d.hostname = 'av1.baoson.net' and s.deleted_at is null and ${INDEXABLE_OF_SITE} in ${FALSY_JSONB}"

# #1553: the tools that make av1 print the banner, as ConsentBanner decides (ConsentNotices::tools(): enabled,
# a public id the tool's pattern accepts, a consent group; TrackingProviders), and the tracking setting stored
# as an object or list whose consent_mode is not off
AV1_CONSENT_SQL="select count(*) from site_integrations i join domains d on d.site_id = i.site_id where d.hostname = 'av1.baoson.net' and i.enabled and i.public_id is not null and char_length(i.public_id) between 1 and 2048 and case i.provider when 'ga4' then i.public_id ~* '^G-[A-Z0-9]{6,}$' when 'clarity' then i.public_id ~* '^[a-z0-9]{6,}$' when 'meta' then i.public_id ~ '^[0-9]{10,20}$' when 'gads' then i.public_id ~* '^AW-[0-9]{6,}$' when 'tiktok' then i.public_id ~ '^C[A-Z0-9]{10,}$' when 'zalo' then i.public_id ~ '^[0-9]{8,}$' when 'messenger' then i.public_id ~ '^[0-9]{8,}$' when 'gtm' then i.public_id ~* '^GTM-[A-Z0-9]{5,}$' when 'pinterest' then i.public_id ~ '^[0-9]{6,}$' when 'linkedin' then i.public_id ~ '^[0-9]{4,}$' when 'x_ads' then i.public_id ~* '^[a-z0-9]{5,}$' when 'snapchat' then i.public_id ~* '^[a-z0-9-]{8,}$' when 'reddit' then i.public_id ~* '^[at]2_[a-z0-9]+$' else false end and exists (select 1 from site_settings ss where ss.site_id = i.site_id and ss.group_name = 'tracking' and ss.key = 'config' and jsonb_typeof(ss.value) in ('object', 'array') and coalesce(ss.value->>'consent_mode', '') <> 'off')"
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
# #1563: the four mails now queued encrypted, as each queued job's JSON names them ("displayName", one job per line)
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
rel_seen_checks() { # #1556 schema facts after the migrations (step 4 and the smoke)
    local max sql
    max=$(cat "$STATE/sites-max-id")
    [[ "$max" =~ ^[0-9]+$ ]] || die "id website lớn nhất của bước 0 không phải số: '$max'"
    sql=${SEEN_NULL_SQL/"$SITES_MAX_ID_SUB"/$max}
    [ "$sql" != "$SEEN_NULL_SQL" ] || die "không thay được id lớn nhất vào câu đếm giờ vào quản trị"
    expect "sites.last_admin_seen_at có, timestamptz, được để trống" "$(q "$SEEN_COL_SQL")" "timestamp with time zone|null"
    expect "ràng buộc trạng thái website nhận paused và đã VALIDATE" "$(q "$STATUS_CHECK_SQL")" "tp"
    expect "website có từ bước 0 (id ≤ ${max}) đều có giờ vào quản trị (2134 điền)" "$(q "$sql")" "0"
}

release_before() { # read-only, step 0, old code serving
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
    # #1556: the old shape 2134 starts from (SCHEMA_REMOVED_NONE rests on the CHECK being validated now)
    expect "sites chưa có cột last_admin_seen_at" "$(q "$SEEN_COL_SQL")" "none"
    expect "ràng buộc trạng thái website đã VALIDATE, chưa nhận paused" "$(q "$STATUS_CHECK_SQL")" "t-"
    note "số dòng sites 2134_000000 ghi giờ vào quản trị (giữ khoá ACCESS EXCLUSIVE trên sites suốt lúc ghi): $(q "$SITES_ROWS_SQL")"
    n=$(q "$SITES_MAX_ID_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đọc id lớn nhất của sites không ra số: '$n'"
    printf '%s\n' "$n" > "$STATE/sites-max-id"
    note "id website lớn nhất lúc này (bước 4 và bước 8 kiểm mọi dòng tới id này đã có giờ): $n"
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
    # #1563: plain-text jobs of these mails already waiting still run after the deploy (CallQueuedHandler reads `O:` as is)
    note "việc gửi thư mã đăng nhập, mã đổi email, liên kết đặt lại mật khẩu, lời mời thành viên đang chờ trong hàng đợi (chữ thường, vẫn chạy sau khi lên): $(rel_queued_mails)"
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
    need_state sites-max-id 0
    rel_seen_checks
    expect "không website nào tạm dừng" "$(q "$PAUSED_SQL")" "0"
}

release_smoke() {
    local n out h p v sx
    need_state by-status-before 0
    need_state einvoices-before 0
    for p in sites-max-id av1-noindex av1-robots av1-home-noindex av1-consent-tools av1-domain-kind av1-unpublished; do need_state "$p" 0; done
    n=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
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
    # #1556 (again here: step 4's checks do not run on a resume past it)
    rel_seen_checks
    expect "không website nào tạm dừng" "$(q "$PAUSED_SQL")" "0"
    out=$(art config:show trial.idle_pause_enabled 2>&1) || die "config:show lỗi: ${out}"
    expect "tạm dừng website dùng thử bỏ không đang tắt (TRIAL_IDLE_PAUSE_ENABLED)" "$(grep -cE 'trial\.idle_pause_enabled[ .]+false' <<<"$out" || true)" "1"
    # --dry-run only reads (count(): SELECTs); every website counts its idle days from step 4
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
