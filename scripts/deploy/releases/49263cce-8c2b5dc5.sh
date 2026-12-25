# Release file: prod 49263cce → 8c2b5dc5 (main on 24/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/49263cce-8c2b5dc5.sh
# Range (`git log 49263cce..8c2b5dc5`):
#
# Migrations, four, all before the new code; the old code runs with each there and reads none of it:
#   2140 six empty tables, `billing_promotions` and its codes, benefits, accounts, redemptions and reversals, with their
#     guard functions and triggers. No row security and no site_id, on purpose: a promotion belongs to the platform, not
#     to a website. app_user adds and reads; it changes the columns a promotion's life needs, and deletes only a benefit
#     or a listed customer. No screen writes them yet. Locks users, tenants, billing_items and billing_checkouts for a
#     moment (reads go on).
#   2165 two empty columns on `form_submission_files`, keep_months and delete_after, and a check that both are empty or
#     both set (added NOT VALID, so no scan under the lock). A file the old code saves leaves both empty.
#   2166 validates that check and builds an index on the same table, CONCURRENTLY, so outside a transaction. A stop there
#     leaves the check validated or not, and maybe an INVALID index: reads never use it and the old code never notices.
#     Run again from step 4: the file drops an INVALID index of that name first, then builds it anew. A leftover cannot
#     pass unseen: step 4 refuses a new index that is not valid, and release_schema asks for this one by name.
#   2167 `edit_sessions`: who has a page, a post or a product open. A website's table: site_id, row security on and
#     forced, one policy. Its rows go with the website, the item or the member. Locks sites, entries, products and users
#     for a moment (reads go on).
#   2140, 2165 and 2167 give up after 5 s of waiting for a lock, with nothing changed. PgBouncer restarts (about 3 s)
#   after each of these three, and once more in step 7.
# Schedule, two jobs more: `presence:purge` at 18:33 UTC (01:33 VN), rows of edit_sessions a day old; and
#   `storefront:purge-edge-waiting` every minute, which queues a purge when something waits for the edge.
#   The hourly `forms:sweep-files` now also deletes the files whose `delete_after` has passed. Only the new code ever writes
#   that column, so its first run can find none: a read-only gate counts them right before step 5 puts the new code there.
# Purges of pages kept at the edge now wait in one line (Valkey, keys edge_purge:*), many websites to one call. Purge jobs
#   the old code queued still run. The other way round, from step 5 until Horizon restarts in step 7 the new scheduler may
#   queue a PurgeEdgeLine that an old worker cannot run: it is listed as failed and nothing is lost, step 7 purges all. New env names STOREFRONT_EDGE_PURGE_BURST (20) and STOREFRONT_EDGE_ZONE (the first of
#   tenancy.base_domains) are left at their defaults. As before, only names in the edge's own zone are purged; pages of a
#   website on any other domain are kept 5 minutes at most (storefront.edge_cache.unpurged_s_maxage). The engine's own
#   `storefront:purge-edge --all` in step 7 keeps its name and does the same.
# config/octane.php: three listeners more for a request that ends in a worker error. A reload is enough, no restart of the
#   container: the list is read by OctaneServiceProvider::boot, once in the life of each worker's application, and an
#   octane:reload starts every worker anew.
# Security headers: they are now put on around everything else a web route does, so a redirect to the sign-in carries them
#   too. Livewire's own files are the exception.
# Packages: no change in composer.lock or pnpm-lock.yaml.
# In the code, with nothing that calls it in production: the customer's side of an order (no screen, and the switch
#   billing.checkout_enabled is asked for in step 0), promotions, the readers of an old website's texts, one more language on
#   a draft, and who has an item open (its two addresses exist, no editor calls them). The command
#   `cms:open-legal-documents` is NOT run here: the public list of official documents is a page only on a website that has
#   the section. None has one today, and step 0 stops when that has changed.
# New accounts get a welcome mail. Sign-up is closed (step 0 says so), so none is sent; SIGNUP_SIGN_IN_URL is empty, and
#   then the mail has no button.
# Visitors of a website that uses the cookie bar's own words are asked once more: those words changed.
# Linking a Google or Facebook account begun before step 7 may have to be begun again.
#
# One-offs: none. Nothing stored is removed or rewritten by the release. Still not run: `notifications:search-text --all`
#   and the new edition of the AI writing guide.
# Rollback to 49263cce (code only; tables, columns and the index stay) is safe at any time:
#   - A purge job of the new kind left in the queue fails there and is listed as failed. Nothing is lost by it: the
#     rollback purges every website. What waits in the line stays and is purged when the release goes up again.
#   - A welcome mail still queued is not sent. Rows of edit_sessions stay until the release goes up again.
#   - The old sweep does not know delete_after: files with a keeping period would stay longer than their form said. There
#     are none while CVs are not taken (forms.file_kinds).
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:20, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs).
#
# After the release. Step 8 checks: the seven tables, the policy, the columns, the check and the indexes, the session
#   cookie, the new build on both sign-in pages, the security headers on five kinds of answer, the purge line, Horizon, the
#   app log. People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=49263cceae427d5347eaa480072a5486ed48e258
TARGET=8c2b5dc5f94b708444df7c0a80cca0594d563c4d
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds). `data` is
# one template of the careers page: its form is now one that every new website has. Pages already made keep theirs.
DECLARED=(migration schedule data)
MIGRATIONS=(
    2140_01_01_000000_create_billing_promotion_tables
    2165_01_01_000000_add_keeping_period_to_form_submission_files
    2166_01_01_000000_index_expiring_form_submission_files
    2167_01_01_000000_create_edit_sessions_table
)
declare -gA MIG_OK=(
    [2140_01_01_000000_create_billing_promotion_tables]="one transaction, lock_timeout 5 s: six empty tables with their keys, indexes, guard functions and triggers; every right of app_user taken back, then the ones it needs given; no row written and no existing table changed"
    [2165_01_01_000000_add_keeping_period_to_form_submission_files]="one transaction, lock_timeout 5 s: two nullable columns without a default and one check NOT VALID, whose name is dropped first only if there; no row written"
    [2166_01_01_000000_index_expiring_form_submission_files]="validates that check (reads and writes go on) and builds one index CONCURRENTLY; drops only an INVALID index of the same name; no row written"
    [2167_01_01_000000_create_edit_sessions_table]="one transaction, lock_timeout 5 s: one empty table with its keys and indexes, row security on and forced with its policy, and the rights of app_user; no row written"
)
declare -gA MIG_NOTX_OK=(
    [2166_01_01_000000_index_expiring_form_submission_files]="CREATE INDEX CONCURRENTLY cannot run in a transaction; the file changes no column, and each of its steps can be run again: a check already validated stays so, an INVALID index is dropped and built anew"
)
declare -gA PGB_SKIP=(
    [2166_01_01_000000_index_expiring_form_submission_files]="a check validated and an index, no column: no prepared plan changes its result type"
)
declare -gA SERVER_OK=(
    [config/octane.php]="9560f16df9e6a726e8bc6046b03089ba19e3596a9081f279c6caf4a8a8578d41 · three listeners more, read once at the start of each worker: octane:reload starts them all anew"
)
SCHEMA_REMOVED_NONE="2165 drops a check of its own name only before adding it, 2166 an INVALID index of its own name, 2167 a policy of its own table: nothing that was there before the release goes"
SCHEDULE_ADDED=(presence:purge storefront:purge-edge-waiting)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(STOREFRONT_EDGE_PURGE_BURST STOREFRONT_EDGE_ZONE)

