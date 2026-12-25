# Release file: prod 306e194c → 4c88075f (main). Two migrations, no one-off command; the engine (scripts/deploy/deploy.sh) does
# every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/306e194c-4c88075f.sh
# Range (`git log 306e194c..4c88075f`): #2183, #2348, #2327, #2350, #2345, #2352, #2354, #2355, #2206, #2359, #2236, #2360,
#   #2361, and the last release file (#2357).
#
# Migrations (step 4, the old code serving; it reads neither of the two):
#   2158 one index of import_items by website and id. Outside a transaction, built CONCURRENTLY: the table stays readable and
#        writable. It is empty on prod (25/12).
#   2191 the empty table ai_text_runs: what AI does to a text that is there already. Its foreign keys take a short lock on
#        sites, users, entries and ai_post_drafts; the wait for it ends after 5 s, and the step can then be run again.
#   No column of an existing table changes, no row is written. PgBouncer is restarted after 2191, as the engine's rule asks
#   for a new table; not after 2158, which only builds an index (step 4 stops if a column changed all the same).
#
# No change of rights, no scheduled job added or moved, no new name in the settings file, no change in composer.lock or
#   pnpm-lock.yaml. The nightly `ai:purge-drafts` clears the new table too.
#   config/horizon.php lets the queue `ai` grow to three workers (two before). At rest it keeps one, and nothing fills that
#   queue while the parts of AI below are off, so the memory in use stays as it is.
#
# Two more classes to declare, neither of which changes anything stored:
#   sanitizer: RichTextSanitizer gets one more, narrower kind (`simple`: paragraphs, lists, links, quotes, small headings) for
#     the text of two blocks. The kinds that were there keep their lists. Step 7 runs `cms:resanitize-bodies --dry-run`, which
#     writes nothing, and prints how many stored texts the new code would write in another way.
#   schedule: a comment of routes/console.php; the list of jobs is the same, and step 8 compares it.
#
# The part to watch: the text of the blocks «Giới thiệu (ảnh + chữ)» and «Văn bản (đơn giản)» of the page builder. The new code
#   stores it as one formatted text (`html`); the old code reads the older list of paragraphs only. The release itself rewrites
#   none. But the first save that changes anything in the blocks of a page or a shared block stores EVERY such block of it in
#   the new form, the ones nobody touched too. So does any save of a category's blocks, and any change of a live page that is
#   kept waiting for approval, its title alone included. Visitors read the same words on the new code; in «Giới thiệu» a line
#   break typed inside a paragraph now shows as one, and empty paragraphs go. See the rollback below.
#   Between the change of the files in step 5 and the reload in step 7, about half a minute, a worker of the old code may read
#   a class of the new one for the first time: an action of the admin screens, a form or a background job may then answer with
#   an error; in the last second or two before the reload any page may. Done again after the reload, it works.
#
# What visitors see from the reload on (the purge of every website at the end of the reload in step 7 covers kept pages):
#   - A phone takes a picture 768 pixels wide where it took the one of 960. The picture server gives that width already;
#     step 0 asks it for a picture of the front page at that width and stops when it refuses, step 8 asks again.
#   - A list of products holds only products written in the language of the page, with names and links in it. On a website with
#     one language the lists stay as they were, unless a product has no name or no address in it. Post lists are as before.
#   - A picture beside a text may have another shape and other corners, once somebody chooses them. What a screen reader says
#     of it is the picture's own description in the library, and the block's heading only when there is none.
#
# What the people of a website see:
#   - The page builder: one editor for the text of a block, with bold, italic, links and lists. A form left open across the
#     release says «chưa lưu» once. The code of a page copied before has to be copied again.
#   - The list a button chooses its page from holds only pages visitors can open. A button that leads elsewhere keeps its link.
#   - A page left open while its website is paused says so in a box and keeps what was typed.
#   - After a save, three editors (plan, shared block, category blocks) no longer ask about unsaved changes on the way out.
#   - «Gói & mức dùng»: the website's own people who may open the page can send a request for more AI words, «Liên hệ để mua
#     thêm». It is real at once: the platform's staff get a notice. They answer it on the new tab «Yêu cầu mua thêm» of the
#     console's page about AI.
#   - «Thanh toán & hóa đơn» of a website: on the menu only for a website that has an order (none on prod, 25/12) or once
#     customers may open one themselves.
#
# Switched off, and it stays off:
#   - customers opening an order themselves (platform_settings billing/checkout_enabled);
#   - writing a post with AI (bs-ai.write_post.enabled), with its new choice to learn how the website writes;
#   - rewriting a text with AI and the check that goes with it (bs-ai.rewrite.enabled, bs-ai.check.enabled): the runs of 2191
#     are server code that no screen calls yet;
#   - connecting Claude Code to a website (mcp.connections.enabled), with its two new questions;
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on, or when the settings file would switch one on at the reload. Step 8 reads them
#   all again.
#
# Background work: two new kinds of job, a step of a run over a text and the save of a customer's invoice details. The first
#   belongs to a part that is off; the second is queued only by staff who may answer for a website's billing, until customers
#   may open orders themselves. No other queued class changes its stored form, so what the old code left in the queue is read
#   by the new code.
#
# Rollback to 306e194c (code only; the table and the index stay), possible at any time, with one thing to look at FIRST:
#   - On the old code a block «Giới thiệu (ảnh + chữ)» or «Văn bản (đơn giản)» shows NO text to visitors when its page was
#     saved on the new code with any change to its blocks, whether that block was touched or not. The text stays stored, and
#     going up again shows it, unless the page was saved on the old code meanwhile. Before the rollback an AI session counts
#     these places and names the pages (REL_TEXT_SQL, read-only); who answers for the website then decides. This file counts
#     them in step 0 and after the rollback.
#   - A block of these two copied on the new code (a copy is kept for a day) and pasted on the old one has no text either.
#   - A saved version with such a block, restored on the old code, shows no text either. The rollback counts such versions.
#   - The shape and corners of a picture stay stored; the old code draws the usual ones.
#   - A request for more AI already sent stays stored and open. The old code has no page that shows it.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 cuts off a job that is running, and the next night goes on with what is left.
#
# After the release. Step 8 checks: the table, its policy and the index, the session cookie, the new build on both sign-in
#   pages, an address only the new code has, the switches, Horizon, the failed jobs, the app log, the cards of six lists by
#   their links and order, and a picture of the new width.
#   By hand, read-only: `catalog:sync-routes` without `--apply` says whether a product lacks an address.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=306e194caa689e46cc95e5ac0159d784d85da117
TARGET=4c88075f5c7b92d8bc00b7b43f8abd7f129f43a9
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(migration sanitizer schedule)
MIGRATIONS=(
    2158_01_01_000000_index_import_items_by_site_and_id
    2191_01_01_000000_create_ai_text_runs_table
)
declare -gA MIG_OK=(
    [2158_01_01_000000_index_import_items_by_site_and_id]="one index of import_items built CONCURRENTLY; it drops only an invalid index of its own name; no column and no row changes"
    [2191_01_01_000000_create_ai_text_runs_table]="one transaction, lock_timeout 5 s: one empty table with its keys, checks and indexes, row security on and forced with its policy, and the rights of app_user; no row written"
)
declare -gA MIG_NOTX_OK=(
    [2158_01_01_000000_index_import_items_by_site_and_id]="CREATE INDEX CONCURRENTLY cannot run inside a transaction; the file builds that one index and changes no column, and run again it builds a half-made one anew"
)
declare -gA PGB_SKIP=(
    [2158_01_01_000000_index_import_items_by_site_and_id]="index only, no column change: no kept plan goes stale"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2158 drops only an invalid index it may have left itself, 2191 a policy of its own table before creating it: nothing that was there before the release goes"
ONEOFFS_PRE=()
ONEOFFS=()

REL_MARK=bsSiteClosed     # a name this range adds to the admin's script (the box of a paused website)
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/js/app.js $REL_MARK" "resources/css/sf-about.css about__text")

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 306e194c; cơ sở dữ liệu giữ nguyên. TRƯỚC KHI LÙI, nhắn AI đếm các trang có khối «Giới thiệu» hay «Văn bản» đã được sửa phần khối và lưu ở bản mới: bản cũ KHÔNG hiện chữ của các khối đó cho khách, kể cả khối không ai động tới. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# what the migrations create, when it is there already
REL_THERE_SQL="select coalesce(string_agg(n, ' ' order by n), 'none') from unnest(array['ai_text_runs', 'import_items_site_id_id_index']) n where to_regclass('public.' || n) is not null"
# the policy of ai_text_runs: name, commands (* all), permissive | the same rule for reading and for writing | the rule
REL_POLICY_SQL="select coalesce((select string_agg(p.polname || ' ' || p.polcmd::text || p.polpermissive::int || '|' || coalesce((pg_get_expr(p.polqual, p.polrelid) = pg_get_expr(p.polwithcheck, p.polrelid))::int::text, '-') || '|' || coalesce(pg_get_expr(p.polqual, p.polrelid), 'none') || '|' || (p.polroles = '{0}')::int, ' ; ' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.ai_text_runs')), 'none')"
REL_POLICY_WANT="ai_text_runs_site_isolation *1|1|(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)|1"
# the index of import_items: valid, ready, live | what it is
REL_INDEX_SQL="select coalesce((select x.indisvalid::int::text || x.indisready::int || x.indislive::int || '|' || pg_get_indexdef(x.indexrelid) from pg_index x where x.indexrelid = to_regclass('public.import_items_site_id_id_index')), 'none')"
REL_INDEX_WANT='111|CREATE INDEX import_items_site_id_id_index ON public.import_items USING btree (site_id, id)'
# rows whose «Giới thiệu» or «Văn bản» block holds its text in the new form, which the old code does not print: texts of
# pages and posts, changes not yet published, shared blocks, a website's own blocks around its lists, a category's
REL_TEXT_AT="'\$.** ? ((@.type == \"richtext\" || @.type == \"about\") && exists(@.props.html))'"
REL_TEXT_SQL="select (select count(*) from entry_translations where jsonb_path_exists(body, $REL_TEXT_AT))
    + (select count(*) from entry_drafts where jsonb_path_exists(content, $REL_TEXT_AT))
    + (select count(*) from content_block_translations where jsonb_path_exists(body, $REL_TEXT_AT))
    + (select count(*) from site_settings where group_name = 'storefront' and key = 'layout_blocks' and jsonb_path_exists(value, $REL_TEXT_AT))
    + (select count(*) from taxonomies where jsonb_path_exists(meta, $REL_TEXT_AT))"
# versions kept in the history: nobody sees one until it is restored
REL_TEXT_KEPT_SQL="select count(*) from entry_revisions where jsonb_path_exists(snapshot, $REL_TEXT_AT)"
# the names of the switches that a settings file turns on, never a value: written with or without `export`, spaces, quotes and
# a remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(AI_WRITE_POST_ENABLED|AI_REWRITE_ENABLED|AI_CHECK_ENABLED|MCP_CONNECTIONS_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
s/=#.*$/=/; s/[[:space:]]+#.*$//; s/[[:space:]]+$//; s/^([A-Z_]+)=(["\x27])(.*)\2$/\1=\3/I; /^[A-Z_]+=(\((false|null|empty)\)|false|null|empty|0|)$/Id; s/=.*$//; p'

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
rel_logged_before() { # rel_logged_before <text>: the same count as step 0 wrote it down
    local n
    n=$(awk -F '\t' -v s="$1" '$2 == s { print $1 }' "$STATE/log-before" || true)
    echo "${n:-không ghi}"
}
rel_times() { # rel_times <text> <log>: when the last five of those lines were written, never what they say
    echo "     giờ của các dòng đó (UTC, tối đa 5 dòng cuối):"
    LC_ALL=C sed -nE "s/^\[([0-9-]{10} [0-9:]{8})\].*$1.*/     \1/p" <<<"$2" | tail -n 5
}
rel_inside() { # rel_inside <host> <path> <what>: asked at the app itself, inside its container, as a request over https for that
    # name. Neither Cloudflare nor a browser is between, so no kept answer. <what>: status = the status and where a redirect
    # leads; body = the text
    local w=(-w '%{http_code} %{redirect_url}' -o /dev/null)
    [ "$3" = status ] || w=()
    docker exec "${PREFIX}app" curl -s -m 10 "${w[@]}" -H "Host: $1" -H 'X-Forwarded-Proto: https' "http://localhost:80$2"
}
rel_guest() { # rel_guest <path>: what a guest gets on the website's host: the status and, for a redirect, the path it leads to
    local s
    s=$(rel_inside "$HOST" "$1" status) || return 1
    sed -E 's#^([0-9]+) https?://[^/]*#\1 #; s# *$##' <<<"$s"
}
rel_switches() { # rel_switches <what a stop says>: parts of the platform that are off, as the code in service reads them
    local n s x back=$1
    n=$(rel_count "công tắc cho khách tự đặt đơn" "$REL_CHECKOUT_SQL") || die "không đọc được công tắc cho khách tự đặt đơn"
    [ "$n" = 0 ] || die "công tắc cho khách tự đặt đơn thanh toán đang BẬT, trong khi bản này được duyệt cho lúc nó tắt. $back"
    echo "OK   đang tắt: khách tự đặt đơn thanh toán"
    for x in 'bs-ai.write_post.enabled|AI viết bài' 'bs-ai.rewrite.enabled|AI viết lại đoạn văn' 'bs-ai.check.enabled|AI soát chữ' 'mcp.connections.enabled|kết nối Claude Code với website' 'tenancy.writes_by_plan|chỉ xem khi gói không có tính năng'; do
        s=$(rel_config "${x%%|*}") || die "không đọc được ${x%%|*}"
        [ "$s" = false ] || die "${x#*|} (${x%%|*}) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt. $back"
        echo "OK   đang tắt: ${x#*|}"
    done
}
rel_before() { # steps 0 and 5, while the old code serves: a stop here leaves the website as it was
    local s old='Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật'
    rel_switches "$old"
    # names only, never a value. The file is read itself, since a line added after the last reload is not in the
    # configuration the old code runs on, and step 7 would switch it on
    s=$(sed -nE "$REL_ENV_ON" "$PROD/.env" | paste -sd' ') || die "không đọc được tên các khóa trong .env"
    [ -z "$s" ] || die ".env trên máy chủ có dòng $s không phải false, 0 hay để trống, trong khi bản này được duyệt cho lúc phần đó tắt. Website vẫn chạy bản cũ. Anh bỏ dòng đó khỏi .env rồi chạy lại từ bước này; hoặc nhắn AI làm tệp khai báo cho lúc nó bật"
    echo "OK   AI viết bài, AI viết lại đoạn văn, AI soát chữ và kết nối Claude Code sẽ vẫn tắt (.env không bật)"
}
rel_lists() { # the pages of the website that show lists, each with the address of every card (post, project, product), in the
    # order of the page, asked inside the server
    local p s
    for p in / /san-pham /tin-tuc /du-an /tuyen-dung /nang-luc; do
        s=$(rel_inside "$HOST" "$p" body) || die "không gọi được $HOST$p trong máy chủ"
        s=$(tr '\n' ' ' <<<"$s" | sed 's/<article/\n&/g' | sed -n '/^<article/s/href="/\n&/p' | grep '^href=' | cut -d'"' -f2 | paste -sd' ' || true)
        printf '%s: %s\n' "$p" "$s"
    done
}
rel_counts() { # rel_counts <what rel_lists wrote>: the same as numbers, "/ 24; /tin-tuc 8"
    awk '{ sub(/:$/, "", $1); printf "%s%s %d", (NR > 1 ? "; " : ""), $1, NF - 1 }' <<<"$1"
}
rel_nothing_there() { # IF NOT EXISTS would keep a table or an index of the same name, whatever its shape
    rel_is "chưa có bảng hay chỉ mục nào mà bản này tạo" "$REL_THERE_SQL" "none"
}
rel_picture() { # a picture of the front page at the width phones take on the new code; $1 = the width that page offers now:
    # 960 in step 0, where a refusal stops the release before anything changes, and 768 in step 8
    local s u i
    s=$(rel_inside "$HOST" / body) || die "không gọi được $HOST/ trong máy chủ"
    u=$(grep -m 1 -oE "https?://[^\" ,]*[?&;]w=$1" <<<"$s" || true)
    u=${u%%$'\n'*}
    if [ -z "$u" ]; then
        if [ "$1" = 960 ]; then note "trang chủ $HOST không có ảnh nào đủ rộng: bước 8 không thử ảnh cho điện thoại"; rm -f "$STATE/picture-ok"; return 0; fi
        if [ ! -s "$STATE/picture-ok" ]; then note "trang chủ $HOST không có ảnh nào đủ rộng từ trước khi lên: không thử ảnh cho điện thoại"; return 0; fi
        die "trang chủ $HOST trước khi lên có ảnh rộng, nay không có cỡ 768 cho điện thoại: có thể trang vừa được sửa, hoặc bản mới chưa vẽ cỡ này. Nhắn AI ngay. $REL_BACK"
    fi
    u=${u%w=*}w=768
    for i in 1 2 3; do   # one lost answer on the way is no fault of the release
        s=$(curl -s -m 15 -o /dev/null -w '%{http_code} %{content_type}' "$u" || true)
        case "$s" in '200 image/'*) break ;; esac
        [ "$i" = 3 ] || sleep 5
    done
    case "$s" in
        '200 image/'*) echo "OK   máy chủ ảnh trả ảnh trang chủ ở cỡ 768 cho điện thoại: $s"; echo "$u" > "$STATE/picture-ok" ;;
        *) [ "$1" = 960 ] && die "máy chủ ảnh chưa trả cỡ 768 (trả '$s' cho $u): bản mới sẽ làm điện thoại mất ảnh. Lần chạy này chưa đổi gì; nhắn AI."
            die "ảnh cỡ 768 của trang chủ trả '$s', cần 200 và là ảnh ($u): điện thoại có thể không thấy ảnh. Nhắn AI ngay. $REL_BACK" ;;
    esac
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Bản này không sửa và không xoá dữ liệu nào đang có: một bảng mới, trống, và một chỉ mục"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (khoảng nửa phút): ai đăng bài, dịch bằng AI, gửi biểu mẫu hay làm việc khác trong trang quản trị có thể gặp báo lỗi, một việc nền có thể lỗi; riêng một hai giây ngay trước lúc nạp lại, trang nào cũng có thể lỗi. Làm lại sau khi nạp xong là được; bước 8 đếm việc nền bị lỗi"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_before   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n s
    # a resume from step 0 after the migrations finds their work there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; fi
    rel_before
    n=$(rel_count "khối chữ ở dạng mới" "$REL_TEXT_SQL") || die "không đếm được khối chữ ở dạng mới"
    note "chỗ có khối «Giới thiệu» hoặc «Văn bản» ở dạng mới (lên lần đầu thì là 0; khác 0 mà bản cũ đang chạy là chữ của khối đó không hiện, bản mới sẽ hiện lại): $n"
    rel_cookies
    rel_picture 960
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    s=$(rel_lists) || die "không đọc được các danh sách"
    printf '%s\n' "$s" > "$STATE/lists-before"
    note "số thẻ (bài, dự án, sản phẩm) trên các trang có danh sách lúc này: $(rel_counts "$s")"
    for s in "${REL_LINES[@]}"; do printf '%s\t%s\n' "$(rel_logged "$s")" "$s"; done > "$STATE/log-before"
    note "các loại dòng đã có trong nhật ký app trước khi lên (bước 8 so với số này):"
    sed 's/^/       /' "$STATE/log-before"
    s=$(rel_logged_before "$REL_GUARD_MSG")
    [ "$s" = 0 ] || printf 'LƯU Ý đã có dòng «%s» trước khi lên (%s): lỗi có từ trước, nhắn AI trước khi chạy tiếp.\n' "$REL_GUARD_MSG" "$s"
}

