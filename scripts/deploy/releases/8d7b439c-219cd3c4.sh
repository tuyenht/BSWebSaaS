# Release file: prod 8d7b439c → 219cd3c4 (main). Data checks and two one-off commands; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/8d7b439c-219cd3c4.sh
# Range (`git log 8d7b439c..219cd3c4`): #2312, #2319, #2321, #2326, #2172, one rule for the project's own work, and the last
#   release file.
#
# No migration, no change of rights, no new name in the server's settings file, no change in composer.lock or pnpm-lock.yaml.
#   The schedule file is in the range for a comment only: the same jobs at the same times. Without a migration step 3 checks
#   nothing and step 4 does nothing, so PgBouncer is not restarted.
#
# What visitors see from the reload on:
#   - Partner logos on a phone, in a block whose row slides or is swiped: two whole logos and a part of the next.
#   - A contact block prints a phone number or an email address without `tel:` / `mailto:`, in a link that works. A field that
#     holds a label, opening hours or two numbers is printed as typed and dials its first number.
#   Kept public pages: the purge of every website at the end of the reload in step 7 covers both.
#
# What the people of a website see:
#   - The lists of pages, posts and documents say who else has a row open in the editor, and leave that row to them: it can be
#     read and copied, the rest waits, and a bulk action leaves it out and says how many it left. The strip in the editor says
#     that whoever saves second is asked which version to keep.
#   - The page builder: a list of posts can show posts picked by hand, 12 at most and in the order given, or skip the first
#     posts of its category, 20 at most. A block saved before is read as before. The check before publishing names a
#     hand-picked list that would show nothing. The fields of the right panel have clearer names and order.
#   - The head of the page builder takes three rows on a phone, and its state is said in words, or by its sign where the words
#     do not fit. The block of floating figures has its name at its bottom edge.
#   - Page templates: the sample phone number and address of the contact blocks are written without `tel:` / `mailto:`, and
#     the check before publishing knows them as samples in that form too.
#   An admin tab opened before the reload keeps the old script: the list for people says to load it again.
#
# What the platform's staff see on the console: one page more, /payments, «Xác nhận tiền đã về»: the orders waiting for a bank
#   transfer, the ones paid, the ones closed, and what waits for a person to settle. To read it takes platform.billing.view, to
#   record money platform.billing.manage; both exist already, and nobody's rights change.
#   The rules that go with it: money for a first plan or an order of services counts until the end, in Vietnam, of the 7th day
#   after its time to pay, by the bank's time, and for a first plan never past the moment the plan is given up; what comes
#   later waits for staff. An unpaid first plan, or an order of services that holds a promotion's use, is ended once 3 days
#   more have passed, so that staff can confirm what came in on the last day; a first plan in any case 28 days after it was
#   made, as before.
#   `billing:expire` counts those orders in its line: «plan change or discounted service checkout(s) past their days of grace».
#
# Switched off, and it stays off:
#   - customers opening an order themselves (platform_settings billing/checkout_enabled). An order that staff open can be paid;
#   - writing a post with AI (bs-ai.write_post.enabled);
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on, step 8 reads all three again.
#
# One-offs, both after the reload in step 7, in this order. The dump of step 2 is there by then. Neither changes a public page:
#   load_writing_guide: copies the platform's private writing guide for AI translation (kept outside the repository on this
#     host, pinned by its SHA-256) into prod's storage, stores it with `ai:writing-guide`, and removes the copy. Its version is
#     the first 12 characters of the SHA-256 of the text, and the day. The command writes one row of platform_settings and one
#     line of the Audit log, in one transaction. Steps 0 and 5, and step 7 right before it loads, ask for one of the two
#     versions known here, so no other text is written over. Preview 1 = this version is not stored yet.
#   fill_notice_search: `notifications:search-text --all` writes the search text of notices again from their own facts, only
#     where it differs. It is a derived column: no fact of a notice changes. The command has no preview: preview 1 = it has not
#     run to its end in this release yet. Verify runs it once more: it may write no more rows than notices came in since.
#   A one-off that stops: the new code is live and serves; running step 7 again is safe, and does only what is still missing.
#
# Background work: no queued class changes its stored form, so what the old code left in the queue is read by the new code.
#
# Rollback to 8d7b439c (code only), possible at any time:
#   - Both one-offs stay. The code that reads the guide, and the code that writes and reads the search text of a notice, are
#     the same in both versions, so nothing is taken back. To put the earlier guide back is a decision of its own, by hand.
#   - A list of posts saved with picked posts, or with posts skipped, is drawn by the old code from its category, from the
#     first post on, and stays empty when it has none.
#   - The page /payments goes; what was recorded on it stays, and the old code ends unpaid first plans by its own days.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 cuts off a job that is running, and the next night goes on with what is left.
#
# After the release. Step 8 checks: the switches, the session cookie, the new build on both sign-in pages and the part of it
#   that holds the page builder, an address only the new code has, Horizon, the failed jobs, the app log.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=8d7b439c836ebfcc829203bfd2fd6486007fa900
TARGET=219cd3c4c2ed9ad0800e81a517a9aa47f57b6c1c
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(data schedule)
MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
ONEOFFS_PRE=()
ONEOFFS=(load_writing_guide fill_notice_search)

