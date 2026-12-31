# Release file: prod ff78d16c → c05281d8 (main). No migration, no one-off command; the engine (scripts/deploy/deploy.sh) does
# every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/ff78d16c-c05281d8.sh
# Range (`git log ff78d16c..c05281d88`): #2608, #2617, #2618, #2619, #2625, #2632, #2634, #2635; and #2631 (a package of the
#   browser tests), #2621, #2623, #2626, #2629 (tests), #2624 (CI), #2622 (the release file before this one).
#
# The database does not change and PgBouncer is not started again. No settings name is added or read anew, no scheduled command is
#   added or taken away, no queued job changes, no PHP package changes.
# Declared: npm (#2631). pnpm-lock.yaml and pnpm-workspace.yaml name one newer package, ws 8.23.4, which only the browser tests of
#   the CI use: nothing of it is in the build or on the pages. Step 6 fetches it, as `pnpm install` does for every changed
#   lock file. Should that fail, the run stops there while the old code goes on serving beside the new files: run again from step 6,
#   or roll back.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds in the releases before this one and here the time
#   to fetch that package besides, old and new code work side by side: a worker keeps the classes it has used, reads the other
#   classes from the new files, and draws the screens already compiled. The pages visitors read are not affected. On such a worker
#   these can answer with an error, and nothing is stored then:
#   - moving, deleting or merging a category whose posts come into «Thư viện tài liệu» by it; and, on a website with that library,
#     deleting any category outside it without choosing another one for its posts;
#   - rarely, the page shown inside the page builder.
#   Between the clearing of the screens and the reload, seconds, EVERY SCREEN of a website's admin opened or loaded again on such
#   a worker can answer with an error: the new frame holds the lock box, whose addresses the old worker does not know. The error page
#   is then drawn without its menu. Saving on a screen already open works, and so do the sign-in pages and the platform's own console.
#   At the reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about
#   five seconds may be cut off (measured on a private copy of the server, before its own software was renewed on 28/12). Should
#   the server not take that order, its container starts again and the website is away for a few seconds. Done again when step 7
#   has ended, it works.
#
# What visitors get (#2632); one stylesheet of the public pages changes, sf-consent.css:
#   - the list of official documents («Văn bản»), on a website that has one: where large text leaves the table too little room, a
#     computer shows the cards of the phone too. At the usual text size it is as before;
#   - on a page with the cookie bar, a link reached with the Tab key is scrolled clear of the bar.
#   The file of the block «Bố cục cột (tự do)» changes (#2634), and what it gives a visitor does not: only the frame of the page
#   builder asks it to keep the places still to fill.
#
# What the people of a website get:
#   - «Khóa màn hình» in the menu under one's own name (#2617). It covers every open tab of that admin, and the server answers that
#     session with the box «Màn hình đã khóa» alone, also after a reload or in a new tab, until the member gives their password, or the
#     6 digits of their authenticator app. What was being typed stays. «Đăng xuất» is always there. NOBODY IS LOCKED BY THIS RELEASE:
#     who is signed in stays so, and a screen is locked only when its member presses that row. An account with neither a password nor
#     the app does not get the row; nor does a support visit, nor the platform's own console. For the website's own pages a
#     locked session is a visitor's. Too many wrong tries leave a line in «Nhật ký hệ thống» of the platform's console,
#     not in the website's own log;
#   - a page of the admin opened before the reload has no such box: it is not covered when another tab locks the
#     screen, and what it asks is refused meanwhile. It is loaded again once, as after every release;
#   - the page builder: «Lên» and «Xuống» pressed quickly all count, and in Firefox words opened on the page stay open (#2635);
#     a block «Bố cục cột (tự do)» keeps the place of a picture not chosen yet and of an empty column, with the button that fills it (#2634);
#   - in the dark theme the words of the writing area can be read (#2619); a message no longer covers the save bar at the end of a
#     page (#2618); a locked «Dịch» of the categories and the media library says so with a lock and stays until closed, and
#     «Xem gói nâng cấp» lands on the plans also where the page is drawn late (#2625);
#   - «Thư viện tài liệu» (#2608): a change that brings posts into it waits for a file of theirs that is on its way to the Trash,
#     so it counts the post as one without a file, as the Trash then leaves it. A scheduled document without a file
#     keeps its time: another time is refused before anything is stored, and what was typed stays on the screen. The media library says
#     why a chosen file stays.
#
# Switched off, and it stays off:
#   - learning a website's manner of writing from its own posts, its screen «Văn phong thương hiệu» and the choice of its notice
#     on the account page (bs-ai.learn_voice.enabled; the screen shows only while the writing assistant is on);
#   - customers opening an order themselves, and with it the page of a further website and what leads to it (platform_settings
#     billing/checkout_enabled);
#   - writing a post with AI, the check step of its panel and the button that asks the owner for it included, rewriting a text
#     with AI and the check that goes with it (bs-ai.write_post.enabled, bs-ai.rewrite.enabled, bs-ai.check.enabled);
#   - connecting Claude Code to a website (mcp.connections.enabled);
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on, or when the settings file would switch one on at the reload. Step 8 reads them
#   all again.
#
# Rollback to ff78d16c (code), possible at any time while ordering is off; the rollback itself removes nothing. What the older code does
#   with what was stored meanwhile:
#   - it has no lock of the screen: a session locked before is an ordinary signed-in one again. A tab that still shows the box
#     cannot be opened by it any more: the page is loaded again. The marks of the locked sessions stay in Valkey, 30 days
#     from the last look at them, so when this release is put up
#     again a session still locked asks for the password or the code again;
#   - «Nhật ký hệ thống» of the console names the new kind of line by its general words. Everything else saved meanwhile is read as before.
#   While the files change back and until the reload more fails than on the way up, since the files this release adds are gone from
#   the disk: EVERY SCREEN of a website's admin opened or loaded again, on every worker, until the screens are cleared right before
#   the reload (the frame in use still asks for the lock box); «Khóa màn hình» and «Mở khóa»; the changes of categories named
#   above; and, on a worker that had served no page since it started, the sign-in pages and what is done on a screen already
#   open, the platform's console included. The public pages are not affected. After the reload it works.
#   The packages are installed and the build is made anew within that time (`pnpm install` with the older ws). Should that fail, the
#   run stops there and those screens go on failing: run "rollback" again at once.
#   The pages kept at the edge are dropped, as at every release. The rollback leaves the server's own software (the images of the wave
#   of 28/12) as it is: going back in that is
#   `scripts/deploy/runtime-wave-prod-261228.sh rollback`, apart from this one.
#   Further back than ff78d16c, a website that asks its members for the authenticator app no longer does: they work without it, and may turn
#   their own app off meanwhile; its row stays and counts again once ff78d16c or later is back (7f1d94e9-ff78d16c.sh).
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What the
#   releases before this one add, and what is not shown without them, is in the headers of their files.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). One daily job starts at 05:40 and may go on
#   until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and the next night
#   goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: the addresses with the server's file, a list past its end, a redirect with a question, the
#   sitemap and /llms.txt against what they named before, the session cookie, the build on both sign-in pages, what a guest gets from
#   «Tài khoản của tôi», the switcher's list and the page of a further website, that the workers know the two addresses of the
#   lock, the AI providers against the state before, the switches, Horizon, the failed jobs, the app log, the cards of six
#   lists by their links and order, and the buttons of the blocks at 20 addresses (18 pages, /llms.txt and an unknown one) by their
#   words and address. Step 6 looks for this release's own strings in the build.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=ff78d16c7af1053af7059bdae59bcb7a9db77baa
TARGET=c05281d88c2481a43278465c9e20a67d743d1848
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the list of official
# documents (/van-ban, on a website that has one), the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /van-ban /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi' /admin/account /admin/websites/mine /admin/settings/advanced /admin/settings/plan-usage)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
# npm: one newer package of the browser tests (ws), in pnpm-lock.yaml and pnpm-workspace.yaml
DECLARED=(npm)
MIGRATIONS=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
# the name the box of the lock is registered under, its mark in the admin's stylesheet, the rule of the cookie bar, and the mark of a
# picture's place in the page builder's frame
BUILD_DYNAMIC=()
BUILD_MARKERS=('resources/js/app.js bsScreenLock' 'resources/css/app.css data-lock-cover' 'resources/css/sf-consent.css html:has(.sf-cookie-room)' 'resources/css/sf-builder-bridge.css data-pb-nopic')

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
REL_DNS_MSG='the target host did not resolve'     # a check of the domains gave its run up
REL_BAND_MSG='join billing_checkouts c on c.site_id = s.id'     # a failed read of the payment band leaves its query in the log
REL_READS_MSG='A page read by an AI tool was not counted'     # the page went out; one number is missing
REL_CACHE_MSG='could not read the memory use of the cache server'     # the hourly look at the cache's memory got no answer
REL_PRICE_MSG='the price entered in ai_model_prices is not used'     # the cost is written at the configuration's price
REL_NO_PRICE_MSG='has no list price ('     # no price anywhere: the cost is written as 0
REL_LOCK_MSG='The lock of the screen was not kept'     # the cache server did not take a lock: the page asks again by itself
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" "$REL_DNS_MSG" "$REL_READS_MSG" "$REL_CACHE_MSG" "$REL_PRICE_MSG" "$REL_NO_PRICE_MSG" "$REL_LOCK_MSG" 'Scheduled command [' 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về ff78d16c; cơ sở dữ liệu không đổi. Sau khi lùi không còn «Khóa màn hình»: phiên nào đang khóa lại dùng được như thường. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# whether the platform invites to a higher plan (1) or not (0)
REL_INVITE_SQL="select count(*) from platform_settings where group_name = 'plans' and key = 'config' and value -> 'upgrade_invitation' = 'true'::jsonb"
# the AI providers: entered but not active with the driver the AI jobs call, then the keys stored for any of them (one added and not saved
# yet too). Numbers only
REL_AI_SQL="select (select count(*) from ai_providers where driver = 'anthropic' and status <> 'active') || ' ' || (select count(*) from ai_provider_keys)"
# the names of the switches that a settings file turns on, never a value: written with or without `export`, spaces, quotes and
# a remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(AI_WRITE_POST_ENABLED|AI_REWRITE_ENABLED|AI_CHECK_ENABLED|AI_LEARN_VOICE_ENABLED|MCP_CONNECTIONS_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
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
rel_leads() { # rel_leads <host> <path>: the status, and where a redirect leads as a path of that host, asked inside the server
    local h
    h=$(docker exec "${PREFIX}app" curl -s -m 10 -D - -o /dev/null -H "Host: $1" -H 'X-Forwarded-Proto: https' "http://localhost:80$2") || return 1
    tr -d '\r' <<<"$h" | awk -v own="https://$1" 'NR == 1 { s = $2 } tolower($1) == "location:" { to = $2 } END { if (index(to, own "/") == 1) to = substr(to, length(own) + 1); print s (to == "" ? "" : " " to) }'
}
rel_posted() { # rel_posted <path>: the status of an empty POST of a guest, asked inside the server. The check of the form token,
    # the first of every such address, refuses it (419); an address the workers do not know answers 405
    docker exec "${PREFIX}app" curl -s -m 10 -X POST -o /dev/null -w '%{http_code}' -H "Host: $HOST" -H 'X-Forwarded-Proto: https' "http://localhost:80$1"
}
rel_named() { # the addresses the sitemap and /llms.txt name, one a line, asked inside the server
    local s
    s=$(rel_inside "$HOST" /sitemap.xml body) || die "không gọi được sitemap.xml trong máy chủ"
    { grep -oE '<loc>[^<]*' <<<"$s" || true; } | sed 's/^<loc>/sitemap /' | sort
    s=$(rel_inside "$HOST" /llms.txt body) || die "không gọi được llms.txt trong máy chủ"
    { grep -oE '\]\(https?://[^)]*' <<<"$s" || true; } | sed 's/^](/llms /' | sort
}
rel_switches() { # rel_switches <what a stop says>: parts of the platform that are off, as the code in service reads them
    local n s x back=$1
    n=$(rel_count "công tắc cho khách tự đặt đơn" "$REL_CHECKOUT_SQL") || die "không đọc được công tắc cho khách tự đặt đơn"
    [ "$n" = 0 ] || die "công tắc cho khách tự đặt đơn thanh toán đang BẬT, trong khi bản này được duyệt cho lúc nó tắt. $back"
    echo "OK   đang tắt: khách tự đặt đơn thanh toán"
    for x in 'bs-ai.write_post.enabled|AI viết bài' 'bs-ai.rewrite.enabled|AI viết lại đoạn văn' 'bs-ai.check.enabled|AI soát chữ' 'bs-ai.learn_voice.enabled|AI học văn phong của website' 'mcp.connections.enabled|kết nối Claude Code với website' 'tenancy.writes_by_plan|chỉ xem khi gói không có tính năng'; do
        s=$(rel_config "${x%%|*}") || die "không đọc được ${x%%|*}"
        [ "$s" = false ] || die "${x#*|} (${x%%|*}) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt. $back"
        echo "OK   đang tắt: ${x#*|}"
    done
}
rel_before() { # steps 0 and 5, while the old code serves: a stop here leaves the website as it was
    local s x old='Website vẫn chạy bản cũ. Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật'
    rel_switches "$old"
    # names only, never a value. The file is read itself, since a line added after the last reload is not in the
    # configuration the old code runs on, and step 7 would switch it on
    s=$(sed -nE "$REL_ENV_ON" "$PROD/.env" | paste -sd' ') || die "không đọc được tên các khóa trong .env"
    [ -z "$s" ] || die ".env trên máy chủ có dòng $s không phải false, 0 hay để trống, trong khi bản này được duyệt cho lúc phần đó tắt. Website vẫn chạy bản cũ. Anh bỏ dòng đó khỏi .env rồi chạy lại từ bước này; hoặc nhắn AI làm tệp khai báo cho lúc nó bật"
    echo "OK   AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong và kết nối Claude Code sẽ vẫn tắt (.env không bật)"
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
        note "Cơ sở dữ liệu không đổi, không có gì phải khởi động lại ở phần đó"
        note "Người xem website: danh sách «Văn bản» (website có mục này) hiện dạng thẻ khi cỡ chữ lớn làm bảng không đủ chỗ; liên kết tới được bằng phím Tab không còn nằm dưới thanh hỏi cookie. Ngoài ra không có gì đổi"
        note "!! Trang quản trị của website có dòng mới «Khóa màn hình» trong bảng chọn dưới tên mình: bấm thì mọi tab của phiên đó bị che, mở lại bằng mật khẩu hoặc mã 6 số trong ứng dụng xác thực. Bản này không tự khóa ai, ai đang đăng nhập vẫn đăng nhập"
        note "Bước 6 tải một gói mới dùng cho kiểm thử (ws 8.23.4), không nằm trong website; tải lỗi thì bản cũ vẫn phục vụ, chạy lại từ bước 6"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây ở các bản trước, lần này thêm lúc tải gói) mã cũ và mã mới chạy cạnh nhau. Trang khách xem không bị ảnh hưởng; trong quản trị, việc chuyển, xóa hay gộp chuyên mục đưa bài vào «Thư viện tài liệu», và ở website có mục đó cả việc xóa một chuyên mục khác mà không chọn nơi chuyển bài, có thể báo lỗi và khi đó chưa lưu gì. Vài giây ngay trước lúc nạp lại, mọi màn quản trị của website mở mới có thể báo lỗi; mở lại sau bước 7 là được. Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "Nếu lùi: từ lúc tệp đổi về tới lúc nạp lại, mọi màn quản trị của website mở mới hay tải lại đều báo lỗi, trang khách xem thì không; nạp lại xong thì mở lại là được. Bước cài gói và dựng giao diện nằm trong khoảng đó: nếu hỏng thì chạy «rollback» lại ngay"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_before   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
    [ ! -s "$STATE/t7" ] || echo "LƯU Ý phiên nào đã khóa màn hình từ lần lên trước của bản này mà chưa mở khóa thì sau khi nạp lại sẽ lại hỏi mật khẩu hoặc mã 6 số. Đó là đúng."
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
    s=$(rel_named) || die "không đọc được sitemap và llms.txt"
    printf '%s\n' "$s" > "$STATE/named-before"
    note "số địa chỉ mà sitemap.xml và llms.txt nêu lúc này: $(grep -c '^sitemap ' <<<"$s" || true) và $(grep -c '^llms ' <<<"$s" || true)"
    # AI: numbers to compare in step 8, never a stop
    s=$(q "$REL_AI_SQL") || s='không đọc được'
    printf '%s\n' "$s" > "$STATE/ai-before"
    note "nhà cung cấp AI đang dùng mà không ở trạng thái hoạt động, và số khóa đã lưu ở «Điều phối AI», lúc này: $s"
    # kept when step 0 runs again: what an earlier try logged is not «before the release»
    if [ ! -s "$STATE/log-before" ]; then
        for s in "${REL_LINES[@]}"; do printf '%s\t%s\n' "$(rel_logged "$s")" "$s"; done > "$STATE/log-before"
    fi
    note "các loại dòng đã có trong nhật ký app trước khi lên (bước 8 so với số này):"
    sed 's/^/       /' "$STATE/log-before"
    s=$(rel_logged_before "$REL_GUARD_MSG")
    [ "$s" = 0 ] || printf 'LƯU Ý đã có dòng «%s» trước khi lên (%s): lỗi có từ trước, nhắn AI trước khi chạy tiếp.\n' "$REL_GUARD_MSG" "$s"
}