# a name this range adds to the admin's script: it proves the new build
REL_MARK=bsPickList
BUILD_MARKERS=("resources/js/app.js $REL_MARK")
BUILD_DYNAMIC=()

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 49263cce; cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what the migrations create, when it is there already
REL_THERE_SQL="select coalesce(string_agg(x.name, ' ' order by x.name), 'none') from (
    select n as name from unnest(array['billing_promotions', 'billing_promotion_codes', 'billing_promotion_benefits', 'billing_promotion_accounts', 'billing_promotion_redemptions', 'billing_promotion_reversals', 'edit_sessions', 'form_submission_files_expiry_idx']) n where to_regclass('public.' || n) is not null
    union all select 'form_submission_files.' || a.attname from pg_attribute a where a.attrelid = 'public.form_submission_files'::regclass and a.attname in ('keep_months', 'delete_after') and not a.attisdropped
    union all select k.conname::text from pg_constraint k where k.conrelid = 'public.form_submission_files'::regclass and k.conname = 'form_submission_files_keep_check'
    union all select p.proname || '()' from pg_proc p where p.pronamespace = 'public'::regnamespace and starts_with(p.proname::text, 'billing_promotion')) x"
# the six promotion tables: "<table> guard=<its trigger is on, and its function runs with the caller's rights>"
REL_GUARDS_SQL="select coalesce(string_agg(t.tgname || '=' || (t.tgenabled = 'O')::int || (not p.prosecdef)::int, ', ' order by t.tgname), 'none') from pg_trigger t join pg_proc p on p.oid = t.tgfoid join pg_class c on c.oid = t.tgrelid where not t.tgisinternal and c.relnamespace = 'public'::regnamespace and starts_with(c.relname::text, 'billing_promotion')"
REL_GUARDS_WANT='billing_promotion_accounts_guard=11, billing_promotion_benefits_guard=11, billing_promotion_codes_guard=11, billing_promotion_redemptions_guard=11, billing_promotion_reversals_guard=11, billing_promotions_guard=11'
# the policy of edit_sessions: name, commands (* all), permissive | the same rule for reading and for writing | the rule
REL_POLICY_SQL="select coalesce((select string_agg(p.polname || ' ' || p.polcmd::text || p.polpermissive::int || '|' || coalesce((pg_get_expr(p.polqual, p.polrelid) = pg_get_expr(p.polwithcheck, p.polrelid))::int::text, '-') || '|' || coalesce(pg_get_expr(p.polqual, p.polrelid), 'none'), ' ; ' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.edit_sessions')), 'none')"
REL_POLICY_WANT="edit_sessions_site_isolation *1|1|(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)"
REL_SHAPE_SQL="select coalesce((select string_agg(a.attname || ' ' || format_type(a.atttypid, a.atttypmod) || case when a.attnotnull then ' NOT NULL' else '' end, ', ' order by a.attnum) from pg_attribute a where a.attrelid = to_regclass('public.edit_sessions') and a.attnum > 0 and not a.attisdropped), 'none')"
REL_SHAPE_WANT='id bigint NOT NULL, site_id bigint NOT NULL, entry_id bigint, product_id bigint, user_id bigint NOT NULL, started_at timestamp with time zone NOT NULL, seen_at timestamp with time zone NOT NULL'
# its constraints: name, kind (c check, f foreign key, p primary key, u unique), validated; c after f1 = a row goes with its parent
REL_KEYS_SQL="select coalesce((select string_agg(k.conname || ' ' || k.contype::text || k.convalidated::int || case when k.contype = 'f' then k.confdeltype::text else '' end, ', ' order by k.conname) from pg_constraint k where k.conrelid = to_regclass('public.edit_sessions') and k.contype <> 'n'), 'none')"
REL_KEYS_WANT='edit_sessions_entry_id_fkey f1c, edit_sessions_one_target_check c1, edit_sessions_pkey p1, edit_sessions_product_id_fkey f1c, edit_sessions_site_entry_user_unique u1, edit_sessions_site_id_fkey f1c, edit_sessions_site_product_user_unique u1, edit_sessions_user_id_fkey f1c'
# four indexes: valid, ready, live | columns | condition
REL_INDEXES_SQL="select coalesce(string_agg(i.relname || '=' || x.indisvalid::int || x.indisready::int || x.indislive::int || '|' || (select string_agg(pg_get_indexdef(x.indexrelid, g, true), ',' order by g) from generate_series(1, x.indnkeyatts) g) || '|' || coalesce(pg_get_expr(x.indpred, x.indrelid), 'none'), ' ; ' order by i.relname), 'none') from pg_index x join pg_class i on i.oid = x.indexrelid where x.indrelid in (to_regclass('public.edit_sessions'), to_regclass('public.form_submission_files')) and i.relname in ('edit_sessions_entry_id_idx', 'edit_sessions_product_id_idx', 'edit_sessions_user_id_idx', 'form_submission_files_expiry_idx')"
REL_INDEXES_WANT='edit_sessions_entry_id_idx=111|entry_id|(entry_id IS NOT NULL) ; edit_sessions_product_id_idx=111|product_id|(product_id IS NOT NULL) ; edit_sessions_user_id_idx=111|user_id|none ; form_submission_files_expiry_idx=111|site_id,delete_after,id|((delete_after IS NOT NULL) AND (form_submission_id IS NOT NULL))'
# the two columns of form_submission_files: type, may be empty, no default, app_user may read, add and change it
REL_COLUMNS_SQL="select coalesce((select string_agg(a.attname || ' ' || format_type(a.atttypid, a.atttypmod) || ' ' || (not a.attnotnull)::int || (not a.atthasdef)::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'SELECT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'INSERT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'UPDATE')::int, ', ' order by a.attname) from pg_attribute a where a.attrelid = 'public.form_submission_files'::regclass and a.attname in ('keep_months', 'delete_after') and not a.attisdropped), 'none')"
REL_COLUMNS_WANT='delete_after timestamp with time zone 11111, keep_months smallint 11111'
# its row security, on and forced, as before | the new check: validated, rule
REL_FILES_SQL="select c.relrowsecurity::int::text || c.relforcerowsecurity::int || '|' || coalesce((select k.convalidated::int || ' ' || pg_get_constraintdef(k.oid) from pg_constraint k where k.conrelid = c.oid and k.conname = 'form_submission_files_keep_check'), 'none') from pg_class c where c.oid = 'public.form_submission_files'::regclass"
REL_FILES_WANT='11|1 CHECK ((((keep_months IS NULL) = (delete_after IS NULL)) AND ((keep_months IS NULL) OR (keep_months = ANY (ARRAY[1, 3, 6, 12])))))'

