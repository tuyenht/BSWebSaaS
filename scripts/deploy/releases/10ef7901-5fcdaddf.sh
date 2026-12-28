# Release file: prod 10ef7901 → 5fcdaddf (main). One migration that DELETES DATA, no one-off command; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/10ef7901-5fcdaddf.sh
# Range (`git log 10ef7901..5fcdaddf`): #2523, #2525; #2526, tests only; and #2524, a release file.
#
# STARTED BY THE OWNER, never by a room: it removes stored data, and only a backup made before step 4 holds it afterwards. Step 3
#   notes the newest one, and step 4 once more right before it starts; steps 4 and 8 and a rollback name it. One made after the
#   deletion («dump», or step 2 again) lacks the plans.
#
# The migration (step 4), while the old code serves:
#   2145_01_01_000000: the five plans of the first price list, which the sales catalog replaced, are deleted by their keys, with
#     what is set on them (features, AI routes and costing, their item in the sales catalog with its texts, grants, components and
#     counter). In the customers' history and the audit log, the rows that only name one of them go, a move from a plan
#     that stays TO an old one included; a move from one of them to a plan that stays is kept, without the old plan's name. The
#     number that tells an open price screen to read again goes up by one. What the AI was used for stays as recorded. One transaction; the wait
#     for a lock is at most 5 s, at most three tries.
#   It refuses, and then nothing is changed, while a customer or a website (in the trash too) holds one of the plans, or when a
#     price, a cost, an order or a subscription names one. Steps 0, 3 and 4 ask the same first, and that none of the
#     five is on sale, while everything can still be left.
#   A second run finds no such plan and changes nothing.
#   Background work (Horizon) is stopped before the migration and starts again after PgBouncer: about two minutes with one
#     try, up to about four with three. Mail sent meanwhile, a sign-in code included, goes out after that.
#   PgBouncer restarts in step 4, after each try of the migration, and once more in step 7, within about half a minute after the
#     reload (a rollback restarts it once too); about 3 seconds each: a page or a background job may answer with an error meanwhile.
#
# Nothing else in the database changes: no table, column or index, no change of rights, no scheduled job, no new name
#   in the settings file, no new kind of background job. No package changes. The command platform:ai-words goes (nothing starts it).
#   Between the change of the files in step 5 and the reload in step 7, about half a minute, a worker of the old code may read a
#   class or a view of the new one for the first time: a page or an action of the admin screens or a background job may then
#   answer with an error; in the last second or two before the reload any page may. At the
#   reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about five seconds may
#   be cut off (measured on a private copy of the server). Should the server not take that order, its container starts again and the website is
#   away for a few seconds. Done again when step 7 has ended, it works.
#
# What visitors of a website see: the same pages.
#
# What the people of a website see: the same screens, and in them the way to a higher plan is offered only to who manages the
#   website's payments (billing.manage) or, on the card of a paused trial, to the customer's own owner; anybody else reads whom to
#   ask. No right, role or limit changes (#2525).
#
# What changes for money: no price, no plan on sale and no customer's plan. The five old plans were no longer sold (asked before
#   the deletion).
#
# Nothing here is new in what a page shows to somebody who is not signed in, so step 8 has no mark of this build to look
#   for. It checks that both sign-in pages name the stylesheet and the script of the build in place.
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
# Rollback to 10ef7901 (code), possible at any time while ordering is off; it does not bring the five plans back, and the older code
#   does not need them (it names them only in the command platform:ai-words, which nothing starts). The deleted rows are only in
#   a backup made before step 4: keep the one the log names as holding the five plans.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What the
#   releases before this one add, and what is not shown without them, is in the headers of their files.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and
#   the next night goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: that the five plans and their items are gone and no audit row holds one of their keys (a plan's name in a
#   free text, and what the AI was used for, are not read), the session cookie, the build on both sign-in pages, the address of the page of a further website, the
#   switches, Horizon, the failed jobs, the app log, the cards of six lists by their links and order, and the buttons of the
#   blocks on 18 pages by their words and address.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=10ef7901933206f8a9e4bf506f202f6ae1c3ce78
TARGET=5fcdaddfa936316dd8a490cd12d6274157d0c135
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(migration)
MIGRATIONS=(2145_01_01_000000_remove_the_first_price_list)
declare -gA MIG_OK=(
    [2145_01_01_000000_remove_the_first_price_list]="deletes data, by the owner's order of 28/12: one transaction, lock_timeout 5 s; the five plans by key, what hangs on them, and the rows of two logs that only name them; refuses while a customer or a website holds one; no table, column or index"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
ONEOFFS_PRE=()
ONEOFFS=()

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_LOST_MSG='The database connection was lost inside this transaction'
REL_FAULT_MSG='The request ended in a fault'
REL_BAND_MSG='join billing_checkouts c on c.site_id = s.id'     # a failed read of the payment band leaves its query in the log
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" 'Scheduled command [' 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về 10ef7901 (chỉ mã; năm gói cũ đã xoá thì không trở lại, chỉ còn trong bản sao lưu làm trước khi xoá). KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# the names of the switches that a settings file turns on, never a value: written with or without `export`, spaces, quotes and
# a remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(AI_WRITE_POST_ENABLED|AI_REWRITE_ENABLED|AI_CHECK_ENABLED|AI_LEARN_VOICE_ENABLED|MCP_CONNECTIONS_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
s/=#.*$/=/; s/[[:space:]]+#.*$//; s/[[:space:]]+$//; s/^([A-Z_]+)=(["\x27])(.*)\2$/\1=\3/I; /^[A-Z_]+=(\((false|null|empty)\)|false|null|empty|0|)$/Id; s/=.*$//; p'

# the five plans of the first price list, and their items in the sales catalog
REL_KEYS="('mien-phi','khoi-dau','co-ban','chuyen-nghiep','doanh-nghiep')"
REL_P="(select id from plans where key in $REL_KEYS)"
REL_I="(select id from billing_items where plan_id in $REL_P or code in ('plan.mien-phi','plan.khoi-dau','plan.co-ban','plan.chuyen-nghiep','plan.doanh-nghiep'))"
REL_PLANS_SQL="select count(*) from plans where key in $REL_KEYS"
REL_SOLD_SQL="select count(*) from plans where key in $REL_KEYS and is_active"
REL_CODED_SQL="select count(*) from $REL_I i where i.id not in (select id from billing_items where plan_id in $REL_P)"     # an old plan's code on an item of no old plan
REL_RAN_SQL="select count(*) from migrations where migration = '2145_01_01_000000_remove_the_first_price_list'"
# what makes the migration refuse: a customer or a website on one of them; then anything that names one of their items
REL_HELD_SQL="select (select count(*) from tenants where plan_id in $REL_P) + (select count(*) from sites where plan_id in $REL_P)"
REL_USED_SQL="select (select count(*) from billing_item_prices where item_id in $REL_I) + (select count(*) from billing_item_costs where item_id in $REL_I) + (select count(*) from subscriptions where item_id in $REL_I or next_item_id in $REL_I) + (select count(*) from subscription_items where feature_item_id in $REL_I) + (select count(*) from billing_checkout_lines where item_id in $REL_I) + (select count(*) from billing_promotion_benefits where item_id in $REL_I) + (select count(*) from billing_plan_items where feature_item_id in $REL_I) + (select count(*) from billing_items where parent_item_id in $REL_I)"
# rows of a shape the migration was not written for: a website's own history, a new order of the plans, a website back on its
# customer's plan (their audit rows may list old plans)
REL_ODD_SQL="select (select count(*) from tenant_history where (from_plan_id in $REL_P or to_plan_id in $REL_P) and meta is not null) || ' ' || (select count(*) from audit_logs where action = 'tenancy.plan.reordered') || ' ' || (select count(*) from audit_logs where action = 'billing.site.back_to_customer_plan')"
REL_VERSION_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'catalog_version'"
# after it: the plans and their items (their foreign keys answer for the customers' history); and audit rows that name one
REL_LEFT_SQL="select (select count(*) from plans where key in $REL_KEYS) || ' ' || (select count(*) from $REL_I i)"
REL_NAMED_SQL="select count(*) from audit_logs where meta::text ~ '\"(plan\.)?(mien-phi|khoi-dau|co-ban|chuyen-nghiep|doanh-nghiep)\"'"
# what must stay as it is, as one mark: every other plan with its features, every other item, every price, and which plan each
# customer and website is on
REL_REST_SQL="select md5(coalesce(string_agg(t, '|' order by t), '')) from (select 'p' || p::text as t from plans p where key not in $REL_KEYS union all select 'f' || f::text from plan_features f where plan_id not in $REL_P union all select 'i' || i::text from billing_items i where id not in $REL_I union all select 'r' || r::text from billing_item_prices r union all select 't' || id || ' ' || coalesce(plan_id, 0) from tenants union all select 's' || id || ' ' || coalesce(plan_id, 0) from sites union all select 'h' || id || ' ' || kind from tenant_history where kind <> 'plan_changed') x"

# ----------------------------------------------------------------------------------------------------- helpers
rel_is() { # rel_is <label> <sql> <wanted>
    local got
    got=$(q "$2") || die "$1: không đọc được cơ sở dữ liệu"
    expect "$1" "$got" "$3"
}
rel_plans_before() { # steps 0, 3 and 4: everything the migration would refuse, and the rows it was not written for. True when the
    # plans are still there, false when an earlier try has already removed them
    local n
    n=$(rel_count "migration xoá năm gói cũ đã chạy chưa" "$REL_RAN_SQL") || die "không đọc được bảng migrations"
    if [ "$n" != 0 ]; then note "năm gói cũ đã được xoá ở lần chạy trước: bỏ qua phần kiểm trước khi xoá"; return 1; fi
    n=$(rel_count "số gói của bảng giá đầu tiên" "$REL_PLANS_SQL") || die "không đọc được bảng gói"
    if [ "$n" = 0 ] && [ -s "$STATE/dump-with-plans" ]; then   # cut off between the deletion and the note that it ran
        note "năm gói cũ đã được xoá ở lần chạy trước, chỉ chưa kịp ghi là đã chạy: bỏ qua phần kiểm trước khi xoá, bước 4 chạy lại không xoá thêm gì"; return 1
    fi
    expect "số gói của bảng giá đầu tiên đang có" "$n" "5"
    rel_is "gói cũ còn đang bán" "$REL_SOLD_SQL" "0"
    rel_is "mục bán mang mã của một gói cũ mà không thuộc gói đó" "$REL_CODED_SQL" "0"
    rel_is "khách hoặc website còn giữ một gói cũ (tính cả trong thùng rác)" "$REL_HELD_SQL" "0"
    rel_is "giá, chi phí, đơn, kỳ dùng, khuyến mãi hay mục khác còn nhắc tới gói cũ" "$REL_USED_SQL" "0"
    n=$(q "$REL_ODD_SQL") || die "không đọc được lịch sử và nhật ký thao tác"
    [ "$n" = "0 0 0" ] || die "có dòng lịch sử hoặc nhật ký thuộc loại mà phần xoá chưa tính tới (được '$n', cần '0 0 0'). Chưa xoá gì, website vẫn chạy bản cũ; chạy lại cũng dừng ở đây. Nhắn AI để làm lại bản phát hành"
    echo "OK   lịch sử và nhật ký không có dòng loại lạ"
    n=$(q "$REL_VERSION_SQL") || die "không đọc được cài đặt nền tảng"
    [ "$n" = 1 ] || echo "LƯU Ý chưa có dòng đánh số bảng giá: ai đang mở sẵn màn giá thì phải tự tải lại sau bước 4. Không ngăn bản này."
}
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
    local s old='Website vẫn chạy bản cũ. Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật'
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
        note "!! BẢN NÀY XOÁ DỮ LIỆU nên chỉ chủ website chạy, AI không tự chạy: bước 4 xoá hẳn năm gói của bảng giá đầu tiên (mien-phi, khoi-dau, co-ban, chuyen-nghiep, doanh-nghiep) và các dòng lịch sử, nhật ký chỉ nhắc tới chúng. Không lùi lại được; chỉ còn trong bản sao lưu làm trước khi xoá (bước 4 và bước 8 in tên tệp đó: giữ nó, đừng xoá). Gói đang bán, giá, gói của từng khách và từng website không đổi"
        note "Có khách, website, giá, đơn hay kỳ dùng nào còn nhắc tới gói cũ thì bản này dừng trước khi xoá, không đổi gì"
        note "Bước 4 khởi động lại PgBouncer sau khi xoá (bảng đang bận thì thử lại, nhiều nhất ba lần); bước 7 khởi động lại nó thêm một lần. Mỗi lần khoảng 3 giây, trong lúc đó một trang có thể báo lỗi, đợi vài giây rồi tải lại là được. Việc nền cũng dừng ở bước 4, thường khoảng hai phút, lâu nhất chừng bốn phút: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (khoảng nửa phút): ai mở một màn quản trị, lưu bài hay làm việc khác trong trang quản trị có thể gặp báo lỗi, một việc nền có thể lỗi; riêng một hai giây ngay trước lúc nạp lại, trang nào cũng có thể lỗi; đúng lúc nạp lại, trang chờ chừng hai giây (có lúc tám giây hoặc hơn), việc nào còn cần quá khoảng năm giây nữa có thể bị cắt (nếu máy chủ không nhận lệnh nạp lại thì nó tự khởi động lại, website ngắt vài giây). Làm lại sau khi nạp xong là được; bước 8 đếm việc nền bị lỗi"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    if [ "$CUR" = 4 ] && [ -s "$STATE/s3-ok" ] && [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ]; then
        rel_note_before   # asked again: hours may have passed since step 3
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_before   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n s
    rel_plans_before || true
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
    # kept when step 0 runs again: what an earlier try logged is not «before the release»
    if [ ! -s "$STATE/log-before" ]; then
        for s in "${REL_LINES[@]}"; do printf '%s\t%s\n' "$(rel_logged "$s")" "$s"; done > "$STATE/log-before"
    fi
    note "các loại dòng đã có trong nhật ký app trước khi lên (bước 8 so với số này):"
    sed 's/^/       /' "$STATE/log-before"
    s=$(rel_logged_before "$REL_GUARD_MSG")
    [ "$s" = 0 ] || printf 'LƯU Ý đã có dòng «%s» trước khi lên (%s): lỗi có từ trước, nhắn AI trước khi chạy tiếp.\n' "$REL_GUARD_MSG" "$s"
}

