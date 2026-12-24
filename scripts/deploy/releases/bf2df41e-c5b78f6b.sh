# Release file: prod bf2df41e → c5b78f6b (main on 24/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/bf2df41e-c5b78f6b.sh
# Runs after da4a5c36-bf2df41e.sh. Range (release 72; `git log bf2df41e..c5b78f6b`):
#
# !! EVERYONE SIGNED IN TO AN ADMIN AREA OR THE CONSOLE SIGNS IN ONCE MORE, at step 7. The session cookie gets the
#   __Host- prefix (config/session.php): it belongs to the one host that set it. The browser's former cookie has
#   another name and is no longer read. HoldSessionToHost (bootstrap/app.php, the `web` group, before anything asks who
#   is signed in) also ends a signed-in session shown on another host than the one it was signed in on.
#   The prefix needs SESSION_SECURE_COOKIE true, SESSION_PATH / and no SESSION_DOMAIN, and a SESSION_COOKIE set on prod
#   would win over it: step 0 checks all four before anything changes, step 8 reads the real Set-Cookie.
# Migration 2170: the view `site_activity`, the audit log as one website may read it (its own rows only, no internal
#   column, app_user SELECT only). No table, column, index, constraint or row changes. The old code does not read it.
# Permission `activity.view` («Nhật ký hoạt động» of a website): step 7's rbac:sync creates it and grants it to every
#   website's owner and admin role and to the console's super_admin. Editor, author, contributor, viewer, support and
#   billing do not get it; a custom role gets it only when someone ticks it.
# Packages (composer.lock): Laravel 13.45 → 13.49, Octane 2.26 → 2.28 (its changes are in the Swoole server and the file
#   watcher; prod runs FrankenPHP, so a reload is enough), Symfony 8.2.2, Guzzle, CommonMark and small ones. None added
#   or removed. npm: vite, sweetalert2, @uppy/locales, patch versions.
# Mails about a person's account (invitation, changed sign-in address, second step switched off, owner restored, support
#   sign-in) leave through the platform's outbox, never a website's own mail server. Three of them are now encrypted on
#   the queue; the worker reads both forms, before and after this release.
# Schedule: media:sweep-staged is new (each hour at :40: deletes staged uploads over an hour old that never became a
#   library file), and queue:prune-failed --hours=720 (10:50 VN: failed jobs older than 30 days leave the list).
#   Four nightly recounts stop after 60 minutes and go on the next night. Neither new job is run by hand here.
# Storage: a website's used storage counts the words of its pages, posts, products and leads too. The nightly
#   counters:reconcile (03:20 VN) fills in what is already there; until then the figure leaves it out.
# Cookie notice: new layout, and new default words. Visitors of a website that keeps the default words are asked once
#   more. The engine empties the edge after the reload.
# A plan's limits on product writes and pages ship switched off (config/tenancy.php, writes_by_plan).
# New env names, each with its default in config/: see ENV_DEFAULT_OK.
#
# One-offs: none. Nothing stored is removed or rewritten by the release.
# Rollback to bf2df41e is safe: the old code does not read the view, the packages go back with the lock file, and
#   rbac:sync runs again with the old list (the websites' roles keep a grant the old code does not know). Everyone signs in
#   again; a session from before step 7 is found again while its lifetime lasts (step 0 prints it). A domain check still
#   queued at that moment fails: press it again. NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:20, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs).
#
# After the release. Step 8 checks: `/`, an address behind the default language's code, one behind another language's
#   code, the session cookie, the new build, the activity log's address and data, the roles, the two new jobs' times,
#   Horizon. People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=bf2df41e780e703f5460de9275376bae87284743
TARGET=c5b78f6be12b8d88ab9e65445bbd564b68f5da5f
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), and what a guest gets from the admin
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule composer-lock npm permission)
MIGRATIONS=(2170_01_01_000000_create_site_activity_view)
declare -gA MIG_OK=(
    [2170_01_01_000000_create_site_activity_view]="one transaction: creates the read-only view site_activity over audit_logs (the rows of the transaction's website, 13 named columns), owner audit_owner, every right of PUBLIC and app_user taken back, then SELECT to app_user; its only DROP is of the same view, IF EXISTS, so that it can run again; no row written"
)
declare -gA PGB_SKIP=(
    [2170_01_01_000000_create_site_activity_view]="a new view, no table's column changes"
)
SCHEMA_REMOVED_NONE="the file's only DROP is of the view it creates itself; the snapshot holds the columns, indexes and constraints of tables, and none of them changes"
SCHEDULE_ADDED=(media:sweep-staged queue:prune-failed)
SCHEDULE_REMOVED=()
# config/cms.php, config/signup.php, config/storefront.php: each has its default
ENV_DEFAULT_OK=(CMS_SITEMAP_KEEP_FROM CMS_SITEMAP_KEEP_SECONDS SIGNUP_MAIL_ALERT_PER_HOUR STOREFRONT_CONSENT_ROWS_PER_SITE_PER_HOUR)

