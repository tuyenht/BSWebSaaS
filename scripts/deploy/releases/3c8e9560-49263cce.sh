# Release file: prod 3c8e9560 → 49263cce (main on 24/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/3c8e9560-49263cce.sh
# Runs after c5b78f6b-3c8e9560.sh, the same day: its state is another folder, and nothing of it is read here.
# Range (`git log 3c8e9560..49263cce`):
#
# Migration, one, before the new code and only adding; the old code runs with it there and reads none of it:
#   2152 `users.two_factor_secret_set_at` (empty) and the table `email_change_reversals`: with every change of a sign-in
#     address, a request that can give the earlier address back for 72 hours. Of the request's token it keeps a hash
#     only, and nobody is handed a token yet: no page or mail uses it. No row security and no site_id, on purpose: a
#     row belongs to an account, not to a website. app_user may read, add and delete rows and change `used_at` only.
#     It locks `users` for a moment, reads included, and gives up after 5 s of waiting.
#   PgBouncer restarts (about 3 s) right after it, since `users` gets a column, and once more in step 7.
# Schedule: one job more, `email-reversals:prune` at 03:50 UTC (10:50 VN, inside the hours without a deploy below): it
#   deletes the requests that ran out more than 7 days ago. Nothing is there for it to delete yet.
# Packages: altcha-org/altcha (composer.lock) and altcha with hash-wasm (npm); nothing upgraded or removed.
#   They are the background check of the contact forms, the sign-in and the password reset request. It only counts: a
#   form is saved, a password is tried and a reset is answered whatever the check says, and also when it fails or the
#   browser sends nothing. config/botcheck.php is new, with no env name. New addresses, answering JSON that no browser
#   or edge may keep: /_check/contact and /_check/login on every website, /_check/login on the console's host.
# Sliders: the new code reads a slide's own buttons only, no longer one pair kept for the whole band. A slider that still
#   keeps that pair would lose it, so a read-only gate asks in step 0, and again right before step 5 puts the new code
#   there, that none is left. This file never moves one.
# Refused once, begin again: linking a Google or Facebook account, or connecting a website's Google mailbox, when begun
#   before step 7 and finished after it; a Google or Facebook sign-in that step 7 catches between its last two pages; a
#   support sign-in link issued before step 7 (it lives 60 seconds).
# Mails and notices: a mail to a person is written in the language that person uses. The web workers and Horizon take the
#   new code in the same step (7). Mails the old code queued are still sent: the one new field is empty on them, which
#   means no end time.
#   `notifications:search-text --all` is NOT run here. Until it is, the notices search does not find a notice stored
#   before this release by the role given or the screen asked for in it. New notices are found by both.
# Public pages: each can be read as Markdown (?format=markdown), and /llms.txt lists a website's pages, only on a website
#   that search engines may find and that lets AI tools read it; elsewhere both are a 404. Meta Pixel and TikTok Pixel
#   run on a website that has one switched on, on its own domain, once the visitor allows ads. An id switched on there
#   before this release starts to work with it. Step 7 queues the removal of every page kept at the edge.
# Also: menus (expired badges, hidden parents), the product list per language, the review inbox, the confirm dialogs, the
#   share image after a change of the default language, quicker word counts in the searches. The files and filters of
#   official documents belong to a section that is off unless the platform turns it on for a website: not done here. The
#   checked core that writes an old website's drafts and redirects has no caller yet.
# NOT deployed by this engine: deploy/media-worker (pictures 768 wide), a step of its own. The app asks for no such width.
# The engine's own change in this range concerns releases that change the permission list: this one does not.
#
# From step 5 to the reload in step 7 the old workers keep drawing the views they had (the engine's hold_views, in the
#   same commit as this file on main). Without it a page with a slider and every page of a website with a cookie bar could
#   answer an error in that time: both views ask for what only the new code has. What is left is the moment between
#   view:clear and the reload, a second or two.
#
# One-offs: none. Nothing stored is removed or rewritten by the release.
# Rollback to 3c8e9560 (code only; the table and the column stay) is safe at any time:
#   - Requests to give an earlier address back stay in the table and run out by their own time; nobody holds a token, so
#     nobody loses anything. The daily clean-up pauses. An address changed on the old code makes no request, and an
#     authenticator app set there leaves the new column as it was.
#   - A mail with a code or a link that the new code queued may fail on the old code: ask for it again. A bell notice
#     about a changed role or an access request may show a placeholder in its text until the release goes up again.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:20, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs).
#
# After the release. Step 8 checks: the table's shape, owner, rights and indexes, the column, the check's configuration
#   and addresses, the session cookie, the new build on both sign-in pages, the Markdown reading and /llms.txt, the content
#   security header, Horizon, the app log. People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=3c8e956024899ec9a50e1c0a9acd6dfa165729db
TARGET=49263cceae427d5347eaa480072a5486ed48e258
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch. The addresses this
# release adds answer 404 before it: the smoke asks those
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule composer-lock npm worker)
MIGRATIONS=(2152_01_01_000000_create_email_change_reversals_table)
declare -gA MIG_OK=(
    [2152_01_01_000000_create_email_change_reversals_table]="one transaction, lock_timeout 5 s: one nullable column without a default on users, one empty table with its keys and two indexes; every right of app_user on the table taken back, then the ones it needs given; no row written"
)
SCHEDULE_ADDED=(email-reversals:prune)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()