# The page builder's script is loaded by the admin's script when it is needed: it is a file of its own in the build, and
# REL_MARK is a name this range adds to it
REL_PART=resources/js/admin-builder.js
REL_MARK=stShort
BUILD_DYNAMIC=("$REL_PART")
BUILD_MARKERS=("resources/css/admin-builder.css pb-mi--svr" "resources/js/sf-builder-bridge.js floatOver")

GUIDE_SRC=/opt/bswebsaas/dev/plans/ai/writing-guide-web.md
GUIDE_SHA256=547991d2891f31b1
GUIDE_VERSION=7e2b0c4ea3bf
GUIDE_EARLIER=8df0806854d6     # the version an earlier release loaded

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 8d7b439c; cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'
REL_AGAIN='Bản mới đang phục vụ, website không phụ thuộc việc này. Nhắn AI xem log; khi AI bảo thì chạy lại dòng tmux, thêm "7" ở cuối: chạy lại an toàn, việc đã xong không làm lại'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
REL_ORDERS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
# the version of the guide stored now, without its day; never the text
GUIDE_NOW_SQL="select coalesce((select coalesce(substring(value->>'version' from '^([0-9a-f]{12})-'), 'unreadable') from platform_settings where group_name = 'ai' and key = 'writing_guide'), 'none')"
# this version, and a text that is the one the version names
GUIDE_SQL="select count(*) from platform_settings where group_name = 'ai' and key = 'writing_guide' and value->>'version' like '${GUIDE_VERSION}-%' and left(encode(sha256(convert_to(value->>'text', 'UTF8')), 'hex'), 12) = '${GUIDE_VERSION}'"
GUIDE_AUDIT_SQL="select count(*) from audit_logs where action = 'platform.ai.writing_guide.set' and meta->>'after' like '${GUIDE_VERSION}-%'"
NOTICES_SQL="select count(*) from site_notifications"
NOTICES_LAST_SQL="select coalesce(max(id), 0) from site_notifications"
NOTICES_EMPTY_SQL="select count(*) from site_notifications where search_text is null"
# the name of the switch that a settings file turns on, never a value: written with or without `export`, spaces, quotes and a
# remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(AI_WRITE_POST_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
s/=#.*$/=/; s/[[:space:]]+#.*$//; s/[[:space:]]+$//; s/^([A-Z_]+)=(["\x27])(.*)\2$/\1=\3/I; /^[A-Z_]+=(\((false|null|empty)\)|false|null|empty|0|)$/Id; s/=.*$//; p'

