# Release file: prod 219cd3c4 → 306e194c (main). Data checks only, no one-off command; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/219cd3c4-306e194c.sh
# Range (`git log 219cd3c4..306e194c`): #2310, #2329, #2330, #2331, #2335, #2344, #2339, #2340, #2337, #2270, #2323, #2325,
#   #2342, and the last release file (#2347).
#
# No migration, no change of rights, no scheduled job added or moved, no change in composer.lock or pnpm-lock.yaml. Without a
#   migration step 3 checks nothing and step 4 does nothing, so PgBouncer is not restarted.
#   config/bs-ai.php reads 18 names that prod's settings file does not hold, listed in ENV_DEFAULT_OK: AI_REWRITE_* and
#   AI_CHECK_*. With none of them set both switches are false.
#
# The part to watch: the class of the database connection, which every page and every job uses. A transaction whose connection
#   drops saves nothing: each later statement in it, and its commit, is refused with «The database connection was lost inside
#   this transaction», the work that waits for the commit is dropped, and the contact form answers that nothing was sent. No
#   query is added to a page. Between the change of the files in step 5 and the reload in step 7, about half a minute, a worker
#   of the old code may read a class of the new one for the first time: publishing a post, an AI translation, a form, a
#   background job or another action of the admin screens may then answer with an error; in the last second or two before the
#   reload any page may. Done again after the reload, it works. One action is not to be done in that time: a new website made on
#   the console would stand without the invitation to its owner.
#   Step 8 counts the line of a lost connection, the line of a query outside a transaction and the line of a request that ended
#   in a fault, all since the reload, beside the counts of step 0.
#
# What visitors see from the reload on (the purge of every website at the end of the reload in step 7 covers kept pages):
#   - A list of posts holds only posts published in the language of the page, with links in that language; what it skips, counts
#     and says about more is counted over the same posts. On a website with one language the lists stay as they were, unless a
#     published post has no published version in it. Product lists are as before.
#   - The «Xem tất cả» button of a list is drawn too when its typed address is a part of the page, a phone number or an email.
#   - An earlier address of a website that moved answers /robots.txt and /sitemap.xml itself, with its own addresses, so that
#     search engines can follow the move. Every other address there leads to the main one, as before.
#
# What the people of a website see:
#   - The side menu opens the group of the screen and marks its entry on every screen, editing and creating included.
#   - The page builder: the «Xem tất cả» button of a list is set like every other button, and the darkness of a page's title band
#     is chosen in four steps. A band saved with another number keeps it until a step is pressed.
#   - An imported post without a date goes live under the day it was first published on the earlier website.
#   - A passkey made without a fingerprint, face or PIN check passes step two once with that check, and signs in alone from then
#     on; its owner gets one mail and one line in the bell.
#
# What the platform's staff see on the console: one page more, /promotions, «Khuyến mại». It takes platform.billing.manage; to
#   approve one takes a super admin who did not prepare it. The right exists already, and nobody's rights change.
#   The owner of a new website is invited only while the account that makes it still has the password it signed in with.
#
# Switched off, and it stays off:
#   - customers opening an order themselves (platform_settings billing/checkout_enabled), so no customer uses a promotion yet;
#   - writing a post with AI (bs-ai.write_post.enabled); its new choice, only the title and description for Google, is a part of
#     the same panel;
#   - rewriting a text with AI and the check that goes with it (bs-ai.rewrite.enabled, bs-ai.check.enabled): no screen has it;
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on. Step 8 reads them all again; the two of rewriting have a value to read only
#   there, so before the reload their names in the settings file are asked instead.
#
# Background work: no queued class changes its stored form, so what the old code left in the queue is read by the new code. No
#   value the old code left in the cache is read in another way.
#
# Rollback to 219cd3c4 (code only), possible at any time:
#   - A «Xem tất cả» button whose link was chosen from the new list has no button in the old code; the choice stays in the block.
#   - The darkness of a band is the same number in both. Posts that went live under their first day keep that day.
#   - The page /promotions goes. What was recorded there stays, and a promotion that runs goes on in the old code: stop it on the
#     page before going back when it must not run.
#   - The notice of a passkey that signs in alone has no words in the old code: a line already in the bell shows its key, and one
#     still in the queue goes out as the notice of two-step sign-in turned off. The passkey itself is not touched.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 cuts off a job that is running, and the next night goes on with what is left.
#
# After the release. Step 8 checks: the switches, the session cookie, the new build on both sign-in pages, an address only the
#   new code has, the two lists of the earlier address, Horizon, the failed jobs, the app log.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=219cd3c4c2ed9ad0800e81a517a9aa47f57b6c1c
TARGET=306e194caa689e46cc95e5ac0159d784d85da117
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=()
MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
# all in config/bs-ai.php; each has a default there; unset, the two *_ENABLED are false
ENV_DEFAULT_OK=(AI_REWRITE_ENABLED AI_REWRITE_PROVIDER AI_REWRITE_MODEL AI_REWRITE_TIMEOUT AI_REWRITE_BUDGET AI_REWRITE_REPAIR AI_REWRITE_MAX_TOKENS AI_REWRITE_CONCURRENT AI_REWRITE_PLATFORM AI_CHECK_ENABLED AI_CHECK_PROVIDER AI_CHECK_MODEL AI_CHECK_TIMEOUT AI_CHECK_BUDGET AI_CHECK_REPAIR AI_CHECK_MAX_TOKENS AI_CHECK_CONCURRENT AI_CHECK_PLATFORM)
SCHEMA_REMOVED_OK=()
ONEOFFS_PRE=()
ONEOFFS=()

