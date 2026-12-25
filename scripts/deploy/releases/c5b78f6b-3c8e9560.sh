# Release file: prod c5b78f6b → 3c8e9560 (main on 24/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/c5b78f6b-3c8e9560.sh
# Runs after bf2df41e-c5b78f6b.sh. Range (release 73; `git log c5b78f6b..3c8e9560`):
#
# Migrations, six, all before the new code and all only adding; the old code runs with them there and reads none of it:
#   2153 four tables for outside applications (Laravel Passport's), 2154 `mcp_grants` (which application may work in
#     which website, row security forced). Both take a short lock on `users` (2154 on `sites` too: writes wait, reads go
#     on) and give up after 5 s of waiting. Nothing uses the tables yet.
#   2162, 2163 two partial indexes on `entries`, outside a transaction, CONCURRENTLY (they wait for open transactions).
#     One cut off half-way is not recorded and leaves its index INVALID: "4" runs that file again, which drops the
#     INVALID index and builds it anew. Step 4 stops on an INVALID index, and on one that is not the index meant.
#   2164 the function `sites_with_due_content`: the ids of the websites with something due, for the three every-minute
#     jobs. The new code needs it: it is there since step 4.
#   2180 `subscriptions` gets two empty columns, one CHECK, and app_user's right to change the two. Every row there
#     meets the CHECK, whatever its state: both columns start empty.
#   PgBouncer restarts (about 3 s each) after 2153, 2154 and 2180, whose columns are new, and once more in step 7.
# Packages (composer.lock): laravel/mcp and laravel/passport with those they need; nothing upgraded or removed. Passport
#   is left out of package discovery (composer.json): no address, key file, command or job of it. Only laravel/mcp
#   touches its class, at start, to name one scope.
#   laravel/mcp is loaded: it opens no address without routes/ai.php (there is none) and adds console commands (mcp:start,
#   mcp:inspector, make:mcp-…) and two middleware that change only the answers of its own and Passport's addresses.
# Schedule: the same jobs at the same times (routes/console.php changed in a comment). Three of them visit only the
#   websites with something due. npm: development packages only.
# Unpaid plans: one past due is told the day it ends (config/billing.php, past_due_days = 14 after its period, later when it
#   is told late), is reminded, and ends only after that day has passed unpaid; two new
#   mails. Step 3 stops when a website's plan is past due or its period ends within the hour: in the first seconds of
#   step 5 the new code still reads the old configuration, and a day promised then would come too early.
# A plan's content sections decide what may be written only while config/tenancy.php, writes_by_plan, is on. It stays
#   off, and `billing:keep-existing-features` is NOT run here: it belongs to the release that turns the switch on.
# Sign-in accounts: linking Google or Facebook asks the password first, and the member is told in the bell and by mail. A
#   Google or Facebook sign-in, link or mailbox connection begun on a website before step 7 and finished after it is
#   refused once: begin it again.
# Two billing mails wait encrypted on the queue; the worker reads both forms, before and after this release.
# Also: a paused trial website's own page (the pause itself keeps its switch, TRIAL_IDLE_PAUSE_ENABLED), the set-up step
#   for the sitemap, and the certificate request through the platform's one client for outside addresses
#   (CUSTOM_DOMAIN_TLS_ENDPOINT, when set, works as before). No new env name.
#
# One-offs: none. Nothing stored is removed or rewritten by the release.
# Rollback to c5b78f6b (code only; the tables, indexes, function and columns stay) is safe while no plan holds a promised
#   day: `subscriptions.ends_unpaid_at` empty on every row. The old code does not know the two columns, so on a plan that
#   holds a day it can neither renew nor end it (the CHECK refuses, the plan stays past due, nothing is lost). The
#   rollback counts those plans and says so. The way out is forward again, or 2180's down(), which drops the columns and
#   the promised days with them: the owner's decision, never a step of this file.
#   A mail of a new kind still queued at that moment fails on the old code, and a bell notice about a linked account
#   shows its text's key there, until the release goes up again. NEVER further back than da4a5c36: older code
#   loses the sliders' buttons.
# Do not run 03:10–05:20, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs).
#
# After the release. Step 8 checks: the tables' owner and rights, both indexes, the function and its use by the app, the
#   two columns, that no address or command of Passport came along, the switches, the session cookie, the new build, the
#   new return address, Horizon, the app log. People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=c5b78f6be12b8d88ab9e65445bbd564b68f5da5f
TARGET=3c8e956024899ec9a50e1c0a9acd6dfa165729db
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the addresses the two new packages would open
# if they were switched on
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state /oauth/authorize /oauth/token /.well-known/oauth-authorization-server /.well-known/oauth-protected-resource)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule composer-lock npm)
MIGRATIONS=(
    2153_01_01_000000_create_oauth_tables
    2154_01_01_000000_create_mcp_grants_table
    2162_01_01_000000_index_scheduled_entries_by_time
    2163_01_01_000000_index_entries_waiting_for_review
    2164_01_01_000000_create_sites_with_due_content_function
    2180_01_01_000000_add_unpaid_end_to_subscriptions
)
declare -gA MIG_OK=(
    [2153_01_01_000000_create_oauth_tables]="one transaction, lock_timeout 5 s: creates four empty tables with their keys and indexes; every right of PUBLIC and app_user on them taken back, then the ones app_user needs given; no row written, no other table changed"
    [2154_01_01_000000_create_mcp_grants_table]="one transaction, lock_timeout 5 s: creates one empty table with its keys, index, forced row security and two policies; its only DROPs are of its own two policies, IF EXISTS, so that it can run again; rights as in 2153; no row written"
    [2162_01_01_000000_index_scheduled_entries_by_time]="creates one partial index on entries; its only DROP is of that same index when an interrupted build left it INVALID; no row written"
    [2163_01_01_000000_index_entries_waiting_for_review]="creates one partial index on entries; its only DROP is of that same index when an interrupted build left it INVALID; no row written"
    [2164_01_01_000000_create_sites_with_due_content_function]="one transaction: creates one read-only function (STABLE, runs as its owner, returns website ids only), taken from PUBLIC and given to app_user; it refuses to be created by a role that row security holds; no table changes"
    [2180_01_01_000000_add_unpaid_end_to_subscriptions]="one transaction, lock_timeout 5 s: two nullable columns without a default and one CHECK that empty columns always meet, in one ALTER; app_user may update the two; no row written"
)
declare -gA MIG_NOTX_OK=(
    [2162_01_01_000000_index_scheduled_entries_by_time]="chỉ tạo một chỉ mục CONCURRENTLY, không đổi cột nào; bị ngắt thì chạy lại được: tự xoá chỉ mục dở (INVALID) rồi tạo lại"
    [2163_01_01_000000_index_entries_waiting_for_review]="chỉ tạo một chỉ mục CONCURRENTLY, không đổi cột nào; bị ngắt thì chạy lại được: tự xoá chỉ mục dở (INVALID) rồi tạo lại"
)
declare -gA PGB_SKIP=(
    [2162_01_01_000000_index_scheduled_entries_by_time]="an index, no column changes"
    [2163_01_01_000000_index_entries_waiting_for_review]="an index, no column changes"
    [2164_01_01_000000_create_sites_with_due_content_function]="a new function, no table's column changes"
)
SCHEMA_REMOVED_NONE="2154 drops only its own two policies; 2162 and 2163 drop only the index they create, and only when an interrupted build left it INVALID: before the first run none of them is there (step 3 checks), so no line of the snapshot goes or changes"
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()

