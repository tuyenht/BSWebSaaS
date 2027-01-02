# Release file: prod e74b9db2 → 9cfa8f3f (main). Four migrations (two new tables, three wider checks), no one-off command; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/e74b9db2-9cfa8f3f.sh
# Range (`git log e74b9db2..9cfa8f3f`), eight merged pull requests and 150 files as the cap of a release counts them (the plan run counts more
#   folders): #2734, #2733, #2736, #2738, #2737, #2739, #2745, #2744.
#
# The database, step 4, while the old code serves. No stored row is written, and no table that is there already gets or loses a column:
#   - 2205_01_01_000000 (#2738) changes the checks of block_usages in one statement: the places a shared block may have get «header» and
#     «footer» (slot_check), such a row names the setting it stands in (chrome_owner_check, new) and no language (locale_check). Each
#     check allows all it allowed before. Added NOT VALID, so nothing is read: the table is held for a moment only;
#   - 2206_01_01_000000 (#2738) validates the three, one after the other: three readings of the table, while reading and writing of it go on;
#   - 2207_01_01_000000 (#2738) makes form_setting_placements (which header or footer places a form), with its indexes, row-level security in
#     force and the rights of app_user. Its foreign keys take a short lock on sites, forms and site_settings;
#   - 2208_01_01_000000 (#2738) makes site_chrome_versions (the previous headers and footers of a website), the same way. Short lock on sites and users.
#   Those short locks let reading go on and let writing wait. Each file gives up after five seconds of waiting for a lock and is tried up to
#   three times, 20 seconds apart. The old code reads neither table and writes only what the wider checks allow.
#   PgBouncer starts again after each try of each of the four files, about three seconds, while Horizon stands still, and once more in
#   step 7: the engine does so after every file that makes or changes a table. Each file waits for the seconds 8 to 40 of a minute, so step 4
#   takes some minutes. Their numbers stand before 2210, which production has already: the engine runs them by name.
#   BOTH NEW TABLES STAY EMPTY after this release: rows of a header or footer have their form, templates, checks and print (#2733, #2734, #2738, #2739,
#   #2744), but no screen or command of this range saves any. They take effect with a later release.
# No PHP or npm package changes, no image, no file of the server or of Cloudflare, no permission or role, no name of the settings file (.env),
#   no command of the schedule, no queued job or mail of a new or a changed form.
# One configuration file changes: config/storefront.php gets `page_frame`, the headers and footers that «Khung trang» offers, «site» and «none»
#   (#2745). One address is added, behind the sign-in: /admin/settings/places (#2736).
# The build gets four files of its own: sf-frame.css, sf-hero-side.css, sf-rows.css and sf-hero-side.js.
# Declared: migration, and data: database/page-templates/block-presets.json gets two ready-made blocks (#2737), read from the file, written nowhere.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds in the releases before this one, old and new code
#   work side by side: a worker keeps the classes it has used, reads the other classes from the new files, and draws the
#   screens already compiled. On such a worker these can answer with an error, and nothing is stored then:
#   - sending a form of the website (#2739): the visitor sees that it did not go out and sends it again after step 7;
#   - «Thông tin chung», the screen of the menus, and opening or saving «Đầu trang & chân trang» (#2736, #2737, #2739).
#   «Địa điểm & chi nhánh» is there from the reload on.
#   Between the clearing of the screens and the reload, seconds, also:
#   - PAGES OF THE WEBSITE with a form, and those with the home slider, the home page included when it has one (#2737, #2739);
#   - every screen of the settings (#2736) and the editors of pages and posts (#2745). Opened again after step 7, they work.
#   The classes behind it. Another constructor: DeleteMenu, DrawerProducts, MenuScreen, MenuSelfCheck, ReconcileContentUsage. Other arguments:
#   SetSiteChrome::handle, ReconcileBlockUsage::handle; one more, which may be left out: Editor::restoreLayout, PageRenderer::scriptFlags,
#   BlockMediaUsage::sync. Moved from SiteChromeDraft to PlaceDraft: the form of one place. New members that other classes or screens call:
#   FormComponent::sentName and ::FROM, StorefrontChrome::hasFooter, SectionProps::SLIDER_ADS_MAX. No class has another name.
#   At the reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about
#   five seconds may be cut off. Should the server not take that order, its container starts again and the website is away for a
#   few seconds. Done again when step 7 has ended, it works.
#
# What visitors get: a page nobody changes reads and looks as before, but for two small things:
#   - a band with a form and a photo behind it shows nothing, where it showed an empty band, once its form is switched off or deleted (#2739);
#   - the list of contents beside a post marks only entries whose heading shows on the screen in use (#2745).
#   What people choose below shows on the pages they save.
#
# What the people of a website get:
#   - «Địa điểm & chi nhánh» (#2736), opened from «Địa điểm khác» in «Thông tin chung» or the search of the settings: the other offices, shops and
#     factories, for who may manage the settings (before: the platform's super admins, in «Đầu trang & chân trang», where one line now leads
#     here). A picture needs the right to see the library. Twelve places at most, as before; the footer, the maps and the contact page
#     read them. When somebody else saved first, the screen says so and overwrites nothing. A save is in the activity log;
#   - «Khung trang» for a page (#2745), in the builder and in «Thuộc tính trang»: «Theo website» (every page today), «Trang trống» (no header and no footer),
#     «Một trang cuộn» (a bar of contents, from three named sections on) and «Có cột bên» (left or right). Home keeps its
#     footer, a legal page takes neither bar nor column. «Tự chỉnh từng phần» in the builder sets each part by itself: header and footer (the
#     website's or none), the bar with its short names, the column and what it shows («Các trang cùng nhóm» or the shared block «Cột tư vấn»).
#     Changed in the default language, for all. It goes with a pending change, the versions and undo. The other headers and
#     footers of its code (over the photo, shown on scrolling, short ones) are NOT offered;
#   - the home slider, «Băng chuyển ảnh» (#2737): «Danh mục bên cạnh» (the product categories or a menu, left or right, 3 to 12 rows) and «Ảnh quảng cáo
#     bên cạnh» (up to two photos with a link), and two ready-made blocks with them. A menu that a page's slider shows counts as in
#     use when somebody deletes it.
# What the platform's staff get: nothing but the line in «Đầu trang & chân trang» that leads to the places.
#
# Pages of the admin opened before the reload are loaded again, after saving.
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
# Rollback to e74b9db2 (code), possible at any time while ordering is off. The two tables and the wider checks stay; the older code does not use
#   them. No row of the two tables and no row of block_usages with the place «header» or «footer» can be there, as nothing in this range saves
#   one. Nothing that was stored is lost, but some of it shows differently:
#   - THE FOOTER OF SOME WEBSITES CHANGES: one that saved its places here and had no footer of its own has a footer row with
#     the mark places_only. The older code does not know the mark and shows that row as the whole footer, with little in it. Step 8 and
#     the rollback say how many there are. Going up again brings the footer back as it was. Otherwise a super admin sets it in «Đầu
#     trang & chân trang» with the website's owner, and gives the footer a menu as well: the older code adds no columns of links
#     by itself to a row that is there already. A footer saved by the older code keeps the mark: ask the AI to take it off such a
#     row before going up again, or the newer code takes that footer for one that was never saved. Steps 0 and 5 say so too;
#   - places are changed by super admins only again;
#   - a page with «Khung trang» shows the website's header and footer, no bar of contents and no side column. The older editor keeps
#     the choice when it saves, and it counts again when the release goes up again;
#   - a slider with categories or advertising photos shows its slides alone; the older editor keeps them too. A menu only such a
#     slider shows is then deleted without a question;
#   - «Nhật ký hoạt động» names the new kind of line «Thao tác khác»;
#   - an admin page opened under this release is loaded again before it is used, after saving.
#   While the files change back and until the reload, the files this release adds are gone from the disk. An error can then come, on a worker
#   that had not used them, from: a page of the website, above all one with the slider or a form, the sending of a form, the settings,
#   the menus and the editors. After the reload it works.
#   The build is made anew within that time. Should that fail, the run stops there: run "rollback" again at once.
#   The pages kept at the edge are dropped, as at every release. The rollback leaves the server's own software and its limits as they are.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. What the releases before this one add, and what is
#   not shown without them, is in the headers of their files: 69ad8f2c-e74b9db2.sh first (the mails that wait in the queue).
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). One daily job starts at 05:40 and may go on
#   until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and the next night
#   goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Steps 3, 4 and 8 check the three checks and the two tables. Step 8 checks: the addresses with the server's file, the
#   session cookie, the build on both sign-in pages, what a guest gets from the screens this release touches, the configuration in
#   service, the switches, Horizon, the failed jobs, the app log, and the cards, the buttons and the named addresses of the website
#   against the state before. Step 6 looks for this release's own strings in the build. No form and no mail is sent by this file.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=e74b9db29a0d631c1c677202a3ce63bd39f780dd
TARGET=9cfa8f3f815b4e3698dff960447ddd10e829a032
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the list of official
# documents (/van-ban, on a website that has one), the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /van-ban /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi' /admin/account /admin/websites/mine /admin/settings/advanced /admin/settings/plan-usage)

