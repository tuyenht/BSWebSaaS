# Release file: prod 6e88b3d4 → 9e3b48cb (main on 25/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/6e88b3d4-9e3b48cb.sh
# Range (`git log 6e88b3d4..9e3b48cb`):
#
# Migrations, three, all before the new code, each in one transaction that gives up after 5 s of waiting for a lock. No row
#   is written, and the one change to a table that exists is a new column:
#   2142 `abuse_reports`, empty: what visitors report about free-trial websites. No row security, on purpose, though it has
#     a site_id: it belongs to the platform, and a website must never read who reported it. app_user adds, reads and
#     deletes, and changes nothing. A deleted website leaves its reports, without its number. Locks sites for a moment
#     (reads go on).
#   2156 one column on `mcp_grants`, code_traded_at, empty for every row and without a rewrite; app_user may change it.
#     Locks that table alone, reads too, for an instant. The old code never names the column.
#   2168 `ai_post_drafts`, empty: posts being written by AI. A website's table: site_id, row security on and forced, one
#     policy. Its rows go with the website, the person or the post. Locks sites, entries and users for a moment (reads go
#     on).
#   The old code runs with each of them there. PgBouncer restarts (about 3 s) after each, and once more in step 7.
#
# Switched off in the code, with no line in the server's settings:
#   - Outside applications working in a website (mcp.connections.enabled). While it is off, or while the two signing keys
#     are missing, every address of it answers 404, the consent page too, before anybody is asked to sign in. The packages
#     were there before this range, and the authorization package's own addresses stay unregistered. What runs all the same:
#     a change of password and a change of the platform's staff look for connections to end; there is none.
#   - Writing a post with AI (bs-ai.write_post.enabled), and a feature of the plan, ai.write_post, off by default too.
#   - The public price page (billing.price_page.enabled): /bang-gia and /en/pricing on the console's host answer 404 with
#     «Bảng giá đang được cập nhật», and ask search engines to stay away. Step 8 uses that page to know the new code
#     answers.
#   Step 0 stops when the server's settings file switches one of the three on, steps 0 and 5 also when the running
#   configuration has the second on. Step 8 reads all three.
# The mail to the owner of a free-trial website paused for want of use goes out only from the daily pass that pauses such
#   websites, trial.idle_pause_enabled, off (steps 0, by the settings file too, and 5 stop when it is on). MAIL_PLATFORM_BULK_PERCENT is 50 when
#   absent and is read for that mail alone.
# The page to report a free-trial website, /bao-lam-dung on the sign-up host: the one new page that no switch closes. It is
#   there when that host is set and the bot check has its keys, sign-up open or not. It answers 404 unless it is given an
#   open website whose plan has the trial line; the footer of such a website links to it. Step 0 prints how many there are
#   (0 at the last read: then nobody can send a report). Once there is one: the visitor picks a reason, may add a text and an
#   e-mail address, and sees a page saying it was sent; no mail goes to them. The report is kept 12 months and mailed to the
#   platform's support address: the one of «Thông tin», else the one in the server's settings. Without either, or without
#   an outbox, it is only kept, and the app log says so. The website's owner is not told.
#
# What visitors see from the reload on:
#   - Products: each website chooses how price, stock and the contact button show. The switch is the stored setting
#     catalog/mode. «Giới thiệu» (also when nothing is stored): as before, no price. «Bán hàng»: price, sale price and stock
#     appear on product pages, cards and lists, and the price is given to search engines. The old code stored that choice
#     and showed no price. So steps 0 and 5 stop when a website has chosen «Bán hàng» (0 at the last read): its prices would
#     appear at the reload without anybody having looked at them. Step 0 keeps the price and button lines of one product
#     page; step 8 says when they differ.
#   - A form with a file field: a frame to drop files in, which refuses a wrong file before the send. A form that requires a
#     CV: the send button looks off until the file and the consent are there, and the page after the send says «Đã nhận hồ
#     sơ của bạn.» Without the script the send itself works as before.
#   - Two block icons are drawn anew, the sliders and the wrench. An empty product list speaks of products.
#   - Lists, tags and product pages send their view to a new address, /_view, and count in the website's views per day. A
#     view sent by another website no longer counts.
#   - The model privacy page no longer says that a website has no tracking tools. A page made before keeps its words:
#     nothing is loaded here. The tracking screen of the admin tells a website whose page still has the sentence.
#   Kept public pages: the purge of every website at the end of the reload in step 7 covers all of it.
#
# What the people of a website see: the page builder (typing on the page, choosing instead of codes, hiding a block, a
#   question before a template goes on a page that has blocks), who else has a page, a post or a product open, why a
#   scheduled post did not go up, which menu items go with a category, the newest activities on «Tổng quan», where a contact
#   came from (the downloaded list has it too), AI for the missing texts of a form and of categories (it uses the plan's AI
#   words).
#   A product somebody else has open can only be read or copied until they close it.
#   An admin tab opened before the reload keeps the old script and gets the new screens: in an editor, the page builder or a
#   form, some buttons may do nothing until the page is loaded again. The list for people says so.
# Two people changing one member's roles take turns. A page above a scheduled page cannot be moved, relinked or restored by
#   somebody who may not publish the scheduled one. A person who comes back to an unfinished sign-up goes on where they
#   were: the newest proof of the address decides how that account signs in, its other sessions end and a password link still
#   out no longer works. Step 0 prints whether sign-up is open (closed at the last read).
#
# Sign-in: setting a new password by the mailed link also counts as a new proof of the address. Somebody given a platform
#   role on the server itself is signed out of their older sessions. After an address is given back to its owner, the
#   password is asked for before a passkey may be used.
#
# Schedule, five jobs more. Their first runs change nothing on a website:
#   billing:reconcile-promotions 03:40 VN: counts again what promotions gave and writes one warning in the app log for each
#     that differs; corrects nothing
#   abuse-reports:digest 08:35 VN: one mail to the support address about reports that had none; no report, no mail. It keeps
#     the time it reached in platform_settings
#   abuse-reports:purge 10:25 VN (reports over 12 months) · ai:purge-drafts 01:48 VN (AI drafts unchanged for 7 days): both
#     tables start empty
#   passport:purge 10:20 VN: codes and tokens of outside applications that ended a week ago; none was ever given
#
# Background work: one Horizon supervisor more, `supervisor-ai`, on its own connection `redis-ai` (the same Valkey, the queue
#   `ai`): the supervisor and one worker at rest, two workers at most, each worker held to 128 MB. Step 8 waits for it.
#   From step 5 until Horizon restarts, an old worker could not run the new kinds of job and mail: a step of an AI post, a
#   paused website, a report and the summary of reports. Nothing queues them then: the first two are switched off, a report
#   needs the new page and a website with the trial line, the summary comes at 08:35. Mails queued by the old code go out by
#   the new one.
#
# Rights: no permission and no role default changes. The engine runs no rbac:sync.
# Packages: no change in composer.lock or pnpm-lock.yaml.
# Restarts in step 7, all by the engine: workers, Horizon, scheduler, PgBouncer.
#
# One-offs: none. No stored data is removed or rewritten. Still not run: `notifications:search-text --all`, the new edition
#   of the AI writing guide, `cms:open-legal-documents`.
# Rollback to 6e88b3d4 (code only; tables and the column stay): possible at any time, with one thing to look at FIRST:
#   - A block hidden in the page builder is stored with `disabled: true`. The old code does not know the mark: it shows such
#     a block to visitors, and the mark is lost when the page is next saved there. Before the rollback, on the new code,
#     `php artisan cms:hidden-blocks` in the app container lists the places and changes nothing. Whoever answers for the
#     website then takes the block out or agrees that it shows. After the rollback this file counts them once more. Going up
#     again hides them again, except where the page was saved meanwhile.
#   - What a website chose for its products (catalog/display) stays stored and unread: no price shows, a hidden product is
#     listed again, the contact button has its standard words.
#   - New choices of a block stay stored, and the old code does not read them: news cards that show their
#     category or excerpt by a choice made in the new builder lose both until going up again.
#   - A saved version with a hidden block, restored on the old code, shows the block. The rollback counts such versions.
#   - A mail of a new kind still queued fails in Horizon and is listed there. A step of an AI post would wait on its own
#     queue, which the old Horizon does not read; that part is off.
#   - The link to report a website answers 404, and reports stay stored. The five new jobs rest. A page still open in a
#     browser may send its view to /_view, which the old code does not know; the visitor sees nothing of it.
#   - Going up again: step 5 asks again whether a website has chosen «Bán hàng», which people may have done after the first
#     time. Then its prices were already shown to visitors once: the website goes back to «Giới thiệu» for the reload, or a
#     file is made that accepts it. The rollback prints how many there are. Nothing else is needed.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:20, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs).
#
# After the release. Step 8 checks: the two tables, the policy, the column, the switches, the session cookie, the new build
#   on both sign-in pages, a page only the new code has, the closed addresses, the content security header, Horizon with its
#   new supervisor, the app log. People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=6e88b3d4b4aedf75f7bc03342c1a625e0b508a3c
TARGET=9e3b48cbb2834b8cd92a2c823b20e1b3f09f5378
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
# content-pack, data: the words of the model privacy page, in the sample site's pack and in the page templates; the engine
# loads neither
DECLARED=(content-pack data migration schedule)
MIGRATIONS=(
    2142_01_01_000000_create_abuse_reports
    2156_01_01_000000_add_code_traded_at_to_mcp_grants
    2168_01_01_000000_create_ai_post_drafts_table
)
declare -gA MIG_OK=(
    [2142_01_01_000000_create_abuse_reports]="one transaction, lock_timeout 5 s: one empty table with its keys, two checks and two indexes; every right of app_user taken back, then the ones it needs given; no row written"
    [2156_01_01_000000_add_code_traded_at_to_mcp_grants]="one transaction, lock_timeout 5 s: one column that may be empty, without a default, so no rewrite of the table; app_user may change it; no row written"
    [2168_01_01_000000_create_ai_post_drafts_table]="one transaction, lock_timeout 5 s: one empty table with its keys, checks and indexes, row security on and forced with its policy, and the rights of app_user; no row written"
)
declare -gA PGB_SKIP=()
SCHEMA_REMOVED_NONE="2168 drops a policy of its own table before creating it: nothing that was there before the release goes"
SCHEDULE_ADDED=(abuse-reports:digest abuse-reports:purge ai:purge-drafts billing:reconcile-promotions passport:purge)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(PRICE_PAGE_ENABLED MCP_CONNECTIONS_ENABLED MAIL_PLATFORM_BULK_PERCENT SIGNUP_REPORTS_PER_IP_PER_HOUR SIGNUP_REPORTS_PER_WEBSITE_PER_DAY SIGNUP_REPORT_MAILS_PER_WEBSITE_PER_DAY)
ONEOFFS=()