# a name this range adds: it proves the new build; step 8 finds it in public
REL_MARK=data-bs-check
BUILD_MARKERS=("resources/js/app.js $REL_MARK")
BUILD_DYNAMIC=(resources/js/page-check.js)

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 3c8e9560; cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what the migration creates, when it is there already
REL_THERE_SQL="select coalesce(string_agg(x.name, ' ' order by x.name), 'none') from (
    select n as name from unnest(array['email_change_reversals', 'email_change_reversals_id_seq', 'email_change_reversals_user_id_index', 'email_change_reversals_expires_at_index']) n where to_regclass('public.' || n) is not null
    union all select 'users.' || a.attname from pg_attribute a where a.attrelid = 'public.users'::regclass and a.attname = 'two_factor_secret_set_at' and not a.attisdropped) x"
# the table: row security on, forced | owned by a role that row security does not hold (the migrating one), not app_user |
# what app_user may do on the whole table | the columns it may update | rights of PUBLIC, on the table or a column |
# app_user may number new rows
REL_TABLE_SQL="select coalesce((select c.relrowsecurity::int::text || c.relforcerowsecurity::int
    || '|' || (select (r.rolsuper or r.rolbypassrls)::int from pg_roles r where r.oid = c.relowner)
    || '|' || coalesce((select string_agg(a.privilege_type, ',' order by a.privilege_type) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = to_regrole('app_user')), 'none')
    || '|' || coalesce((select string_agg(t.attname || case when a.privilege_type = 'UPDATE' then '' else ':' || a.privilege_type end, ',' order by t.attnum) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = to_regrole('app_user')), 'none')
    || '|' || ((select count(*) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = 0) + (select count(*) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = 0))
    || '|' || coalesce(has_sequence_privilege('app_user', to_regclass('public.email_change_reversals_id_seq'), 'USAGE')::int::text, 'none')
    from pg_class c where c.oid = to_regclass('public.email_change_reversals')), 'none')"
