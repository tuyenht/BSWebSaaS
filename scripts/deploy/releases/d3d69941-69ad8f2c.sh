# Release file: prod d3d69941 → 69ad8f2c (main). One migration (a new table), no one-off command; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/d3d69941-69ad8f2c.sh
# Range (`git log d3d69941..69ad8f2c`), thirteen merged pull requests and 124 files as the cap of a release counts them
#   (the plan run counts more folders): #2682, #2685, #2686, #2687, #2689, #2694, #2699, #2700, #2703, #2707; two of tests only,
#   #2691 and #2701; and the release file before this one, #2695.
#
# The database, step 4, while the old code serves (#2687): 2210_01_01_000000 makes the table site_exports, one row for each export of its
#   content that a website asks for, with its indexes, row-level security in force, and the rights of app_user. No table that is there
#   already gets or loses a column, and no stored row is written. Its two foreign keys take a short lock on sites and users that lets
#   reading go on and lets writing wait; the file gives up after five seconds of waiting for it and is tried up to three times. The old
#   code never reads the table.
#   PgBouncer starts again after each try, about three seconds, while Horizon stands still, and once more in step 7: the engine does so
#   after every file that makes or changes a table. The file waits for the seconds 8 to 40 of a minute.
# No PHP or npm package changes, no image, no file of the server or of Cloudflare, no permission or role, no name of the settings
#   file (.env). config/filesystems.php gets the disk «exports»: the private store of the files visitors send with a form (the disk
#   «leads»), by the same names of the settings file, under a prefix of its own.
# Two addresses are added, both behind the sign-in: /admin/settings/backup and /admin/settings/backup/download/{code}.
# One queued job (on the queue of the AI, «ai», one export of the platform at a time) and one queued mail to whoever asked. The file is
#   packed in the temporary folder inside the Horizon container, which is writable there, and only while 3 GB stay free; step 0 looks at both.
# One number is new in a stored setting that is there already, platform_settings security/sign_in_rules: idle_minutes (#2685). Without it: 120.
# The seeder of the first account holds its password to the rule of every new password (#2682). No step here runs a seeder.
# Declared: migration, and schedule. One hourly command is added: exports:sweep, at minute 25. It deletes the file of an export 24 hours after
#   it was made, and marks failed an export no job ends any more. It touches nothing else. Until somebody makes an export it only reads.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds in the releases before this one, old and new code
#   work side by side: a worker keeps the classes it has used, reads the other classes from the new files, and draws the
#   screens already compiled. On such a worker these can answer with an error, and nothing is stored then:
#   - saving, publishing, approving, moving or restoring a post, and renaming, moving, merging or deleting a category (#2686, #2707);
#   - «Bảo mật đăng nhập» (#2685) and «Điều phối AI» (#2689) on the console;
#   - rarely, a page of the website for a signed-in member, on a worker that had served no page of a website (#2685). Visitors who are not
#     signed in never meet it.
#   Between the clearing of the screens and the reload, seconds, also: every page of the admin and of the console on a worker where
#   somebody had signed in since it started (#2685). Opened again after step 7, they work.
#   Signing in works, and so does an invitation: its link stays good.
#   An export asked for right after the reload may still meet the older background workers and end as failed: a failed one does not use up
#   the one export of the day. Horizon waits up to 100 seconds for the work under way when it stops, in this release and in every later one;
#   an export that needs longer is cut off, ends as failed by itself, and its person is told.
#   At the reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about
#   five seconds may be cut off. Should the server not take that order, its container starts again and the website is away for a
#   few seconds. Done again when step 7 has ended, it works.
#
# What visitors get:
#   - a form sent while the browser says that the device is offline (#2703): the page first asks the server, and sends by itself when it
#     answers; only without an answer does the line about the lost connection show, with what was typed kept.
#
# What the people of a website get:
#   - «Dữ liệu & Phục hồi» in the settings (#2687), for who may manage the settings, see and edit every post and see the products, and is
#     not limited to some categories: «Tạo bản xuất» makes one ZIP of the pages, posts, products and categories, with the shared blocks too
#     in the form «Tệp nén», drafts and the authors' display names included, unpublished changes of what is live left out;
#     at most one a day for a website. A mail says when it is made,
#     «Tải về» gives it for 24 hours, and then it is deleted. It holds no picture, customer, order, setting, password or key. Each request
#     and each download is in the activity log. In a support session nobody makes or takes one;
#   - a signed-in session ends after the time without use that the platform sets (#2685), two hours until a super admin chooses otherwise, and
#     never later than the server keeps a session. Two minutes before, the page asks, as it did. NOBODY IS SIGNED OUT BY THIS RELEASE: a
#     session from before it counts from its first request after the reload;
#   - «Mất kết nối» in the admin shows only when the server gives no answer, twice in a row, and goes by itself (#2699);
#   - while a category moves, is renamed, merged or deleted, whoever publishes or approves a post in it waits a moment or is asked to try
#     again, and the post then has the right address (#2686, #2707). A post or product due to come down at that moment may leave the
#     lists a minute or more later. The list of posts, the editor, the inbox and the import say «thử lại» in more places
#     where two people work at once (#2700). Posts and categories already there do not change;
#   - both pages of an invitation (a website's, and the platform's staff) say first whether the link still holds, and take ten sends a minute
#     from one address (#2694). Open invitations stay good.
# Passwords (#2682): one typed in a command of the server (a new website's owner, a new super admin) or on the public sign-up follows the rule of
#   every new password: the length the platform set, and not on the list of leaked ones. A password in use is never checked: every account goes on.
# What the platform's staff get:
#   - on «Bảo mật đăng nhập», for super admins: «Tự đăng xuất khi không dùng», 15 to 120 minutes, 120 until changed (#2685);
#   - on «Điều phối AI», tab «Model», for who may change it: «Giá» opens the cost prices of a model, their history, and a form that adds a new
#     price from a day on; a price there is never written over (#2689). The price counts in the cost ledger alone. Where the calls of a provider go out with
#     the key of the server's configuration and would pass its daily ceiling by, its box says that the ceiling does not work yet.
#
# Pages of the admin opened before the reload: a save of «Bảo mật đăng nhập» from one keeps the stored minutes (#2692). Such a page goes on with the
#   older way of showing «Mất kết nối», and its box about the end of the session counts as before, until it is loaded again.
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
# Rollback to d3d69941 (code), possible at any time while ordering is off; the migration stays, and the rollback itself removes nothing:
#   - the older code does not know the table; a website or an account can be deleted as before, since the foreign keys do their part;
#   - «Dữ liệu & Phục hồi» and its download are gone. AN EXPORT MADE BEFORE STAYS IN THE PRIVATE STORE, past its 24 hours too: nobody can take it
#     out, and nothing deletes it until this release is back, whose hourly command then does. The rollback prints how many there are. One that
#     was cut off while it was packed can leave its texts in /tmp/site-exports of the Horizon container, until the first
#     export made after this release is back, or until the container is made anew: the rollback says whether that folder is there. An
#     export or its mail that still waits in the queue ends among the failed jobs; once this release is back the export is marked failed;
#   - the minutes without use are kept and count for nothing: a session lasts as long as the server keeps it. Nobody is signed out by the way
#     back. GOING UP AGAIN can sign out, at the first request, whoever had used this release before the rollback: the minutes count from the last
#     use under it. Tell people to save first;
#   - a cost price added meanwhile stays and is used: the older code reads the same table. Only the way to add one is gone;
#   - the addresses posts got stay, redirects included; a category and a post published in it at the same moment can miss each other again;
#   - a password set meanwhile works; on the server and at the sign-up the list of leaked ones is not asked;
#   - «Nhật ký hoạt động» names the new kinds of line «Thao tác khác»;
#   - a page of «Bảo mật đăng nhập» or «Điều phối AI» opened under this release is loaded again before it is used.
#   While the files change back and until the reload, the files this release adds are gone from the disk. An error can then come from every
#   page of the admin and of the console on a worker that had served none since it started, from a change of a post or a category, and
#   rarely from a page of the website for a signed-in member. After the reload it works.
#   The build is made anew within that time. Should that fail, the run stops there: run "rollback" again at once.
#   The pages kept at the edge are dropped, as at every release. The rollback leaves the server's own software and its limits as they are.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. What the releases before this one add, and what is
#   not shown without them, is in the headers of their files: 76c24b23-d3d69941.sh first.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). One daily job starts at 05:40 and may go on
#   until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and the next night
#   goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: the addresses with the server's file, the table with its security and rights, the session cookie, the
#   build on both sign-in pages, that the two files which ask the server whether the line is there answer that question at the public
#   addresses, what a guest gets from the new screen and its download, the place the exports are kept in, the switches, Horizon, the failed jobs, the app
#   log, and the cards, the buttons and the named addresses of the website against the state before. Step 6 looks for this release's own string in the build.
#   No form is sent and no export is made by this file.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=d3d69941ef0ee5b5cfd504265d5c4221bcf845c3
TARGET=69ad8f2cfd39c21969255c09b06db4a1893e0348
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the list of official
# documents (/van-ban, on a website that has one), the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /van-ban /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi' /admin/account /admin/websites/mine /admin/settings/advanced /admin/settings/plan-usage)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
# schedule: one hourly command in routes/console.php; step 8 compares the real list with the name below
DECLARED=(migration schedule)
MIGRATIONS=(2210_01_01_000000_create_site_exports_table)
declare -gA MIG_OK=(
    [2210_01_01_000000_create_site_exports_table]="một bảng mới, trống, kèm chỉ mục, quy tắc tách riêng từng website và quyền cho app_user; không đổi cột của bảng đang có, không sửa hay xoá dòng nào"
)
SCHEDULE_ADDED=(exports:sweep)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
BUILD_DYNAMIC=()
# the event by which the admin says that the server gives no answer
BUILD_MARKERS=('resources/js/app.js bs-net-off')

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
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" "$REL_DNS_MSG" "$REL_READS_MSG" "$REL_CACHE_MSG" "$REL_PRICE_MSG" "$REL_NO_PRICE_MSG" "$REL_LOCK_MSG" "$REL_LEGAL_MSG" "$REL_LIBRARY_MSG" "$REL_LOADING_MSG" "$REL_CEILING_MSG" "$REL_SWEEP_MSG" "$REL_STORE_MSG" 'Scheduled command [' 'Scheduled background command failed' 'The work for website')
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về d3d69941; cơ sở dữ liệu giữ nguyên, bảng mới ở lại và mã cũ không dùng tới nó. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# the new table: not there before step 4; then row-level security on and forced, its one rule, the four rights of app_user, its six
# indexes (valid, all), and the rule of one export a day
REL_EXPORTS_THERE_SQL="select count(*) from pg_class where oid = to_regclass('public.site_exports')"
REL_EXPORTS_RLS_SQL="select relrowsecurity::int || ' ' || relforcerowsecurity::int from pg_class where oid = to_regclass('public.site_exports')"
REL_EXPORTS_POLICY_SQL="select string_agg(cmd || ' ' || permissive || ' ' || array_to_string(roles, ',') || ' ' || (qual = with_check)::int || ' ' || (qual like '%site_id = %app.current_site_id%')::int, '; ') from pg_policies where schemaname = 'public' and tablename = 'site_exports'"
REL_EXPORTS_RIGHTS_SQL="select string_agg(has_table_privilege('app_user', 'public.site_exports', p)::int::text, ' ') from unnest(array['SELECT', 'INSERT', 'UPDATE', 'DELETE']) p"
REL_EXPORTS_INDEXES_SQL="select count(*) filter (where indisvalid and indisready) || ' ' || count(*) from pg_index where indrelid = to_regclass('public.site_exports')"
REL_EXPORTS_DAY_SQL="select indexdef from pg_indexes where schemaname = 'public' and indexname = 'site_exports_site_day_unique'"
REL_EXPORTS_DAY="CREATE UNIQUE INDEX site_exports_site_day_unique ON public.site_exports USING btree (site_id, day) WHERE ((status)::text <> 'failed'::text)"
REL_EXPORTS_KEPT_SQL="select count(*) from site_exports where storage_key is not null"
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
rel_head() { # rel_head <url>: the status of the question a page asks by itself (HEAD), at the public address
    local code='' try
    for try in 1 2 3; do   # the network may fail once; a file that is not there answers the same each time
        [ "$try" = 1 ] || sleep 2
        code=$(curl -s -m 15 -I -o /dev/null -w '%{http_code}' "$1") || true
        [ "$code" != 200 ] || break
    done
    echo "$code"
}
rel_leftover() { # whether an export cut off while it was packed left its texts in the Horizon container: "1" or "0"
    docker exec "${PREFIX}horizon" php -r 'echo (int) (is_dir("/tmp/site-exports") && count((array) scandir("/tmp/site-exports")) > 2), "\n";'
}
rel_room() { # where an export is packed, inside the Horizon container: "<writable> <can pack> <free GB>"
    docker exec "${PREFIX}horizon" php -r '$d = sys_get_temp_dir(); echo (int) is_writable($d), " ", (int) method_exists("ZipArchive", "registerCancelCallback"), " ", (int) floor((float) @disk_free_space($d) / 1073741824), "\n";'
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
        note "Bước 4 có một migration: thêm một bảng mới, trống (mỗi lần một website xuất nội dung là một dòng). Không sửa bảng hay dòng nào đang có. Trong bước này các việc nền (gửi email, việc AI) tạm dừng rồi chạy tiếp. PgBouncer khởi động lại sau đó (bảng đang bận thì thử lại, nhiều nhất ba lần) và thêm một lần ở bước 7. Mỗi lần khoảng 3 giây, trong lúc đó một trang có thể báo lỗi, đợi vài giây rồi tải lại là được"
        note "Mới: Cài đặt › «Dữ liệu & Phục hồi», cho người quản lý cài đặt được xem và sửa mọi bài. Bấm «Tạo bản xuất» thì hệ thống gom trang, bài viết, sản phẩm, chuyên mục (ở dạng tệp nén có thêm khối dùng chung) vào một tệp, kể cả bài còn là bản nháp và tên hiển thị của tác giả, không gồm thay đổi chưa đăng của bài đang hiển thị, xong thì gửi email; mỗi website một bản mỗi ngày, tệp tự xóa sau 24 giờ. Tệp không có ảnh, khách hàng, đơn hàng, mật khẩu hay khóa. Trong phiên hỗ trợ không tạo và không tải được"
        note "Thêm một việc hẹn giờ: phút 25 mỗi giờ, xóa các tệp xuất đã quá 24 giờ. Chưa ai xuất gì thì nó không làm gì"
        note "!! Phiên đăng nhập tự hết sau một thời gian không dùng; số phút đặt ở «Bảo mật đăng nhập» của nền tảng, từ 15 đến 120, đang là 120. Bản này không làm ai bị đăng xuất: người đang đăng nhập được tính lại từ lần mở trang đầu tiên sau khi lên"
        note "«Mất kết nối» trong quản trị chỉ hiện khi máy chủ không trả lời hai lần liền và tự mất khi có lại. Người xem website gửi biểu mẫu lúc trình duyệt báo mất mạng: trang hỏi lại máy chủ trước, có trả lời thì tự gửi"
        note "Đang đổi tên, chuyển, gộp hay xóa một chuyên mục thì người đăng bài trong đó chờ một chút hoặc được mời thử lại. Bài và chuyên mục đang có không đổi"
        note "Mật khẩu đặt bằng lệnh trên máy chủ và ở trang đăng ký theo cùng quy tắc với mọi mật khẩu mới. Mật khẩu đang dùng không phải đổi; lời mời đang chờ vẫn dùng được"
        note "«Điều phối AI», thẻ «Model», có nút «Giá»: xem lịch sử giá vốn và thêm giá mới theo ngày hiệu lực. Giá này chỉ dùng để tính chi phí trong sổ"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây ở các bản trước) mã cũ và mã mới chạy cạnh nhau. Người xem website không bị ảnh hưởng. Trong quản trị, việc lưu, đăng, duyệt, chuyển bài, việc đổi chuyên mục, màn «Bảo mật đăng nhập», «Điều phối AI» và hiếm khi là trang khác có thể báo lỗi, khi đó chưa lưu gì. Vài giây ngay trước lúc nạp lại, mọi trang quản trị đều có thể báo lỗi; mở lại sau bước 7 là được. Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "!! Từ bước 5 tới khi bước 7 xong, đừng ai lưu gì trong quản trị. Ngay sau đó, chờ bước 8 xong rồi hãy bấm «Tạo bản xuất» lần đầu"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "Nếu lùi: từ lúc tệp đổi về tới lúc nạp lại, trang quản trị mở mới và việc lưu bài hay chuyên mục có thể báo lỗi; nạp lại xong thì mở lại là được. Bước dựng giao diện nằm trong khoảng đó: nếu hỏng thì chạy «rollback» lại ngay"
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
    # the exports are packed there: a stop here leaves the website as it was
    s=$(rel_room) || die "không đọc được thư mục tạm của việc nền"
    [[ "$s" =~ ^[01]\ [01]\ [0-9]+$ ]] || die "không đọc được thư mục tạm của việc nền (nhận '$s')"
    expect "việc nền ghi được vào thư mục tạm và đóng gói được tệp ZIP (1 có, 0 không)" "${s% *}" "1 1"
    if [ "${s##* }" -ge 4 ]; then echo "OK   thư mục tạm của việc nền còn ${s##* } GB"
    else echo "LƯU Ý thư mục tạm của việc nền chỉ còn ${s##* } GB. Website không bị ảnh hưởng, nhưng «Tạo bản xuất» cần luôn còn 3 GB trống nên có thể báo hết chỗ. Nhắn AI."; fi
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