release_check() { # step 3, after the dump, right before the first migration
    rel_nothing_there
}

release_schema() { # what the migrations leave: step 4, right after them (old code serving), and again in the smoke
    rel_table ai_text_runs '11|1|DELETE,INSERT,SELECT,UPDATE|none|0|14/14|7/7|21'
    rel_is "bảng ai_text_runs chỉ cho thấy và ghi dòng của website đang mở" "$REL_POLICY_SQL" "$REL_POLICY_WANT"
    rel_is "app_user thêm được dòng vào ai_text_runs (quyền trên bộ đếm số)" "select has_sequence_privilege('app_user', pg_get_serial_sequence('ai_text_runs', 'id'), 'USAGE')::int" "1"
    rel_is "chỉ mục của import_items: dùng được | đúng cột" "$REL_INDEX_SQL" "$REL_INDEX_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u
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
    # an address only the new code has: a guest is sent to sign in; the old code answers 404
    s=$(rel_guest /admin/settings/billing) || die "không gọi được /admin/settings/billing của $HOST"
    expect "«Thanh toán & hóa đơn» của website chuyển khách sang đăng nhập (code cũ trả 404)" "$s" "302 /admin/login"
    rel_switches "Bản mới đang phục vụ. Nhắn AI ngay. $REL_BACK"
    RESUME=

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    # From the end of step 3 on: the workers of the old code still run while the files change in step 5. The engine writes
    # that moment in the machine's own time, without a zone; failed_at is UTC without a zone, and so is the moment asked here
    u=
    if [ -s "$STATE/s3-ok" ]; then u=$(date -d "$(cat "$STATE/s3-ok")" +%s) && u=$(date -u -d "@$u" '+%F %T') || u=; fi
    [ -n "$u" ] || u=$(date -u -d "$(cat "$STATE/t7")" '+%F %T') || die "không đọc được giờ nạp lại"
    # the name is read as text: a payload may hold characters that a jsonb cast refuses
    s=$(q "select coalesce(string_agg(x.name || '=' || x.n, ' ' order by x.name), '0') from (select coalesce(substring(payload from '\"displayName\":\"([^\"]*)\"'), '?') as name, count(*) as n from failed_jobs where failed_at >= '$u' group by 1) x") || die "không đếm được việc nền bị lỗi"
    [ -n "$s" ] || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc sao lưu xong, $u giờ UTC (khác 0: nhắn AI xem trong Horizon): $s"

    # ---- the app log since the reload: only what this release's code wrote
    s=$(rel_config tenancy.assert) || die "không đọc được tenancy.assert"
    case "$s" in
        strict|sample) note "bộ kiểm giữ dữ liệu giữa các website tách riêng đang bật (tenancy.assert = $s)" ;;
        *) printf 'LƯU Ý bộ kiểm giữ dữ liệu giữa các website tách riêng có thể đang TẮT (tenancy.assert = %s): dòng kiểm nhật ký dưới đây không chứng minh gì. Nhắn AI.\n' "${s:-không đọc được}" ;;
    esac
    out=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    n=$(grep -acF -- "$REL_GUARD_MSG" <<<"$out" || true)
    if [ "$n" != 0 ]; then
        rel_times "$REL_GUARD_MSG" "$out"
        RESUME=7   # a line already logged stays counted at 8: step 7 reads the log from its own moment
        die "nhật ký app có $n dòng «$REL_GUARD_MSG» từ lúc nạp lại (một lỗi có thể ghi nhiều dòng; cả nhật ký trước khi lên có $(rel_logged_before "$REL_GUARD_MSG")): có trang hoặc việc chạy nền đang lỗi. Nhắn AI ngay. $REL_BACK"
    fi
    echo "OK   nhật ký app không có dòng «$REL_GUARD_MSG» từ lúc nạp lại"
    # not a stop: the connection may drop for a reason outside the code, and the new code then saves nothing, as it should. Many
    # of them, or one with every try of the same page, is for a person to read
    n=$(grep -acF -- "$REL_LOST_MSG" <<<"$out" || true)
    if [ "$n" = 0 ]; then
        echo "OK   nhật ký app không có dòng «$REL_LOST_MSG» từ lúc nạp lại"
    else
        rel_times "$REL_LOST_MSG" "$out"
        echo "LƯU Ý nhật ký app có $n dòng «$REL_LOST_MSG» từ lúc nạp lại: kết nối tới cơ sở dữ liệu đã rớt giữa chừng, phần đang lưu dở không được lưu và người dùng thấy báo lỗi. Nhắn AI ngay để xem vì sao rớt. $REL_BACK"
    fi
    n=$(grep -acF -- "$REL_FAULT_MSG" <<<"$out" || true)
    [ "$n" = 0 ] || rel_times "$REL_FAULT_MSG" "$out"
    note "dòng «$REL_FAULT_MSG» từ lúc nạp lại (khác 0: một trang vừa báo lỗi cho người dùng, nhắn AI xem): $n"

    # ---- the lists and the pictures: after the log, since a stop here is about these pages alone
    s=$(rel_lists) || die "không đọc được các danh sách"
    n=$(cat "$STATE/lists-before" || true)
    if [ "$s" = "$n" ]; then echo "OK   các trang có danh sách hiện đúng các thẻ như trước khi lên, đúng thứ tự: $(rel_counts "$s")"
    else
        echo "LƯU Ý các danh sách khác trước khi lên (< trước, > lúc này). Đúng khi vừa có người đăng, gỡ hoặc sửa; không phải vậy thì nhắn AI:"
        diff <(tr ' ' '\n' <<<"$n") <(tr ' ' '\n' <<<"$s") | grep '^[<>]' | sed 's/^/       /' | head -n 20 || true
    fi
    RESUME=7
    rel_picture 768
    RESUME=

    # ---- what only a person can check
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. việc hằng ngày, một bài nháp: mở, sửa một chữ, lưu, tải lại trang: chữ mới còn đó. Trên website dùng để thử thì đăng bài đó lên rồi gỡ xuống"
    echo "       2. trang liên hệ của website dùng để thử: gửi một tin, thấy lời cảm ơn, tin có trong trang quản trị"
    echo "       3. trình dựng trang, một trang nháp, khối «Giới thiệu (ảnh + chữ)» và khối «Văn bản (đơn giản)»: gõ chữ, bôi đậm một từ, đặt một liên kết, làm một danh sách, lưu, xem thử: chữ hiện đúng như lúc soạn"
    echo "       4. trình dựng trang, mở một trang cũ đang có trên website rồi đóng, không sửa gì: không hỏi lưu, trang ngoài website vẫn như trước"
    echo "       5. cùng trang nháp, khối «Giới thiệu (ảnh + chữ)», phần ảnh: đổi «Tỉ lệ khung» và «Bo góc ảnh», xem thử trên máy tính và điện thoại"
    echo "       6. trang chủ và một bài viết của $HOST trên điện thoại: ảnh hiện đủ và rõ"
    echo "       7. website có thêm ngôn ngữ thứ hai: ở trang của ngôn ngữ đó, khối danh sách sản phẩm chỉ còn sản phẩm đã có tên bằng ngôn ngữ đó. Khối ít hơn trước là đúng; khối trống thì báo người viết"
    echo "       8. «Cài đặt», «Gói & mức dùng»: mở được. Nút «Liên hệ để mua thêm» gửi yêu cầu thật cho nền tảng, chỉ thử trên website dùng để thử"
    echo "       9. trang nền tảng, «Điều phối AI», thẻ «Yêu cầu mua thêm»: chỉ người có quyền nhận yêu cầu thấy thẻ này. Mở được, chưa có yêu cầu thì ghi là chưa có"
    echo "      10. trang nền tảng, sửa một gói rồi lưu: về danh sách, không hiện hộp hỏi thay đổi chưa lưu"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 306e194c back
    local forward='"dump", rồi với "5"' n
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    n=$(q "$REL_TEXT_SQL") || n=
    if [ "$n" = 0 ]; then note "Không có khối «Giới thiệu» hay «Văn bản» nào lưu theo cách của bản mới: khách không mất chữ nào."
    else printf 'LƯU Ý %s chỗ có khối «Giới thiệu» hoặc «Văn bản» đã lưu theo cách của bản mới (cả khối không ai động tới): bản cũ KHÔNG hiện chữ của các khối đó nếu trang đang mở cho khách. Chữ vẫn còn trong cơ sở dữ liệu; đừng lưu các trang đó và đừng duyệt thay đổi đang chờ của chúng ở bản cũ. Nhắn AI ngay: tìm các trang đó, hoặc lên lại.\n' "${n:-Không đếm được}"; fi
    n=$(q "$REL_TEXT_KEPT_SQL") || n=
    [ "$n" = 0 ] || printf 'LƯU Ý %s bản lưu trong lịch sử có khối như vậy: khôi phục một bản đó ở bản cũ thì khối không có chữ.\n' "${n:-Không đếm được}"
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; bảng và chỉ mục mới để yên: bản cũ không đọc tới."
    note "Khối danh sách sản phẩm trở lại như trước: trang của ngôn ngữ khác có thể hiện tên và liên kết của ngôn ngữ chính."
    note "Tỉ lệ khung và bo góc ảnh đã chọn vẫn được giữ, nhưng bản cũ vẽ như thường lệ."
    note "Yêu cầu mua thêm từ AI đã gửi vẫn được giữ; bản cũ không có màn nào hiện yêu cầu. Có yêu cầu đang mở thì nhắn AI."
    note "Màn «Thanh toán & hóa đơn» của website không còn; đơn và thông tin hóa đơn vẫn giữ nguyên."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