REL_TABLE_WANT='00|1|DELETE,INSERT,SELECT|used_at|0|1'
REL_SHAPE_SQL="select coalesce((select string_agg(a.attname || ' ' || format_type(a.atttypid, a.atttypmod) || case when a.attnotnull then ' NOT NULL' else '' end, ', ' order by a.attnum) from pg_attribute a where a.attrelid = to_regclass('public.email_change_reversals') and a.attnum > 0 and not a.attisdropped), 'none')"
REL_SHAPE_WANT='id bigint NOT NULL, user_id bigint NOT NULL, old_email citext NOT NULL, new_email citext NOT NULL, token_hash character varying(64) NOT NULL, authenticator_hash character varying(64), changed_at timestamp with time zone NOT NULL, expires_at timestamp with time zone NOT NULL, used_at timestamp with time zone'
# its constraints: name, kind (c check, f foreign key, p primary key, u unique), validated; c after f1 = a row goes with its account
REL_KEYS_SQL="select coalesce((select string_agg(k.conname || ' ' || k.contype::text || k.convalidated::int || case when k.contype = 'f' then k.confdeltype::text else '' end, ', ' order by k.conname) from pg_constraint k where k.conrelid = to_regclass('public.email_change_reversals')), 'none')"
REL_KEYS_WANT='email_change_reversals_authenticator_hash_check c1, email_change_reversals_expires_at_check c1, email_change_reversals_pkey p1, email_change_reversals_token_hash_check c1, email_change_reversals_token_hash_unique u1, email_change_reversals_user_id_fkey f1c'
# the two indexes: valid, ready, live | columns | condition
REL_INDEXES_SQL="select coalesce((select string_agg(i.relname || '=' || x.indisvalid::int || x.indisready::int || x.indislive::int || '|' || (select string_agg(pg_get_indexdef(x.indexrelid, g, true), ',' order by g) from generate_series(1, x.indnkeyatts) g) || '|' || coalesce(pg_get_expr(x.indpred, x.indrelid), 'none'), ' ; ' order by i.relname) from pg_index x join pg_class i on i.oid = x.indexrelid where x.indrelid = to_regclass('public.email_change_reversals') and i.relname in ('email_change_reversals_user_id_index', 'email_change_reversals_expires_at_index')), 'none')"
REL_INDEXES_WANT='email_change_reversals_expires_at_index=111|expires_at|none ; email_change_reversals_user_id_index=111|user_id|none'
# the new column of users: type, may be empty, no default, app_user may read it, may update it
REL_COLUMN_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || ' ' || (not a.attnotnull)::int || (not a.atthasdef)::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'SELECT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'UPDATE')::int from pg_attribute a where a.attrelid = 'public.users'::regclass and a.attname = 'two_factor_secret_set_at' and not a.attisdropped), 'none')"
REL_COLUMN_WANT='timestamp with time zone 1111'
# a slider that keeps one pair of buttons for the whole band, as the command cms:slider-slide-buttons looks for it
REL_BAND='(@.type == "hero_slider" && (exists(@.props.cta_label) || exists(@.props.cta_url) || exists(@.props.cta_url_do) || exists(@.props.cta2_label) || exists(@.props.cta2_url) || exists(@.props.cta2_url_do)))'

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
rel_answer() { # rel_answer <url>: "<status> <content type>" on the first line, then the body
    local s
    s=$(curl -s -m 15 -w '\n%{http_code} %{content_type}' "$1") || die "không gọi được $1"
    printf '%s\n%s\n' "$(tr '[:upper:]' '[:lower:]' <<<"${s##*$'\n'}")" "${s%$'\n'*}"
}
rel_band_sql() { # the rows that hold such a slider, per table: the six places the command walks, on every website
    local t c p s=
    while read -r t c p; do
        s+="${s:+ union all }select '$t' as t, count(*) as n from public.$t x where (jsonb_path_exists(x.$c::jsonb, '$p[*] ? $REL_BAND') or jsonb_path_exists(x.$c::jsonb, '$p.* ? $REL_BAND'))"
        [ "$t" != site_settings ] || s+=" and x.group_name = 'storefront' and x.key = 'layout_blocks'"
    done <<'PLACES'
entry_translations body $.blocks
entry_drafts content $.locales.*.body.blocks
content_block_translations body $.blocks
entry_revisions snapshot $.body.blocks
site_settings value $.*.*.blocks
taxonomies meta $.layout_blocks.*.*.blocks
PLACES
    printf "select coalesce(string_agg(t || '=' || n, ' ' order by t) filter (where n > 0), 'none') from (%s) y" "$s"
}
rel_no_band_buttons() { # proves that no page, draft, saved version or shared block loses its slider buttons to the new code.
    # The command's own dry run is not the proof: it leaves out a slider whose buttons are too large to move
    local got sql
    sql=$(rel_band_sql)
    got=$(q "$sql") || die "không đếm được băng chuyển ảnh còn giữ nút kiểu cũ"
    [ "$got" = none ] || die "còn băng chuyển ảnh giữ nút chung cho cả băng (bảng=số dòng): $got. Dòng nào còn nút có chữ thì lên bản này là nút đó mất (nút để trống, bài trong thùng rác và phiên bản cũ thì không mất gì, nhưng phép đếm này không tách riêng). Code đang chạy chưa đổi, website vẫn đủ nút. Nhắn AI: cần một bước riêng anh duyệt, chạy lệnh cms:slider-slide-buttons trên code đang chạy (chuyển nút về từng ảnh), rồi chạy tiếp từ bước này. Dòng nào lệnh đó không chuyển được thì AI phải làm tệp khai báo mới"
    echo "OK   không băng chuyển ảnh nào còn giữ nút chung cho cả băng"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then only step 5, whose first act puts the new code there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Từ bước 5 tới lúc nạp lại ở bước 7: worker cũ vẽ tiếp giao diện cũ; chỉ còn một hai giây ngay trước lúc nạp lại trang có thể lỗi"
        note "!! Không chạy lúc 03:10–05:20, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    # on every way into step 5 (a resume, going up again after a rollback). With the new code there already the
    # question is settled: no code from here on keeps such a pair
    [ "$CUR" = 5 ] || return 0
    if [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ]; then rel_no_band_buttons; fi
}

rel_nothing_there() { # IF NOT EXISTS would keep a table, an index or a column of the same name, whatever its shape
    rel_is "chưa có bảng, chỉ mục hay cột nào mà bản này tạo" "$REL_THERE_SQL" "none"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n
    # a resume from step 0 after the migration finds its work there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; fi
    rel_no_band_buttons
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_check() { # step 3, after the dump, before migrate
    rel_nothing_there
}

release_schema() { # what the migration leaves: step 4, right after it (old code serving), and again in the smoke
    rel_is "bảng email_change_reversals: RLS bật+buộc (cố ý không, bảng theo tài khoản) | chủ là vai trò quản trị | quyền của app_user | cột app_user được sửa | quyền của PUBLIC | app_user đánh số dòng mới được" "$REL_TABLE_SQL" "$REL_TABLE_WANT"
    rel_is "các cột của bảng đó" "$REL_SHAPE_SQL" "$REL_SHAPE_WANT"
    rel_is "các ràng buộc của bảng đó" "$REL_KEYS_SQL" "$REL_KEYS_WANT"
    rel_is "hai chỉ mục của bảng đó: hợp lệ | cột | điều kiện" "$REL_INDEXES_SQL" "$REL_INDEXES_WANT"
    rel_is "cột mới users.two_factor_secret_set_at: để trống được, không mặc định, app_user đọc được, sửa được" "$REL_COLUMN_SQL" "$REL_COLUMN_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u life
    release_schema

    # ---- the running configuration, then the new build: a worker reads the build's list of files once in its life, so
    # one that had read the old list would still name the old file. Step 7 cures either
    RESUME=7
    n=$(rel_config botcheck.driver) || die "không đọc được botcheck.driver"
    expect "kiểm tra ngầm chống máy tự động, chỉ đếm (botcheck.driver)" "$n" "altcha"
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
        expect "https://$u có ô của phần kiểm tra ngầm" "$([ "$(grep -cF -- "$REL_MARK=\"/_check/login\"" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"

    # ---- the check's addresses: a signed question, good for as many seconds as config/botcheck.php says. Asking adds
    # one to the day's count of questions
    while read -r u life; do
        s=$(rel_answer "https://$u") || die "không gọi được https://$u"
        expect "https://$u trả lời" "$(head -n 1 <<<"$s")" "200 application/json"
        n=$(sed 1d <<<"$s" | jq -r 'if (.parameters | type) == "object" and (.signature | type) == "string" then .ttl else "thiếu phần" end' 2>&1) || n="không phải JSON"
        expect "câu hỏi của https://$u có chữ ký, dùng được trong (giây)" "$n" "$life"
    done <<<"${HOST}/_check/login 120
${HOST}/_check/contact?form=contact 300
${REL_CONSOLE}/_check/login 120"
    RESUME=

    # ---- the Markdown reading and /llms.txt: the home page names them exactly when they answer, whatever the website's
    # settings. The page is read inside the container, past any copy kept outside
    n=$(has / 'type="text/markdown"') || die "không đọc được trang chủ"
    s=$(rel_answer "https://${HOST}/?format=markdown") || die "không gọi được bản Markdown của trang chủ"
    out=$(rel_answer "https://${HOST}/llms.txt") || die "không gọi được /llms.txt"
    if [ "$n" -ge 1 ]; then
        expect "trang chủ đọc được dạng Markdown (?format=markdown)" "$(head -n 1 <<<"$s")" "200 text/markdown; charset=utf-8"
        expect "bản Markdown đó có nội dung" "$([ "$(sed 1d <<<"$s" | grep -c . || true)" -ge 1 ] && echo 1 || echo 0)" "1"
        expect "/llms.txt" "$(head -n 1 <<<"$out")" "200 text/plain; charset=utf-8"
        expect "/llms.txt mở đầu bằng tên website" "$(sed -n 2p <<<"$out" | grep -c '^# .' || true)" "1"
    else
        note "website $HOST đang không cho công cụ tìm kiếm hoặc AI đọc: hai địa chỉ dưới đây phải là 404. Nếu trong cài đặt SEO hai mục đó đang BẬT thì nhắn AI"
        n=$(head -n 1 <<<"$s"); expect "?format=markdown của trang chủ" "${n%% *}" "404"
        n=$(head -n 1 <<<"$out"); expect "/llms.txt" "${n%% *}" "404"
    fi

    # ---- the content security header, one and in force, on a page a visitor gets
    s=$(curl -s -m 15 -I "https://${HOST}/") || die "không gọi được https://${HOST}/"
    s=$(tr -d '\r' <<<"$s" | grep -i '^content-security-policy:' || true)
    expect "trang chủ: số dòng Content-Security-Policy | số dòng mở đầu bằng default-src 'self'" "$(grep -c . <<<"$s" || true)|$(grep -ciE "^content-security-policy: *default-src 'self';" <<<"$s" || true)" "1|1"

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
    echo "       1. trang chủ: băng chuyển ảnh còn đủ nút trên từng ảnh"
    echo "       2. đăng nhập bằng mật khẩu và mã gửi về email; thử «Quên mật khẩu»: thư tới, đúng ngôn ngữ mình dùng"
    echo "       3. đổi ngôn ngữ ở trang quản trị: vẫn ở trang đang mở, đăng nhập lại vẫn là ngôn ngữ đó"
    echo "       4. website có cài Google hoặc Facebook: đăng nhập và «Liên kết» tài khoản chạy bình thường"
    echo "       5. trang nền tảng: tạo liên kết đăng nhập hỗ trợ mới và mở được"
    echo "       6. gửi thử một biểu mẫu liên hệ: báo đã gửi, liên hệ hiện trong trang quản trị"
    echo "       7. «Menu», danh sách sản phẩm (mở từng ngôn ngữ) và danh sách chờ duyệt mở bình thường"
    echo "       8. đổi vai trò của một thành viên thử: báo ở chuông ghi đủ tên vai trò"
    echo "       9. website có gắn Meta Pixel hoặc TikTok Pixel: chỉ chạy sau khi khách đồng ý quảng cáo ở thanh cookie"
    # the whole file, not since the reload: the old workers may have logged the two last kinds before it
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng lỗi này (nhiều hơn số lúc này là có lỗi mới; hai loại sau có thể có vài dòng từ lúc đang nạp lại):"
    for s in "$REL_GUARD_MSG" 'SlideButtons::forSlide()' 'Undefined array key "clears"'; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$s"))"
    done
    echo "     Sau 10:50 (giờ Việt Nam) lần tới, AI xem lịch mới đã chạy (có dòng DONE, không có FAIL):"
    echo "       docker logs --since 24h ${PREFIX}scheduler 2>&1 | grep -a 'email-reversals:prune'"
    echo "     Chưa làm trong bản này: tìm trong «Thông báo» theo tên vai trò hay màn hình chưa ra các báo cũ (cần lệnh notifications:search-text --all, bước riêng)."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 3c8e9560 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; bảng và cột mới để yên, không ai mất gì."
    note "Thư có mã hoặc liên kết còn trong hàng đợi lúc lùi có thể không gửi được (nằm ở việc nền bị lỗi): người dùng xin lại. Báo ở chuông về đổi vai trò hay xin quyền có thể hiện mã thay cho tên tới khi lên lại."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
