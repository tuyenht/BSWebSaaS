# Release file: prod 64457f55 → 59273125 (main). Two migrations of the platform's invoice table; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/64457f55-59273125.sh
# Range (`git log 64457f55..59273125`): #2448, #2449, #2451, #2453, #2454, #2455, #2456, #2457, #2459, #2461; and #2447, a
#   release file.
#
# Migrations (step 4, #2457), both on einvoices, the invoices of the platform to its customers: 0 rows on production on 26/12/2026.
#   2144_01_01_000000: three empty columns (who withdrew a request for a replacement or an adjustment, when, why), four constraints
#     not checked yet, and the guard function of the table replaced: it now asks a withdrawal for its person and reason. One
#     transaction; its locks, on einvoices and for the new foreign key on users, are held for a moment and waited for at most
#     5 seconds a try (a write to a person's account waits as long). PgBouncer is restarted after it.
#   2144_01_01_000100: checks the four constraints and builds three partial indexes CONCURRENTLY, outside a transaction.
#     Interrupted, it is run again: a half-built index is dropped and built anew.
#   No row changes. The old code works on the new table: what it writes when a request is withdrawn (the status alone) is still
#   accepted, and counts as a request the issuer failed.
# No one-off command, no scheduled job, no new name in the settings file, no new kind of background job, no change in
#   composer.lock or pnpm-lock.yaml.
#
# While it goes up:
#   PgBouncer restarts in step 4, after each try of the first migration (one, at most three when a table is busy), and once
#     more in step 7, within about half a minute after the reload; about 3 seconds each: a page or a background job may answer
#     with an error meanwhile.
#   Between the change of the files in step 5 and the reload in step 7, about half a minute, a worker of the old code may read
#   a class or a view of the new one for the first time: a page or an action of the admin screens, a form, the website's
#   search page, a sign-up, abuse report, data deletion or price page of the platform, or a background job may then answer with an error; in
#   the last second or two before the reload any page may, and so may a request that arrives in the second the workers start
#   again. Done again when step 7 has ended, it works.
#
# What visitors of a website see: the same pages.
#
# What the people of a website see:
#   - «Gói & mức dùng»: whoever may open it but does not manage the billing no longer sees «Nâng gói», the card for more AI
#     words and the buttons that choose a plan, cannot ask for more words, and no longer sees the requests they sent before,
#     nor is told the answer to one: a line says whom to ask (#2456). «Liên hệ hỗ trợ» stays. A website on the free plan reads
#     «0 ₫» there. The strip of a plan that only shows a screen, and the storage line, have the words of the design (#2451).
#   - The page builder names its blocks with everyday words (#2453); nothing in a page changes.
#   - «Tích hợp & theo dõi»: a plan without sending events from the server shows that switch locked, with the reason; one
#     that is on can still be switched off (#2461). The server refused it before as well.
#   - Closing a dialog with Esc puts the keyboard focus back where it was (#2459).
#   - On «Gói & mức dùng», what a plan does not limit is said in words, «Không giới hạn» (#2455).
#   - The file of redirects is taken one at a time, as the screen always sent it (#2454).
#
# What the platform's staff see on the console:
#   - «Thương hiệu trắng»: a super admin may set the platform's logo, a PNG (#2448). Until somebody saves one, every page draws
#     the logo it draws now.
#   - «Xác nhận tiền đã về», «Hóa đơn»: three groups, «Chờ xuất», «Đã xuất», «Đã rút» (#2457).
#   - Plans: every feature has a name in four languages, and «no limit» is said in words (#2455).
#   - A website's features: «Sửa» and «Bỏ ghi đè» are locked on what the customer bought (the server refused before as well);
#     a request for more AI words says when the asker has no account any more or the customer is suspended (#2451).
#   - A tab of «Thương hiệu trắng» left open since before the release is to be loaded again before «Lưu»: saved as it is, it
#     takes away a logo another super admin has set meanwhile.
#   - No temporary upload has a preview address any more (config/livewire.php, #2448); no screen used one.
#
# Switched off, and it stays off:
#   - customers opening an order themselves (platform_settings billing/checkout_enabled);
#   - writing a post with AI, the check of a finished draft included (#2449, no screen yet), rewriting a text with AI and the
#     check that goes with it (bs-ai.write_post.enabled, bs-ai.rewrite.enabled, bs-ai.check.enabled);
#   - connecting Claude Code to a website (mcp.connections.enabled);
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on, or when the settings file would switch one on at the reload. Step 8 reads them
#   all again.
#
# Rollback to 64457f55 (code only), possible at any time; the database stays as it is. What is stored is kept. Not used by the
#   old code until the way up: a logo saved meanwhile (the old logo shows), and who withdrew an invoice request and why (the
#   audit log says it there). A request withdrawn by the old code, between steps 4 and 7 or after a rollback, does not appear
#   under «Đã rút» later.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What the
#   releases before this one add, and what is not shown without them, is in the headers of their files.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 cuts off a job that is running, and the next night goes on with what is left.
#
# After the release. Step 8 checks: the new columns, constraints, indexes and guard, the session cookie, the new build on both
#   sign-in pages, the switches, Horizon, the failed jobs, the app log, the cards of six lists by their links and order, and the
#   buttons of the blocks on 18 pages by their words and address.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=64457f55ea4992e94d4f8608311c1c5f99430d81
TARGET=592731258a3e2908cfc909f1b72edad82beafa5b
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(migration)
MIGRATIONS=(2144_01_01_000000_add_withdrawal_to_einvoices 2144_01_01_000100_index_issued_and_withdrawn_einvoices)
declare -gA MIG_OK=(
    [2144_01_01_000000_add_withdrawal_to_einvoices]="three nullable columns without a default, four NOT VALID constraints and the guard function of einvoices replaced; no row is read or written, lock_timeout 5 s"
    [2144_01_01_000100_index_issued_and_withdrawn_einvoices]="validates four constraints and builds three partial indexes CONCURRENTLY; it drops only an invalid index of one of these three names; no column and no row changes"
)
declare -gA MIG_NOTX_OK=(
    [2144_01_01_000100_index_issued_and_withdrawn_einvoices]="CREATE INDEX CONCURRENTLY cannot run inside a transaction; the file changes no column, and run again it validates for nothing and builds a half-made index anew"
)
declare -gA PGB_SKIP=(
    [2144_01_01_000100_index_issued_and_withdrawn_einvoices]="indexes and VALIDATE only, no column change: no kept plan goes stale"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2144_01_01_000100 drops only an invalid index it may have left itself, and before the first run none of the three is there: nothing that was there before the release goes"
ONEOFFS_PRE=()
ONEOFFS=()

REL_MARK=brand-logo--own     # a class this range adds to the admin's stylesheet (the platform's own logo)
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/css/app.css $REL_MARK")

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
REL_BAND_MSG='join billing_checkouts c on c.site_id = s.id'     # a failed read of the payment band leaves its query in the log
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 64457f55; cơ sở dữ liệu giữ nguyên, không mất gì đã lưu. Logo vừa lưu ở «Thương hiệu trắng» vẫn còn, chỉ chưa được dùng cho tới khi lên lại. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# the three columns; the four constraints, validated; the three indexes, usable, by columns, order and condition; the guard's new rule;
# what the application may write: one line, compared whole
REL_INVOICES_SQL="select concat_ws(' ; ',
 (select string_agg(a.attname || ':' || format_type(a.atttypid, a.atttypmod) || ':' || a.attnotnull::int, ' ' order by a.attname) from pg_attribute a where a.attrelid = 'public.einvoices'::regclass and a.attname like 'withdrawn%' and not a.attisdropped),
 (select string_agg(c.conname || '=' || c.convalidated::int, ' ' order by c.conname) from pg_constraint c where c.conrelid = 'public.einvoices'::regclass and c.conname like 'einvoices_withdrawn%'),
 (select string_agg(i.relname || '=' || x.indisvalid::int || x.indisready::int || x.indislive::int || substring(pg_get_indexdef(x.indexrelid) from ' USING .*'), ' ' order by i.relname) from pg_index x join pg_class i on i.oid = x.indexrelid where x.indrelid = 'public.einvoices'::regclass and i.relname in ('einvoices_issued_index', 'einvoices_issued_number_index', 'einvoices_withdrawn_index')),
 (select 'guard=' || (p.prosrc like '%withdrawing := OLD.status%')::int from pg_proc p where p.oid = 'public.billing_einvoice_guard()'::regprocedure),
 (select 'app_user=' || string_agg(has_column_privilege('app_user', 'public.einvoices', a.attname, 'UPDATE')::int::text, '' order by a.attname) from pg_attribute a where a.attrelid = 'public.einvoices'::regclass and a.attname like 'withdrawn%' and not a.attisdropped))"