REL_MARK=groupLook     # a name this range adds to the admin's script (the side menu)
BUILD_DYNAMIC=()
BUILD_MARKERS=("resources/js/app.js $REL_MARK" "resources/js/app.js data-nav-entry")

REL_CONSOLE=website.baoson.net     # the console's host
REL_OLD_HOST=av1.baoson.net        # an earlier address of $HOST's website
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 219cd3c4; cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# the names of the switches that a settings file turns on, never a value: written with or without `export`, spaces, quotes and
# a remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(AI_WRITE_POST_ENABLED|AI_REWRITE_ENABLED|AI_CHECK_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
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
rel_guest() { # rel_guest <path>: what a guest gets on the console's host: the status and, for a redirect, the path it leads to
    local s
    s=$(rel_inside "$REL_CONSOLE" "$1" status) || return 1
    sed -E 's#^([0-9]+) https?://[^/]*#\1 #; s# *$##' <<<"$s"
}
rel_switches() { # rel_switches <what a stop says> [<key>|<name> …]: parts of the platform that are off, as the code in service
    # reads them; the keys given are asked too
    local n s x back=$1
    shift
    n=$(rel_count "công tắc cho khách tự đặt đơn" "$REL_CHECKOUT_SQL") || die "không đọc được công tắc cho khách tự đặt đơn"
    [ "$n" = 0 ] || die "công tắc cho khách tự đặt đơn thanh toán đang BẬT, trong khi bản này được duyệt cho lúc nó tắt. $back"
    echo "OK   đang tắt: khách tự đặt đơn thanh toán"
    for x in 'bs-ai.write_post.enabled|AI viết bài' 'tenancy.writes_by_plan|chỉ xem khi gói không có tính năng' "$@"; do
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
    echo "OK   AI viết bài, AI viết lại đoạn văn và AI soát chữ sẽ vẫn tắt (.env không bật)"
}
rel_lists() { # the pages of the website that show lists of posts, each with how many cards it holds, asked inside the server
    local p s
    for p in / /tin-tuc /du-an /tuyen-dung; do
        s=$(rel_inside "$HOST" "$p" body) || die "không gọi được $HOST$p trong máy chủ"
        printf '%s %s\n' "$p" "$(grep -o '<article' <<<"$s" | grep -c . || true)"
    done
}
rel_old_address() { # step 8: the two lists of the earlier address, compared with the main address as it answers now
    local was now s p i all own
    was=$(cat "$STATE/old-address") || die "không đọc được địa chỉ cũ $REL_OLD_HOST trả gì ở bước 0"
    now=$(rel_inside "$REL_OLD_HOST" / status) || die "không gọi được $REL_OLD_HOST trong máy chủ"
    expect "trang chủ địa chỉ cũ $REL_OLD_HOST trả như trước khi lên" "$now" "$was"
    if [[ ! "$was" =~ ^301\ https?://${HOST//./\\.}/ ]]; then
        printf 'LƯU Ý %s không còn chuyển về %s từ trước khi lên (trả: %s): bỏ qua phần kiểm hai tệp của địa chỉ cũ. Nhắn AI.\n' "$REL_OLD_HOST" "$HOST" "$was"
        return 0
    fi

    # its sitemap: there when the main address has one, its own addresses only, and not empty when the main one is not
    now=$(rel_inside "$HOST" /sitemap.xml status) || die "không gọi được sitemap của $HOST trong máy chủ"
    s=$(rel_inside "$REL_OLD_HOST" /sitemap.xml status) || die "không gọi được sitemap của $REL_OLD_HOST trong máy chủ"
    expect "https://$REL_OLD_HOST/sitemap.xml trả như của https://$HOST (code cũ trả 301)" "${s%% *}" "${now%% *}"
    if [ "${now%% *}" = 200 ]; then
        s=$(rel_inside "$REL_OLD_HOST" /sitemap.xml body) || die "không đọc được sitemap của $REL_OLD_HOST"
        s=$(tr '<' '\n' <<<"$s")   # the file is one long line
        all=$(grep -c '^loc>' <<<"$s" || true)
        own=$(grep -cF "loc>https://$REL_OLD_HOST/" <<<"$s" || true)
        expect "địa chỉ trong sitemap của $REL_OLD_HOST: số địa chỉ của chính nó, trên tổng số" "$own" "$all"
        s=$(rel_inside "$HOST" /sitemap.xml body) || die "không đọc được sitemap của $HOST"
        i=$(tr '<' '\n' <<<"$s" | grep -c '^loc>' || true)
        [ "$i" = 0 ] || [ "$all" != 0 ] || die "sitemap của $REL_OLD_HOST không có địa chỉ nào, trong khi của $HOST có $i"
        note "sitemap của $HOST lúc này có $i địa chỉ"
    fi

    # its robots.txt: the platform adds the line of the sitemap, unless the owner's own text names one or the sitemap is off
    s=$(rel_inside "$REL_OLD_HOST" /robots.txt status) || die "không gọi được robots.txt của $REL_OLD_HOST trong máy chủ"
    expect "https://$REL_OLD_HOST/robots.txt (code cũ trả 301)" "${s%% *}" "200"
    s=$(rel_inside "$REL_OLD_HOST" /robots.txt body) || die "không đọc được robots.txt của $REL_OLD_HOST"
    if grep -cxF "Sitemap: https://$REL_OLD_HOST/sitemap.xml" <<<"$(tr -d '\r' <<<"$s")" >/dev/null; then
        echo "OK   robots.txt của $REL_OLD_HOST chỉ tới sitemap của chính nó"
    else
        echo "LƯU Ý robots.txt của $REL_OLD_HOST không chỉ tới sitemap của chính nó: đúng khi chủ website tự ghi dòng Sitemap hoặc tắt sitemap; không phải vậy thì nhắn AI."
    fi

    # the same two at the public address. The old code's redirect is marked private, so Cloudflare has no copy to give; a
    # browser that asked before the release may keep it for up to an hour. Different here: said, not a stop
    for p in /sitemap.xml /robots.txt; do
        now=$(rel_inside "$REL_OLD_HOST" "$p" status) || die "không gọi được $REL_OLD_HOST$p trong máy chủ"
        for i in 1 2 3; do
            s=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://$REL_OLD_HOST$p" || true)
            [ "$s" != "${now%% *}" ] || break
            [ "$i" = 3 ] || sleep 5
        done
        if [ "$s" = "${now%% *}" ]; then echo "OK   https://$REL_OLD_HOST$p từ ngoài trả $s"
        else echo "LƯU Ý https://$REL_OLD_HOST$p từ ngoài còn trả '$s', trong khi máy chủ trả '${now%% *}': 10 phút sau hỏi lại, vẫn vậy thì nhắn AI."; fi
    done
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Bản này không chạy lệnh nào trên dữ liệu"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (khoảng nửa phút): ai đăng bài, dịch bằng AI, gửi biểu mẫu hay làm việc khác trong trang quản trị có thể gặp báo lỗi, một việc nền có thể lỗi; riêng một hai giây ngay trước lúc nạp lại, trang nào cũng có thể lỗi. Làm lại sau khi nạp xong là được; bước 8 đếm việc nền bị lỗi"
        note "!! Đừng tạo website mới trên trang nền tảng trong nửa phút đó: website vẫn được tạo nhưng chủ website không nhận được thư mời"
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
    s=$(rel_inside "$REL_OLD_HOST" / status) || die "không gọi được $REL_OLD_HOST trong máy chủ"
    printf '%s\n' "$s" > "$STATE/old-address"
    note "địa chỉ cũ $REL_OLD_HOST lúc này trả: $s"
    s=$(rel_lists) || die "không đếm được bài trong các danh sách"
    printf '%s\n' "$s" > "$STATE/lists-before"
    note "số bài trên các trang có danh sách lúc này: $(paste -sd';' <<<"$s")"
    for s in "${REL_LINES[@]}"; do printf '%s\t%s\n' "$(rel_logged "$s")" "$s"; done > "$STATE/log-before"
    note "các loại dòng đã có trong nhật ký app trước khi lên (bước 8 so với số này):"
    sed 's/^/       /' "$STATE/log-before"
    s=$(rel_logged_before "$REL_GUARD_MSG")
    [ "$s" = 0 ] || printf 'LƯU Ý đã có dòng «%s» trước khi lên (%s): lỗi có từ trước, nhắn AI trước khi chạy tiếp.\n' "$REL_GUARD_MSG" "$s"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u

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
    s=$(rel_guest /promotions) || die "không gọi được /promotions trên trang nền tảng"
    expect "«Khuyến mại» trên trang nền tảng chuyển khách sang đăng nhập (code cũ trả 404)" "$s" "302 /login"
    rel_switches "Bản mới đang phục vụ. Nhắn AI ngay. $REL_BACK" 'bs-ai.rewrite.enabled|AI viết lại đoạn văn' 'bs-ai.check.enabled|AI soát chữ'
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

    # ---- the lists of posts, and the earlier address: after the log, since a stop here is about these pages alone
    s=$(rel_lists) || die "không đếm được bài trong các danh sách"
    n=$(cat "$STATE/lists-before" || true)
    if [ "$s" = "$n" ]; then echo "OK   các trang có danh sách bài hiện đủ số bài như trước khi lên: $(paste -sd';' <<<"$s")"
    else echo "LƯU Ý số bài trên các trang có danh sách khác trước khi lên. Trước: $(paste -sd';' <<<"${n:-không ghi}"). Lúc này: $(paste -sd';' <<<"$s"). Đúng khi vừa có người đăng hoặc gỡ bài; không phải vậy thì nhắn AI."; fi
    RESUME=7
    rel_old_address
    RESUME=

    # ---- what only a person can check
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. việc hằng ngày, một bài nháp: mở, sửa một chữ, lưu, tải lại trang: chữ mới còn đó. Trên website dùng để thử thì đăng bài đó lên rồi gỡ xuống"
    echo "       2. trang liên hệ của website dùng để thử: gửi một tin, thấy lời cảm ơn, tin có trong trang quản trị"
    echo "       3. menu bên trái: mở một bài để sửa, tạo một trang mới, sửa một sản phẩm: nhóm của màn đó mở sẵn và đúng một mục được tô"
    echo "       4. trang chủ, trang tin tức, trang dự án và trang tuyển dụng của $HOST: các khối danh sách bài có đủ bài như trước. Thiếu một bài thì mở bài đó xem bản tiếng Việt đã «Đã đăng» chưa"
    echo "       5. website có thêm ngôn ngữ thứ hai: ở trang của ngôn ngữ đó, khối danh sách bài chỉ còn bài đã đăng bằng ngôn ngữ đó, bấm vào ra đúng ngôn ngữ. Khối ít bài hơn trước là đúng; khối trống thì báo người viết bài"
    echo "       6. trình dựng trang, một trang nháp, khối danh sách bài: điền «Chữ nút «Xem tất cả»», ở «Khi bấm «Xem tất cả»» chọn một trang rồi lưu, xem thử: nút hiện và mở đúng trang. Khối «Băng tiêu đề trang» có ảnh: bấm từng nấc của «Độ tối của lớp phủ», ảnh tối dần"
    echo "       7. các nút «Xem tất cả» đang có trên trang chủ $HOST: vẫn hiện, bấm ra đúng trang"
    echo "       8. trang nền tảng, nhóm «Gói dịch vụ», «Khuyến mại»: chỉ người được sửa phần thanh toán của nền tảng thấy mục này. Mở được, chưa có chương trình thì ghi là chưa có. Chỉ cần mở xem: nháp đã lưu thì không xóa được, còn «Lưu và chạy» thì chương trình chạy ngay"
    echo "       9. đăng nhập bằng khóa truy cập như mọi ngày. Khóa nào được hỏi thêm mật khẩu một lần thì đăng nhập bằng mật khẩu rồi dùng khóa ở bước 2, lần sau khóa đăng nhập thẳng. Khóa không hỏi vân tay, khuôn mặt hay mã PIN thì vẫn chỉ dùng ở bước 2"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 219cd3c4 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Nút «Xem tất cả» của khối danh sách đã chọn đích theo kiểu mới: bản cũ không hiện nút. Lên lại thì đúng như đã chọn, nếu chưa ai sửa khối đó trên bản cũ."
    note "Khối danh sách bài trở lại như trước: có thể hiện cả bài chưa đăng bằng ngôn ngữ của trang."
    note "Màn «Khuyến mại» không còn; những gì đã ghi vẫn giữ nguyên, và chương trình đang chạy thì vẫn chạy trên bản cũ. Cần dừng một chương trình thì nhắn AI."
    note "Ai vừa có khóa truy cập đăng nhập thẳng được: dòng báo trong chuông có thể hiện một mã thay cho câu chữ, hoặc thư báo nhầm là «đã tắt xác thực 2 lớp». Khóa và xác thực 2 lớp của người đó không đổi."
    note "Địa chỉ cũ $REL_OLD_HOST lại chuyển cả sitemap và robots.txt về $HOST như trước."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
