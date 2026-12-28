# Release file: prod 1542f43a → 06d7757e (main). One migration that adds two indexes; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/1542f43a-06d7757e.sh
# Range (`git log 1542f43a..06d7757e`): #2408, #2409, #2411, #2419, #2421, #2426, #2427; and #2422, a release file.
#
# Migration 2201 (step 4) builds two partial indexes on products, for lists ordered by price: CONCURRENTLY, so the shop reads
#   and writes meanwhile. Production held 10 products on 26/12/2026. No column, no row, no right changes. Interrupted,
#   it is run again: a half-built index is dropped and built anew. No scheduled job, no new name in the settings file, no new
#   kind of background job, no change in composer.lock or pnpm-lock.yaml.
#   Between the change of the files in step 5 and the reload in step 7, about half a minute, a worker of the old code may read
#   a class or a view of the new one for the first time: a page or an action of the admin screens, a form or a background job
#   may then answer with an error; in the last second or two before the reload any page may, and so may a request that arrives
#   in the second the workers start again. Done again after the reload, it works.
#
# What visitors see: the same pages. The list blocks of products and articles can now be narrowed (#2421); products also ordered
#   by price and started after the first few; articles also from the oldest and with the posts of the categories below. A block
#   without these choices draws what it drew, and no page on production had one on 26/12/2026 (0 texts).
#
# What the people of a website see:
#   - A post first published from another language than the website's main one takes its main-language text along when that
#     text was never on the website; so do «Gửi duyệt» and an approval. Before, the main text stayed a draft and the address
#     visitors use answered «not found». The checks cover both languages. A text taken off the website earlier still goes back
#     only by being published itself.
#   - The list, the dashboard and the editor say what visitors can open: «Chưa đăng», or «Đã đăng: Anh» beside «Chưa đăng:
#     Việt». «Xem trên website» and «Sao chép đường dẫn» give only addresses visitors can open. Each of
#     the 36 published posts and pages on production had its main-language text published on 26/12/2026, so the list
#     and the dashboard read as before.
#   - The panel of the two list blocks has «Lọc» and, for products, «Bỏ qua mấy sản phẩm đầu»; the orders by price only on a
#     website that shows prices. An article block added from now on starts with «Gồm cả chuyên mục con» on.
#   - A dialog that closes gives the keyboard focus back to the button that opened it, one that was off meanwhile too.
#
# What the platform's staff see:
#   - «Xác nhận tiền đã về» has a fifth tab, «Hóa đơn»: the invoices to issue, where the number given on Bkav is recorded, one
#     that failed is asked for again, and a replacement or adjustment is withdrawn. Recording sends the customer the mail with
#     the invoice, as the server command does. There was no invoice and no order on production on 26/12/2026 (0 and 0).
#   - A website's page gets the card «Kết nối Claude Code (MCP)», which lists the connections and stops one, once connecting is
#     switched on or that website has had a connection: on no website today (0 connections on 26/12/2026). The «Mở lại» dialog
#     no longer raises a script error.
#
# Switched off, and it stays off:
#   - customers opening an order themselves (platform_settings billing/checkout_enabled);
#   - writing a post with AI, rewriting a text with AI and the check that goes with it (bs-ai.write_post.enabled,
#     bs-ai.rewrite.enabled, bs-ai.check.enabled);
#   - connecting Claude Code to a website (mcp.connections.enabled), so nothing can call the new tool that brings old posts in
#     as drafts (#2408);
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on, or when the settings file would switch one on at the reload. Step 8 reads them
#   all again.
#
# Rollback to 1542f43a (code only), possible at any time: nothing kept is lost, and the two indexes stay, unused. A list block
#   saved with one of the new choices meanwhile draws as if none was made: without the filter, newest first, from the first
#   item, and an article block without the posts of the categories below its own (the job look: always with its first ones). The
#   choice stays stored; a page with an order by price cannot be saved on the old code until another order is picked (a
#   block with picked products: until its source is changed first).
#   A text that went up along with its translation stays on the website.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What 2f933eb9 does not show of
#   the parts of 38dbc401 is in the header of 2f933eb9-38dbc401.sh.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 cuts off a job that is running, and the next night goes on with what is left.
#
# After the release. Step 8 checks: the two indexes, the session cookie, the new build on both sign-in pages, the switches,
#   Horizon, the failed jobs, the app log, the cards of six lists by their links and order, and the buttons of the blocks on 18
#   pages by their words and address.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=1542f43a100188d8dab7f6ffa35ab5f686736ebe
TARGET=06d7757e8d47053191116893091f2ad140d70bb4
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(migration)
MIGRATIONS=(2201_01_01_000000_index_live_products_by_price)
declare -gA MIG_OK=(
    [2201_01_01_000000_index_live_products_by_price]="two partial indexes of products built CONCURRENTLY; it drops only an invalid index of one of these two names; no column and no row changes"
)
declare -gA MIG_NOTX_OK=(
    [2201_01_01_000000_index_live_products_by_price]="CREATE INDEX CONCURRENTLY cannot run inside a transaction; the file only builds these two indexes and changes no column, and run again it builds a half-made one anew"
)
declare -gA PGB_SKIP=(
    [2201_01_01_000000_index_live_products_by_price]="indexes only, no column change: no kept plan goes stale"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2201 drops only an invalid index it may have left itself, and before the first run neither is there: nothing that was there before the release goes"
ONEOFFS_PRE=()
ONEOFFS=()

REL_MARK=bsOpener     # a name this range adds to the admin's script (what a dialog gives the keyboard focus back to)
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/js/app.js $REL_MARK")

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
REL_BAND_MSG='join billing_checkouts c on c.site_id = s.id'     # a failed read of the payment band leaves its query in the log
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 1542f43a; cơ sở dữ liệu giữ nguyên, không mất gì đã lưu. Khối danh sách nào vừa được lưu với một lựa chọn mới (gồm cả chuyên mục con, bộ lọc, sắp theo giá, bài cũ nhất trước, bỏ qua mấy sản phẩm đầu) thì hiện như chưa chọn. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# the two indexes migration 2201 builds: usable | their columns | their condition
REL_INDEXES_SQL="select coalesce(string_agg(i.relname || '=' || x.indisvalid::int || x.indisready::int || x.indislive::int || '|' || (select string_agg(pg_get_indexdef(x.indexrelid, k, true), ',' order by k) from generate_series(1, x.indnkeyatts) k) || '|' || coalesce(regexp_replace(pg_get_expr(x.indpred, x.indrelid), '[()]', '', 'g'), 'none'), ' ; ' order by i.relname), 'none') from pg_index x join pg_class i on i.oid = x.indexrelid where x.indrelid = 'public.products'::regclass and i.relname in ('products_live_price_idx', 'products_live_sale_price_idx')"
REL_INDEXES_WANT='products_live_price_idx=111|site_id,status,price,id|deleted_at IS NULL ; products_live_sale_price_idx=111|site_id,status,sale_price,id|deleted_at IS NULL AND sale_price IS NOT NULL'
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
rel_buttons() { # the buttons of the blocks on the pages a visitor opens: their address and words, in the order of the page
    local p s
    for p in "${PAGES[@]}"; do
        case "$p" in /admin*|/vi/*|/en|/sitemap.xml|/robots.txt|*\?*) continue ;; esac
        s=$(rel_inside "$HOST" "$p" body) || die "không gọi được $HOST$p trong máy chủ"
        tr '\n' ' ' <<<"$s" | sed 's/<a /\n&/g' \
            | sed -nE '/^<a class="(hero__cta|sf-slide__cta|cta__button|about__cta|slot-consult__button|sf-view-all__link sf-plan__cta)/s/<\/a>.*//p' \
            | sed -E 's/^<a [^>]*href="([^"]*)"[^>]*>/\1 /; s/<[^>]*>/ /g; s/[[:space:]]+/ /g; s/ $//' \
            | awk -v p="$p" '{ print p ": " $0 }'
    done
}
rel_counts() { # rel_counts <what rel_lists wrote>: the same as numbers, "/ 24; /tin-tuc 8"
    awk '{ sub(/:$/, "", $1); printf "%s%s %d", (NR > 1 ? "; " : ""), $1, NF - 1 }' <<<"$1"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Bước 4 thêm hai chỉ mục cho bảng sản phẩm (lúc soạn bản này có 10 sản phẩm); trang web vẫn đọc và ghi bình thường, không sửa hay xoá dữ liệu nào"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (khoảng nửa phút): ai mở một màn quản trị, đăng bài, dịch bằng AI, gửi biểu mẫu hay làm việc khác trong trang quản trị có thể gặp báo lỗi, một việc nền có thể lỗi; riêng một hai giây ngay trước lúc nạp lại và giây máy chủ chạy lại, trang nào cũng có thể lỗi. Làm lại sau khi nạp xong là được; bước 8 đếm việc nền bị lỗi"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_before   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n s
    rel_before
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    s=$(rel_lists) || die "không đọc được các danh sách"
    printf '%s\n' "$s" > "$STATE/lists-before"
    note "số thẻ (bài, dự án, sản phẩm) trên các trang có danh sách lúc này: $(rel_counts "$s")"
    s=$(rel_buttons) || die "không đọc được các nút trên trang"
    printf '%s\n' "$s" > "$STATE/buttons-before"
    note "số nút của các khối trên các trang khách xem lúc này: $(grep -c . <<<"$s" || true)"
    for s in "${REL_LINES[@]}"; do printf '%s\t%s\n' "$(rel_logged "$s")" "$s"; done > "$STATE/log-before"
    note "các loại dòng đã có trong nhật ký app trước khi lên (bước 8 so với số này):"
    sed 's/^/       /' "$STATE/log-before"
    s=$(rel_logged_before "$REL_GUARD_MSG")
    [ "$s" = 0 ] || printf 'LƯU Ý đã có dòng «%s» trước khi lên (%s): lỗi có từ trước, nhắn AI trước khi chạy tiếp.\n' "$REL_GUARD_MSG" "$s"
}

