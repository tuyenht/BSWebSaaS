# Release file: prod 0d8d9a02 → 7f1d94e9 (main). No migration, no one-off command; the engine (scripts/deploy/deploy.sh) does
# every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/0d8d9a02-7f1d94e9.sh
# Range (`git log 0d8d9a02..7f1d94e9`): #2567, #2571, #2572, #2574, #2576, #2578, #2579, #2580, #2581, #2585, #2587, #2588, #2590; and
#   #2586 (tests), #2577 (the release file before this one).
#
# The database does not change and PgBouncer is not started again. No settings name is added or read anew, no package changes, no
#   scheduled command is added or taken away.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds, old and new code work side by side: a worker
#   keeps the classes it has used and the parts it was put together from at its start, reads the other classes from the new files, and draws
#   the screens already compiled. Two new parts are put together only at the reload: where the key of an AI call comes from, and which
#   files a published document holds. On such a worker these can answer with an error:
#   - a screen of the admin that says whether AI is on, on a worker that had not drawn that kind since it started; an AI call begun then, which
#     charges nobody for it;
#   - «Thư viện ảnh & tệp» and the picker of the editors, on a worker that had opened neither; a move to the Trash;
#   - saving or publishing a document of «Thư viện tài liệu», and a run over several posts;
#   - a page of a website, when that worker had answered only the admin, the search or the sitemap since it started, and no page yet;
#   - «Giao diện website», on a worker that had drawn a page of a website but not this screen: the likeliest of all;
#   - setting a publishing time for any post, on a worker that had published but set no time;
#   - the sitemap, on a worker that had drawn a document but no sitemap.
#   Most other pages, and saving a post, work on either side. At the reload itself pages wait for about two seconds, in some cases eight or
#   more, and work that still needs more than about five seconds may be cut off (measured on a private copy of the server, before
#   its own software was renewed on 28/12). Should the server not take that order, its container starts again and the website is
#   away for a few seconds. Done again when step 7 has ended, it works.
#
# What visitors get:
#   - the buttons and other fills in the brand colour (#2581): where white reads at least 3:1 but not 4.5:1 on the chosen colour, the fill is
#     drawn a little deeper and its words are white; until now the words were a dark shade of the same hue. So a website that never
#     chose a colour (the default blue), or chose one of that middle range (many reds, greens and blues), CHANGES ITS LOOK. A lighter colour, as an amber, keeps its fill and its dark words. The
#     colour the website stores is not rewritten. Small brand words on a tint, brand-coloured links and icons on dark grounds, and the ground under words on
#     a photo change a little too, to read better;
#   - a website that stores no font of its own is drawn in Inter instead of the visitor's own system font (#2574). One that stores a
#     font keeps it. The two heading faces are loaded only where a pair was chosen;
#   - the sitemap gives a document of «Thư viện tài liệu» the day of its file when that is later than the day of its words (#2572);
#   - a line above the header (#2587) and columns side by side (#2579) only where the website's people put them.
#
# What the people of a website get:
#   - «Giao diện website»: a pair of fonts, and one line of text above the header for each language, off until it is switched on (#2574, #2587);
#   - in the page builder a block of two to four columns, each holding headings, texts, buttons and pictures (#2585); and one line that
#     says when «Bo góc mềm» shows, or that the website's motion is switched off (#2576). «Bo góc mềm» stays offered on every
#     block: what the file before this one says about it is corrected here;
#   - the file of a published document of «Thư viện tài liệu» stays out of the Trash, and a publishing time asks for the file (#2572);
#   - who does not manage the payments reads whom to ask for a higher plan, instead of a button that led nowhere for them (#2580);
#   - a menu button says whether its menu is open, and Escape closes it and gives the button the focus back (#2590).
#
# What the platform's staff get: on «Điều phối AI», tab «Nhà cung cấp», who holds the right to manage AI can try, rename, pause and resume a
#   provider, record its two data commitments, and add, switch or delete its keys (#2571); an AI call takes its key from there (#2567).
#   AS LONG AS NO KEY IS STORED THERE AND THE PROVIDER IN USE IS ACTIVE, EVERY CALL GOES ON WITH THE SERVER'S OWN KEY, AS BEFORE. Steps 0 and 5
#   ask for exactly that and stop otherwise; step 8 says what it finds. After the release it is the staff's to change: a paused provider,
#   or a stored key that can no longer be used, means no AI at all, never the server's key instead.
#   The sentence about the free export in the services of the price list (#2588) is the text of a NEW installation only. What this server stores
#   stays as it is, and no screen edits the text of a service yet; the public price page, where it would show, is off.
#   On «Giá & bán hàng» the focus of the keyboard is no longer lost after a button is used (#2578).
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
# Rollback to 0d8d9a02 (code), possible at any time while ordering is off; the rollback itself removes nothing. What the older code does
#   with what was stored meanwhile:
#   - A KEY STORED, OR A PROVIDER PAUSED, on «Điều phối AI» counts for nothing: every AI call uses the server's own key again. Who paused AI on
#     purpose must know that before going back;
#   - a block of columns is not drawn, on the website and in the builder; the stored page keeps it, but the older builder does not save that
#     page as it stands: leave such a page alone until the newer code is back;
#   - a pair of fonts and the line above the header are not drawn; both stay stored. The buttons take their earlier colours, and a
#     website that stores no font goes back to the visitor's system font;
#   - the file of a published document can be moved to the Trash again.
#   While the files change back and until the reload more can fail than on the way up, since the classes this release adds are gone
#   from the disk: any screen of the admin, lists, posts, and any page of a website on a worker that had opened none since it
#   started. After the reload it works. The pages kept at the edge are dropped, as at every release. It leaves the
#   server's own software (the images of the wave of 28/12) as it is: going back in that is
#   `scripts/deploy/runtime-wave-prod-261228.sh rollback`, apart from this one.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What the
#   releases before this one add, and what is not shown without them, is in the headers of their files.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and
#   the next night goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: the addresses with the server's file, a list past its end, a redirect with a question, the
#   sitemap and /llms.txt against what they named before, the session cookie, the build on both sign-in pages, the two heading faces,
#   the brand colour of the first website against the one before, the AI providers, the addresses of the switcher's list and of the page of a
#   further website for a guest, the switches, Horizon, the failed jobs, the app log, the cards of six lists by their links and
#   order, and the buttons of the blocks on 18 pages by their words and address. Step 6 looks for this release's own strings in the build.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=0d8d9a025523a22022e906b574278cadd8a3fb26
TARGET=7f1d94e9c1dc9373d68c2e6e9e3643c4a7fbae49
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=()
MIGRATIONS=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
# a class of the new stylesheet, and a name each of the two others uses from now on
BUILD_DYNAMIC=()
BUILD_MARKERS=('resources/css/sf-columns.css sf-cols__divider' 'resources/css/storefront.css font-heading' 'resources/css/admin-website-look.css pv-head')

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
REL_DNS_MSG='the target host did not resolve'     # a check of the domains gave its run up
REL_BAND_MSG='join billing_checkouts c on c.site_id = s.id'     # a failed read of the payment band leaves its query in the log
REL_READS_MSG='A page read by an AI tool was not counted'     # the page went out; one number is missing
REL_CACHE_MSG='could not read the memory use of the cache server'     # the hourly look at the cache's memory got no answer
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" "$REL_DNS_MSG" "$REL_READS_MSG" "$REL_CACHE_MSG" 'Scheduled command [' 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về 0d8d9a02; cơ sở dữ liệu không đổi. Sau khi lùi, khóa AI đã lưu hay nhà cung cấp đã tạm dừng ở «Điều phối AI» không còn tác dụng: AI lại chạy bằng khóa của máy chủ. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# the AI providers: entered but not active with the driver the AI jobs call, then the keys stored for any of them (one added and not saved
# yet too). "0 0" = every call goes on with the server's own key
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
rel_colours() { # the brand colour the home page is drawn with, the words on it and the body font, one a line, asked inside the server
    local s
    s=$(rel_inside "$HOST" / body) || die "không gọi được trang chủ trong máy chủ"
    { grep -oE -- '--(color-primary|color-on-primary|font|font-heading): ?[^;]*;' <<<"$s" || true; } | sort -u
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
    for x in translate seo_pair; do   # the jobs that run on this server; the others are off, as asked above
        s=$(rel_config "bs-ai.$x.provider") || die "không đọc được nhà cung cấp AI của $x"
        expect "nhà cung cấp AI đang dùng cho $x" "$s" "anthropic"
    done
    s=$(q "$REL_AI_SQL") || die "không đọc được các nhà cung cấp AI"
    [ "$s" = "0 0" ] || die "nhà cung cấp AI đang dùng không ở trạng thái hoạt động, hoặc đã có khóa lưu ở «Điều phối AI» (đọc được '$s', cần '0 0'): từ bản này AI làm theo hai điều đó. Website vẫn chạy bản cũ. Nhắn AI xem lại trước khi lên"
    echo "OK   nhà cung cấp AI đang hoạt động, chưa có khóa nào lưu trên trang: AI tiếp tục dùng khóa của máy chủ"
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
        note "!! Website chưa chọn màu thương hiệu (đang dùng màu xanh mặc định), hoặc đã chọn một màu tầm trung (nhiều màu đỏ, xanh lá, xanh dương), sẽ thấy nút và nền màu thương hiệu đậm hơn một chút, chữ trên đó thành trắng; màu vàng, màu nhạt giữ nguyên. Website chưa chọn phông thì chữ chuyển sang Inter"
        note "!! Từ bản này, ở «Điều phối AI» tạm dừng nhà cung cấp hoặc lưu một khóa là có tác dụng ngay với mọi lượt gọi AI. Chưa ai lưu khóa nào thì AI vẫn dùng khóa của máy chủ"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây) mã cũ và mã mới chạy cạnh nhau: vài lượt mở một trang của website; trong quản trị là «Giao diện website», «Thư viện ảnh & tệp», ô chọn ảnh, hẹn giờ đăng bài, lưu hay đăng một tài liệu, các nút AI và những màn lâu chưa ai mở, có thể báo lỗi; mở lại sau bước 7 là được. Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "Nếu lùi: từ lúc tệp đổi về tới lúc nạp lại, mọi màn quản trị, trang danh sách, trang bài viết và vài trang khác có thể báo lỗi; nạp lại xong thì mở lại là được"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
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
    s=$(rel_named) || die "không đọc được sitemap và llms.txt"
    printf '%s\n' "$s" > "$STATE/named-before"
    note "số địa chỉ mà sitemap.xml và llms.txt nêu lúc này: $(grep -c '^sitemap ' <<<"$s" || true) và $(grep -c '^llms ' <<<"$s" || true)"
    s=$(rel_colours) || die "không đọc được màu của trang chủ"
    printf '%s\n' "$s" > "$STATE/colours-before"
    note "màu thương hiệu và phông của trang chủ lúc này: $(paste -sd' ' <<<"$s")"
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
    # the same as an older page behind the same gates gives, whatever a website's own limits make of it
    n=$(rel_inside "$HOST" /admin/settings/billing status) || die "không gọi được trang thanh toán của quản trị trong máy chủ"
    expect "người chưa đăng nhập mở /admin/websites/new được trả như trang thanh toán của quản trị" "$s" "$n"
    # new address: a guest is led to the sign-in page. A 200 or an error here is a fault, whatever the page above answers
    s=$(rel_leads "$HOST" /admin/websites/mine) || die "không gọi được danh sách website của người dùng trong máy chủ"
    expect "người chưa đăng nhập hỏi /admin/websites/mine được đưa tới trang đăng nhập" "$s" "302 /admin/login"
    # ---- the heading faces, the colour of the first website, the AI providers
    for u in heading-bvp heading-serif; do
        s=$(rel_inside "$HOST" "/fonts/$u.woff2" status) || die "không gọi được phông $u trong máy chủ"
        expect "phông tiêu đề /fonts/$u.woff2" "${s%% *}" "200"
    done
    s=$(rel_colours) || die "không đọc được màu của trang chủ"
    n=$(cat "$STATE/colours-before" || true)
    if [[ "$n" != *--color-primary:* ]]; then echo "LƯU Ý trước khi lên không đọc thấy màu thương hiệu của trang chủ, nên phép so màu không chứng minh gì. Nhắn AI."
    elif [ "$s" = "$n" ]; then echo "OK   màu thương hiệu, chữ trên nút và phông của trang chủ như trước khi lên: $(paste -sd' ' <<<"$s")"
    else echo "LƯU Ý màu thương hiệu, chữ trên nút hoặc phông của trang chủ khác trước khi lên. Trước: $(paste -sd' ' <<<"$n"). Lúc này: $(paste -sd' ' <<<"$s"). Đúng khi vừa có người đổi giao diện; không phải vậy thì nhắn AI."; fi
    s=$(q "$REL_AI_SQL") || die "không đọc được các nhà cung cấp AI"
    if [ "$s" = "0 0" ]; then echo "OK   nhà cung cấp AI đang hoạt động, chưa có khóa nào lưu trên trang: AI dùng khóa của máy chủ như trước"
    else echo "LƯU Ý nhà cung cấp AI đang dùng đã bị tạm dừng, hoặc đã có khóa lưu ở «Điều phối AI» (đọc được '$s', trước khi lên '0 0'). Đúng khi nhân sự vừa đổi ở đó; không phải vậy thì nhắn AI."; fi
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
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. đăng nhập một lần bằng email và mật khẩu đúng, trong cửa sổ ẩn danh, qua cả bước mã xác nhận nếu có: vào được như mọi khi. Thành viên của một website đăng nhập ở trang quản trị của website đó; nhân sự nền tảng đăng nhập ở https://$REL_CONSOLE/login, không ở trang của website"
    echo "       2. trong trang quản trị, mở lần lượt ba mục ở thanh bên rồi bấm Quay lại của trình duyệt: mỗi lần hiện đúng trang, không trắng, không phải tải lại"
    echo "       3. việc hằng ngày, một bài nháp: mở, sửa một chữ, lưu, tải lại trang: chữ mới còn đó"
    echo "       4. trang chủ, một bài viết và trang liên hệ của từng website: nút màu thương hiệu đọc rõ chữ. Màu vàng, màu nhạt: như trước. Website chưa chọn màu, hoặc đã chọn một màu tầm trung (nhiều màu đỏ, xanh lá, xanh dương): nút và nền màu thương hiệu đậm hơn một chút, chữ trắng (đổi ở bản này)"
    echo "       5. một người chỉ có một website mở trang quản trị: khung trang như trước, không thấy nút đổi website"
    echo "       6. mở «Thư viện ảnh & tệp», chọn một ảnh không dùng ở đâu, cho vào Thùng rác rồi lấy lại: được như mọi khi"
    echo "       7. chủ website mở Cài đặt, «Giao diện website»: phần phông đang ở lựa chọn mặc định, thanh thông báo đầu trang đang tắt; đổi thử phông thì khung xem trước đổi theo; thoát ra không lưu thì website như cũ (mới ở bản này)"
    echo "       8. trong trình dựng của một trang nháp: thêm khối cột, gõ một tiêu đề, đổi số cột, lưu, tải lại: còn đủ chữ (mới ở bản này)"
    echo "       9. nhân sự nền tảng có quyền quản lý AI mở «Điều phối AI», thẻ «Nhà cung cấp»: nhà cung cấp đang dùng ghi «Đang chạy» và «0 khoá đang dùng». Đừng tạm dừng hay lưu khóa khi chưa định đổi: có tác dụng ngay với mọi website (mới ở bản này)"
    echo "       10. website có từ hai ngôn ngữ: một bài nháp ngắn đã lưu, mở bản ngôn ngữ còn trống, bấm «Dịch bản …»: ra bản dịch như trước (trừ từ AI theo độ dài bài)"
    echo "     Sau ít nhất một ngày, xem lượt đọc của các công cụ AI đã được đếm chưa: bảng của lệnh này nêu tên từng công cụ (đầu tháng thì đổi 1 thành 2 để thấy cả tháng trước); vẫn ghi «nothing counted» thì nhắn AI:"
    echo "       docker exec ${PREFIX}app php artisan ai-reads:report --months=1"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 0d8d9a02 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "!! AI lại chạy bằng khóa của máy chủ, kể cả khi nhà cung cấp đã bị tạm dừng hoặc đã có khóa lưu ở «Điều phối AI»."
    note "Khối cột không hiện trên website và trong trình dựng; đừng lưu trang có khối đó cho tới khi lên lại. Phông tiêu đề và thanh thông báo đầu trang đã chọn không hiện; mọi thứ đã lưu vẫn còn nguyên."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, vài trang hoặc lần lưu có thể đã báo lỗi: làm lại là được."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi xa hơn 0d8d9a02 thì đọc đầu các tệp khai báo của những bản đó trước."
    note "Lên lại: chạy dòng tmux với $forward. Nếu ở «Điều phối AI» đã lưu khóa hay đã tạm dừng nhà cung cấp thì lần lên lại sẽ dừng ở bước 0 hoặc 5: nhắn AI làm tệp khai báo cho trường hợp đó trước."
}