rel_keep() { # the backup that holds the five plans: one made after the deletion does not
    local f
    [ -s "$STATE/dump-with-plans" ] || return 0
    f=$(cat "$STATE/dump-with-plans")
    if [ -s "$f" ]; then note "!! Tệp sao lưu còn đủ năm gói cũ, giữ lại, đừng xoá: $f (tệp sao lưu làm sau khi xoá không còn chúng)"
    else echo "LƯU Ý không thấy tệp sao lưu còn đủ năm gói cũ ở $f: nhắn AI ngay, đừng xoá tệp sao lưu nào."; fi
}
rel_note_before() { # while the plans are still there: what must stay the same, and which backup holds the plans
    local s
    if rel_plans_before; then
        s=$(q "$REL_REST_SQL") || die "không đọc được phần phải giữ nguyên"
        [[ "$s" =~ ^[0-9a-f]{32}$ ]] || die "không đọc được phần phải giữ nguyên (nhận '$s')"
        printf '%s\n' "$s" > "$STATE/rest-before"
        cp "$STATE/dump" "$STATE/dump-with-plans"
    fi
    rel_keep
}

release_check() { rel_note_before; }   # step 3, after the dump, right before the migration

release_schema() { # step 4, right after the migration (old code serving), and again in the smoke
    local s
    if [ "$CUR" = 4 ]; then rel_is "gói cũ và mục bán của chúng còn lại (khác 0: website vẫn chạy bản cũ, nhắn AI)" "$REL_LEFT_SQL" "0 0"
    else   # somebody may have added a plan since then that took a freed key
        s=$(q "$REL_LEFT_SQL") || die "không đọc được bảng gói"
        if [ "$s" = "0 0" ]; then echo "OK   năm gói cũ không còn"
        else echo "LƯU Ý có gói mang mã của một gói cũ ($s). Đúng khi vừa có người thêm một gói trùng tên cũ; không phải vậy thì nhắn AI."; fi
    fi
    rel_keep
    s=$(rel_count "dòng nhật ký còn nhắc tới gói cũ" "$REL_NAMED_SQL") || die "không đọc được nhật ký thao tác"
    if [ "$s" = 0 ]; then echo "OK   không dòng nhật ký thao tác nào còn nhắc tới gói cũ"
    else echo "LƯU Ý $s dòng nhật ký thao tác có chữ trùng mã của một gói cũ: có thể là một mục khác trùng tên. Không gấp, nhắn AI xem."; fi
    [ "$CUR" = 4 ] || return 0   # later on the people at work may have changed a price or a plan
    s=$(q "$REL_REST_SQL") || die "không đọc được phần phải giữ nguyên"
    if [ "$s" = "$(cat "$STATE/rest-before" || true)" ]; then echo "OK   các gói còn lại và tính năng của chúng, các mục bán, giá, và gói của từng khách, từng website giữ nguyên như ngay trước khi xoá (không so giá theo bậc, thành phần và lời của mục bán)"
    else echo "LƯU Ý gói, giá, hoặc gói của một khách hay website khác lúc ngay trước khi xoá. Đúng khi vừa có người sửa bảng giá, đổi gói hay tính năng, thêm khách hoặc website; không phải vậy thì nhắn AI ngay."; fi
}