release_check() { # step 3, after the dump, before migrate
    local got
    got=$(q "$REL_INDEXES_SQL") || die "không đọc được các chỉ mục của bảng sản phẩm"
    # one left half-built before this run: step 4 would take its rebuilding for a line of the tables that went, and stop there
    # with no way on. An interruption of step 4 inside this run is another matter: run on from 4, it is built anew
    [[ ! "$got" =~ =(0[01][01]|10[01]|110)[|] ]] || die "bảng sản phẩm đã có sẵn chỉ mục dựng dở từ trước bản này (dòng có số khác 111): $got. Website vẫn chạy bình thường. Nhắn AI: anh duyệt lệnh DROP INDEX CONCURRENTLY public.<tên chỉ mục đó>, xong thì chạy lại từ bước 3"
    case "$got" in
        none) echo "OK   chưa có chỉ mục nào mà bản này tạo" ;;
        "$REL_INDEXES_WANT") echo "OK   hai chỉ mục của bản này đã có sẵn, đúng cột và điều kiện (chạy lại sau lần trước)" ;;
        # one of the two, or one of another shape, which IF NOT EXISTS keeps: step 4 builds what is missing and judges both
        *) note "chỉ mục cùng tên đã có sẵn, bước 4 dựng cái còn thiếu rồi kiểm lại cả hai: $got" ;;
    esac
}