REL_INVOICES_WANT="withdrawn_at:timestamp with time zone:0 withdrawn_by:bigint:0 withdrawn_reason:character varying(500):0 ; einvoices_withdrawn_by_fkey=1 einvoices_withdrawn_check=1 einvoices_withdrawn_original_check=1 einvoices_withdrawn_reason_check=1 ; einvoices_issued_index=111 USING btree (issued_at DESC, id DESC) WHERE ((status)::text = 'issued'::text) einvoices_issued_number_index=111 USING btree (number) WHERE ((status)::text = 'issued'::text) einvoices_withdrawn_index=111 USING btree (withdrawn_at DESC, id DESC) WHERE (((status)::text = 'failed'::text) AND (withdrawn_at IS NOT NULL)) ; guard=1 ; app_user=011"
REL_HALF_SQL="select coalesce(string_agg(i.relname, ' ' order by i.relname), 'none') from pg_index x join pg_class i on i.oid = x.indexrelid where x.indrelid = 'public.einvoices'::regclass and i.relname in ('einvoices_issued_index', 'einvoices_issued_number_index', 'einvoices_withdrawn_index') and not (x.indisvalid and x.indisready and x.indislive)"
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
    local s old='Website vẫn chạy bản cũ (bước 4 xong rồi thì bảng hóa đơn đã có thêm cột, bản cũ vẫn dùng được). Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật'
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
        note "Bước 4 thêm ba cột trống, bốn điều kiện và ba chỉ mục cho bảng hóa đơn của nền tảng (lúc soạn bản này chưa có hóa đơn nào), rồi khởi động lại PgBouncer (bảng đang bận thì thử lại, nhiều nhất ba lần); bước 7 khởi động lại nó thêm một lần, trong khoảng nửa phút sau khi nạp lại. Mỗi lần khoảng 3 giây, trong lúc đó một trang có thể báo lỗi, đợi vài giây rồi tải lại là được. Không sửa hay xoá dữ liệu nào"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (khoảng nửa phút): ai mở một màn quản trị, đăng bài, dịch bằng AI, gửi biểu mẫu hay làm việc khác trong trang quản trị, hoặc tìm kiếm trên website, đăng ký, báo vi phạm, xem trang giá hay trang xoá dữ liệu của nền tảng, có thể gặp báo lỗi, một việc nền có thể lỗi; riêng một hai giây ngay trước lúc nạp lại và giây máy chủ chạy lại, trang nào cũng có thể lỗi. Làm lại sau khi nạp xong là được; bước 8 đếm việc nền bị lỗi"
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
    got=$(rel_count "hóa đơn của nền tảng" "select count(*) from einvoices") || die "không đếm được hóa đơn của nền tảng"
    note "số hóa đơn trong bảng lúc này: $got (lúc soạn bản này: 0)"
    got=$(q "$REL_HALF_SQL") || die "không đọc được các chỉ mục của bảng hóa đơn"
    # one left half-built before this run: step 4 would take its rebuilding for a line of the tables that went, and stop there
    # with no way on. An interruption of step 4 inside this run is another matter: run on from 4, it is built anew
    [ "$got" = none ] || die "bảng hóa đơn đã có sẵn chỉ mục dựng dở từ trước bản này: $got. Website vẫn chạy bình thường. Nhắn AI: anh duyệt lệnh DROP INDEX CONCURRENTLY public.<tên chỉ mục đó>, xong thì chạy lại từ bước 3"
    echo "OK   bảng hóa đơn không có chỉ mục nào dựng dở"
}

