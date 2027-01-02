# Release file: prod 69ad8f2c → e74b9db2 (main). No migration, no one-off command; the engine (scripts/deploy/deploy.sh) does every
# generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/69ad8f2c-e74b9db2.sh
# Range (`git log 69ad8f2c..e74b9db2`), thirteen merged pull requests and 85 files as the cap of a release counts them (84 without the
#   release file before this one; the plan run counts more folders): #2704, #2705, #2711, #2714, #2715, #2716, #2719, #2720, #2721, #2725,
#   #2726; one of tests only, #2722; and the release file before this one, #2713.
#
# The database: nothing. No migration, and no step of this file writes a row.
# No PHP or npm package changes, no image, no file of the server or of Cloudflare, no permission or role, no route, no command of the
#   schedule, no name of the settings file (.env). Three configuration files change, in values the code itself holds:
#   - config/mail.php (#2721): the seconds one answer of a mail server and one whole mail may take, for the platform's outbox and the
#     notices of the operators;
#   - config/filesystems.php (#2721): for the three stores on R2, the seconds to connect, the seconds a call may stand still, and how often one is
#     tried again. A large file that moves takes as long as it needs;
#   - config/bs-ai.php (#2704): remarks only.
#
# Queues. One mail moves to the queue, the one with the link that confirms an address (#2720): a queued notification of its own,
#   VerifyEmailLinkNotification, encrypted, three tries, not sent any more when its link has ended. Horizon takes it where it takes the other
#   mails of the accounts. One asked for right after the reload may still be taken by an older background worker: that one reads the new class
#   from the disk and sends it; its line in the list of mails may then be without its own name.
#   The run that rewrites the addresses of a website (ReflowPermalinks, #2711, #2716) gets one number more in its job, which starts at 0 in a
#   job the old code left behind. The place of a run is kept in the database in the same form as before: a run under way at the switch goes on from
#   its last finished part, and the two codes hold the same lock of the website, so they never write side by side. Should all three tries of
#   its job fall in the switch, the run starts again where it stood when somebody opens the screen of the addresses in the settings
#   once its last progress is 15 minutes old.
#   Steps 0 and 8 say how many websites have a run that has begun; neither stops for it. A change saved a moment ago, whose run has not
#   made its first step, is not in that number.
# Cache. The counters of the ceilings keep their names, their numbers and their windows (#2726): what is counted at the switch goes on counting.
#   New are the places long waits share (#2704), locks under «waiting-place:» that end by themselves: 30 seconds to a little over a minute after a
#   request that was cut off at the reload. Work on the queue takes none. No other form in the cache changes, and no page of a website does.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds in the releases before this one, old and new code
#   work side by side: a worker keeps the classes it has used, reads the other classes from the new files, and draws the
#   screens already compiled. On such a worker these can answer with an error, and nothing is stored then:
#   - putting a video into a text (#2719);
#   - a translation or a title suggestion by AI (#2704), with no AI word charged;
#   - rarely, bringing in pictures from Google Drive, which is switched off (see below).
#   Between the clearing of the screens and the reload, seconds, also: the editor of a post, the editor of a product and
#   «Khối dùng chung» (#2705, #2719). Opened again after step 7, they work. The website itself is drawn as before all the while.
#   At the reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about
#   five seconds may be cut off. Should the server not take that order, its container starts again and the website is away for a
#   few seconds. Done again when step 7 has ended, it works.
#
# What visitors get: no page of a website looks or reads differently.
#
# What the people of a website get:
#   - «Khối dùng chung» has a second tab, «Vị trí đặt», for who may manage the blocks and the settings, on a plan with shared blocks (#2705): which shared blocks the whole website shows in
#     each place around the lists, the posts and the products, one language at a time. A save is in the activity log. Nothing that is
#     placed today changes by the release;
#   - «Giao diện trang quản trị» in the settings is called «Giao diện mặc định cho thành viên» (#2705); the choices stay;
#   - a video in a text is a card in the editor (#2719): pressed, it opens «Sửa video» with its options, «Lưu thay đổi» and «Xóa video»;
#   - what is pasted, dropped or typed as source into a writing area shows at once what a post can have (#2725): headings, lists,
#     tables and links stay, Word's too, and so do the words of any other tag;
#   - the second step of the sign-in shows its line about the code while the step is still to be passed, and goes back to the sign-in page when
#     the first step has run out (#2715);
#   - the sign-in does not wait for the mail that confirms an address: it arrives a moment later (#2720). Six an hour for an account, as before.
#     One that could not be sent after three tries is in the activity log, «Không gửi được thư xác minh email»;
#   - translations, title suggestions, the test of a webhook, test mails, a picture by its address (and the reading of an old website, which
#     belongs to the Claude Code connection, switched off) share a number of places (#2704, #2721). With none free the page says that the system is busy, and nothing is
#     charged; a webhook test counts as one of the website's tests of that minute;
#   - a call to another service that a page waits for ends within its own time and says so in plain words (#2721);
#   - a translation that meets the month's last AI words in use says that they are in use elsewhere (#2714);
#   - a save of a category, a post or a product while the addresses of the website are rewritten waits for one part of 500 items at most, some
#     seconds, and the address is written from what was saved (#2711, #2716).
# The ceilings (sign-in codes, reset links, exports, requests for help and others) keep their numbers and their answers (#2726).
#
# Pages of the admin opened before the reload go on with the older editor until they are loaded again: a video is a plain frame there, and a
#   save stores what it stored before. Nothing typed is lost; people save first and load the page again.
#
# Switched off, and it stays off:
#   - learning a website's manner of writing from its own posts (bs-ai.learn_voice.enabled);
#   - customers opening an order themselves, and with it the page of a further website (platform_settings billing/checkout_enabled);
#   - writing a post with AI, rewriting a text with AI and the check that goes with it (bs-ai.write_post.enabled, bs-ai.rewrite.enabled,
#     bs-ai.check.enabled);
#   - connecting Claude Code to a website (mcp.connections.enabled);
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code).
#   Steps 0 and 5 stop when one of them is on, or when the settings file would switch one on at the reload. Step 8 reads them
#   all again.
# Off as well, by itself and without a stop: choosing pictures in Google Drive, until staff enter the keys of a Google app with
#   `media:google-picture-keys`. Of those keys only the secret is kept encrypted. Step 8 says how it stands and does not stop for it.
#
# Rollback to 69ad8f2c (code), possible at any time while ordering is off; the database has nothing to go back:
#   - a mail with the link that confirms an address that still waits in the queue ends among the failed jobs: the older code does not know
#     its class. Nobody gets that mail, and no line of the activity log says so. Whoever waits for it signs in again and gets another, sent
#     by the older code; the one that failed stays counted in the six of its hour;
#   - any other mail of the queue that a background worker takes up between the files changing back and the end of the rollback (a code of the
#     sign-in, a link to a new password, an invitation, a notice of a form) may end among the failed jobs as well: the way mails are sent
#     has files of its own in this release. Who waits for a code or a link asks for it again; the failed jobs are read after the rollback,
#     a notice of a form is sent again from there (the message of the visitor itself is kept in «Khách liên hệ»);
#   - a run that rewrites addresses goes on from where it stood: the older code reads the same place in the database, and leaves the added
#     number of a waiting job aside. What was moved stays, redirects included;
#   - posts saved meanwhile stay as they are and are shown the same: a video is stored in the same form, its address may carry its start
#     second or the private part of a Vimeo address, which the older code plays and keeps too, and the tags are those the
#     older code stores. The editor itself is the one of the older release;
#   - the blocks chosen in «Vị trí đặt» STAY ON THE WEBSITE: the older code draws them from the same row, but has no screen to change them.
#     Take out what should not stay before going back, or ask the AI;
#   - the shared places and the times of their own for outside calls are gone; the counters go on with the same numbers;
#   - «Nhật ký hoạt động» names the two new kinds of line «Thao tác khác»;
#   - an admin page opened under this release is loaded again before it is used, after saving.
#   While the files change back and until the reload, the files this release adds are gone from the disk. An error can then come, on a worker
#   that had not used them, from: a sign-in with an address not yet confirmed, «Quên mật khẩu» and the page behind its link, the two invitation
#   pages, «Không phải tôi», a translation by AI, asking for help with a domain or a tracking code, a picture by its address,
#   the support sign-in, the recheck in the SEO settings and of the mail's DNS, clearing a month of the activity log, the test buttons, an export of contacts, «Khối dùng chung» and the editors. After the reload it works.
#   The build is made anew within that time. Should that fail, the run stops there: run "rollback" again at once.
#   The pages kept at the edge are dropped, as at every release. The rollback leaves the server's own software and its limits as they are.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. What the releases before this one add, and what is
#   not shown without them, is in the headers of their files: d3d69941-69ad8f2c.sh first (the files of the exports).
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). One daily job starts at 05:40 and may go on
#   until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and the next night
#   goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: the addresses with the server's file, the session cookie, the build on both sign-in pages, the
#   editor's own file in the build, what a guest gets from the screens this release touches, the configuration in service, the
#   switches, Horizon, the failed jobs, the app log, and the cards, the buttons and the named addresses of the website against the state
#   before. Step 6 looks for this release's own string in the build. No form and no mail is sent by this file.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=69ad8f2cfd39c21969255c09b06db4a1893e0348
TARGET=e74b9db29a0d631c1c677202a3ce63bd39f780dd
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the list of official
# documents (/van-ban, on a website that has one), the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /van-ban /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi' /admin/account /admin/websites/mine /admin/settings/advanced /admin/settings/plan-usage)