release_smoke() { # after the engine asked every address of PAGES again
    local css js s n out u
    release_schema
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
    echo "       1. đăng nhập một lần bằng email và mật khẩu đúng, trong cửa sổ ẩn danh, qua cả bước mã xác nhận nếu có: vào được như mọi khi. Thành viên của một website đăng nhập ở trang quản trị của website đó; nhân sự nền tảng đăng nhập ở https://$REL_CONSOLE/login, không ở trang của website"
    echo "       2. trong trang quản trị, mở lần lượt ba mục ở thanh bên rồi bấm Quay lại của trình duyệt: mỗi lần hiện đúng trang, không trắng, không phải tải lại"
    echo "       3. việc hằng ngày, một bài nháp: mở, sửa một chữ, lưu, tải lại trang: chữ mới còn đó"
    echo "       4. nhân sự nền tảng quản lý bảng giá, ở https://$REL_CONSOLE: mở «Gói & tính năng» rồi «Giá & bán hàng»: năm gói cũ không còn, các gói đang bán còn đủ và đúng giá (chỉ mở và đọc, KHÔNG bấm nút, không gạt, không kéo gì trong hai trang này: nhiều nút ở đó có tác dụng NGAY trên website thật)"
    echo "       5. cũng ở đó, mở «Khách hàng» rồi mở một khách: gói hiện tại vẫn đúng, phần lịch sử mở được; khách nào từng dùng một gói cũ thì dòng chuyển từ gói đó sang gói đang dùng vẫn còn, chỉ không ghi tên gói cũ (chỉ xem, đừng đổi gói hay tạm ngưng)"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 10ef7901 back
    local n forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại."
    n=$(q "$REL_PLANS_SQL" 2>/dev/null) || n=?     # what is there, whatever step was reached; a rollback never stops here
    case "$n" in
        0) note "Năm gói cũ ĐÃ bị xoá và không trở lại: chúng chỉ còn trong bản sao lưu làm trước khi xoá." ;;
        5) note "Năm gói cũ CHƯA bị xoá, còn nguyên." ;;
        *) echo "LƯU Ý không đọc chắc được năm gói cũ còn hay đã xoá (nhận '$n'): nhắn AI." ;;
    esac
    rel_keep
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi xa hơn 10ef7901 thì đọc đầu các tệp khai báo của những bản đó trước."
    note "Lên lại: chạy dòng tmux với $forward."
}