# a name this range adds: it proves the new build; step 8 finds it in public
REL_MARK=bsShowSwitch
BUILD_MARKERS=("resources/js/app.js $REL_MARK")

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_CERT_MSG='No certificate answered for'
REL_BACK='Lùi được: thêm "rollback" vào dòng tmux của bản này sẽ về c5b78f6b, an toàn khi chưa có gói website nào được báo ngày kết thúc vì chưa thanh toán (lệnh lùi tự đếm và nói rõ); cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what the six migrations create, when it is there already
REL_THERE_SQL="select coalesce(string_agg(x.name, ' ' order by x.name), 'none') from (
    select n as name from unnest(array['oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'mcp_grants', 'entries_scheduled_due_idx', 'entries_review_idx']) n where to_regclass('public.' || n) is not null
    union all select 'sites_with_due_content' where to_regprocedure('public.sites_with_due_content(text, timestamptz)') is not null
    union all select 'subscriptions.' || a.attname from pg_attribute a where a.attrelid = 'public.subscriptions'::regclass and a.attname in ('ends_unpaid_at', 'ending_reminded_at') and not a.attisdropped) x"
# per table: row security on, forced | owned by a role that row security does not hold (the migrating one), not app_user |
# what app_user may do on the whole table | the columns it may update | rights of PUBLIC, on the table or a column
REL_TABLES_SQL="select coalesce(string_agg(c.relname || '=' || c.relrowsecurity::int || c.relforcerowsecurity::int
    || '|' || (select (r.rolsuper or r.rolbypassrls)::int from pg_roles r where r.oid = c.relowner)
    || '|' || coalesce((select string_agg(a.privilege_type, ',' order by a.privilege_type) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = to_regrole('app_user')), 'none')
    || '|' || coalesce((select string_agg(t.attname || case when a.privilege_type = 'UPDATE' then '' else ':' || a.privilege_type end, ',' order by t.attnum) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = to_regrole('app_user')), 'none')
    || '|' || ((select count(*) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = 0) + (select count(*) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = 0)), ' ' order by c.relname), 'none')
    from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind = 'r' and c.relname in ('oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'mcp_grants')"
REL_TABLES_WANT="mcp_grants=11|1|INSERT,SELECT|scopes,last_used_at,revoked_at,revoked_by_id|0 oauth_access_tokens=00|1|DELETE,INSERT,SELECT|revoked,updated_at|0 oauth_auth_codes=00|1|DELETE,INSERT,SELECT|revoked|0 oauth_clients=00|1|INSERT,SELECT|revoked,updated_at|0 oauth_refresh_tokens=00|1|DELETE,INSERT,SELECT|revoked|0"
# the policies of mcp_grants: name, permissive, command (* = all, w = update): condition / condition of the new row,
# without the brackets and casts PostgreSQL adds
REL_POLICIES_SQL="select coalesce(string_agg(p.polname || ' ' || p.polpermissive::int || p.polcmd::text || ': ' || regexp_replace(pg_get_expr(p.polqual, p.polrelid) || ' / ' || pg_get_expr(p.polwithcheck, p.polrelid), '::[a-z]+|[()]', '', 'g'), ' ; ' order by p.polname), 'none') from pg_policy p where p.polrelid = to_regclass('public.mcp_grants')"
REL_POLICIES_WANT="mcp_grants_site_isolation 1*: site_id = NULLIFcurrent_setting'app.current_site_id', true, '' / site_id = NULLIFcurrent_setting'app.current_site_id', true, '' ; mcp_grants_stop_is_final 0w: revoked_at IS NULL / true"
# the two indexes: valid, ready, live | columns | condition, without brackets and casts
REL_INDEXES_SQL="select coalesce(string_agg(i.relname || '=' || x.indisvalid::int || x.indisready::int || x.indislive::int || '|' || (select string_agg(pg_get_indexdef(x.indexrelid, k, true), ',' order by k) from generate_series(1, x.indnkeyatts) k) || '|' || coalesce(regexp_replace(pg_get_expr(x.indpred, x.indrelid), '::[a-z]+( [a-z]+)*|[()]', '', 'g'), 'none'), ' ; ' order by i.relname), 'none') from pg_index x join pg_class i on i.oid = x.indexrelid where x.indrelid = 'public.entries'::regclass and i.relname in ('entries_scheduled_due_idx', 'entries_review_idx')"
REL_INDEXES_WANT="entries_review_idx=111|site_id,workflow_state|workflow_state IS NOT NULL AND scheduled_by IS NULL AND deleted_at IS NULL ; entries_scheduled_due_idx=111|site_id,published_at|status = 'scheduled' AND deleted_at IS NULL"
# the function: its owner reads every website | runs as its owner, STABLE, STRICT | settings | app_user may call it |
# rights of PUBLIC (a function without a rights list is open to everyone: acldefault says so)
REL_FUNCTION_SQL="select coalesce((select (r.rolsuper or r.rolbypassrls)::int || '|' || p.prosecdef::int || p.provolatile::text || p.proisstrict::int || '|' || coalesce(array_to_string(p.proconfig, ';'), 'none') || '|' || has_function_privilege('app_user', p.oid, 'EXECUTE')::int || '|' || (select count(*) from aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a where a.grantee = 0) from pg_proc p join pg_roles r on r.oid = p.proowner where p.oid = to_regprocedure('public.sites_with_due_content(text, timestamptz)')), 'none')"
REL_FUNCTION_WANT="1|1s1|search_path=pg_catalog, pg_temp;row_security=off|1|0"
# the two columns: name, type, may be empty, no default, app_user may update it | the CHECK, validated
REL_COLUMNS_SQL="select coalesce((select string_agg(a.attname || ' ' || format_type(a.atttypid, a.atttypmod) || ' ' || (not a.attnotnull)::int || (not a.atthasdef)::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'UPDATE')::int, ', ' order by a.attnum) from pg_attribute a where a.attrelid = 'public.subscriptions'::regclass and a.attname in ('ends_unpaid_at', 'ending_reminded_at') and not a.attisdropped), 'none') || '|' || coalesce((select k.convalidated::int || ' ' || regexp_replace(pg_get_constraintdef(k.oid), '::[a-z]+( [a-z]+)*|[()]', '', 'g') from pg_constraint k where k.conrelid = 'public.subscriptions'::regclass and k.conname = 'subscriptions_unpaid_end_check'), 'none')"
REL_COLUMNS_WANT="ends_unpaid_at timestamp with time zone 111, ending_reminded_at timestamp with time zone 111|1 CHECK ends_unpaid_at IS NULL AND ending_reminded_at IS NULL OR status = 'past_due' AND ends_unpaid_at IS NOT NULL"
REL_PLANS_SQL="select count(*) || ' (quá hạn chưa thanh toán: ' || count(*) filter (where s.status = 'past_due') || ')' from public.subscriptions s"
# plans the every-15-minutes billing job would tell about their end while the release runs
REL_FALLING_SQL="select count(*) from public.subscriptions s where s.kind = 'plan' and (s.status = 'past_due' or (s.status = 'active' and s.current_period_end <= now() + interval '1 hour'))"
# plans that hold a promised day; reads 0, not an error, where 2180 has not run
REL_PROMISED_SQL="select count(*) from public.subscriptions s where to_jsonb(s) ->> 'ends_unpaid_at' is not null"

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
rel_cookies() { # the session cookie of both sign-in pages: the same before and after this release
    local u s
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_cookie "https://$u") || die "không đọc được cookie của trang đăng nhập $u"
        expect "cookie phiên của https://$u (chỉ HTTPS, cả website, không ghi tên miền)" "$s" "$REL_COOKIE"
    done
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
rel_logged() { # rel_logged <text>: how many lines of the whole app log hold it
    local n
    n=$(grep -acF -- "$1" "$PROD/storage/logs/laravel.log" || true)
    echo "${n:-không đọc được}"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; nothing before a step
    [ "$MODE" = plan ] || return 0
    note "!! $REL_BACK"
    note "!! Không chạy lúc 03:10–05:20, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
}

rel_nothing_there() { # IF NOT EXISTS would keep a table or an index of the same name, whatever its shape
    rel_is "chưa có bảng, chỉ mục, hàm hay cột nào mà bản này tạo" "$REL_THERE_SQL" "none"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n
    # a resume from step 0 after a migration finds its work there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; fi
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_check() { # step 3, after the dump, before migrate
    local n
    rel_nothing_there
    n=$(q "$REL_PLANS_SQL") || die "không đếm được gói website đã bán"
    note "gói đã bán: $n. Số nào migration cũng chạy được."
    n=$(q "$REL_FALLING_SQL") || die "không đếm được gói website quá hạn hay sắp hết kỳ"
    [ "$n" = 0 ] || die "có $n gói website đang quá hạn, hoặc hết kỳ trong một giờ tới: lên lúc này thì khách có thể nhận ngày kết thúc quá sớm. Production còn nguyên. Nhắn AI."
    echo "OK   không gói website nào quá hạn hay hết kỳ trong một giờ tới"
}

release_schema() { # what the six migrations leave: step 4, right after them (old code serving), and again in the smoke
    local got
    rel_is "bảng mới: RLS bật+buộc | chủ là vai trò quản trị | quyền của app_user | cột app_user được sửa | quyền của PUBLIC" "$REL_TABLES_SQL" "$REL_TABLES_WANT"
    rel_is "mcp_grants: chỉ thấy dòng của website đang mở, kết nối đã dừng thì không sửa được nữa" "$REL_POLICIES_SQL" "$REL_POLICIES_WANT"
    got=$(q "$REL_INDEXES_SQL") || die "không đọc được hai chỉ mục mới của entries"
    # an index of the right shape that is not valid: rebuilding it in place is what brings this line to pass
    if [ "$got" != "$REL_INDEXES_WANT" ] && [ "$(sed -E 's/=[01]{3}\|/=111|/g' <<<"$got")" = "$REL_INDEXES_WANT" ]; then
        die "chỉ mục mới của entries chưa hợp lệ (dòng có số khác 111): $got. Website vẫn chạy, chỉ chậm hơn. Nhắn AI: anh duyệt lệnh REINDEX INDEX CONCURRENTLY public.<tên chỉ mục đó>, xong thì chạy tiếp"
    fi
    expect "hai chỉ mục mới của entries: hợp lệ | cột | điều kiện" "$got" "$REL_INDEXES_WANT"
    rel_is "hàm sites_with_due_content: chủ đọc được mọi website | chạy bằng quyền của chủ, chỉ đọc | cài đặt | app_user gọi được | quyền của PUBLIC" "$REL_FUNCTION_SQL" "$REL_FUNCTION_WANT"
    rel_is "hai cột mới của subscriptions (để trống được, không mặc định, app_user sửa được) | điều kiện" "$REL_COLUMNS_SQL" "$REL_COLUMNS_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u
    release_schema

    # ---- the three every-minute jobs' question, asked as the app asks it: one fresh process as app_user through
    # PgBouncer, READ ONLY and rolled back. Any count is right; an error is not
    out=$(art tinker --execute='use App\Modules\Tenancy\Context\DueSites as D; use Illuminate\Support\Facades\DB; DB::beginTransaction(); try { DB::statement("set transaction read only"); $n = []; foreach ([D::ENTRIES_PUBLISH, D::ENTRIES_UNPUBLISH, D::PRODUCTS_UNPUBLISH] as $what) { $n[] = count(app(D::class)->ids($what, now())); } echo "ok ", implode(" ", $n), "\n"; } finally { DB::rollBack(); }' 2>&1 || true)
    n=$(sed '/^[[:space:]]*$/d' <<<"$out" | tail -n 1)
    [[ "$n" =~ ^ok\ [0-9]+\ [0-9]+\ [0-9]+\ *$ ]] || die "app chưa hỏi được website nào có bài tới giờ (cần 'ok' và ba số): $(tail -n 3 <<<"$out"). Bài hẹn giờ có thể không tự lên. Nhắn AI ngay. $REL_BACK"
    echo "OK   app hỏi được website có việc tới giờ (đăng bài, gỡ bài, gỡ sản phẩm): ${n#ok }"

    # ---- the packages: Passport registers nothing (its addresses: PAGES, same answers as before)
    out=$(art list --raw 2>&1) || die "artisan list lỗi: $(tail -2 <<<"$out")"
    expect "Passport chưa được bật (số lệnh passport: của app)" "$(grep -c '^passport:' <<<"$out" || true)" "0"

    # ---- the running configuration, then the new build: a worker reads the build's list of files once in its life, so
    # one that had read the old list would still name the old file. Step 7 cures either
    RESUME=7
    n=$(rel_config tenancy.writes_by_plan) || die "không đọc được tenancy.writes_by_plan"
    expect "giới hạn viết theo gói đang tắt (tenancy.writes_by_plan)" "$n" "false"
    n=$(rel_config billing.past_due_days) || die "không đọc được billing.past_due_days"
    expect "số ngày khách có để trả đơn gia hạn quá hạn (billing.past_due_days)" "$n" "14"
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    RESUME=
    n=$(rel_config trial.idle_pause_enabled) || die "không đọc được trial.idle_pause_enabled"
    note "tự tạm dừng website dùng thử lâu không ai mở (trial.idle_pause_enabled; bản này không đổi): ${n:-không đọc được}"

    # ---- the new address where linking an account ends: a guest with nothing to finish goes to the sign-in page
    s=$(curl -s -m 15 -w '\n%{http_code} %{redirect_url}' "https://${HOST}/admin/oauth/return") || die "không gọi được https://${HOST}/admin/oauth/return"
    n=${s##*$'\n'}
    expect "khách mở https://${HOST}/admin/oauth/return thì được đưa về trang đăng nhập" "${n/ http:/ https:}" "302 https://${HOST}/admin/login?oauth_error=failed"

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    n=$(q "select count(*) from failed_jobs where failed_at >= '$(cat "$STATE/t7")'") || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc nạp lại (khác 0: nhắn AI xem trong Horizon): $n"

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
    echo "       1. đăng nhập bằng mật khẩu và mã gửi về email"
    echo "       2. mở «Tài khoản của tôi» › «Tài khoản liên kết»: trang mở được; website có cài Google hoặc Facebook thì thấy nút «Liên kết»"
    echo "       3. bấm «Liên kết»: được hỏi lại mật khẩu trước; liên kết xong thì có báo ở chuông và có thư"
    echo "       4. hẹn giờ đăng một bài thử sau vài phút: bài lên trong khoảng một phút kể từ giờ hẹn"
    echo "       5. trang quản trị của website: «Tổng quan» và phần cài đặt SEO mở bình thường"
    echo "       6. website nào gửi thư qua Google: kết nối lại hộp thư trong cài đặt Email, xong thì về đúng trang đó"
    echo "     AI xem sau 20 phút (mỗi lệnh đều có dòng DONE, không có FAIL):"
    echo "       docker logs --since 20m ${PREFIX}scheduler 2>&1 | grep -aE 'entries:publish-due|entries:unpublish-due|products:unpublish-due'"
    # the whole file, not since the reload: lines of an earlier attempt that "7" cleared stay in it
    echo "     Trong vài giờ tới, AI đếm lại hai loại dòng lỗi này (nhiều hơn số lúc này là có lỗi mới):"
    echo "       grep -acF '$REL_GUARD_MSG' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$REL_GUARD_MSG"))"
    echo "       grep -acF '$REL_CERT_MSG' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$REL_CERT_MSG"); sau lần xin chứng chỉ kế tiếp của một tên miền)"
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put c5b78f6b back
    local n forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    n=$(q "$REL_PROMISED_SQL") || n=
    case "$n" in
        0) echo "OK   không gói website nào đang giữ ngày kết thúc đã báo khách: bản cũ chạy đủ trên cơ sở dữ liệu hiện tại" ;;
        *) printf '!!!!! Gói website đang giữ ngày kết thúc đã báo khách: %s. Bản cũ không gia hạn và không kết thúc được các gói đó (gói giữ nguyên, không mất dữ liệu, nhưng khách trả tiền thì gói chưa sang kỳ mới). Nhắn AI ngay. Cách nên làm: lên lại bản này. Cách khác là gỡ hai cột mới (down() của migration 2180, mất các ngày đã báo): chỉ anh quyết định; đã gỡ thì không lên lại bằng dòng tmux này nữa, phải có tệp khai báo mới.\n' "${n:-không đếm được}" ;;
    esac
    note "Thư báo liên kết tài khoản hay báo gói quá hạn còn trong hàng đợi lúc lùi sẽ không gửi được (nằm ở việc nền bị lỗi); báo ở chuông về liên kết tài khoản hiện mã thay cho câu chữ tới khi lên lại."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