release_schema() { # step 4, right after the migration (old code serving), and again in the smoke
    local got
    got=$(q "$REL_INDEXES_SQL") || die "không đọc được hai chỉ mục mới của bảng sản phẩm"
    # The right shape but not usable: a finished build never leaves that. In step 4 the engine's own look at the tables stops
    # first; the cure is the same one
    if [ "$got" != "$REL_INDEXES_WANT" ] && [ "$(sed -E 's/=[01]{3}\|/=111|/g' <<<"$got")" = "$REL_INDEXES_WANT" ]; then
        die "chỉ mục mới của bảng sản phẩm chưa dùng được (dòng có số khác 111): $got. Website vẫn chạy bình thường. Nhắn AI: anh duyệt lệnh REINDEX INDEX CONCURRENTLY public.<tên chỉ mục đó>, xong thì chạy tiếp"
    fi
    expect "hai chỉ mục mới của bảng sản phẩm: dùng được (111) | cột | điều kiện" "$got" "$REL_INDEXES_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u
    release_schema

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file. Step 7 cures it
    RESUME=7
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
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
    n=$(grep -acF -- "$REL_BAND_MSG" <<<"$out" || true)
    note "dòng lỗi có câu đọc của dải nhắc thanh toán từ lúc nạp lại (khác 0: dải không hiện ở vài trang quản trị; trang vẫn mở được, trừ khi kết nối cơ sở dữ liệu rớt; nhắn AI xem): $n"

    # ---- the lists and the buttons
    s=$(rel_lists) || die "không đọc được các danh sách"
    n=$(cat "$STATE/lists-before" || true)
    if [[ "$n" != *': /'* && "$n" != *': http'* ]]; then echo "LƯU Ý trước khi lên không đọc thấy thẻ nào trên các trang có danh sách, nên phép so các thẻ không chứng minh gì. Nhắn AI."
    elif [ "$s" = "$n" ]; then echo "OK   các trang có danh sách hiện đúng các thẻ như trước khi lên, đúng thứ tự: $(rel_counts "$s")"
    else
        echo "LƯU Ý các danh sách khác trước khi lên (< trước, > lúc này). Đúng khi vừa có người đăng, gỡ hoặc sửa; không phải vậy thì nhắn AI:"
        diff <(tr ' ' '\n' <<<"$n") <(tr ' ' '\n' <<<"$s") | grep '^[<>]' | sed -n '1,20s/^/       /p' || true
    fi

    s=$(rel_buttons) || die "không đọc được các nút trên trang"
    n=$(cat "$STATE/buttons-before" || true)
    if [ -z "$n" ]; then echo "LƯU Ý trước khi lên không đọc thấy nút nào trên các trang, nên phép so các nút không chứng minh gì. Nhắn AI."
    elif [ "$s" = "$n" ]; then echo "OK   các nút của khối trên các trang khách xem giữ đúng chữ và liên kết như trước khi lên: $(grep -c . <<<"$s" || true)"
    else
        echo "LƯU Ý vài nút khác trước khi lên (< trước, > lúc này). Đúng khi vừa có người sửa trang đó; không phải vậy thì nhắn AI:"
        diff <(printf '%s\n' "$n") <(printf '%s\n' "$s") | grep '^[<>]' | sed -n '1,20s/^/       /p' || true
    fi

    # ---- what only a person can check
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. việc hằng ngày, một bài nháp: mở, sửa một chữ, lưu, tải lại trang: chữ mới còn đó. Trên website dùng để thử thì đăng bài đó lên rồi gỡ xuống"
    echo "       2. trang liên hệ của website dùng để thử: gửi một tin, thấy lời cảm ơn, tin có trong trang quản trị"
    echo "       3. trên website dùng để thử có hai ngôn ngữ, một bài mới có cả bản Việt và bản Anh: mở bản Anh, bấm «Đăng»: cả hai bản lên website, danh sách bài ghi «Đã đăng», «Xem trên website» mở được bài; rồi gỡ xuống"
    echo "       4. trên website dùng để thử, có hiện giá và có vài sản phẩm, một trang nháp: thêm khối «Lưới sản phẩm», chọn sắp «Giá thấp → cao»: bản xem trước xếp đúng giá, sản phẩm chưa có giá ở cuối. Website không hiện giá thì không có lựa chọn này"
    echo "       5. mở một hộp thoại bất kỳ bằng bàn phím rồi bấm Esc: con trỏ về lại nút vừa mở hộp"
    echo "       6. trang quản trị nền tảng, «Xác nhận tiền đã về», tab «Hóa đơn»: mở được; lúc soạn bản này chưa có hóa đơn nào. KHÔNG ghi số hóa đơn để thử: ghi rồi chưa sửa lại được ở màn đó, và khách nhận email"
    echo "       7. trang quản trị nền tảng, mở trang của một website, «Tổng quan»: mở được như trước. Chưa có thẻ «Kết nối Claude Code (MCP)» là đúng: thẻ chỉ hiện khi đã bật kết nối hoặc website đó từng có kết nối"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 1542f43a back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; hai chỉ mục mới để nguyên, bản cũ không cần tới."
    note "Khối danh sách nào được lưu với một lựa chọn mới (gồm cả chuyên mục con, bộ lọc, sắp theo giá, bài cũ nhất trước, bỏ qua mấy sản phẩm đầu) thì hiện như chưa chọn; lựa chọn vẫn còn trong trang. Riêng khối sắp theo giá: bản cũ không cho lưu trang đó cho tới khi chọn cách sắp khác."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi về trước 38dbc401 thì đọc đầu tệp 2f933eb9-38dbc401.sh trước."
    note "Lên lại: chạy dòng tmux với $forward."
}