# ----------------------------------------------------------------------------------------------------- helpers
# A value that comes from a function that can stop is always assigned first: inside another command's argument the stop
# would end the "$(…)" only, and the run would go on with an empty value.
rel_is() { # rel_is <label> <sql> <wanted>
    local got
    got=$(q "$2") || die "$1: không đọc được cơ sở dữ liệu"
    expect "$1" "$got" "$3"
}
rel_count() { # rel_count <what> <sql>: one number; anything else stops
    local got
    got=$(q "$2") || die "không đếm được $1"
    [[ "$got" =~ ^[0-9]+$ ]] || die "không đếm được $1 (nhận '$got')"
    echo "$got"
}
rel_table() { # rel_table <table> <wanted>: row security on, forced | owned by a role that row security does not hold (the
    # migrating one), not app_user | what app_user may do on the whole table | the columns it may update | rights of PUBLIC,
    # on the table or a column | constraints validated/all | indexes valid/all | columns
    rel_is "bảng $1: RLS bật+buộc | chủ là vai trò quản trị | quyền của app_user | cột app_user được sửa | quyền của PUBLIC | ràng buộc đã kiểm | chỉ mục hợp lệ | số cột" "select coalesce((select c.relrowsecurity::int::text || c.relforcerowsecurity::int
    || '|' || (select (r.rolsuper or r.rolbypassrls)::int from pg_roles r where r.oid = c.relowner)
    || '|' || coalesce((select string_agg(a.privilege_type, ',' order by a.privilege_type) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = to_regrole('app_user')), 'none')
    || '|' || coalesce((select string_agg(t.attname || case when a.privilege_type = 'UPDATE' then '' else ':' || a.privilege_type end, ',' order by t.attnum) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = to_regrole('app_user')), 'none')
    || '|' || ((select count(*) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = 0) + (select count(*) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = 0))
    || '|' || (select count(*) filter (where k.convalidated) || '/' || count(*) from pg_constraint k where k.conrelid = c.oid and k.contype <> 'n')
    || '|' || (select count(*) filter (where x.indisvalid and x.indisready and x.indislive) || '/' || count(*) from pg_index x where x.indrelid = c.oid)
    || '|' || (select count(*) from pg_attribute t where t.attrelid = c.oid and t.attnum > 0 and not t.attisdropped)
    from pg_class c where c.oid = to_regclass('public.$1')), 'none')" "$2"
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
rel_headers() { # rel_headers <url>: "<status> <how many of the five security headers it carries, with the values the app gives>"
    local h
    h=$(curl -s -m 15 -D - -o /dev/null "$1") || die "không gọi được $1"
    h=$(tr -d '\r' <<<"$h")
    printf '%s %s\n' "$(sed -nE '1s/^[^ ]+ ([0-9]{3}).*/\1/p' <<<"$h")" \
        "$(grep -iE '^(strict-transport-security: *max-age=[1-9]|x-content-type-options: *nosniff$|x-frame-options: *sameorigin$|referrer-policy: *strict-origin-when-cross-origin$|permissions-policy: *geolocation=\(\))' <<<"$h" | cut -d: -f1 | tr '[:upper:]' '[:lower:]' | sort -u | grep -c . || true)"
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
rel_edge_line() { # what has waited more than a minute for the edge: "<n that should have gone> <n the edge refused before,
    # which wait longer on purpose>". Reads only. The names of the keys are checked against the class that owns them
    local out
    out=$(art tinker --execute='use App\Modules\Storefront\EdgeCache\EdgePurgeLine as L; use Illuminate\Support\Facades\Redis; $k = ["edge_purge:since", "edge_purge:apart"]; if (array_diff($k, L::KEYS) !== []) { echo "line=?"; } else { $m = Redis::zrangebyscore($k[0], "-inf", (string) (now()->getTimestampMs() - 60000)); $a = count(array_filter($m, fn ($x) => is_numeric(Redis::zscore($k[1], $x)))); echo "line=", count($m) - $a, " ", $a, "\n"; }' 2>&1) || true
    sed -nE 's/^line=([0-9]+ [0-9]+)$/\1/p' <<<"$out"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then only step 5, whose first act puts the new code there
    local n
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Từ bước 5 tới lúc nạp lại ở bước 7: worker cũ vẽ tiếp giao diện cũ; chỉ còn một hai giây ngay trước lúc nạp lại trang có thể lỗi"
        note "!! Không chạy lúc 03:10–05:20, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without step 4 the column is not there, and step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    # proves that the first hourly sweep of the new code deletes no file for its age: from step 5 on the scheduler runs it
    n=$(rel_count "tệp khách gửi có ngày phải xoá" "select count(*) from form_submission_files where delete_after is not null") || die "không đếm được tệp có ngày phải xoá"
    if [ "$n" = 0 ]; then echo "OK   không tệp khách gửi nào có ngày phải xoá: lượt dọn đầu tiên của code mới không xoá tệp nào vì hết hạn"; return 0; fi
    # also after a rollback: CVs are not taken, so no code of this release writes a date either
    die "$n tệp khách gửi đã có ngày phải xoá, trong khi chưa website nào nhận hồ sơ xin việc: lượt dọn đầu tiên có thể xoá tệp. Code đang chạy chưa đổi và không xoá gì theo ngày đó. Nhắn AI: tìm ai đã ghi cột delete_after; anh quyết. Bỏ các ngày đó thì chạy tiếp từ bước này; giữ thì AI làm tệp khai báo mới"
}

rel_nothing_there() { # IF NOT EXISTS would keep a table, an index or a column of the same name, whatever its shape
    rel_is "chưa có bảng, hàm, chỉ mục, ràng buộc hay cột nào mà bản này tạo" "$REL_THERE_SQL" "none"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n s
    # a resume from step 0 after the migrations finds their work there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; fi
    # proves that no customer can open an order himself: only a stored `true` turns that on (CheckoutSwitch)
    n=$(rel_count "công tắc khách tự mở đơn" "select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value::text = 'true'") || die "không đọc được công tắc khách tự mở đơn"
    [ "$n" = 0 ] || die "công tắc cho khách tự mở đơn (billing.checkout_enabled) đang BẬT, trong khi bản này được duyệt cho lúc nó tắt. Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: anh quyết tắt công tắc rồi chạy lại từ bước 0, hay để AI làm tệp khai báo cho lúc nó bật"
    echo "OK   công tắc cho khách tự mở đơn đang tắt (billing.checkout_enabled)"
    s=$(rel_config signup.enabled) || die "không đọc được signup.enabled"
    note "khách tự đăng ký (signup.enabled): ${s:-không đọc được} (true: từ bản này người đăng ký mới nhận thêm một thư chào)"
    n=$(rel_count "website có mục văn bản chính thức" "select count(distinct site_id) from content_sections where key = 'legal_documents'") || die "không đếm được website có mục văn bản chính thức"
    # from this release on that section's public pages follow the website's plan: shown, or not found
    [ "$n" = 0 ] || die "$n website đã có mục văn bản chính thức, trong khi bản này được duyệt cho lúc chưa website nào có: từ bản này trang văn bản của website đó hiện hay ẩn theo gói. Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: xem từng website rồi làm tệp khai báo khác"
    echo "OK   chưa website nào có mục văn bản chính thức"
    s=$(art config:show forms.file_kinds 2>&1) || die "config:show forms.file_kinds lỗi: $(tail -2 <<<"$s")"
    note "loại tệp khách được gửi (forms.file_kinds): $(sed -nE 's/^.*\.{3,} *([a-z]+) *$/\1/p' <<<"$s" | paste -sd' ' -) (không có cv nghĩa là không website nào nhận hồ sơ xin việc)"
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_check() { # step 3, after the dump, before migrate
    rel_nothing_there
}

release_schema() { # what the migrations leave: step 4, right after them (old code serving), and again in the smoke
    # the promotion tables carry no row security on purpose: they are the platform's, no website's
    rel_table billing_promotions '00|1|INSERT,SELECT|name,status,audience,starts_at,ends_at,max_uses,per_account_limit,budget_vnd,used_count,used_vnd,needs_approval,over_ceiling,legal_basis,decision_note,terms_by,submitted_by,submitted_at,decided_by,decided_at,stopped_by,stopped_at,updated_at|0|24/24|3/3|26'
    rel_table billing_promotion_codes '00|1|INSERT,SELECT|code,updated_at|0|4/4|3/3|5'
    rel_table billing_promotion_benefits '00|1|DELETE,INSERT,SELECT|none|0|8/8|3/3|7'
    rel_table billing_promotion_accounts '00|1|DELETE,INSERT,SELECT|none|0|5/5|3/3|5'
    rel_table billing_promotion_redemptions '00|1|INSERT,SELECT|none|0|9/9|7/7|9'
    rel_table billing_promotion_reversals '00|1|INSERT,SELECT|none|0|6/6|3/3|7'
    rel_is "sáu bảng khuyến mãi: hàm canh đang bật, chạy bằng quyền người gọi" "$REL_GUARDS_SQL" "$REL_GUARDS_WANT"
    rel_table edit_sessions '11|1|DELETE,INSERT,SELECT,UPDATE|none|0|8/8|6/6|7'
    rel_is "bảng edit_sessions chỉ cho thấy và ghi dòng của website đang mở" "$REL_POLICY_SQL" "$REL_POLICY_WANT"
    rel_is "các cột của bảng đó" "$REL_SHAPE_SQL" "$REL_SHAPE_WANT"
    rel_is "các ràng buộc của bảng đó" "$REL_KEYS_SQL" "$REL_KEYS_WANT"
    rel_is "bốn chỉ mục mới: hợp lệ | cột | điều kiện" "$REL_INDEXES_SQL" "$REL_INDEXES_WANT"
    rel_is "hai cột mới của form_submission_files: để trống được, không mặc định, app_user đọc, thêm, sửa được" "$REL_COLUMNS_SQL" "$REL_COLUMNS_WANT"
    rel_is "bảng form_submission_files: RLS bật+buộc | ràng buộc mới đã kiểm" "$REL_FILES_SQL" "$REL_FILES_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u want i
    release_schema

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file. Step 7 cures it, and a missing header below too
    RESUME=7
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"

    # ---- the security headers: a guest sent to the sign-in (the old code left them out there, so this also proves that the
    # new code answers), a page not found, JSON, another redirect, the console
    while read -r want u; do
        s=$(rel_headers "https://$u") || die "không gọi được https://$u"
        expect "https://$u: mã trả lời, số tiêu đề bảo vệ (trên 5)" "$s" "$want 5"
    done <<<"302 ${HOST}/admin
404 ${HOST}/khong-co-trang-nay
200 ${HOST}/tim-kiem/goi-y?q=jig
301 ${HOST}/vi/lien-he
200 ${REL_CONSOLE}/login"
    RESUME=
    # the content security header, one and in force, on a page a visitor gets
    s=$(curl -s -m 15 -I "https://${HOST}/") || die "không gọi được https://${HOST}/"
    s=$(tr -d '\r' <<<"$s" | grep -i '^content-security-policy:' || true)
    expect "trang chủ: số dòng Content-Security-Policy | số dòng mở đầu bằng default-src 'self'" "$(grep -c . <<<"$s" || true)|$(grep -ciE "^content-security-policy: *default-src 'self';" <<<"$s" || true)" "1|1"

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    # the line of purges: up to 2 minutes, as a call waits its turn behind the purge of every website that step 7 queued,
    # and what a rollback left there is asked for by the every-minute job. Said, not a stop: a page the edge could not
    # drop ages out by itself
    for i in $(seq 1 12); do
        s=$(rel_edge_line)
        if [ "${s%% *}" = 0 ] || [ "$i" = 12 ]; then break; fi
        sleep 10
    done
    case "$s" in
        '0 '*) echo "OK   không website nào chờ quá một phút để xoá trang lưu ở Cloudflare (Cloudflare từng từ chối, đang chờ lượt riêng: ${s#* })" ;;
        '') echo "LƯU Ý không đọc được hàng chờ xoá trang lưu ở Cloudflare. Nhắn AI." ;;
        *) echo "LƯU Ý ${s%% *} website hoặc tên miền vẫn chờ quá một phút để xoá trang lưu ở Cloudflare: khách có thể còn thấy trang cũ, trang tự hết hạn theo thời gian lưu. Nhắn AI." ;;
    esac
    s=$(q "select coalesce(string_agg(x.name || '=' || x.n, ' ' order by x.name), '0') from (select coalesce(payload::jsonb ->> 'displayName', '?') as name, count(*) as n from failed_jobs where failed_at >= '$(cat "$STATE/t7")' group by 1) x") || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc nạp lại (khác 0: nhắn AI xem trong Horizon; PurgeEdgeLine lỗi trước lúc Horizon khởi động lại thì vô hại): $s"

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
    echo "       1. trang chủ trên điện thoại và máy tính: chữ ở ảnh đầu trang đúng cột, không tràn; bấm nút gọi và Zalo vẫn mở"
    echo "       2. thanh cookie: khách được hỏi lại một lần nếu website dùng lời có sẵn; chọn xong thì không hỏi nữa"
    echo "       3. đăng nhập bằng mật khẩu và mã gửi về email; tài khoản: liên kết Google hoặc Facebook, hỏi mật khẩu trước"
    echo "       4. đổi ngôn ngữ ở trang quản trị: vẫn ở trang đang mở"
    echo "       5. xoá thử một bài rồi «Hoàn tác»: bài về như cũ"
    echo "       6. «Chọn ảnh» trên điện thoại và máy tính: mở, chọn được ảnh; đổi cỡ chữ thì chữ trong trang quản trị đổi theo"
    echo "       7. hẹn giờ đăng một bài bằng tài khoản được đăng bài: lưu được. Tài khoản chỉ được viết: không đổi được bài đã hẹn giờ"
    echo "       8. dịch hoặc viết bằng AI: câu báo số từ còn lại đọc hiểu được"
    echo "       9. dung lượng đã dùng ở «Tổng quan» và ở thư viện ảnh là cùng một số"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng lỗi này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "$REL_GUARD_MSG" 'A purge of edge-cached pages has waited more than ten minutes' 'forms:sweep-files could not'; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$s"))"
    done
    echo "     Sau vài phút, và sau 01:33 (giờ Việt Nam) lần tới, AI xem hai lịch mới đã chạy (có dòng DONE, không có FAIL):"
    echo "       docker logs --since 24h ${PREFIX}scheduler 2>&1 | grep -aE 'storefront:purge-edge-waiting|presence:purge' | tail -n 5"
    echo "     Chưa làm trong bản này: tìm trong «Thông báo» theo tên vai trò hay màn hình chưa ra các báo cũ (cần lệnh notifications:search-text --all, bước riêng); hướng dẫn viết cho AI bản mới cũng chưa đưa lên."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 49263cce back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; bảng, cột và chỉ mục mới để yên, không ai mất gì."
    note "Trong Horizon có thể có việc nền bị lỗi tên PurgeEdgeLine: bỏ qua được, lần lùi này đã xếp việc xoá trang lưu của mọi website. Thư chào khách mới còn trong hàng đợi thì không gửi được."
    note "Hai lịch chạy presence:purge và storefront:purge-edge-waiting nghỉ tới khi lên lại."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