release_smoke() { # after the engine asked every address of PAGES again
    local css js s n out u

    # ---- the build in place: a worker reads the build's list of files once in its life, so one that had read an older list
    # may name an older file. Step 7 cures it
    RESUME=7
    rel_cookies
    css=$(jq -er '."resources/css/app.css".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/css/app.css"
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng CSS của bản build đang có trên máy chủ ($css)" "$([ "$(grep -cF -- "/build/$css" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
        expect "https://$u dùng mã JS của bản build đang có trên máy chủ ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_inside "$HOST" /admin/websites/new status) || die "không gọi được trang «Tạo website mới» trong máy chủ"
    # the same as an older page behind the same gates gives, whatever a website's own settings make of it
    n=$(rel_inside "$HOST" /admin/settings/billing status) || die "không gọi được trang thanh toán của quản trị trong máy chủ"
    expect "người chưa đăng nhập mở /admin/websites/new được trả như trang thanh toán của quản trị" "$s" "$n"
    # a guest is led to the sign-in page. A 200 or an error here is a fault, whatever the page above answers
    for u in /admin/websites/mine /admin/account; do
        s=$(rel_leads "$HOST" "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập hỏi $u được đưa tới trang đăng nhập" "$s" "302 /admin/login"
    done
    # the lock of the screen: its two addresses answer as an older one behind the same gates, so the workers know them
    n=$(rel_posted /admin/session/ping) || die "không gọi được /admin/session/ping trong máy chủ"
    for u in /admin/session/lock /admin/session/unlock; do
        s=$(rel_posted "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập gửi tới $u bị từ chối như ở /admin/session/ping" "$s" "$n"
    done
    # ---- AI: what people may have changed since the reload is said, not stopped for
    s=$(q "$REL_AI_SQL") || s='không đọc được'
    n=$(cat "$STATE/ai-before" || true)
    if [ "$s" = 'không đọc được' ]; then echo "LƯU Ý không đọc được các nhà cung cấp AI. Nhắn AI."
    elif [ "$s" = "$n" ]; then echo "OK   nhà cung cấp AI không hoạt động và số khóa đã lưu như trước khi lên: $s"
    else echo "LƯU Ý nhà cung cấp AI không hoạt động và số khóa đã lưu: lúc này '$s', trước khi lên '$n'. Đúng khi nhân sự vừa đổi ở «Điều phối AI»; không phải vậy thì nhắn AI."; fi
    # ---- one address for a page, a list past its end, a redirect with a question: settled by the releases before, asked again. The server starts index.php apart from the workers; the last address of
    # the list is answered by one of them
    while read -r n u s; do
        out=$(rel_leads "$n" "$u") || die "không gọi được https://$n$u trong máy chủ"
        expect "https://$n$u chuyển về địa chỉ gọn" "$out" "301 $s"
    done <<EOT
$HOST /index.php /
$HOST /index.php/lien-he /lien-he
$HOST /index.php/lien-he?a=1&b=%20x /lien-he?a=1&b=%20x
$HOST /index.php/admin/login /admin/login
$REL_CONSOLE /index.php/login /login
$HOST /frankenphp-worker.php/lien-he /lien-he
EOT
    # only while Vietnamese is the website's default language, which its people may change
    s=$(rel_leads "$HOST" '/vi/lien-he?utm_source=x') || die "không gọi được /vi/lien-he trong máy chủ"
    if [ "$s" = '301 /lien-he?utm_source=x' ]; then echo "OK   /vi/lien-he?utm_source=x chuyển về địa chỉ gọn và giữ phần sau dấu hỏi"
    else echo "LƯU Ý /vi/lien-he?utm_source=x trả '$s', chờ '301 /lien-he?utm_source=x'. Đúng khi website đã đổi ngôn ngữ mặc định; không phải vậy thì nhắn AI."; fi
    s=$(rel_leads "$HOST" '/tin-tuc?page=50') || die "không gọi được /tin-tuc?page=50 trong máy chủ"
    if [ "$s" = 404 ]; then echo "OK   trang danh sách quá bài cuối cùng (/tin-tuc?page=50) trả 404"
    else echo "LƯU Ý /tin-tuc?page=50 trả '$s', chờ 404. Đúng khi mục Tin tức có tới 50 trang bài; không phải vậy thì nhắn AI."; fi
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

    s=$(rel_named) || die "không đọc được sitemap và llms.txt"
    n=$(cat "$STATE/named-before" || true)
    if [ -z "$n" ]; then echo "LƯU Ý trước khi lên không đọc thấy địa chỉ nào trong sitemap.xml và llms.txt, nên phép so không chứng minh gì. Nhắn AI."
    elif [ "$s" = "$n" ]; then echo "OK   sitemap.xml và llms.txt nêu đúng các địa chỉ như trước khi lên: $(grep -c . <<<"$s" || true)"
    else
        echo "LƯU Ý sitemap.xml hoặc llms.txt khác trước khi lên (< trước, > lúc này). Đúng khi vừa có người đăng, gỡ hay sửa; không phải vậy thì nhắn AI:"
        diff <(printf '%s\n' "$n") <(printf '%s\n' "$s") | grep '^[<>]' | sed -n '1,20s/^/       /p' || true
    fi

    # ---- what only a person can check
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy, và tab đó không tự che khi khóa màn hình ở tab khác."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. đăng nhập một lần bằng email và mật khẩu đúng, trong cửa sổ ẩn danh, qua cả bước mã xác nhận nếu có: vào được như mọi khi. Thành viên của một website đăng nhập ở trang quản trị của website đó; nhân sự nền tảng đăng nhập ở https://$REL_CONSOLE/login, không ở trang của website"
    echo "       2. trong trang quản trị, mở lần lượt ba mục ở thanh bên rồi bấm Quay lại của trình duyệt: mỗi lần hiện đúng trang, không trắng, không phải tải lại"
    echo "       3. việc hằng ngày, một bài nháp: mở, sửa một chữ, lưu, tải lại trang: chữ mới còn đó"
    echo "       4. trang chủ, một bài viết và trang liên hệ của từng website: như trước"
    echo "       5. ở trang quản trị của một website, bấm tên mình ở góc trên rồi «Khóa màn hình»: hiện hộp «Màn hình đã khóa»; tải lại trang: hộp vẫn còn; nhập mật khẩu của mình rồi «Mở khóa»: về đúng trang đó. Tài khoản chưa có mật khẩu thì hộp hỏi mã 6 số của ứng dụng xác thực; chưa có cả hai thì không có dòng này (mới ở bản này)"
    echo "       6. chọn giao diện Tối, mở một bài nháp có tiêu đề nhỏ và vài đoạn chữ: chữ trong vùng soạn đọc rõ (sửa ở bản này)"
    echo "       7. trong trình dựng của một trang nháp có từ bốn khối: ở danh sách khối, bấm «Xuống» của khối đầu hai lần thật nhanh: khối xuống hai chỗ (sửa ở bản này)"
    echo "       8. cũng trang nháp đó: thêm khối «Bố cục cột (tự do)», thêm một phần tử Ảnh mà chưa chọn ảnh: chỗ của ảnh hiện trên trang với nút «Bấm để thêm ảnh» (mới ở bản này)"
    echo "       9. website có từ hai ngôn ngữ: một bài nháp ngắn đã lưu, mở bản ngôn ngữ còn trống, bấm «Dịch bản …»: ra bản dịch như trước (trừ từ AI theo độ dài bài)"
    n=$(q "$REL_INVITE_SQL") || n=0   # the list goes on without that line
    [ "$n" = 0 ] || echo "       10. trên điện thoại, người quản lý thanh toán của một website mở một mục mà gói chưa có, bấm «Xem gói nâng cấp»: trang dừng đúng chỗ chọn gói (sửa ở bản này)"
    echo "     Sau ít nhất một ngày, xem lượt đọc của các công cụ AI đã được đếm chưa: bảng của lệnh này nêu tên từng công cụ (đầu tháng thì đổi 1 thành 2 để thấy cả tháng trước); vẫn ghi «nothing counted» thì nhắn AI:"
    echo "       docker exec ${PREFIX}app php artisan ai-reads:report --months=1"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc; dòng «$REL_PRICE_MSG» và «$REL_NO_PRICE_MSG» chỉ nói về số chi phí ghi lại, AI vẫn chạy; dòng «$REL_LOCK_MSG» là một lần khóa màn hình chưa được nhận, trang tự gửi lại):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put ff78d16c back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "!! Không còn «Khóa màn hình»: phiên nào đang khóa lại dùng được như thường. Tab nào còn hiện hộp «Màn hình đã khóa» thì tải lại trang đó. Lên lại bản này thì phiên chưa mở khóa lại hỏi mật khẩu hoặc mã 6 số."
    note "«Nhật ký hệ thống» gọi loại dòng mới bằng câu chung; mọi thứ đã lưu vẫn còn nguyên."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, màn quản trị mở mới và vài lần lưu có thể đã báo lỗi: làm lại là được."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi xa hơn ff78d16c thì website đã bật «Bắt buộc thành viên bật xác thực 2 lớp» không còn bắt buộc, và trong lúc đó thành viên tự tắt được ứng dụng của mình; đọc đầu các tệp khai báo của những bản đó trước."
    note "Lên lại: chạy dòng tmux với $forward."
}