# a name this range adds to the admin's script: it proves the new build
REL_MARK=bsEditPresence
BUILD_MARKERS=("resources/js/app.js $REL_MARK" "resources/css/admin-builder.css pb-itab" "resources/css/sf-form.css lead-form__drop")
BUILD_DYNAMIC=(resources/js/admin-edit-presence-strip.js resources/js/sf-lead-files.js resources/js/sf-builder-type.js)

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_PRODUCT=/jig-kiem-tap-lo-vf7   # the product page whose price and button lines are kept in step 0 and compared in step 8
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 6e88b3d4; cơ sở dữ liệu giữ nguyên. TRƯỚC KHI LÙI, nhắn AI chạy lệnh chỉ đọc «php artisan cms:hidden-blocks» trong container app: bản cũ sẽ hiện các khối đang ẩn cho khách xem. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what the migrations create, when it is there already
REL_THERE_SQL="select coalesce(string_agg(x.name, ' ' order by x.name), 'none') from (
    select n as name from unnest(array['abuse_reports', 'ai_post_drafts']) n where to_regclass('public.' || n) is not null
    union all select 'mcp_grants.' || a.attname from pg_attribute a where a.attrelid = 'public.mcp_grants'::regclass and a.attname = 'code_traded_at' and not a.attisdropped) x"