# class names this range adds: they prove the new build; step 8 finds the first one in public
REL_MARK=nvb-acts
BUILD_MARKERS=("resources/css/app.css $REL_MARK" "resources/css/storefront.css sf-bar__quote--hasbar" "resources/css/sf-consent.css --sf-cookie-min" "resources/js/sf-consent.js --sf-dock-h")

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE_OLD=bswebsaas-session
REL_COOKIE="__Host-$REL_COOKIE_OLD"
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_BACK='Lùi được: thêm "rollback" vào dòng tmux của bản này sẽ về bf2df41e, an toàn (cơ sở dữ liệu giữ nguyên, bản cũ không đọc phần mới; mọi người đăng nhập lại). KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
REL_VIEW_THERE_SQL="select coalesce(to_regclass('public.site_activity')::text, 'none')"
# what the migration needs, the role that owns the log: may log in, superuser, passes row security | owns audit_logs
REL_NEEDS_SQL="select coalesce((select r.rolcanlogin::int::text || r.rolsuper::int || r.rolbypassrls::int || '|' || (select count(*) from pg_class c where c.oid = to_regclass('public.audit_logs') and c.relowner = r.oid) from pg_roles r where r.rolname = 'audit_owner'), 'none')"
# owner | kind (v = view) | options | app_user may SELECT | app_user may write in any way | rights given to PUBLIC
REL_VIEW_SQL="select coalesce((select pg_get_userbyid(c.relowner) || '|' || c.relkind::text || '|' || coalesce(array_to_string(c.reloptions, ','), 'none') || '|' || has_table_privilege('app_user', c.oid, 'SELECT')::int || '|' || has_table_privilege('app_user', c.oid, 'INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')::int || '|' || (select count(*) from aclexplode(c.relacl) a where a.grantee = 0) from pg_class c where c.oid = to_regclass('public.site_activity')), 'none')"
REL_VIEW_COLUMNS_SQL="select coalesce(string_agg(a.attname, ' ' order by a.attnum), 'none') from pg_attribute a where a.attrelid = to_regclass('public.site_activity') and a.attnum > 0 and not a.attisdropped"
REL_VIEW_COLUMNS_WANT="id ulid created_at action site_id actor_id actor_label impersonator_id impersonator_label support_session_ulid ip_address user_agent meta"
# its source and its one condition, as PostgreSQL prints them
REL_VIEW_FROM_SQL="select coalesce(regexp_replace(substring(pg_get_viewdef(to_regclass('public.site_activity')) from 'FROM .*'), '[[:space:]]+', ' ', 'g'), 'none')"
REL_VIEW_FROM_WANT="FROM audit_logs WHERE (site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint);"
# activity.view: the permission | owner and admin roles of websites without it | the console's super_admin with it |
# any other built-in role with it (PermissionRegistry's templates; rbac:sync skips roles in the trash)
REL_GRANTS_SQL="with p as (select id from permissions where name = 'activity.view' and guard_name = 'web'),
    r as (select r.*, exists (select 1 from role_has_permissions x join p on p.id = x.permission_id where x.role_id = r.id) as has from roles r where r.is_system and r.deleted_at is null)
    select (select count(*) from p)
    || '|' || (select count(*) from r where r.name in ('owner', 'admin') and not r.has and exists (select 1 from sites s join site_types t on t.id = s.site_type_id where t.key = 'corporate' and (r.site_id = 0 or s.id = r.site_id)))
    || '|' || (select count(*) from r where r.name = 'super_admin' and r.site_id = 0 and r.has)
    || '|' || (select count(*) from r where r.name not in ('owner', 'admin', 'super_admin') and r.has)"