# ----------------------------------------------------------------------------------------------------- helpers
# A value that comes from a function that can stop is always assigned first: inside another command's argument the stop
# would end the "$(…)" only, and the run would go on with an empty value.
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
rel_guest() { # rel_guest <path>: what a guest gets on the console's host, asked inside the container: the status and, for a
    # redirect, the path it leads to
    local s
    s=$(docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code} %{redirect_url}' -H "Host: $REL_CONSOLE" -H 'X-Forwarded-Proto: https' "http://localhost:80$1") || return 1
    sed -E 's#^([0-9]+) https?://[^/]*#\1 #; s# *$##' <<<"$s"
}
rel_switches() { # rel_switches <what a stop says>: three parts of the platform that are off, as the code in service reads them
    local n s x
    n=$(rel_count "công tắc cho khách tự đặt đơn" "$REL_CHECKOUT_SQL") || die "không đọc được công tắc cho khách tự đặt đơn"
    [ "$n" = 0 ] || die "công tắc cho khách tự đặt đơn thanh toán đang BẬT, trong khi bản này được duyệt cho lúc nó tắt. $1"
    echo "OK   đang tắt: khách tự đặt đơn thanh toán"
    for x in 'bs-ai.write_post.enabled|AI viết bài' 'tenancy.writes_by_plan|chỉ xem khi gói không có tính năng'; do
        s=$(rel_config "${x%%|*}") || die "không đọc được ${x%%|*}"
        [ "$s" = false ] || die "${x#*|} (${x%%|*}) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt. $1"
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
    echo "OK   AI viết bài sẽ vẫn tắt (.env không bật)"

    # the guide: the reviewed file is on this host, and what prod holds is a version known here, so no other text is lost
    [ -s "$GUIDE_SRC" ] || die "không thấy tệp hướng dẫn viết $GUIDE_SRC. Website vẫn chạy bản cũ. Nhắn AI đặt lại tệp rồi chạy lại từ bước này"
    s=$(sha256sum "$GUIDE_SRC" | cut -c1-16) || die "không đọc được tệp hướng dẫn viết $GUIDE_SRC"
    [ "$s" = "$GUIDE_SHA256" ] || die "tệp hướng dẫn viết khác bản đã soát ($GUIDE_SHA256). Website vẫn chạy bản cũ. Nhắn AI đặt lại đúng bản đã soát rồi chạy lại từ bước này"
    s=$(q "$GUIDE_NOW_SQL") || die "không đọc được phiên bản hướng dẫn viết đang dùng"
    case "$s" in
        "$GUIDE_EARLIER"|"$GUIDE_VERSION") echo "OK   hướng dẫn viết cho AI dịch đang dùng: phiên bản $s (bản này nạp $GUIDE_VERSION)" ;;
        none) die "máy chủ chưa có hướng dẫn viết nào, trong khi bản này chờ thấy phiên bản $GUIDE_EARLIER: có người đã gỡ. Website vẫn chạy bản cũ. Nhắn AI hỏi lại anh trước khi nạp" ;;
        *) die "hướng dẫn viết đang dùng là phiên bản lạ ('${s:0:12}'): nạp bản mới sẽ mất bản đó. Website vẫn chạy bản cũ. Nhắn AI xem ai đã nạp, anh quyết giữ bản nào" ;;
    esac
    [ "$s" = "$GUIDE_VERSION" ] || printf '%s\n' "$s" > "$STATE/guide-before"   # kept for whoever wants the earlier one back
}