release_schema() { # step 4, right after the migrations (old code serving), and again in the smoke
    rel_is "bảng hóa đơn: ba cột mới | bốn điều kiện đã kiểm (1) | ba chỉ mục dùng được (111) | luật rút yêu cầu | quyền ghi" "$REL_INVOICES_SQL" "$REL_INVOICES_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local css s n out u
    release_schema

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file. Step 7 cures it
    RESUME=7
    rel_cookies
    css=$(jq -er '."resources/css/app.css".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/css/app.css"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng CSS của bản build mới ($css)" "$([ "$(grep -cF -- "/build/$css" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$css") || die "không đọc được tệp CSS mới"
    expect "tệp CSS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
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
    echo "       3. quản trị nền tảng, «Cài đặt nền tảng» › «Thương hiệu trắng»: chọn một ảnh PNG cao từ 80 đến 1000 px, rộng không quá 2000 px, dưới 1 MB: hiện ảnh mẫu và dòng «Đã nhận ảnh. Bấm Lưu để dùng logo này.». Không bấm Lưu; tải lại trang (đồng ý rời đi khi được hỏi) thì về logo cũ"
    echo "       4. quản trị nền tảng, «Xác nhận tiền đã về», «Hóa đơn»: mở lần lượt «Chờ xuất», «Đã xuất», «Đã rút». Lúc soạn bản này chưa có hóa đơn nào nên cả ba đều trống là đúng"
    echo "       5. trình dựng trang, một trang nháp, bấm thêm khối: các khối mang tên thường ngày («Banner đầu trang», «Kêu gọi hành động»). Không cần lưu"
    echo "       6. «Gói & mức dùng», đăng nhập bằng chủ website: «Nâng gói» vẫn còn như trước"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 64457f55 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; ba cột và ba chỉ mục mới của bảng hóa đơn để nguyên. Yêu cầu hóa đơn rút trong lúc chạy bản cũ sẽ không hiện ở «Đã rút» sau này; nhật ký vẫn ghi ai rút, vì sao."
    note "Logo đã lưu ở «Thương hiệu trắng» vẫn còn trong cơ sở dữ liệu; bản cũ hiện logo cũ."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi xa hơn 64457f55 thì đọc đầu các tệp khai báo của những bản đó trước."
    note "Lên lại: chạy dòng tmux với $forward."
}