REL_SITE_SQL="select coalesce((select site_id::text from domains where hostname = '${HOST}' and verified_at is not null), 'none')"

# ----------------------------------------------------------------------------------------------------- helpers
# A value that comes from a function that can stop is always assigned first: inside another command's argument the stop
# would end the "$(…)" only, and the run would go on with an empty value.
rel_is() { # rel_is <label> <sql> <wanted>
    local got
    got=$(q "$2") || die "$1: không đọc được cơ sở dữ liệu"
    expect "$1" "$got" "$3"
}
rel_public() { # rel_public <url>: what a visitor gets, at the public address; anything but a 200 stops
    local s
    s=$(curl -s -m 15 -w '\n%{http_code}' "$1") || die "không gọi được $1"
    [ "${s##*$'\n'}" = 200 ] || die "$1 trả ${s##*$'\n'}, cần 200"
    printf '%s\n' "${s%$'\n'*}"
}
rel_config() { # rel_config <key>: one value of the running configuration (null, true, a word); empty when it is empty
    local s
    s=$(art config:show "$1" 2>&1) || die "config:show $1 lỗi: $(tail -2 <<<"$s")"
    sed -nE "s/^ *${1//./\\.} \.+ *([^ ]*) *\$/\1/p" <<<"$s"
}
rel_cookie() { # rel_cookie <url>: the session cookie a visitor gets, "<name> secure=. path=/=. domain=."; never its value
    local h s a
    h=$(curl -s -m 15 -D - -o /dev/null "$1") || die "không gọi được $1"
    s=$(tr -d '\r' <<<"$h" | sed -nE 's/^set-cookie: *([^=;]*session[^=;]*)=[^;]*/\1/Ip')
    [ "$(grep -c . <<<"$s" || true)" = 1 ] || { echo "$(grep -c . <<<"$s" || true) cookie phiên"; return 0; }
    a=";$(tr -d ' ' <<<"${s#*;}" | tr '[:upper:]' '[:lower:]');"
    printf '%s secure=%s path=/=%s domain=%s\n' "${s%%;*}" \
        "$(case "$a" in *';secure;'*) echo 1 ;; *) echo 0 ;; esac)" \
        "$(case "$a" in *';path=/;'*) echo 1 ;; *) echo 0 ;; esac)" \
        "$(case "$a" in *';domain='*) echo 1 ;; *) echo 0 ;; esac)"
}
rel_own_cookie() { # is SESSION_COOKIE set on prod: in the container's environment, in its .env file (how many lines; never a value)
    docker exec "${PREFIX}app" sh -c 'echo "env=${SESSION_COOKIE+SET} dotenv-lines=$(grep -cE "^[[:space:]]*(export[[:space:]]+)?SESSION_COOKIE[[:space:]]*=" /app/.env)"'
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

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; nothing before a step
    [ "$MODE" = plan ] || return 0
    note "!! Từ bước 7, mọi người đang đăng nhập trang quản trị phải đăng nhập lại một lần"
    note "!! $REL_BACK"
    note "!! Không chạy lúc 03:10–05:20, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n path domain secure
    # a resume from step 0 after the migration finds the view there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có site_activity»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_is "chưa có site_activity" "$REL_VIEW_THERE_SQL" "none"; fi
    rel_is "vai trò audit_owner: không đăng nhập, không superuser, không bỏ qua RLS | là chủ của audit_logs" "$REL_NEEDS_SQL" "000|1"

    # what gives the session cookie its __Host- prefix on the new code (config/session.php)
    n=$(rel_own_cookie) || die "không đọc được cấu hình cookie phiên của app"
    [ "$n" = "env= dotenv-lines=0" ] || die "prod đặt riêng SESSION_COOKIE ($n): cookie đăng nhập sẽ không đổi như bản này cần. Chưa có gì thay đổi. Anh bỏ dòng SESSION_COOKIE trong .env của prod, tạo lại container (docker compose up -d app horizon scheduler, trong ${PROD}), rồi chạy lại dòng tmux từ đầu"
    echo "OK   prod không đặt riêng SESSION_COOKIE"
    n=$(rel_config session.cookie) || die "không đọc được tên cookie phiên"
    expect "tên cookie phiên đang dùng" "$n" "$REL_COOKIE_OLD"
    secure=$(rel_config session.secure) || die "không đọc được session.secure"
    path=$(rel_config session.path) || die "không đọc được session.path"
    domain=$(rel_config session.domain) || die "không đọc được session.domain"
    [ "$secure" != 1 ] || secure=true
    expect "cookie phiên chỉ gửi qua HTTPS | đường dẫn | tên miền (đủ điều kiện nhận tiền tố __Host-)" "$secure|$path|${domain:-null}" "true|/|null"
    n=$(rel_config session.lifetime) || die "không đọc được session.lifetime"
    note "một phiên đăng nhập còn dùng được $n phút sau lần bấm cuối: lùi trong khoảng đó thì phiên cũ dùng tiếp được"

    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    n=$(grep -acF -- "$REL_GUARD_MSG" "$PROD/storage/logs/laravel.log" || true)
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): ${n:-không đọc được}"
}