release_check() { # step 3, after the dump, right before the migration
    rel_is "bảng site_exports đã có sẵn trong cơ sở dữ liệu" "$REL_EXPORTS_THERE_SQL" 0
}

release_schema() { # step 4, right after the migration (old code serving), and again in the smoke
    rel_is "bảng site_exports đã có" "$REL_EXPORTS_THERE_SQL" 1
    rel_is "bảng site_exports tách riêng từng website (bật, bắt buộc)" "$REL_EXPORTS_RLS_SQL" "1 1"
    rel_is "quy tắc tách riêng của bảng site_exports" "$REL_EXPORTS_POLICY_SQL" "ALL PERMISSIVE public 1 1"
    rel_is "quyền của app_user trên bảng site_exports (đọc, thêm, sửa, xoá)" "$REL_EXPORTS_RIGHTS_SQL" "1 1 1 1"
    rel_is "chỉ mục của bảng site_exports (dùng được, tất cả)" "$REL_EXPORTS_INDEXES_SQL" "6 6"
    rel_is "chỉ mục giữ một bản xuất mỗi ngày cho một website" "$REL_EXPORTS_DAY_SQL" "$REL_EXPORTS_DAY"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js form s n out u
    release_schema

    RESUME=7
    rel_cookies
    # ---- the build in place: a file missing from it, or an older one, is a fault of the build. Step 6 cures it
    RESUME=6
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    form=$(jq -er '."resources/js/sf-lead-form.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/sf-lead-form.js"
    expect "tệp $js biết hỏi máy chủ trước khi báo «Mất kết nối»" "$([ "$(grep -cF -- 'bs-net-off' "$PROD/public/build/$js" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # a worker reads the build's list of files once in its life, so one that had read an older list may name an older file.
    # Step 7 cures it
    RESUME=7
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng mã JS của bản build đang có trên máy chủ ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    # each of the two scripts asks for its own file (HEAD) to learn whether the server is there
    RESUME=''   # a file is served without a worker: step 7 cures nothing here
    for u in "$HOST" "$REL_CONSOLE"; do
        for s in "$js" "$form"; do
            n=$(rel_head "https://$u/build/$s")
            expect "https://$u/build/$s trả lời câu hỏi «còn kết nối không» (HEAD)" "$n" "200"
        done
    done
    RESUME=7
    # a guest is led to the sign-in page. A 200 or an error here is a fault
    for u in /admin/websites/mine /admin/account /admin/settings/backup /admin/settings/backup/download/00000000000000000000000000; do
        s=$(rel_leads "$HOST" "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập hỏi $u được đưa tới trang đăng nhập" "$s" "302 /admin/login"
    done
    # the addresses by which a page keeps, locks and opens its session: a guest's empty post is refused at the form token
    for u in /admin/session/ping /admin/session/lock /admin/session/unlock; do
        s=$(rel_posted "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập gửi tới $u bị từ chối" "$s" "419"
    done
    # ---- where the exports are kept: private, and the same store as the files sent with a form. Its name is compared, never printed
    s=$(rel_config filesystems.disks.exports.visibility) || die "không đọc được filesystems.disks.exports.visibility"
    expect "kho của tệp xuất là kho riêng (filesystems.disks.exports.visibility)" "$s" "private"
    for u in bucket root; do
        s=$(rel_config "filesystems.disks.exports.$u") || die "không đọc được filesystems.disks.exports.$u"
        n=$(rel_config "filesystems.disks.leads.$u") || die "không đọc được filesystems.disks.leads.$u"
        if [ -n "$s" ] && [ "$s" = "$n" ]; then echo "OK   kho của tệp xuất là kho riêng đang giữ tệp khách gửi qua biểu mẫu ($u)"
        else echo "LƯU Ý không xác nhận được kho của tệp xuất trùng kho tệp khách gửi qua biểu mẫu ($u). Nhắn AI trước khi ai bấm «Tạo bản xuất»."; fi
    done
    s=$(rel_config session.lifetime) || die "không đọc được session.lifetime"
    note "máy chủ giữ một phiên đăng nhập $s phút; phiên không dùng hết sau số phút ở «Bảo mật đăng nhập» (đang là 120 khi chưa ai đổi), và không lâu hơn số này"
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
    echo "       1. trong cửa sổ ẩn danh, đăng nhập bằng email và mật khẩu đúng ở trang quản trị của website, qua cả bước mã xác nhận nếu có: vào được như mọi khi. Mở một bài nháp, sửa một chữ, lưu, tải lại trang: chữ mới còn đó"
    echo "       2. bằng tài khoản Chủ website: Cài đặt › mở nhóm «Nâng cao» › «Dữ liệu & Phục hồi» › «Tạo bản xuất». Chờ tới khi nút đổi thành «Tải về» (thường vài phút) và có email báo; bấm «Tải về», mở tệp: có các bảng mở được bằng Excel. Việc này không đổi gì trên website, chỉ dùng lượt xuất của ngày hôm đó; tệp tự xóa sau 24 giờ (mới ở bản này)"
    echo "       3. cũng ở trang quản trị: tắt Wi-Fi khoảng 10 giây rồi bật lại. Dải «Mất kết nối» hiện ra, rồi tự mất trong khoảng nửa phút sau khi có mạng lại (sửa ở bản này)"
    echo "       4. ở https://$REL_CONSOLE, bằng tài khoản quản trị nền tảng cao nhất, chỉ xem, không bấm lưu: màn «Bảo mật đăng nhập» có «Tự đăng xuất khi không dùng» là 120 phút; màn «Điều phối AI», thẻ «Model», bấm «Giá» ở một model thì hiện lịch sử giá, rồi đóng lại (mới ở bản này)"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc; dòng «$REL_PRICE_MSG» và «$REL_NO_PRICE_MSG» chỉ nói về số chi phí ghi lại, AI vẫn chạy; dòng «$REL_LOCK_MSG» là một lần khóa màn hình chưa được nhận, trang tự gửi lại; dòng «$REL_LEGAL_MSG» và «$REL_LIBRARY_MSG» là một mục chưa mở được, đêm sau thử lại; dòng «$REL_LOADING_MSG» là máy chủ đệm khởi động lại lâu hơn mức chờ; dòng «$REL_CEILING_MSG» là một thư báo về trần chi AI chưa gửi được, trần vẫn có tác dụng; dòng «$REL_SWEEP_MSG» là tệp xuất quá hạn của một website chưa xóa được, giờ sau thử lại; dòng «$REL_STORE_MSG» là một tệp xuất chưa cất được vào kho, người bấm đã được báo):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Việc xóa tệp xuất quá hạn chạy lần đầu vào phút 25 gần nhất: sau đó AI đếm lại dòng «Scheduled command [» và «$REL_SWEEP_MSG»."
    echo "     Đang tắt, chờ anh quyết mới bật: chọn ảnh từ Google Drive, khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put d3d69941 back
    local n forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    # no table yet: step 4 did not get that far, so nobody has exported anything
    n=$(q "$REL_EXPORTS_KEPT_SQL" 2>/dev/null) || { n=''; [ ! -s "$STATE/s4-ok" ] || n='không đọc được'; }
    [ -z "$n" ] || note "Bảng mới ở lại trong cơ sở dữ liệu; mã cũ không dùng tới nó."
    [ -z "$n" ] || note "!! Màn «Dữ liệu & Phục hồi» không còn. Số tệp xuất còn trong kho riêng: $n. Không ai tải được các tệp đó, và chúng KHÔNG tự xóa sau 24 giờ cho tới khi lên lại bản này. Khác 0 mà chưa định lên lại thì nhắn AI."
    n=$(rel_leftover) || n='không đọc được'
    [ "$n" = 0 ] || note "!! Một bản xuất bị ngắt giữa chừng có thể còn để nội dung ở thư mục tạm của máy Horizon (kết quả: $n): nhắn AI."
    note "Bản xuất hay email báo còn đang chờ thì không chạy nữa, có thể nằm trong danh sách việc nền bị lỗi."
    note "Số phút tự đăng xuất đã chọn không còn tác dụng, vẫn được giữ cho lần lên lại; không ai bị đăng xuất vì lùi. Nhưng khi lên lại, ai đã dùng bản này trước khi lùi có thể phải đăng nhập lại: nhắc mọi người lưu trước."
    note "Giá vốn AI đã thêm vẫn còn và vẫn được dùng để tính chi phí; chỉ không thêm được giá mới trên màn hình."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, trang quản trị mở mới và việc lưu bài hay chuyên mục có thể đã báo lỗi: mở lại là được."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Muốn lùi xa hơn d3d69941 thì đọc đầu tệp khai báo của bản đó trước (76c24b23-d3d69941.sh)."
    note "Lên lại: chạy dòng tmux với $forward."
}