# Classes that need a human look: a migration, and a stored shape (database/page-templates)
DECLARED=(migration data)
MIGRATIONS=(
    2205_01_01_000000_let_a_header_or_footer_place_a_shared_block
    2206_01_01_000000_validate_the_places_of_shared_blocks
    2207_01_01_000000_create_form_setting_placements_table
    2208_01_01_000000_create_site_chrome_versions_table
)
declare -gA MIG_OK=(
    [2205_01_01_000000_let_a_header_or_footer_place_a_shared_block]="one ALTER TABLE on block_usages with a lock_timeout of 5 s: three checks dropped and added again wider, NOT VALID, so no row is read; no column changes"
    [2206_01_01_000000_validate_the_places_of_shared_blocks]="VALIDATE CONSTRAINT of those three checks: reads block_usages three times, once a check, while reading and writing go on; every stored row met the narrower checks"
    [2207_01_01_000000_create_form_setting_placements_table]="a new, empty table with forced row-level security, its policy and the rights of app_user; raw SQL for that and for the foreign keys; lock_timeout 5 s"
    [2208_01_01_000000_create_site_chrome_versions_table]="a new, empty table with forced row-level security, its policy and the rights of app_user; raw SQL for that, the jsonb checks and the foreign keys; lock_timeout 5 s"
)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE="2205 drops block_usages_slot_check and block_usages_locale_check and adds them again under the same names, 2206 validates them: their two lines con|block_usages|…|c|validated are the same before the first file and after the last (step 3 checks that the old ones are validated). block_usages_chrome_owner_check is only added"
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
BUILD_DYNAMIC=()
# the way back from a screen opened from a place of another one («Địa điểm khác»), and the column beside the home slider
BUILD_MARKERS=('resources/js/app.js bsJumpBack' 'resources/js/sf-hero-side.js data-sf-side')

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
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về e74b9db2; không mất dữ liệu nào, nhưng chân trang của website chỉ mới lưu «Địa điểm & chi nhánh» sẽ khác đi cho tới khi đặt lại. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# the three checks of block_usages: for each, validated, and whether it knows «header» and «footer»
REL_CHECKS_SQL="select coalesce(string_agg(conname || ' ' || convalidated::int || ' ' || (pg_get_constraintdef(oid) like '%''header''%' and pg_get_constraintdef(oid) like '%''footer''%')::int, '; ' order by conname), '') from pg_constraint where conrelid = to_regclass('public.block_usages') and contype = 'c' and conname in ('block_usages_slot_check', 'block_usages_locale_check', 'block_usages_chrome_owner_check')"
REL_CHECKS_OLD='block_usages_locale_check 1 0; block_usages_slot_check 1 0'
REL_CHECKS_NEW='block_usages_chrome_owner_check 1 1; block_usages_locale_check 1 1; block_usages_slot_check 1 1'
# the two new tables, each query with one part for each of them, by name
REL_TABLES_THERE_SQL="select count(*) from pg_class where oid in (to_regclass('public.form_setting_placements'), to_regclass('public.site_chrome_versions'))"
REL_TABLES_RLS_SQL="select string_agg(relname || ' ' || relrowsecurity::int || ' ' || relforcerowsecurity::int, '; ' order by relname) from pg_class where oid in (to_regclass('public.form_setting_placements'), to_regclass('public.site_chrome_versions'))"
REL_TABLES_POLICY_SQL="select string_agg(tablename || ' ' || cmd || ' ' || permissive || ' ' || array_to_string(roles, ',') || ' ' || (qual = with_check)::int || ' ' || (qual like '%site_id = %app.current_site_id%')::int, '; ' order by tablename) from pg_policies where schemaname = 'public' and tablename in ('form_setting_placements', 'site_chrome_versions')"
REL_TABLES_RIGHTS_SQL="select string_agg(relname || ' ' || has_table_privilege('app_user', oid, 'SELECT')::int || ' ' || has_table_privilege('app_user', oid, 'INSERT')::int || ' ' || has_table_privilege('app_user', oid, 'UPDATE')::int || ' ' || has_table_privilege('app_user', oid, 'DELETE')::int, '; ' order by relname) from pg_class where oid in (to_regclass('public.form_setting_placements'), to_regclass('public.site_chrome_versions'))"
# usable and all
REL_TABLES_INDEXES_SQL="select string_agg(x.relname || ' ' || x.good || ' ' || x.n, '; ' order by x.relname) from (select c.relname, count(*) filter (where i.indisvalid and i.indisready) as good, count(*) as n from pg_index i join pg_class c on c.oid = i.indrelid where c.oid in (to_regclass('public.form_setting_placements'), to_regclass('public.site_chrome_versions')) group by c.relname) x"
# validated and all
REL_TABLES_KEYS_SQL="select string_agg(x.relname || ' ' || x.good || ' ' || x.n, '; ' order by x.relname) from (select c.relname, count(*) filter (where k.convalidated) as good, count(*) as n from pg_constraint k join pg_class c on c.oid = k.conrelid where k.contype = 'f' and c.oid in (to_regclass('public.form_setting_placements'), to_regclass('public.site_chrome_versions')) group by c.relname) x"
# the websites that saved their places and have no footer of their own; the pages with a «Khung trang» of their own. Numbers only
REL_BRANCHES_SQL="select count(*) from site_settings where group_name = 'storefront' and key = 'footer' and value->'places_only' = 'true'::jsonb"
REL_FRAMES_SQL="select count(*) from entries where type = 'page' and deleted_at is null and jsonb_typeof(meta->'frame') = 'object'"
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
rel_places_only() { # steps 0 and 5. The mark is this release's own: a number here means that it was up already and went back
    local s
    s=$(rel_count "website chỉ mới lưu địa điểm" "$REL_BRANCHES_SQL") || die "không đọc được các website chỉ mới lưu địa điểm"
    [ "$s" = 0 ] || echo "LƯU Ý đã có $s website mang dấu «chỉ mới lưu địa điểm» từ lần lên trước. Nếu trong lúc ở bản cũ có ai lưu chân trang của một website như vậy thì bản mới sẽ không dùng chân trang đó: nhắn AI xem ngay."
}