release_check() { rel_is "chưa có site_activity" "$REL_VIEW_THERE_SQL" "none"; }   # step 3, after the dump, before migrate

release_schema() { # what 2170 leaves: step 4, right after it (old code serving), and again in the smoke
    rel_is "site_activity: chủ | loại | tuỳ chọn | app_user đọc | app_user ghi | quyền của PUBLIC" "$REL_VIEW_SQL" "audit_owner|v|none|1|0|0"
    rel_is "site_activity: đúng các cột được phép xem" "$REL_VIEW_COLUMNS_SQL" "$REL_VIEW_COLUMNS_WANT"
    rel_is "site_activity: chỉ lấy dòng của website đang mở" "$REL_VIEW_FROM_SQL" "$REL_VIEW_FROM_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local css s n out h u l site
    release_schema

    # ---- the session cookie: the configuration, then what a visitor's browser really gets on both sign-in pages
    n=$(rel_own_cookie) || die "không đọc được cấu hình cookie phiên của app"
    s=$(rel_config session.cookie) || die "không đọc được tên cookie phiên"
    if [ "$s" != "$REL_COOKIE" ] || [ "$n" != "env= dotenv-lines=0" ]; then
        RESUME=7   # step 7 stores the configuration again
        die "cookie phiên tên '$s', cần '$REL_COOKIE' (SESSION_COOKIE đặt riêng trên prod: $n). Website và đăng nhập vẫn chạy, chỉ thiếu lớp giữ phiên theo tên miền. Nhắn AI; nếu prod có đặt riêng SESSION_COOKIE hay đã đổi SESSION_SECURE_COOKIE, SESSION_PATH, SESSION_DOMAIN thì trả về như lúc bước 0 kiểm, tạo lại container rồi mới chạy tiếp"
    fi
    echo "OK   cấu hình đang chạy: cookie phiên tên $REL_COOKIE, prod không đặt riêng SESSION_COOKIE"
    RESUME=7   # a worker that still holds the old configuration or the old build's list is cured by step 7's reload only
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_cookie "https://$u") || die "không đọc được cookie của trang đăng nhập $u"
        expect "cookie phiên của https://$u (chỉ HTTPS, cả website, không ghi tên miền)" "$s" "$REL_COOKIE secure=1 path=/=1 domain=0"
    done

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file
    css=$(jq -er '."resources/css/app.css".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/css/app.css"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng CSS của bản build mới ($css)" "$([ "$(grep -cF -- "/build/$css" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$css") || die "không đọc được tệp CSS mới"
    expect "tệp CSS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    RESUME=

    # ---- new addresses: a guest is sent to that host's sign-in page and gets no data
    for l in "$HOST admin/activity admin/login" "$HOST admin/activity/export admin/login" "$REL_CONSOLE search login"; do
        read -r h u s <<<"$l"
        n=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{redirect_url}' "https://$h/$u") || die "không gọi được https://$h/$u"
        expect "khách mở https://$h/$u thì được đưa sang trang đăng nhập" "$n" "302 https://$h/$s"
    done

    # ---- the activity log read as the app reads it: one fresh process as app_user through PgBouncer, READ ONLY and
    # rolled back. Rows inside ${HOST}'s website (0 or 1: at most one is read) | of any other website there: 0 | with
    # no website set: 0
    site=$(q "$REL_SITE_SQL") || die "không đọc được website của ${HOST}"
    [[ "$site" =~ ^[1-9][0-9]*$ ]] || die "không đọc được website của ${HOST}: '$site'"
    out=$(art tinker --execute='use App\Modules\Audit\Models\SiteActivity as A; use App\Modules\Tenancy\Context\Tenancy as T; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $none = count(DB::select("select 1 from site_activity limit 1")); echo "ok ", app(T::class)->enter('"$site"', fn () => A::query()->select("id")->limit(1)->get()->count()." ".count(DB::select("select 1 from site_activity where site_id <> ? limit 1", ['"$site"']))), " ", $none, "\n"; } finally { DB::rollBack(); }' 2>&1 || true)
    n=$(sed '/^[[:space:]]*$/d' <<<"$out" | tail -n 1)
    [[ "$n" =~ ^ok\ [01]\ 0\ 0\ *$ ]] || die "app chưa đọc đúng nhật ký hoạt động của website (cần 'ok 0 0 0' hoặc 'ok 1 0 0'): $(tail -n 3 <<<"$out")"
    echo "OK   app đọc được nhật ký hoạt động của website ${HOST} (có dòng: ${n:3:1}), không thấy dòng của website khác, không mở website nào thì không thấy gì"
    n=$(q "$REL_GRANTS_SQL") || die "không đọc được quyền activity.view"
    # step 7 leaves rbac:sync out while its mark is there: a grant that is missing needs the sync again
    [ "$n" = "1|0|1|0" ] || { rm -f "$STATE/rbac-ok"; RESUME=7; }
    expect "quyền activity.view: đã có | vai trò chủ, quản trị viên của website còn thiếu | super_admin có | vai trò có sẵn khác lại có" "$n" "1|0|1|0"

    # ---- background work
    out=$(docker exec "${PREFIX}scheduler" php artisan schedule:list 2>&1) || die "schedule:list lỗi: $(tail -2 <<<"$out")"
    expect "lịch có media:sweep-staged vào phút 40 mỗi giờ" "$(grep -cE '^ *40 +\* +\* +\* +\* .*artisan media:sweep-staged' <<<"$out" || true)" "1"
    expect "lịch có queue:prune-failed --hours=720 lúc 03:50 UTC (10:50 giờ Việt Nam)" "$(grep -cE '^ *50 +3 +\* +\* +\* .*artisan queue:prune-failed --hours=720' <<<"$out" || true)" "1"
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    n=$(q "select count(*) from failed_jobs where failed_at >= '$(cat "$STATE/t7")'") || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc nạp lại (khác 0: nhắn AI xem trong Horizon): $n"
    # a POST inside the website's transaction: a body of the wrong shape is refused, nothing stored
    n=$(docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" -H 'Content-Type: text/plain' --data-binary '{}' "http://localhost:80/_consent") || die "không gọi được /_consent"
    expect "POST /_consent với thân rỗng (không ghi gì)" "$n" "422"

    # ---- the app log since the reload
    s=$(rel_config tenancy.assert) || die "không đọc được tenancy.assert"
    case "$s" in
        strict|sample) note "bộ kiểm giữ dữ liệu giữa các website tách riêng đang bật (tenancy.assert = $s)" ;;
        *) printf 'LƯU Ý bộ kiểm giữ dữ liệu giữa các website tách riêng có thể đang TẮT (tenancy.assert = %s): dòng kiểm nhật ký dưới đây không chứng minh gì. Nhắn AI.\n' "${s:-không đọc được}" ;;
    esac
    out=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    n=$(grep -acF -- "$REL_GUARD_MSG" <<<"$out" || true)
    if [ "$n" != 0 ]; then
        echo "     giờ của các dòng đó (UTC, tối đa 5 dòng cuối):"
        LC_ALL=C sed -nE "s/^\[([0-9-]{10} [0-9:]{8})\].*${REL_GUARD_MSG}.*/     \1/p" <<<"$out" | tail -n 5
        RESUME=7   # a line already logged stays counted at 8: step 7 reads the log from its own moment
        die "nhật ký app có $n dòng «$REL_GUARD_MSG» từ lúc nạp lại (một lỗi có thể ghi nhiều dòng): có trang hoặc việc chạy nền đang lỗi. Nhắn AI ngay. $REL_BACK"
    fi
    echo "OK   nhật ký app không có dòng «$REL_GUARD_MSG» từ lúc nạp lại"

    # ---- what only a person can check
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. đăng nhập bằng passkey, và thêm một passkey mới"
    echo "       2. mở «Nhật ký hoạt động»: có dòng vừa đăng nhập, địa chỉ IP đúng là của mình"
    echo "       3. tải một ảnh từ máy lên, và lấy một ảnh từ đường dẫn"
    echo "       4. gửi biểu mẫu liên hệ có kèm tệp"
    echo "       5. một thư gửi tới người có tên tiếng Việt: tên hiện đúng dấu"
    echo "       6. thanh hỏi cookie trên điện thoại và máy tính"
    echo "       7. mời thử một thành viên vào một website: thư mời tới nơi, địa chỉ gửi là của nền tảng (tên hiện ra vẫn là tên website)"
    echo "     AI xem sau phút 45 của giờ tới (cần dòng DONE, không có FAIL):"
    echo "       docker logs --since 1h ${PREFIX}scheduler 2>&1 | grep -aF media:sweep-staged"
    n=$(grep -acF -- "$REL_GUARD_MSG" "$PROD/storage/logs/laravel.log" || true)
    # the whole file, not since the reload: lines of an earlier attempt that "7" cleared stay in it
    echo "     Trong vài giờ tới, AI đếm lại dòng lỗi này (lúc này là ${n:-không đọc được}; nhiều hơn là có lỗi mới):"
    echo "       grep -acF '$REL_GUARD_MSG' $PROD/storage/logs/laravel.log"
    note "Dung lượng đã dùng của website chưa tính nội dung cũ cho tới lần đếm lại lúc 03:20 đêm nay."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put bf2df41e back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    # the engine's sync with the old list took activity.view from super_admin (left out when step 8 stopped on that
    # grant: the mark is gone by then, and the old code reads no such permission): the next step 7 must sync again
    rm -f "$STATE/rbac-ok"
    note "Mọi người đăng nhập lại (phiên có từ trước bước 7 và chưa hết hạn thì dùng tiếp được). Màn hình «Nhật ký hoạt động» của website không còn; dữ liệu của nó vẫn giữ."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