# Classes that need a human look: none in this range (the engine stops if this differs from what it finds)
DECLARED=()
MIGRATIONS=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
# the editor is loaded apart, when a screen has a text to write
BUILD_DYNAMIC=('resources/js/admin-rich-editor.js')
# the mark of a video's card in the editor
BUILD_MARKERS=('resources/css/app.css data-bs-card')
REL_EDITOR='admin-editor-replace-video'     # the event by which «Sửa video» answers the editor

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
REL_LEGAL_MSG='Opening the legal documents section failed for a site'     # the next daily run tries it again
REL_LIBRARY_MSG='Opening the document library failed for a site'     # as above
REL_LOADING_MSG='is loading the dataset in memory'     # the cache server took longer to read its data back than a request waits
REL_CEILING_MSG='AI ceiling notice could not be sent'     # the mail about a provider's daily ceiling failed three times; the ceiling itself counts
REL_SWEEP_MSG='exports:sweep could not sweep a website'     # the files of that website's exports wait for the next hour
REL_STORE_MSG='The private store '     # … refused the export, or did not take it: the export failed and its person is told
REL_PLACES_MSG='Long waits inside web requests need a cache store'     # the places cannot be counted: each such wait is answered as busy
REL_RUN_MSG=' met a change under way '     # a run that rewrites addresses met something held for some twelve minutes; it goes on trying
REL_MAIL_MSG='the time for the whole mail is used up'     # a mail server took too long; a queued mail is tried again
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" "$REL_DNS_MSG" "$REL_READS_MSG" "$REL_CACHE_MSG" "$REL_PRICE_MSG" "$REL_NO_PRICE_MSG" "$REL_LOCK_MSG" "$REL_LEGAL_MSG" "$REL_LIBRARY_MSG" "$REL_LOADING_MSG" "$REL_CEILING_MSG" "$REL_SWEEP_MSG" "$REL_STORE_MSG" "$REL_PLACES_MSG" "$REL_RUN_MSG" "$REL_MAIL_MSG" 'Scheduled command [' 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về 69ad8f2c; cơ sở dữ liệu không đổi. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# the websites whose addresses are being rewritten: a run that has ended says «done» in its row
REL_RUNS_SQL="select count(*) from site_settings where group_name = 'permalink_run' and key = 'state' and coalesce(value->>'phase', '') <> 'done'"
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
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
    # the shared places are counted in the cache server: with another store each of those waits would be answered as busy
    s=$(rel_config cache.default) || die "không đọc được cache.default"
    [ "$s" = redis ] || die "cache.default là '${s:-không đọc được}', cần redis. Website vẫn chạy bản cũ. Nhắn AI"
    echo "OK   cache.default là redis"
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
        note "Cơ sở dữ liệu: không có gì thay đổi. Trang của website không đổi"
        note "Mới: «Khối dùng chung» có thẻ «Vị trí đặt», cho người quản lý cài đặt: chọn khối hiện ở từng chỗ trên cả website, theo từng ngôn ngữ. Khối đang đặt giữ nguyên. Mục «Giao diện trang quản trị» trong Cài đặt đổi tên thành «Giao diện mặc định cho thành viên»"
        note "Mới trong khung soạn thảo: video là một thẻ, bấm vào thì mở «Sửa video» để đổi hoặc xóa. Dán chữ từ Word hay từ trang khác thì thấy ngay đúng những gì bài sẽ lưu: tiêu đề, danh sách, bảng, liên kết được giữ"
        note "Thư xác minh địa chỉ email gửi qua việc nền: đăng nhập không phải chờ, thư tới sau đó một chút. Gửi không được sau ba lần thì có dòng trong «Nhật ký hoạt động»"
        note "Dịch bằng AI, gợi ý tiêu đề, gửi thử email hay webhook, lấy ảnh theo liên kết dùng chung một số chỗ chờ. Hết chỗ thì màn hình báo hệ thống đang bận, thử lại sau; chưa trừ từ AI nào. Mỗi lần chờ dịch vụ bên ngoài có giới hạn thời gian riêng"
        note "Website đang đổi dạng đường dẫn lúc lên bản: việc đó tự chạy tiếp từ chỗ đang dở"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây ở các bản trước) mã cũ và mã mới chạy cạnh nhau. Người xem website không bị ảnh hưởng. Trong quản trị, chèn video và dịch bằng AI có thể báo lỗi, khi đó chưa lưu gì. Vài giây ngay trước lúc nạp lại, trang soạn bài, trang sửa sản phẩm và «Khối dùng chung» có thể báo lỗi; mở lại sau bước 7 là được. Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "!! Từ bước 5 tới khi bước 7 xong, đừng ai lưu gì trong quản trị"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "Nếu lùi: thư xác minh email còn đang chờ gửi thì không tới, người đó đăng nhập lại để nhận thư khác; thư khác gửi đúng lúc đang lùi (mã đăng nhập, liên kết đặt lại mật khẩu, lời mời, báo có liên hệ mới) cũng có thể không tới, cần thì xin lại. Khối đã chọn ở «Vị trí đặt» vẫn hiện trên website nhưng không còn màn hình để đổi: bỏ chọn trước khi lùi nếu không muốn giữ. Từ lúc tệp đổi về tới lúc nạp lại, vài trang quản trị, đăng nhập bằng email chưa xác minh, «Quên mật khẩu», trang đặt lại mật khẩu, trang nhận lời mời và trang «Không phải tôi» có thể báo lỗi; nạp lại xong thì mở lại là được. Bước dựng giao diện nằm trong khoảng đó: nếu hỏng thì chạy «rollback» lại ngay"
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
    # never a stop: a run goes on by itself from its last finished part
    s=$(q "$REL_RUNS_SQL") || s='không đọc được'
    note "số website đang đổi đường dẫn dở lúc này (khác 0 vẫn lên được, việc đó tự chạy tiếp): $s"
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
    local js editor s n out u
    RESUME=7
    rel_cookies
    # ---- the build in place: a file missing from it, or an older one, is a fault of the build. Step 6 cures it
    RESUME=6
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    editor=$(jq -er '."resources/js/admin-rich-editor.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/admin-rich-editor.js"
    expect "tệp $editor của khung soạn thảo nhận được trả lời của «Sửa video»" "$([ "$(grep -cF -- "$REL_EDITOR" "$PROD/public/build/$editor" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # a worker reads the build's list of files once in its life, so one that had read an older list may name an older file.
    # Step 7 cures it
    RESUME=7
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng mã JS của bản build đang có trên máy chủ ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    # a guest is led to the sign-in page. A 200 or an error here is a fault
    for u in /admin/websites/mine /admin/account /admin/blocks '/admin/blocks?view=places' /admin/settings/permalinks; do
        s=$(rel_leads "$HOST" "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập hỏi $u được đưa tới trang đăng nhập" "$s" "302 /admin/login"
    done
    # the addresses by which a page keeps, locks and opens its session: a guest's empty post is refused at the form token
    for u in /admin/session/ping /admin/session/lock /admin/session/unlock; do
        s=$(rel_posted "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập gửi tới $u bị từ chối" "$s" "419"
    done
    s=$(rel_config cache.default) || die "không đọc được cache.default"
    expect "cache.default trong cấu hình đang dùng" "$s" "redis"
    # ---- the configuration in service holds the times of this release: numbers the code itself writes, the same on every server
    for u in 'mail.mailers.smtp.timeout 10' 'mail.mailers.smtp.whole 25' 'filesystems.disks.r2.http.connect_timeout 3' 'filesystems.disks.leads.http.connect_timeout 3' 'filesystems.disks.exports.http.connect_timeout 3'; do
        s=$(rel_config "${u% *}") || die "không đọc được ${u% *}"
        expect "giới hạn thời gian trong cấu hình đang dùng (${u% *}, giây)" "$s" "${u##* }"
    done
    # ---- AI: what people may have changed since the reload is said, not stopped for
    s=$(q "$REL_AI_SQL") || s='không đọc được'
    n=$(cat "$STATE/ai-before" || true)
    if [ "$s" = 'không đọc được' ]; then echo "LƯU Ý không đọc được các nhà cung cấp AI. Nhắn AI."
    elif [ "$s" = "$n" ]; then echo "OK   nhà cung cấp AI không hoạt động và số khóa đã lưu như trước khi lên: $s"
    else echo "LƯU Ý nhà cung cấp AI không hoạt động và số khóa đã lưu: lúc này '$s', trước khi lên '$n'. Đúng khi nhân sự vừa đổi ở «Điều phối AI»; không phải vậy thì nhắn AI."; fi
    rel_switches "Bản mới đang phục vụ. Nhắn AI ngay. $REL_BACK"
    RESUME=
    # Google Drive: --show reads one row and writes nothing. Its answer is not printed: it may name the end of a client id
    s=$(art media:google-picture-keys --show 2>&1 || true)
    case "$s" in
        *'No keys are set: Google Drive is off.'*) echo "OK   đang tắt: chọn ảnh từ Google Drive (chưa nhập khóa Google)" ;;
        *'Google Drive is off.'*) echo "OK   đang tắt: chọn ảnh từ Google Drive (đã có khóa, công tắc tắt)" ;;
        *'Google Drive is on.'*) echo "LƯU Ý chọn ảnh từ Google Drive đang BẬT. Đúng khi anh đã cho nhập khóa Google; không phải vậy thì nhắn AI." ;;
        *) echo "LƯU Ý không đọc được chọn ảnh từ Google Drive đang bật hay tắt. Nhắn AI." ;;
    esac

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    s=$(q "$REL_RUNS_SQL") || s='không đọc được'
    note "số website có việc đổi đường dẫn đã bắt đầu mà chưa xong lúc này (khác 0: việc đó đang tự chạy tiếp; quá 15 phút không nhúc nhích thì mở màn đường dẫn trong Cài đặt của website đó, hoặc nhắn AI): $s"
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
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở)."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. trong cửa sổ ẩn danh, đăng nhập bằng email và mật khẩu đúng ở trang quản trị của website, qua cả bước mã xác nhận nếu có: nhập đúng mã thì câu mời nhập mã không còn và vào được. Mở một bài nháp, sửa một chữ, lưu, tải lại trang: chữ mới còn đó"
    echo "       2. trong bài nháp đó: chèn một video YouTube, khung soạn thảo hiện một thẻ. Bấm vào thẻ: «Sửa video» mở ra; đổi một lựa chọn, bấm «Lưu thay đổi», lưu bài, tải lại trang: lựa chọn còn đó. Bấm «Xóa» trên thẻ: thẻ mất, chữ quanh nó còn nguyên (mới ở bản này)"
    echo "       3. cũng trong bài nháp: dán một đoạn từ Word có tiêu đề, danh sách, bảng và liên kết. Lưu rồi tải lại trang: nội dung như lúc vừa dán (mới ở bản này)"
    echo "       4. bằng tài khoản Chủ website, ở website mà gói có khối dùng chung: «Khối dùng chung» › thẻ «Vị trí đặt»: hiện hai nhóm «Danh sách & bài viết» và «Trang sản phẩm» (website chưa có khối nào thì hiện «Chưa có khối nào để đặt»: cũng là đúng). Chỉ xem, không lưu: lưu là đổi trang khách đang xem (mới ở bản này)"
    echo "       5. Cài đặt: có mục «Giao diện mặc định cho thành viên», mở ra thấy lựa chọn đang dùng như trước (đổi tên ở bản này)"
    echo "       6. Cài đặt, phần email: gửi một thư thử tới hộp thư của chính mình: màn hình trả lời trong vòng nửa phút và thư tới"
    echo "       7. trong bài nháp: chọn ảnh bằng liên kết của một ảnh có sẵn trên mạng, bấm «Tải xem trước»: ảnh hiện ra"
    echo "       8. nếu đang có tài khoản chưa xác minh email: đăng nhập bằng tài khoản đó, trang trả lời ngay và thư xác minh tới trong khoảng một phút, liên kết trong thư mở được (đổi ở bản này). Không có thì bỏ qua"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc; dòng «$REL_PRICE_MSG» và «$REL_NO_PRICE_MSG» chỉ nói về số chi phí ghi lại, AI vẫn chạy; dòng «$REL_LOCK_MSG» là một lần khóa màn hình chưa được nhận, trang tự gửi lại; dòng «$REL_LEGAL_MSG» và «$REL_LIBRARY_MSG» là một mục chưa mở được, đêm sau thử lại; dòng «$REL_LOADING_MSG» là máy chủ đệm khởi động lại lâu hơn mức chờ; dòng «$REL_CEILING_MSG» là một thư báo về trần chi AI chưa gửi được, trần vẫn có tác dụng; dòng «$REL_SWEEP_MSG» là tệp xuất quá hạn của một website chưa xóa được, giờ sau thử lại; dòng «$REL_STORE_MSG» là một tệp xuất chưa cất được vào kho, người bấm đã được báo; dòng «$REL_PLACES_MSG» là không đếm được chỗ chờ, màn hình sẽ báo bận: nhắn AI ngay; dòng «$REL_RUN_MSG» là việc đổi đường dẫn của một website chờ lâu vì có người đang sửa, nó vẫn thử tiếp; dòng «$REL_MAIL_MSG» là máy chủ thư trả lời quá chậm, thư trong hàng chờ được gửi lại):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: chọn ảnh từ Google Drive, khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 69ad8f2c back
    local s forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Cơ sở dữ liệu không đổi. Bài đã lưu và đường dẫn đã đổi giữ nguyên."
    note "!! Thư xác minh địa chỉ email còn đang chờ gửi thì không tới nữa, nằm trong danh sách việc nền bị lỗi (VerifyEmailLinkNotification). Ai đang chờ thư đó thì đăng nhập lại để nhận thư khác."
    note "!! Thư khác được gửi trong lúc lùi (mã đăng nhập, liên kết đặt lại mật khẩu, lời mời, báo có liên hệ mới) cũng có thể nằm trong danh sách việc nền bị lỗi. Ai chờ mã hay liên kết thì xin lại; nhắn AI xem danh sách đó để gửi lại thư báo liên hệ."
    note "!! Khối đã chọn ở «Khối dùng chung» › «Vị trí đặt» vẫn hiện trên website, nhưng không còn màn hình để đổi. Cần bỏ một khối thì nhắn AI."
    s=$(q "$REL_RUNS_SQL") || s='không đọc được'
    note "Số website có việc đổi đường dẫn đã bắt đầu mà chưa xong lúc này (khác 0: việc đó tự chạy tiếp; quá 15 phút không nhúc nhích thì mở màn đường dẫn trong Cài đặt của website đó): $s"
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, trang soạn bài, «Khối dùng chung», đăng nhập bằng email chưa xác minh, «Quên mật khẩu», trang đặt lại mật khẩu, trang nhận lời mời, trang «Không phải tôi», dịch bằng AI và các nút gửi thử có thể đã báo lỗi: làm lại là được."
    note "Ai đang mở sẵn trang quản trị thì lưu rồi tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Muốn lùi xa hơn 69ad8f2c thì đọc đầu tệp khai báo của bản đó trước (d3d69941-69ad8f2c.sh)."
    note "Lên lại: chạy dòng tmux với $forward."
}