release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Bước 4 có bốn migration: nới ba điều kiện của bảng ghi chỗ dùng khối dùng chung, rồi thêm hai bảng mới, trống. Không sửa hay xóa dòng nào đang có. Trong bước này các việc nền (gửi email, việc AI) tạm dừng rồi chạy tiếp, mỗi tệp một lần; bước này mất vài phút. PgBouncer khởi động lại sau mỗi tệp (bảng đang bận thì thử lại, nhiều nhất ba lần mỗi tệp) và thêm một lần ở bước 7. Mỗi lần khoảng 3 giây, trong lúc đó một trang có thể báo lỗi, đợi vài giây rồi tải lại là được"
        note "Trang của website không đổi nếu không ai sửa gì, trừ hai chỗ nhỏ: khối biểu mẫu có ảnh nền mà biểu mẫu đã tắt hay đã xóa thì không còn để lại dải trống; mục lục bên bài viết chỉ sáng ở mục đang có trên màn hình"
        note "Mới: «Địa điểm & chi nhánh», mở từ «Thông tin chung» › «Địa điểm khác», cho người quản lý cài đặt của website. Trước đây chỉ quản trị nền tảng sửa được ở «Đầu trang & chân trang». Các địa điểm đang có giữ nguyên"
        note "Mới khi soạn trang: «Khung trang» chọn «Theo website», «Trang trống», «Một trang cuộn» hay «Có cột bên» cho từng trang. Trang đang có vẫn là «Theo website»"
        note "Mới ở «Băng chuyển ảnh»: «Danh mục bên cạnh» và «Ảnh quảng cáo bên cạnh», kèm hai khối dựng sẵn. Băng ảnh đang có giữ nguyên"
        note "Phần đầu trang, chân trang xếp theo hàng đã có mã nhưng chưa có màn hình nào để dùng: chưa ai thấy gì, hai bảng mới vẫn trống"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây ở các bản trước) mã cũ và mã mới chạy cạnh nhau. Khách gửi biểu mẫu lúc đó có thể gặp báo lỗi: chưa gửi được, sau bước 7 gửi lại là được. Trong quản trị, «Thông tin chung», màn trình đơn và việc mở hay lưu «Đầu trang & chân trang» có thể báo lỗi, khi đó chưa lưu gì"
        note "!! Vài giây ngay trước lúc nạp lại, trang của website có biểu mẫu hoặc có băng chuyển ảnh (kể cả trang chủ nếu có băng ảnh) có thể báo lỗi; các màn Cài đặt, trang soạn bài và soạn trang cũng vậy. Tải lại sau bước 7 là được. Nên chọn giờ ít khách"
        note "Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "!! Từ bước 5 tới khi bước 7 xong, đừng ai lưu gì trong quản trị"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "!! Nếu lùi: website chưa từng lưu chân trang mà đã lưu «Địa điểm & chi nhánh» ở bản này thì chân trang khách thấy sẽ khác đi, còn rất ít nội dung; không mất gì. Lên lại bản này thì chân trang trở về như cũ; nếu không thì đặt lại ở «Đầu trang & chân trang» cùng chủ website và chọn cả trình đơn cho khu chân trang, vì mã cũ không tự thêm các cột liên kết. Bước 8 ghi số website như vậy. Trang đã chọn «Khung trang» trở lại đầu trang, chân trang của website; băng ảnh có danh mục hay ảnh quảng cáo bên cạnh chỉ còn hiện băng ảnh. Các lựa chọn đó vẫn được giữ cho lần lên lại"
        note "Từ lúc tệp đổi về tới lúc nạp lại khi lùi, vài trang của website (nhất là trang có băng ảnh hay biểu mẫu) và quản trị có thể báo lỗi; nạp lại xong thì mở lại là được. Bước dựng giao diện nằm trong khoảng đó: nếu hỏng thì chạy «rollback» lại ngay"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_before   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
    rel_places_only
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
    rel_places_only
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