# ---------------------------------------------------------------------------------------------------- one-offs
# The engine calls each verb by itself: preview, apply, preview again (it must say 0), verify. A resume that finds nothing to
# apply still verifies. After verify the engine leaves its own mark and never calls the one-off again.
oneoff_load_writing_guide() {
    local x n rc=0 copy="storage/app/ai-writing-guide-$GUIDE_VERSION.md"
    case "$1" in
        preview)
            x=$(rel_count "hướng dẫn viết cho AI" "$GUIDE_SQL") || die "không đọc được hướng dẫn viết cho AI dịch. $REL_AGAIN"
            echo $(( x > 0 ? 0 : 1 )) ;;
        apply)
            [ -s "$GUIDE_SRC" ] || die "không thấy tệp hướng dẫn viết $GUIDE_SRC, chưa nạp gì. $REL_AGAIN"
            [ "$(sha256sum "$GUIDE_SRC" | cut -c1-16)" = "$GUIDE_SHA256" ] || die "tệp hướng dẫn viết khác bản đã soát ($GUIDE_SHA256), chưa nạp gì. $REL_AGAIN"
            # asked again: a guide may have been loaded by hand since step 5, or between two runs of step 7
            x=$(q "$GUIDE_NOW_SQL") || die "không đọc được phiên bản hướng dẫn viết đang dùng, chưa nạp gì. $REL_AGAIN"
            case "$x" in
                "$GUIDE_EARLIER"|"$GUIDE_VERSION") ;;
                *) die "hướng dẫn viết đang dùng là '${x:0:12}', không phải phiên bản $GUIDE_EARLIER: có người đã đổi. Chưa nạp gì, bản đó giữ nguyên. $REL_AGAIN" ;;
            esac
            install -m 0644 "$GUIDE_SRC" "$PROD/$copy" || die "không chép được tệp hướng dẫn viết vào máy chủ, chưa nạp gì. $REL_AGAIN"
            x=$(art ai:writing-guide "/app/$copy" 2>&1) || rc=$?
            rm -f "$PROD/$copy"
            if [ "$rc" != 0 ]; then
                # the command's own refusals only: the text is private, and no other line of the command is needed here
                grep -E '^The (file|guide) [^{}]{1,200} Nothing was changed\.$' <<<"$x" | sed 's/^/     /' || true
                die "ai:writing-guide lỗi (mã $rc), bản sao tạm đã xoá. $REL_AGAIN"
            fi
            grep -qE "^Writing guide set: version ${GUIDE_VERSION}-[0-9-]{10}, [0-9,]+ characters\.\$" <<<"$x" || die "ai:writing-guide không báo đã nạp phiên bản $GUIDE_VERSION. $REL_AGAIN"
            echo "OK   đã nạp hướng dẫn viết cho AI dịch, phiên bản $GUIDE_VERSION" ;;
        verify)
            rm -f "$PROD/$copy"   # a run cut off between the load and the clean-up leaves the copy
            [ ! -e "$PROD/$copy" ] || die "chưa xoá được bản sao tạm $copy. $REL_AGAIN"
            x=$(rel_count "hướng dẫn viết cho AI" "$GUIDE_SQL") || die "không đọc được hướng dẫn viết cho AI dịch. $REL_AGAIN"
            [ "$x" = 1 ] || die "hướng dẫn viết đang lưu không phải phiên bản $GUIDE_VERSION. $REL_AGAIN"
            n=$(rel_count "dòng nhật ký nạp hướng dẫn viết" "$GUIDE_AUDIT_SQL") || die "không đọc được nhật ký thao tác. $REL_AGAIN"
            [ "$n" -ge 1 ] || die "nhật ký thao tác không có dòng nạp hướng dẫn viết phiên bản $GUIDE_VERSION. $REL_AGAIN"
            echo "OK   hướng dẫn viết cho AI dịch đúng phiên bản $GUIDE_VERSION, có dòng trong nhật ký thao tác, bản sao tạm đã xoá" ;;
    esac
}
rel_fill() { # run the command over every notice; prints how many it wrote, or returns 1 when it did not end as it should
    local out rc=0 last
    out=$(art notifications:search-text --all 2>&1) || rc=$?
    # its own lines only (a website's number and the kind of error): no fact of a notice
    grep -E '^(Site [0-9]+: failed \([A-Za-z0-9_\\]+\)\.|Failed on [0-9]+ site\(s\); see the log\.)$' <<<"$out" | sed 's/^/     /' >&2 || true
    [ "$rc" = 0 ] || { echo "     mã trả về: $rc" >&2; return 1; }
    last=$(tail -n 1 <<<"$out")
    # on no website at all it would have proved nothing
    [[ "$last" =~ ^Wrote\ the\ search\ text\ of\ ([0-9]+)\ notification\(s\)\ on\ [1-9][0-9]*\ site\(s\)\.$ ]] || { echo "     dòng cuối không như mong đợi" >&2; return 1; }
    echo "${BASH_REMATCH[1]}"
}
oneoff_fill_notice_search() {
    # The command has no preview: which lines differ is only known by building each again. So the preview says whether it has
    # run to its end in this release, by a mark written only after it ended well: a run cut off, or one that failed on a
    # website, leaves no mark and is done again. A check that fails below takes the mark away for the same reason.
    local n from new x mark=$STATE/notice-search-ok
    case "$1" in
        preview) if [ -s "$mark" ]; then echo 0; else echo 1; fi ;;
        apply)
            # before the run: a notice that comes in while it runs counts as new
            from=$(rel_count "số cuối của thông báo" "$NOTICES_LAST_SQL") || die "không đọc được danh sách thông báo, chưa chạy gì. $REL_AGAIN"
            printf '%s\n' "$from" > "$STATE/notice-search-from"
            n=$(rel_fill) || die "lệnh viết lại phần tìm kiếm của thông báo chưa chạy trọn. Nội dung thông báo không bị đổi; tìm thông báo cũ có thể còn thiếu. $REL_AGAIN"
            date '+%F %T' > "$mark"
            echo "OK   đã viết lại phần tìm kiếm của $n thông báo (các thông báo khác đã đúng sẵn)" ;;
        verify)
            from=$(cat "$STATE/notice-search-from") && [[ "$from" =~ ^[0-9]+$ ]] || { rm -f "$mark"; die "không đọc được mốc trước khi chạy. $REL_AGAIN"; }
            n=$(rel_fill) || { rm -f "$mark"; die "lần chạy kiểm lại phần tìm kiếm của thông báo lỗi. Nội dung thông báo không bị đổi. $REL_AGAIN"; }
            new=$(rel_count "thông báo mới" "$NOTICES_SQL where id > $from") || { rm -f "$mark"; die "không đếm được thông báo mới. $REL_AGAIN"; }
            [ "$n" -le "$new" ] || { rm -f "$mark"; die "lần chạy kiểm lại còn sửa $n thông báo, nhiều hơn $new thông báo mới tới. Nội dung thông báo không bị đổi. $REL_AGAIN"; }
            x=$(rel_count "thông báo chưa có phần tìm kiếm" "$NOTICES_EMPTY_SQL") || { rm -f "$mark"; die "không đếm được thông báo chưa có phần tìm kiếm. $REL_AGAIN"; }
            [ "$x" = 0 ] || { rm -f "$mark"; die "còn $x thông báo chưa có phần tìm kiếm. Nội dung thông báo không bị đổi. $REL_AGAIN"; }
            x=$(rel_count "thông báo" "$NOTICES_SQL") || die "không đếm được thông báo. $REL_AGAIN"
            echo "OK   chạy lần hai sửa $n thông báo (thông báo mới tới từ trước lần đầu: $new); cả $x thông báo đều có phần tìm kiếm" ;;
    esac
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Sau khi nạp lại, bước 7 làm hai việc một lần: nạp hướng dẫn viết mới cho AI dịch, và viết lại phần tìm kiếm của thông báo cũ. Không sửa nội dung nào khác"
        note "Từ bước 5 tới lúc nạp lại ở bước 7: worker cũ vẽ tiếp giao diện cũ; chỉ còn một hai giây ngay trước lúc nạp lại trang có thể lỗi"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_before   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n
    rel_before
    n=$(rel_count "đơn đang mở hoặc quá hạn" "$REL_ORDERS_SQL") || die "không đếm được đơn đang mở hoặc quá hạn"
    note "đơn thanh toán đang mở hoặc quá hạn: $n (có đơn thì màn «Xác nhận tiền đã về» sẽ liệt kê)"
    n=$(rel_count "thông báo" "$NOTICES_SQL") || die "không đếm được thông báo"
    note "thông báo sẽ được xem lại phần tìm kiếm ở bước 7: $n"
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js part s n out u

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file. Step 7 cures it, and an answer of the old code below too
    RESUME=7
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    part=$(jq -er --arg k "$REL_PART" '.[$k].file' "$PROD/public/build/manifest.json") || die "bản build không có $REL_PART"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ gọi đúng phần trình dựng trang của bản build mới (${part##*/})" "$([ "$(grep -cF -- "${part##*/}" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    s=$(rel_public "https://${HOST}/build/$part") || die "không đọc được phần trình dựng trang của bản build mới"
    expect "phần trình dựng trang đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # an address only the new code has: a guest is sent to sign in; the old code answers 404
    s=$(rel_guest /payments) || die "không gọi được /payments trên trang nền tảng"
    expect "«Xác nhận tiền đã về» trên trang nền tảng chuyển khách sang đăng nhập (code cũ trả 404)" "$s" "302 /login"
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
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó, nhất là trình dựng trang và các danh sách (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. trình dựng trang trên điện thoại, một trang nháp: phần đầu gọn trong khoảng ba hàng, không che mất trang; sửa một chữ rồi lưu, thấy báo «Đã lưu» hoặc một dấu nhỏ ở chỗ đó; nút «Lưu & thu nhỏ» nằm trong «⋯»"
    echo "       2. cũng trang nháp đó trên máy tính: thêm khối «Lưới bài (chuyên mục)», ở «Lấy từ» chọn «Chọn từng bài», tìm và thêm hai bài, đổi thứ tự: trang hiện đúng hai bài, đúng thứ tự"
    echo "       3. đổi lại «Theo chuyên mục», chọn một chuyên mục có nhiều bài, bấm tăng ở «Bỏ qua mấy bài đầu»: bài đầu tiên biến khỏi khối, giảm lại thì bài đó trở về"
    echo "       4. cũng trang nháp đó, khối liên hệ: gõ hai số điện thoại cách nhau bằng dấu gạch, trang hiện đủ cả hai số như đã gõ"
    echo "       5. danh sách bài viết, hai người, hai máy: một người mở một bài để sửa; người kia tải lại danh sách thì thấy tên người đang sửa ở dòng đó, chỉ «Xem» được, chưa đổi trạng thái hay đưa vào Thùng rác được; người đầu đóng bài thì ít phút sau dòng đó trở lại như thường"
    echo "       6. danh sách trang và danh sách sản phẩm: mở, tìm và lọc như trước"
    echo "       7. trang nền tảng, nhóm «Gói dịch vụ», «Xác nhận tiền đã về»: chỉ người được xem phần thanh toán của nền tảng mới thấy mục này. Mở được, đổi được giữa bốn nhóm đơn; chưa có đơn thì ghi là không có đơn nào chờ tiền. ĐỪNG thử bấm «Ghi nhận tiền» trên đơn thật khi tiền chưa về"
    echo "       8. trang liên hệ của một website, mở trên điện thoại: bấm số điện thoại thì máy mở đúng số để gọi (ô có hai số thì gọi số đầu), bấm email thì mở thư mới"
    echo "       9. trang có logo đối tác, trên điện thoại: thấy hai logo đủ và một phần logo kế, vuốt ngang được"
    echo "      10. trang «Thông báo» của một website: gõ tên một người có trong thông báo cũ vào ô tìm thì ra thông báo đó"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "$REL_GUARD_MSG" 'The request ended in a fault' 'Scheduled background command failed' 'The work for website'; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 8d7b439c back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    rm -f "$PROD/storage/app/ai-writing-guide-$GUIDE_VERSION.md" || echo "LƯU Ý chưa xoá được bản sao tạm của hướng dẫn viết: nhắn AI"
    note "Hướng dẫn viết cho AI dịch và phần tìm kiếm của thông báo giữ như lúc này: bản cũ dùng được cả hai, không phải làm gì."
    note "Khối danh sách bài đã chọn từng bài hoặc bỏ qua mấy bài đầu: bản cũ hiện bài theo chuyên mục của khối, từ bài đầu; khối không có chuyên mục thì trống. Lên lại thì đúng như đã chọn, nếu chưa ai sửa khối đó trên bản cũ."
    note "Màn «Xác nhận tiền đã về» không còn; những gì đã ghi nhận vẫn giữ nguyên."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