# the policy of ai_post_drafts: name, commands (* all), permissive | the same rule for reading and for writing | the rule
REL_POLICY_SQL="select coalesce((select string_agg(p.polname || ' ' || p.polcmd::text || p.polpermissive::int || '|' || coalesce((pg_get_expr(p.polqual, p.polrelid) = pg_get_expr(p.polwithcheck, p.polrelid))::int::text, '-') || '|' || coalesce(pg_get_expr(p.polqual, p.polrelid), 'none'), ' ; ' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.ai_post_drafts')), 'none')"
REL_POLICY_WANT="ai_post_drafts_site_isolation *1|1|(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)"
# websites that chose to sell: the stored value the code reads; anything else is «Giới thiệu»
REL_SELLING_SQL="select count(*) from site_settings where group_name = 'catalog' and key = 'mode' and value ->> 'value' = 'commerce'"
# open websites whose plan (or own value) grants the trial line: the ones a visitor can report
REL_TRIAL_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.status = 'active' and s.deleted_at is null
    and coalesce((select f.value #>> '{}' from site_features f where f.site_id = s.id and f.feature_key = 'trial.footer_notice'), (select p.value #>> '{}' from plan_features p where p.plan_id = coalesce(s.plan_id, t.plan_id) and p.feature_key = 'trial.footer_notice'), 'false') = 'true'"
# the names of the four switches that a settings file turns on, never a value: written with or without `export`, spaces,
# quotes and a remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(MCP_CONNECTIONS_ENABLED|PRICE_PAGE_ENABLED|AI_WRITE_POST_ENABLED|TRIAL_IDLE_PAUSE_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
s/=#.*$/=/; s/[[:space:]]+#.*$//; s/[[:space:]]+$//; s/^([A-Z_]+)=(["\x27])(.*)\2$/\1=\3/I; /^[A-Z_]+=(\((false|null|empty)\)|false|null|empty|0|)$/Id; s/=.*$//; p'
# rows that hold a hidden block, by the condition of cms:hidden-blocks: texts of pages and posts, changes not yet published,
# shared blocks, a website's own blocks around its lists, posts and products, a category's
REL_HIDDEN_AT="'\$.** ? (@.disabled == true)'"
REL_HIDDEN_SQL="select (select count(*) from entry_translations where jsonb_path_exists(body, $REL_HIDDEN_AT))
    + (select count(*) from entry_drafts where jsonb_path_exists(content, $REL_HIDDEN_AT))
    + (select count(*) from content_block_translations where jsonb_path_exists(body, $REL_HIDDEN_AT))
    + (select count(*) from site_settings where group_name = 'storefront' and key = 'layout_blocks' and jsonb_path_exists(value, $REL_HIDDEN_AT))
    + (select count(*) from taxonomies where jsonb_path_exists(meta, $REL_HIDDEN_AT))"
# versions kept in the history: nobody sees one until it is restored
REL_HIDDEN_KEPT_SQL="select count(*) from entry_revisions where jsonb_path_exists(snapshot, $REL_HIDDEN_AT)"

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
rel_column() { # rel_column <table> <column> <wanted>: type, never empty, default, app_user may read, add and change it
    rel_is "cột $1.$2: kiểu, không để trống, mặc định, quyền đọc, thêm, sửa của app_user (1 có, 0 không)" "select coalesce((select format_type(a.atttypid, a.atttypmod) || ' ' || a.attnotnull::int || ' ' || coalesce(pg_get_expr(d.adbin, d.adrelid), 'none') || ' ' || has_column_privilege('app_user', a.attrelid, a.attnum, 'SELECT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'INSERT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'UPDATE')::int from pg_attribute a left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum where a.attrelid = 'public.$1'::regclass and a.attname = '$2' and not a.attisdropped), 'none')" "$3"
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
rel_horizon_running() { # a supervisor registers a few seconds after a restart: up to 15 tries, 4 s apart
    local i out
    for i in $(seq 1 15); do
        out=$(docker exec "${PREFIX}horizon" php artisan horizon:status 2>&1 || true)
        if grep -qF 'Horizon is running.' <<<"$out"; then echo 1; return 0; fi
        [ "$i" = 15 ] || sleep 4
    done
    echo 0
}
rel_supervisor() { # rel_supervisor <name>: whether Horizon lists it as running; the same patience as above
    local i out
    for i in $(seq 1 15); do
        out=$(docker exec "${PREFIX}horizon" php artisan horizon:supervisors 2>&1 || true)
        if [ "$(grep -cE ":$1 .*running" <<<"$out" || true)" -ge 1 ]; then echo 1; return 0; fi
        [ "$i" = 15 ] || sleep 4
    done
    echo 0
}
rel_logged() { # rel_logged <text>: how many lines of the whole app log hold it
    local n
    n=$(grep -acF -- "$1" "$PROD/storage/logs/laravel.log" || true)
    echo "${n:-không đọc được}"
}
rel_console_code() { # rel_console_code <method> <path>: what a guest gets on the console's host, asked inside the container
    docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X "$1" -H "Host: $REL_CONSOLE" -H 'X-Forwarded-Proto: https' "http://localhost:80$2"
}
rel_offer_lines() { # the lines of price, stock and contact button on one product page, and whether search engines are told a price
    local h
    h=$(page "$REL_PRODUCT") || die "không gọi được trang $REL_PRODUCT"
    grep -E 'class="product__(offer|price|quote)' <<<"$h" | sed -E 's/^ +//' || true
    echo "số dòng báo giá cho máy tìm kiếm: $(grep -cF '"offers"' <<<"$h" || true)"
}
rel_switches() { # steps 0 and 5, while the old code serves: each was judged for the state named here
    local n s
    # proves that no price appears on a website at the reload without its people having seen it
    n=$(rel_count "website đã chọn «Bán hàng»" "$REL_SELLING_SQL") || die "không đếm được website đã chọn «Bán hàng»"
    [ "$n" = 0 ] || die "$n website đã chọn «Bán hàng» trong cài đặt sản phẩm: bản cũ chưa hiện giá, bản mới sẽ hiện giá và tình trạng hàng cho khách ngay khi nạp lại. Website vẫn chạy bản cũ. Người quản lý website đó đổi về «Giới thiệu» trong cài đặt sản phẩm rồi chạy lại từ bước này (lên xong, xem giá đã đúng thì chọn lại «Bán hàng»); hoặc nhắn AI làm tệp khai báo chấp nhận việc hiện giá"
    echo "OK   chưa website nào chọn «Bán hàng»: trang sản phẩm không hiện giá, như trước"
    # proves that nobody can have a post written by AI from the reload on
    s=$(rel_config bs-ai.write_post.enabled) || die "không đọc được bs-ai.write_post.enabled"
    [ "$s" = false ] || die "AI viết bài (bs-ai.write_post.enabled) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt. Website vẫn chạy bản cũ. Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật"
    echo "OK   AI viết bài đang tắt"
    # proves that the new mail to owners of paused trial websites has nothing to send it
    s=$(rel_config trial.idle_pause_enabled) || die "không đọc được trial.idle_pause_enabled"
    [ "$s" = false ] || die "việc tự tạm dừng website dùng thử lâu không ai vào (trial.idle_pause_enabled) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt: từ bản này chủ website nhận thư khi website bị dừng. Website vẫn chạy bản cũ. Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật"
    echo "OK   việc tự tạm dừng website dùng thử đang tắt: không có thư nào gửi đi vì việc đó"
    # names only, never a value. The file is read itself, since a line added after the last reload is not in the
    # configuration the old code runs on, and step 7 would switch it on
    s=$(sed -nE "$REL_ENV_ON" "$PROD/.env" | paste -sd' ') || die "không đọc được tên các khóa trong .env"
    [ -z "$s" ] || die ".env trên máy chủ có dòng $s không phải false, 0 hay để trống, trong khi bản này được duyệt cho lúc các phần đó tắt. Website vẫn chạy bản cũ. Anh bỏ dòng đó khỏi .env rồi chạy lại từ bước này; hoặc nhắn AI làm tệp khai báo cho lúc nó bật"
    echo "OK   kết nối ứng dụng ngoài, trang bảng giá, AI viết bài và việc tự tạm dừng website dùng thử sẽ tắt (.env không bật phần nào)"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Bản này không sửa và không xoá dữ liệu nào đang có: hai bảng mới và một cột mới, đều trống"
        note "Từ bước 5 tới lúc nạp lại ở bước 7: worker cũ vẽ tiếp giao diện cũ; chỉ còn một hai giây ngay trước lúc nạp lại trang có thể lỗi"
        note "!! Không chạy lúc 03:10–05:20, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_switches   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
}

rel_nothing_there() { # IF NOT EXISTS would keep a table or a column of the same name, whatever its shape
    rel_is "chưa có bảng hay cột nào mà bản này tạo" "$REL_THERE_SQL" "none"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n s
    # a resume from step 0 after the migrations finds their work there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; fi
    rel_switches
    n=$(rel_count "chỗ có khối mang dấu ẩn" "$REL_HIDDEN_SQL") || die "không đếm được chỗ có khối mang dấu ẩn"
    note "chỗ có khối mang dấu ẩn (bản cũ vẫn hiện, bản mới ẩn khỏi trang; lên lần đầu thì là 0, vì bản cũ không ghi dấu này): $n"
    [ "$n" = 0 ] || note "!! các khối đó sẽ ẩn khỏi trang ngay khi nạp lại ở bước 7; nhắn AI xem lại các chỗ đó sau khi lên xong"
    s=$(rel_config signup.enabled) || die "không đọc được signup.enabled"
    note "khách tự đăng ký (signup.enabled; false là đang đóng): ${s:-không đọc được}"
    n=$(rel_count "website có dòng dùng thử" "$REL_TRIAL_SQL") || die "không đếm được website có dòng dùng thử"
    note "website có dòng dùng thử ở chân trang: $n (0: chưa ai gửi báo cáo lạm dụng được). Từ bản này, dòng đó có thêm liên kết «Báo lạm dụng» khi trang đăng ký có tên miền và khóa chống máy tự động"
    [ "$n" = 0 ] || note "!! xem «Cài đặt» › «Thông tin» của trang nền tảng đã có email hỗ trợ chưa: báo cáo của khách được gửi tới đó (để trống thì gửi tới địa chỉ trong cài đặt máy chủ)"
    s=$(rel_offer_lines) || die "không đọc được trang $REL_PRODUCT"
    printf '%s\n' "$s" > "$STATE/product-lines"
    note "dòng giá và nút liên hệ của $REL_PRODUCT trước khi lên (bước 8 so lại):"
    sed 's/^/       | /' "$STATE/product-lines"
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_check() { # step 3, after the dump, right before the first migration
    rel_nothing_there
}

release_schema() { # what the migrations leave: step 4, right after them (old code serving), and again in the smoke
    # no row security on purpose: it is the platform's, a website must not read who reported it
    rel_table abuse_reports '00|1|DELETE,INSERT,SELECT|none|0|5/5|4/4|10'
    rel_table ai_post_drafts '11|1|DELETE,INSERT,SELECT,UPDATE|none|0|10/10|6/6|20'
    rel_is "bảng ai_post_drafts chỉ cho thấy và ghi dòng của website đang mở" "$REL_POLICY_SQL" "$REL_POLICY_WANT"
    rel_is "app_user thêm được dòng vào abuse_reports và ai_post_drafts (quyền trên bộ đếm số)" "select has_sequence_privilege('app_user', pg_get_serial_sequence('abuse_reports', 'id'), 'USAGE')::int || '|' || has_sequence_privilege('app_user', pg_get_serial_sequence('ai_post_drafts', 'id'), 'USAGE')::int" "1|1"
    rel_column mcp_grants code_traded_at 'timestamp with time zone 0 none 111'
    rel_table mcp_grants '11|1|INSERT,SELECT|scopes,last_used_at,revoked_at,revoked_by_id,code_traded_at|0|9/9|4/4|11'
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u x
    release_schema

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file. Step 7 cures it, and an answer of the old code below too
    RESUME=7
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # the switches as the new code reads them
    for x in mcp.connections.enabled billing.price_page.enabled bs-ai.write_post.enabled trial.idle_pause_enabled; do
        s=$(rel_config "$x") || die "không đọc được $x"
        [ "$s" = false ] || die "$x là '${s:-không đọc được}', phải là false: phần này chưa được duyệt để mở. Nhắn AI ngay: anh quyết tắt trong .env (theo sổ tay deploy) rồi chạy lại từ bước 7. $REL_BACK"
        echo "OK   đang tắt: $x"
    done
    # a page only the new code has: closed, with words of its own; the old code answers 404 without them
    for x in '/bang-gia|Bảng giá đang được cập nhật' '/en/pricing|Pricing is being updated'; do
        s=$(curl -s -m 15 -w '\n%{http_code}' "https://${REL_CONSOLE}${x%%|*}") || die "không gọi được https://${REL_CONSOLE}${x%%|*}"
        expect "https://${REL_CONSOLE}${x%%|*}, trang chỉ code mới có, đang đóng (mã | có câu của trang)" "${s##*$'\n'}|$([ "$(grep -cF -- "${x#*|}" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "404|1"
    done
    RESUME=
    # every address of the part for outside applications, and the package's own sign-in address, for a guest
    for x in 'GET /.well-known/oauth-authorization-server' 'GET /.well-known/oauth-protected-resource/mcp/sites/01ARZ3NDEKTSV4RRFFQ69G5FAV' 'GET /mcp/oauth/authorize' \
        'POST /mcp/oauth/register' 'POST /mcp/oauth/token' 'POST /mcp/sites/01ARZ3NDEKTSV4RRFFQ69G5FAV' 'GET /oauth/authorize'; do
        s=$(rel_console_code "${x%% *}" "${x#* }") || die "không gọi được ${x#* } trên trang nền tảng"
        expect "kết nối ứng dụng ngoài đang đóng: $x" "$s" "404"
    done
    # the content security header, one and in force, on a page a visitor gets
    s=$(curl -s -m 15 -I "https://${HOST}/") || die "không gọi được https://${HOST}/"
    s=$(tr -d '\r' <<<"$s" | grep -i '^content-security-policy:' || true)
    expect "trang chủ: số dòng Content-Security-Policy | số dòng mở đầu bằng default-src 'self'" "$(grep -c . <<<"$s" || true)|$(grep -ciE "^content-security-policy: *default-src 'self';" <<<"$s" || true)" "1|1"
    # a product edited meanwhile, or a website that chose to show prices since, differs rightly: said, never a stop
    s=$(rel_offer_lines) || die "không đọc được trang $REL_PRODUCT"
    if [ ! -s "$STATE/product-lines" ]; then note "không còn dòng giá của $REL_PRODUCT trước khi lên để so"
    elif [ "$s" = "$(cat "$STATE/product-lines")" ]; then echo "OK   $REL_PRODUCT: dòng giá và nút liên hệ giống hệt trước khi lên"
    else printf 'LƯU Ý dòng giá hoặc nút liên hệ của %s khác trước khi lên. Trước:\n%s\nBây giờ:\n%s\nNếu không ai vừa sửa sản phẩm hay cài đặt sản phẩm thì nhắn AI.\n' "$REL_PRODUCT" "$(cat "$STATE/product-lines")" "$s"; fi
    n=$(rel_count "website đã chọn «Bán hàng»" "$REL_SELLING_SQL") || die "không đếm được website đã chọn «Bán hàng»"
    note "website đang chọn «Bán hàng» (hiện giá cho khách): $n"

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    n=$(rel_supervisor supervisor-ai)
    if [ "$n" != 1 ]; then
        RESUME=7
        die "sau một phút Horizon chưa có nhóm xử lý mới supervisor-ai. Website vẫn chạy, và chưa việc nào phải chờ nhóm này vì AI viết bài đang tắt. Chạy lại từ bước 7 sẽ khởi động lại Horizon; vẫn vậy thì nhắn AI"
    fi
    echo "OK   Horizon có nhóm xử lý mới supervisor-ai đang chạy"
    # the name is read as text: a payload may hold characters that a jsonb cast refuses
    s=$(q "select coalesce(string_agg(x.name || '=' || x.n, ' ' order by x.name), '0') from (select coalesce(substring(payload from '\"displayName\":\"([^\"]*)\"'), '?') as name, count(*) as n from failed_jobs where failed_at >= '$(cat "$STATE/t7")' group by 1) x") || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc nạp lại (khác 0: nhắn AI xem trong Horizon): $s"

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
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó, nhất là trang soạn bài, trình dựng trang và biểu mẫu (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. trình dựng trang, trên một trang nháp: bấm vào chữ trên trang rồi gõ; ẩn một khối, xem thử thấy khối không còn, rồi cho hiện lại; chọn một mẫu trang khi trang đã có khối thì được hỏi trước"
    echo "       2. mở cùng một bài ở hai tài khoản: mỗi bên thấy bên kia đang sửa; một bên lưu thì bên kia được báo"
    echo "       3. danh sách sản phẩm: sản phẩm người khác đang mở có ghi ai đang mở, và chỉ xem hoặc sao chép được"
    echo "       4. cài đặt sản phẩm: đang là «Giới thiệu», trang sản phẩm không có giá, nút liên hệ như cũ. Chọn «Bán hàng» là giá hiện ra cho khách ngay: chỉ chọn khi giá đã đúng"
    echo "       5. chuyên mục: mở hộp xoá một chuyên mục đang có trong menu (không cần xoá), hộp nói mục menu nào sẽ mất"
    echo "       6. biểu mẫu có ô tệp, trên điện thoại, nếu website có: chọn sai loại tệp thì được báo ngay, chọn đúng thì gửi được. Biểu mẫu bắt buộc có CV: nút gửi mờ tới khi có tệp và đồng ý, gửi xong hiện «Đã nhận hồ sơ của bạn.»"
    echo "       7. mở một liên hệ: có phần khách đến từ đâu; tệp danh sách tải về cũng có"
    echo "       8. «Tổng quan» có các hoạt động mới nhất; trang mã theo dõi nhắc khi trang chính sách bảo mật còn ghi là không dùng công cụ theo dõi"
    echo "       9. thành viên: đổi vai trò một người rồi «Hoàn tác»"
    echo "      10. trang chủ trên điện thoại và máy tính: biểu tượng của các khối vẫn đúng (hai hình thanh trượt và cờ lê được vẽ lại)"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "$REL_GUARD_MSG" 'The request ended in a fault' 'Scheduled background command failed' 'The work for website'; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$s"))"
    done
    echo "     Khi năm lịch mới đã qua đủ một ngày (sau 10:55 giờ Việt Nam hôm sau), AI xem chúng đã chạy (có dòng DONE, không có FAIL):"
    echo "       docker logs --since 26h ${PREFIX}scheduler 2>&1 | grep -aE 'abuse-reports:|ai:purge-drafts|billing:reconcile-promotions|passport:purge' | tail -n 10"
    echo "     Đang tắt, chờ anh quyết mới bật: kết nối ứng dụng ngoài, AI viết bài, trang bảng giá, việc tự tạm dừng website dùng thử (kèm thư báo chủ website)."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 6e88b3d4 back
    local forward='"dump", rồi với "5"' n
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    n=$(q "$REL_HIDDEN_SQL") || n=
    if [ "$n" = 0 ]; then note "Không có khối nào đang ẩn trong trình dựng trang: khách không thấy thêm gì."
    else printf 'LƯU Ý %s chỗ có khối đã được ẩn trong trình dựng trang: bản cũ HIỆN các khối đó nếu trang đang mở cho khách, và lưu trang ở bản cũ là mất dấu ẩn. Nhắn AI ngay: tìm các chỗ đó để gỡ khối, hoặc lên lại.\n' "${n:-Không đếm được}"; fi
    n=$(q "$REL_HIDDEN_KEPT_SQL") || n=
    [ "$n" = 0 ] || printf 'LƯU Ý %s bản lưu trong lịch sử có khối đã ẩn: khôi phục một bản như vậy ở bản cũ thì khối hiện ra.\n' "${n:-Không đếm được}"
    note "Thẻ tin được chọn hiện tên chuyên mục hoặc đoạn tóm tắt trong trình dựng trang mới sẽ mất cả hai cho tới khi lên lại."
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; hai bảng và cột mới để yên: bản cũ không đọc tới."
    note "Cách hiện giá, tồn kho và chữ trên nút liên hệ mà website đã chọn vẫn được giữ, nhưng bản cũ không dùng: không hiện giá, nút có chữ mặc định, sản phẩm hết hàng đã giấu lại hiện trong danh sách."
    note "Thư báo lạm dụng còn trong hàng đợi thì không gửi được (Horizon ghi là lỗi); báo cáo đã nhận vẫn được giữ."
    note "Năm lịch chạy mới nghỉ tới khi lên lại."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    n=$(q "$REL_SELLING_SQL") || n=
    [ "$n" = 0 ] || printf 'LƯU Ý %s website đang chọn «Bán hàng»: bước 5 khi lên lại sẽ dừng vì các website này. Trước khi lên lại, đổi tạm về «Giới thiệu» hoặc nhắn AI làm tệp khai báo chấp nhận.\n' "${n:-Không đếm được}"
    note "Lên lại: chạy dòng tmux với $forward."
}