release_check() { # step 3, after the dump, right before the migrations
    rel_is "điều kiện cũ của bảng block_usages (đã kiểm, chưa biết đầu trang và chân trang)" "$REL_CHECKS_SQL" "$REL_CHECKS_OLD"
    rel_is "hai bảng mới đã có sẵn trong cơ sở dữ liệu" "$REL_TABLES_THERE_SQL" 0
}
release_schema() { # step 4, right after the migrations (old code serving), and again in the smoke
    rel_is "ba điều kiện của bảng block_usages (đã kiểm, biết đầu trang và chân trang)" "$REL_CHECKS_SQL" "$REL_CHECKS_NEW"
    rel_is "hai bảng mới đã có" "$REL_TABLES_THERE_SQL" 2
    rel_is "hai bảng mới tách riêng từng website (bật, bắt buộc)" "$REL_TABLES_RLS_SQL" "form_setting_placements 1 1; site_chrome_versions 1 1"
    rel_is "quy tắc tách riêng của hai bảng mới" "$REL_TABLES_POLICY_SQL" "form_setting_placements ALL PERMISSIVE public 1 1; site_chrome_versions ALL PERMISSIVE public 1 1"
    rel_is "quyền của app_user trên hai bảng mới (đọc, thêm, sửa, xóa)" "$REL_TABLES_RIGHTS_SQL" "form_setting_placements 1 1 1 1; site_chrome_versions 1 1 1 1"
    rel_is "chỉ mục của hai bảng mới (dùng được, tất cả)" "$REL_TABLES_INDEXES_SQL" "form_setting_placements 4 4; site_chrome_versions 3 3"
    rel_is "khóa ngoại của hai bảng mới (đã kiểm, tất cả)" "$REL_TABLES_KEYS_SQL" "form_setting_placements 3 3; site_chrome_versions 2 2"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u
    release_schema

    RESUME=7
    rel_cookies
    # ---- the build in place: a file missing from it, or an older one, is a fault of the build. Step 6 cures it
    RESUME=6
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    # a worker reads the build's list of files once in its life, so one that had read an older list may name an older file.
    # Step 7 cures it
    RESUME=7
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng mã JS của bản build đang có trên máy chủ ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    # a guest is led to the sign-in page. A 200 or an error here is a fault
    for u in /admin/settings/places /admin/settings/general /admin/settings/header-footer /admin/menus /admin/blocks /admin/websites/mine /admin/account; do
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
    # ---- the configuration in service holds the choices of «Khung trang» of this release: words of the code itself
    for u in head foot; do
        s=$(rel_config "storefront.page_frame.$u.1") || die "không đọc được storefront.page_frame.$u.1"
        expect "lựa chọn của «Khung trang» trong cấu hình đang dùng (storefront.page_frame.$u.1)" "$s" "none"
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

    # ---- what a rollback would show differently: numbers, never a stop
    s=$(q "$REL_BRANCHES_SQL") || s='không đọc được'
    note "số website chỉ mới lưu «Địa điểm & chi nhánh» mà chưa từng lưu chân trang (nếu lùi, chân trang khách thấy ở các website này sẽ khác đi): $s"
    s=$(q "$REL_FRAMES_SQL") || s='không đọc được'
    note "số trang đang dùng «Khung trang» khác «Theo website» (nếu lùi, các trang này trở lại đầu trang, chân trang của website): $s"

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
    echo "       Chỉ xem, không bấm «Lưu» hay «Xuất bản» ở chỗ nào đang hiện cho khách, không gửi biểu mẫu nào."
    echo "       1. mở trang chủ, trang Liên hệ, một bài viết và một sản phẩm của website trên điện thoại và trên máy tính: đầu trang, chân trang, băng ảnh, biểu mẫu và bản đồ như trước khi lên"
    echo "       2. bằng tài khoản quản lý cài đặt của website: Cài đặt › «Thông tin chung» › «Địa điểm khác» mở ra «Địa điểm & chi nhánh», có đúng các địa điểm đang hiện ở chân trang (chưa có thì thấy «Chưa có địa điểm nào khác»). Mở một địa điểm: tên, địa chỉ, số điện thoại, bản đồ đúng. Chỉ xem (mới ở bản này)"
    echo "       3. gõ «chi nhánh» vào ô tìm trong Cài đặt: có kết quả dẫn tới màn đó (mới ở bản này)"
    echo "       4. mở một trang ĐÃ ĐĂNG, không phải trang chủ hay trang pháp lý (trang đã đăng không tự lưu; bản nháp thì có), bấm «Mở trình dựng toàn màn hình»: phần «Khung trang» đang ở «Theo website», có thêm «Trang trống», «Một trang cuộn», «Có cột bên», không có «Ảnh tràn lên đầu trang» và «Trang quảng cáo». Bấm thử từng lựa chọn: khung xem trước đổi theo. Chọn lại «Theo website» rồi rời trang, không lưu; lần sau mở lại mà được hỏi khôi phục thì chọn bỏ (mới ở bản này)"
    echo "       5. mở trong trình dựng một trang đã đăng có «Băng chuyển ảnh» (thường là trang chủ), bấm vào khối đó: có «Danh mục bên cạnh» và «Ảnh quảng cáo bên cạnh», đang tắt; băng ảnh xem trước như cũ. Không lưu (mới ở bản này)"
    echo "       6. cũng trong trình dựng, bấm «Chèn khối vào đây»: trong nhóm «Khối dựng sẵn» có «Danh mục sản phẩm + băng ảnh» và «Danh mục + băng ảnh + 2 ảnh quảng cáo», rồi đóng hộp, không chọn khối nào (mới ở bản này)"
    echo "       7. màn «Trình đơn» mở được, các mục như trước"
    echo "       8. bằng tài khoản quản trị nền tảng: «Đầu trang & chân trang» mở được, mọi ô như trước, phần địa điểm là một dòng dẫn tới «Địa điểm & chi nhánh». Chỉ xem"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc; dòng «$REL_PRICE_MSG» và «$REL_NO_PRICE_MSG» chỉ nói về số chi phí ghi lại, AI vẫn chạy; dòng «$REL_LOCK_MSG» là một lần khóa màn hình chưa được nhận, trang tự gửi lại; dòng «$REL_LEGAL_MSG» và «$REL_LIBRARY_MSG» là một mục chưa mở được, đêm sau thử lại; dòng «$REL_LOADING_MSG» là máy chủ đệm khởi động lại lâu hơn mức chờ; dòng «$REL_CEILING_MSG» là một thư báo về trần chi AI chưa gửi được, trần vẫn có tác dụng; dòng «$REL_SWEEP_MSG» là tệp xuất quá hạn của một website chưa xóa được, giờ sau thử lại; dòng «$REL_STORE_MSG» là một tệp xuất chưa cất được vào kho, người bấm đã được báo; dòng «$REL_PLACES_MSG» là không đếm được chỗ chờ, màn hình sẽ báo bận: nhắn AI ngay; dòng «$REL_RUN_MSG» là việc đổi đường dẫn của một website chờ lâu vì có người đang sửa, nó vẫn thử tiếp; dòng «$REL_MAIL_MSG» là máy chủ thư trả lời quá chậm, thư trong hàng chờ được gửi lại):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: chọn ảnh từ Google Drive, khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put e74b9db2 back
    local s forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Ba điều kiện đã nới và hai bảng mới (nếu bước 4 đã xong) ở lại trong cơ sở dữ liệu; mã cũ không dùng tới, và chưa có dòng nào của đầu trang hay chân trang ở đó. Không mất dữ liệu nào."
    s=$(q "$REL_BRANCHES_SQL") || s='không đọc được'
    note "!! Số website chỉ mới lưu «Địa điểm & chi nhánh» mà chưa từng lưu chân trang: $s. Khác 0: chân trang khách thấy ở các website đó lúc này còn rất ít nội dung. Nhắn AI ngay để biết là website nào. Lên lại bản này thì chân trang trở về như cũ; nếu không thì đặt lại ở «Đầu trang & chân trang» cùng chủ website và chọn cả trình đơn cho khu chân trang, vì mã cũ không tự thêm các cột liên kết. Nếu có lưu chân trang như vậy thì trước khi lên lại phải nhắn AI gỡ dấu «chỉ mới lưu địa điểm»."
    s=$(q "$REL_FRAMES_SQL") || s='không đọc được'
    note "Số trang đã chọn «Khung trang» khác «Theo website»: $s. Các trang đó đang hiện đầu trang, chân trang của website, không có thanh mục lục và cột bên. Lựa chọn vẫn được giữ cho lần lên lại."
    note "Băng ảnh có danh mục hay ảnh quảng cáo bên cạnh lúc này chỉ hiện băng ảnh; phần đã chọn vẫn được giữ. Trước khi lên lại, đừng xóa trình đơn đang dùng cho phần đó: màn hình không còn hỏi lại."
    note "Danh sách địa điểm lại chỉ quản trị nền tảng sửa được, ở «Đầu trang & chân trang»."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, vài trang của website (nhất là trang có băng ảnh hay biểu mẫu), việc gửi biểu mẫu, các màn Cài đặt, màn trình đơn và trang soạn bài có thể đã báo lỗi: làm lại là được."
    note "Ai đang mở sẵn trang quản trị thì lưu rồi tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Muốn lùi xa hơn e74b9db2 thì đọc đầu tệp khai báo của bản đó trước (69ad8f2c-e74b9db2.sh)."
    note "Lên lại: chạy dòng tmux với $forward."
}
