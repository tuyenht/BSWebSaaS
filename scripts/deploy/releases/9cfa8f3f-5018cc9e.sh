# Release file: prod 9cfa8f3f → 5018cc9e (main). One migration (five new columns on two tables), no one-off command; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/9cfa8f3f-5018cc9e.sh
# The release before it (e74b9db2-9cfa8f3f.sh) goes out first: step 0 stops while production is not on 9cfa8f3f.
# Range (`git log 9cfa8f3f..5018cc9e`), fifteen merged pull requests: #2747, #2740, #2746, #2751, #2748, #2752, #2753, #2750, #2755, #2758, #2762,
#   #2761, #2764, #2765, #2759. 113 files of code in the folders the cap of a release counts, and 137 photographs of the ready-made pages
#   (database/page-templates/media: 87 new, 50 taken away), which are pictures and are not counted as code.
#
# The database, step 4, while the old code serves: 2211_01_01_000000 (#2740, #2752).
#   - site_profile_translations gets address_label and phone_label, site_profiles gets app_store_url and google_play_url (all four
#     varchar(255), empty) and more_phones (jsonb, never null, an empty list, with a check that it is a list);
#   - one statement takes both tables for itself, in the order the pages read them, then one ALTER TABLE for each. No row is rewritten;
#     the check reads site_profiles once, one row per website;
#   - EVERY PAGE of every website reads these two tables, so pages wait while the file waits for its lock and while it holds it. It gives up
#     after five seconds of waiting for a table, ten for the two at most, and the engine tries it up to three times, 20 seconds apart. Once it has both it is a moment;
#   - the pages of a website name the columns they read, and what is saved names its own: none of the five is among them. Some screens of
#     the admin, «Thông tin chung» and «Địa điểm & chi nhánh» among them, read whole rows: one can answer with an error in the seconds
#     between the file and the start of PgBouncer after it.
#   PgBouncer starts again after each try, about three seconds, while Horizon stands still, and once more in step 7: the engine does so
#   after every file that changes a table. The file waits for the seconds 8 to 40 of a minute.
#   address_label is filled in on «Thông tin chung». THE OTHER FOUR STAY EMPTY after this release: the code that checks and saves several
#   phone numbers with a name, the name of the main number and the app links is there (#2752), but no screen of this range calls it. The same
#   holds for a header made of rows (#2753): it is printed when one is saved, and nothing here saves one.
# No PHP or npm package changes, no image, no file of the server or of Cloudflare, no permission or role, no name of the settings file (.env),
#   no address, no command of the schedule, no queued job or mail of a new or a changed form.
# One configuration file changes: config/storefront.php, the headers and footers that «Khung trang» offers, now all of them (#2759).
# The build gets one file of its own, sf-catlist.css (#2762). storefront.js is loaded by every page of a website now (#2748); before, by
#   those with a header that was set up, a submenu or the contact buttons. Each page allows one more script written in it, by its hash (#2759).
# Declared: migration, and data: database/page-templates (templates.json, block-presets.json, media.json, sample-registry.json, the
#   photographs and a README), read from the files. A picture is copied into the library of a website when somebody applies a ready-made page, so the
#   50 photographs taken away are missing from no page.
#
# THE RELEASE ITSELF CHANGES WHAT A VISITOR SEES, on websites nobody edits, from the reload on:
#   - the footer that was set up says «Trụ sở chính: …» where it said «Trụ sở: …», in each language its own words (#2740);
#   - the map with a chooser beside a form set to the website's places (#2755) HAS THE HEAD OFFICE FIRST, so the map opens there and no
#     longer at the first place of the list. Its address is the one of «Thông tin chung»; one with a province or a ward alone is left
#     out. A website that had typed its head office among its places as well shows it twice. A form that had no place to
#     show and no map address gets the head office's map; one with a map address of its own and no place keeps it. The chooser says
#     «Chọn một nơi» (before: «Chọn nhà máy»), and from five places on its buttons stand in several rows, in a box that scrolls;
#   - the block «Chi nhánh / nhà máy» and the places in the footer show the places of the list as before, without the head office;
#   - lists whose number of columns is left to «Tự động» (#2748): one that would end with a single card takes another number of columns (three
#     and four stand in for each other; quotes and places take two); «Tính năng / Dịch vụ» with 7 or 10 cards stands four across; partner
#     logos follow how many there are, in even rows, in the middle. The same cards in the same order, none more and none less;
#   - a card without a photo shows a tint of the website's colour with a picture sign, also in lists of products and posts where its photo
#     was left out before; a picture that cannot be loaded gets the same, a partner's logo the partner's name (#2748);
#   - a page in a language the product has no words of its own for (Korean, French, German, Thai) has English words around the
#     content, where it printed the names of the texts (#2758).
#   The three new layouts of a category (#2762), the small header and footer and the header over the photo (#2759) show where somebody
#   chooses them. The address of the search takes a product group (#2747), and no page links to it yet.
# WHAT STEP 8 COMPARES: the cards, the buttons and the addresses of sitemap.xml and llms.txt are to be THE SAME as before. Nothing above
#   touches them: no card is added, left out or moved, no block with such a button changes, and neither list names a place. The statuses
#   of the pages are the same too. None of the three comparisons stops the run.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds in the releases before this one, old and new code
#   work side by side: a worker keeps the classes it has used, reads the other classes from the new files, and draws the
#   screens already compiled. On such a worker these can answer with an error, and nothing is stored then:
#   - A PAGE OF THE WEBSITE, on a worker that had served no page or post until then, or no page with a form;
#   - «Thông tin chung», «Địa điểm & chi nhánh», «Danh mục», the page builder, saving a menu or one of its items, and publishing a page that is
#     put into a menu by itself.
#   Between the clearing of the screens and the reload, seconds, also:
#   - PAGES OF THE WEBSITE with «Tính năng / Dịch vụ» of 5, 6, 7, 9 or more cards (not 8, 12, 16…), the home page included when it has one;
#   - «Thông tin chung» and «Địa điểm & chi nhánh», opened or saved. Opened again after step 7, they work.
#   The classes behind it. Another constructor: BranchMap, RowsNeeds (private). Other arguments, all added at the end and optional:
#   PageChrome::for, BranchMap::places, ::cards and ::count, StorefrontChrome::branches, SearchPage::build, SiteSearch::overview and ::more,
#   ListPage::productCards. New members that other classes or screens call: EntryPage::frameOf, PageFrame::asDrawn, ListDisplay::fit and
#   ::fourAcross, TemplateCatalog::offeredLists and ::detailed, StorefrontChrome::keyed, GeneralSettingsStore::MAX, BranchMap::forForm, the codes of
#   EditsMenuTree. No class has another name and none is taken away.
#   At the reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about
#   five seconds may be cut off. Should the server not take that order, its container starts again and the website is away for a
#   few seconds. Done again after step 7, on a page loaded anew, it works.
#
# What the people of a website get:
#   - «Thông tin chung»: «Tên gọi của địa chỉ này», a name for the address in each language, shown in the footer, on the map and in the list of places
#     in place of «Trụ sở chính» (#2740). A save writes only what was changed on the screen, so two people no longer undo each other;
#   - «Địa điểm & chi nhánh»: 200 places (before: 12), opened one at a time (#2751). The head office stands first, to read only, with a
#     button to «Thông tin chung» (#2740); a place with the same address as the head office is pointed out, with «Xoá nơi này» (#2755);
#   - ready-made pages (#2746): 64 of them (before: 55) and 42 ready-made blocks (before: 30), with real photographs, a small drawing of each, a
#     search and groups. A ready-made page may bring a «Khung trang»: it is said before the page is replaced, and «Hoàn tác» takes it back;
#   - «Khung trang» also offers «Ảnh tràn lên đầu trang» and «Trang quảng cáo», and in its parts a small header or footer and a header that
#     comes once the visitor scrolls (#2759);
#   - «Danh mục»: three more layouts of a list, «Danh sách dọc có ảnh nhỏ», «Lưới 2 cột ảnh lớn» and «Danh sách có bảng giá» (#2762);
#   - a link group of a menu keeps a code of its own, written at the next change of that menu (#2750). Nobody sees it.
# What the platform's staff get: nothing of their own.
#
# Pages of the admin opened before the reload are loaded again, after saving. NOT SO «Địa điểm & chi nhánh»: it is loaded again WITHOUT
#   saving, and what was typed is typed anew. The two versions name the rows of that screen in different ways, so a save from a page of the
#   other version can keep only what was just typed of a place, mostly on a website with one place. The release before this one brings
#   that screen to the websites, so this one is best launched soon after it, while hardly anybody has it open.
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
# Rollback to 9cfa8f3f (code), possible at any time while ordering is off. The five columns stay; the older code does not use them.
#   Going back loses nothing that was stored, but what visitors see goes back (the list «THE RELEASE ITSELF CHANGES», the other way round), and some of what
#   the newer code has stored shows differently:
#   - A WEBSITE WITH MORE THAN 12 PLACES: the block of places and the map show the first 12. «Địa điểm & chi nhánh» refuses every save of
#     such a list until 12 or fewer are left in it, so NOBODY IS TO DELETE PLACES TO GET A SAVE THROUGH: they all stay stored, and are all
#     there again when the release goes up again. Nothing else clears that refusal. The keys of the places are ones the older code takes;
#   - the head office is no longer on the map. A website that deleted it from its places here, as the screen offers, then shows it in the
#     footer only. Its name is not shown, and the older «Thông tin chung» leaves it as it is when it saves;
#   - «Khung trang»: a page with the small header or footer, the header over the photo or the one that comes on scrolling shows the website's own
#     header and footer. The older editor names the choice, says that it is not shown yet, and keeps it when it saves;
#   - a category with one of the three new layouts shows a plain list of titles. The older «Danh mục» keeps the choice when it saves, as
#     long as nobody picks another layout;
#   - the code of a link group: the older code reads the same codes. A menu copied under it copies them too, and the newer code
#     gives a code that is there twice a new one at the next change of that menu. Nobody sees any of it;
#   - the numbers with a name and the app links: no row can hold one, as nothing in this range saves them;
#   - a page made from a ready-made page stays as it is, its photographs too: they are in the website's own library;
#   - an admin page opened under this release is loaded again before it is used, after saving; «Địa điểm & chi nhánh» WITHOUT saving, for the
#     reason above, and the same when the release goes up again.
#   Nothing else that is done under the older code has to be undone before going up again.
#   While the files change back and until the reload, the files this release adds are gone from the disk. An error can then come, on a worker
#   that had not used them, from ANY PAGE of the website, the search, «Thông tin chung», the places, the menus, «Danh mục» and the page
#   builder. After the reload it works.
#   The build is made anew within that time. Should that fail, the run stops there: run "rollback" again at once.
#   The pages kept at the edge are dropped, as at every release. The rollback leaves the server's own software and its limits as they are.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. What the releases before this one add, and what is
#   not shown without them, is in the headers of their files: e74b9db2-9cfa8f3f.sh first (the footer of a website that saved its places alone).
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). One daily job starts at 05:40 and may go on
#   until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and the next night
#   goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Steps 3, 4 and 8 check the five columns and the check of more_phones. Step 8 checks: the addresses with the server's file, the
#   session cookie, the build on both sign-in pages, what a guest gets from the screens this release touches, the configuration in
#   service, the switches, Horizon, the failed jobs, the app log, and the cards, the buttons and the named addresses of the website
#   against the state before. Step 6 looks for this release's own strings in the build. No form and no mail is sent by this file.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=9cfa8f3f815b4e3698dff960447ddd10e829a032
TARGET=5018cc9eb83565c3c89ef38c2dc56f12dd7ae422
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the list of official
# documents (/van-ban, on a website that has one), the sitemap,
# robots.txt, llms.txt, the search (one kept to a product group that is not there too: the whole search) and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /van-ban /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem?q=jig&danh-muc=khong-co' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi' /admin/account /admin/websites/mine /admin/settings/advanced /admin/settings/plan-usage)

# Classes that need a human look: a migration, and a stored shape (database/page-templates)
DECLARED=(migration data)
MIGRATIONS=(
    2211_01_01_000000_add_address_label_and_contact_extras_to_site_profiles
)
declare -gA MIG_OK=(
    [2211_01_01_000000_add_address_label_and_contact_extras_to_site_profiles]="up() is four statements: lock_timeout 5 s, one LOCK TABLE for both tables in the order the pages read them, one ALTER TABLE for each. Four columns that may be empty and one with a constant default, so no row is rewritten; its check reads one row per website. down() is never run"
)
SCHEMA_REMOVED_OK=()
SCHEMA_REMOVED_NONE=
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
BUILD_DYNAMIC=()
# the sign in the place of a picture that cannot be loaded, and the new layouts of a category's list
BUILD_MARKERS=('resources/js/storefront.js sf-nopic-ground' 'resources/css/sf-catlist.css sf-catlist')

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
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về 9cfa8f3f; không mất dữ liệu nào, miễn là màn «Địa điểm & chi nhánh» đang mở sẵn thì tải lại, đừng lưu. Website có hơn 12 địa điểm khi đó chỉ hiện 12 địa điểm đầu: đừng xóa địa điểm nào, lên lại là đủ. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# the five new columns: table, name, type, whether it refuses null, default (- = none)
REL_COLS_SQL="select coalesce(string_agg(c.relname || '.' || a.attname || ' ' || format_type(a.atttypid, a.atttypmod) || ' ' || a.attnotnull::int || ' ' || coalesce(pg_get_expr(d.adbin, d.adrelid), '-'), '; ' order by c.relname, a.attname), '') from pg_attribute a join pg_class c on c.oid = a.attrelid left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum where c.oid in (to_regclass('public.site_profiles'), to_regclass('public.site_profile_translations')) and not a.attisdropped and a.attname in ('address_label', 'phone_label', 'more_phones', 'app_store_url', 'google_play_url')"
REL_COLS_NEW="site_profile_translations.address_label character varying(255) 0 -; site_profile_translations.phone_label character varying(255) 0 -; site_profiles.app_store_url character varying(255) 0 -; site_profiles.google_play_url character varying(255) 0 -; site_profiles.more_phones jsonb 1 '[]'::jsonb"
# the check of more_phones: validated, and whether it asks for a list
REL_CHECK_SQL="select coalesce(string_agg(convalidated::int || ' ' || (pg_get_constraintdef(oid) like '%jsonb_typeof(more_phones) = ''array''%')::int, '; '), '') from pg_constraint where conrelid = to_regclass('public.site_profiles') and contype = 'c' and conname = 'site_profiles_more_phones_check'"
# whether app_user may read and write the five columns
REL_RIGHTS_SQL="select count(*) from pg_attribute a where a.attrelid in (to_regclass('public.site_profiles'), to_regclass('public.site_profile_translations')) and not a.attisdropped and a.attname in ('address_label', 'phone_label', 'more_phones', 'app_store_url', 'google_play_url') and has_column_privilege('app_user', a.attrelid, a.attnum, 'SELECT') and has_column_privilege('app_user', a.attrelid, a.attnum, 'INSERT') and has_column_privilege('app_user', a.attrelid, a.attnum, 'UPDATE')"
# what the older code shows differently after a rollback, as numbers only: the websites with more than 12 places, the pages with a header
# or footer of the new kinds, the categories with one of the new layouts
REL_MANY_SQL="select count(*) from site_settings where group_name = 'storefront' and key = 'footer' and case jsonb_typeof(value->'factories') when 'array' then jsonb_array_length(value->'factories') when 'object' then (select count(*) from jsonb_object_keys(value->'factories')) else 0 end > 12"
REL_FRAMES_SQL="select count(*) from entries where type = 'page' and deleted_at is null and (meta->'frame'->>'head' in ('over', 'mini', 'scroll') or meta->'frame'->>'foot' = 'mini')"
REL_LAYOUTS_SQL="select count(*) from taxonomies where list_template in ('list-photo', 'grid-large', 'list-price')"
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
        note "Bước 4 có một migration: thêm năm cột trống vào hai bảng thông tin doanh nghiệp, không sửa hay xóa dòng nào đang có. Trang nào của website cũng đọc hai bảng này nên trong lúc tệp chờ tới lượt, các trang có thể đứng chờ vài giây. Bảng đang bận thì sau năm tới mười giây tệp tự thôi rồi thử lại, nhiều nhất ba lần. Trong bước này các việc nền (gửi email, việc AI) tạm dừng rồi chạy tiếp. PgBouncer khởi động lại sau mỗi lần thử và thêm một lần ở bước 7, mỗi lần khoảng 3 giây, trong lúc đó một trang có thể báo lỗi, đợi vài giây rồi tải lại là được"
        note "!! Khách thấy khác ngay sau bước 7 dù không ai sửa gì: chân trang đã cài đặt ghi «Trụ sở chính» thay cho «Trụ sở»; bản đồ chọn địa điểm bên biểu mẫu có thêm trụ sở chính ở ĐẦU và mở ra ở đó; danh sách để số cột «Tự động» tự đổi số cột để không còn một thẻ lẻ loi ở hàng cuối, logo đối tác đều hàng và nằm giữa; chỗ thiếu ảnh hiện nền màu nhạt có hình bức ảnh"
        note "!! Website nào đã nhập cả trụ sở chính vào «Địa điểm & chi nhánh» thì bản đồ hiện nơi đó hai lần. Sau bước 7 mở «Địa điểm & chi nhánh»: nơi trùng địa chỉ có dòng nhắc; chủ website quyết xóa hay giữ"
        note "Trang bằng tiếng Hàn, Pháp, Đức, Thái hiện chữ tiếng Anh ở các phần quanh nội dung, trước đây hiện tên mã của chữ"
        note "Mới: «Tên gọi của địa chỉ này» ở «Thông tin chung»; tới 200 địa điểm (trước là 12); mẫu trang và khối dựng sẵn có ảnh thật; «Khung trang» có thêm «Ảnh tràn lên đầu trang» và «Trang quảng cáo»; ba kiểu danh sách mới cho «Danh mục». Trang và danh mục đang có giữ nguyên lựa chọn cũ"
        note "Nhiều số điện thoại có tên, liên kết ứng dụng và đầu trang xếp theo hàng đã có mã nhưng chưa có màn hình nào để nhập: chưa ai thấy gì"
        note "!! Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây ở các bản trước) mã cũ và mã mới chạy cạnh nhau: một trang của website có thể báo lỗi. Vài giây ngay trước lúc nạp lại, trang có khối «Tính năng / Dịch vụ» 5, 6, 7, 9 thẻ hoặc hơn (kể cả trang chủ) cũng vậy. Tải lại sau bước 7 là được. Nên chọn giờ ít khách"
        note "Trong lúc đó «Thông tin chung», «Địa điểm & chi nhánh», «Danh mục», trình dựng trang, việc lưu trình đơn và đăng trang cũng có thể báo lỗi, khi đó chưa lưu gì"
        note "Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, tải lại trang rồi làm lại là được"
        note "!! Từ bước 5 tới khi bước 7 xong, đừng ai lưu gì trong quản trị"
        note "!! Ai đang mở sẵn màn «Địa điểm & chi nhánh»: ĐỪNG lưu, tải lại trang sau bước 7 rồi nhập lại; lưu từ trang mở sẵn có thể làm mất phần còn lại của địa điểm. Vì vậy nên chạy bản này sớm sau bản trước, khi hầu như chưa ai mở màn đó"
        note "Ngay sau lúc nạp lại, việc nền dừng để chờ việc đang chạy xong (thường vài giây, tối đa 100 giây) rồi chạy tiếp: thư gửi lúc đó, kể cả thư có mã đăng nhập, tới chậm chừng ấy"
        note "!! Nếu lùi: website có hơn 12 địa điểm chỉ hiện 12 địa điểm đầu, và màn «Địa điểm & chi nhánh» không cho lưu khi còn hơn 12. ĐỪNG xóa địa điểm nào để lưu cho được: tất cả vẫn được giữ, lên lại là đủ. Trụ sở chính không còn trên bản đồ. Trang đã chọn «Ảnh tràn lên đầu trang», «Trang quảng cáo» hay đầu trang, chân trang gọn trở lại đầu trang, chân trang của website. Danh mục dùng kiểu danh sách mới chỉ còn hiện danh sách tên bài. Các lựa chọn đó vẫn được giữ cho lần lên lại. Bước 8 ghi số website, số trang và số danh mục như vậy"
        note "Từ lúc tệp đổi về tới lúc nạp lại khi lùi, mọi trang của website và quản trị có thể báo lỗi; nạp lại xong thì mở lại là được. Bước dựng giao diện nằm trong khoảng đó: nếu hỏng thì chạy «rollback» lại ngay"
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

release_check() { # step 3, after the dump, right before the migration
    rel_is "năm cột mới đã có sẵn trong cơ sở dữ liệu" "$REL_COLS_SQL" ""
}
release_schema() { # step 4, right after the migration (old code serving), and again in the smoke
    rel_is "năm cột mới (kiểu, bắt buộc, giá trị mặc định)" "$REL_COLS_SQL" "$REL_COLS_NEW"
    rel_is "điều kiện của cột more_phones (đã kiểm, phải là một danh sách)" "$REL_CHECK_SQL" "1 1"
    rel_is "số cột mới mà app_user đọc, thêm và sửa được" "$REL_RIGHTS_SQL" 5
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
    # every page of a website loads storefront.js from this release on. Asked inside the server, so no kept page answers
    js=$(jq -er '."resources/js/storefront.js".file' "$PROD/public/build/manifest.json") || { RESUME=6; die "bản build không có resources/js/storefront.js"; }
    s=$(rel_inside "$HOST" / body) || die "không gọi được trang chủ trong máy chủ"
    expect "trang chủ dùng mã JS của bản build đang có trên máy chủ ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # a guest is led to the sign-in page. A 200 or an error here is a fault
    for u in /admin/settings/places /admin/settings/general /admin/taxonomies /admin/menus /admin/blocks /admin/websites/mine /admin/account; do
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
    for u in 'head.1 over' 'head.2 mini' 'head.3 scroll' 'foot.1 mini'; do
        s=$(rel_config "storefront.page_frame.${u% *}") || die "không đọc được storefront.page_frame.${u% *}"
        expect "lựa chọn của «Khung trang» trong cấu hình đang dùng (storefront.page_frame.${u% *})" "$s" "${u#* }"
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
    s=$(q "$REL_MANY_SQL") || s='không đọc được'
    note "số website có hơn 12 địa điểm (nếu lùi, các website này chỉ hiện 12 địa điểm đầu): $s"
    s=$(q "$REL_FRAMES_SQL") || s='không đọc được'
    note "số trang có đầu trang hay chân trang kiểu mới (nếu lùi, các trang này trở lại đầu trang, chân trang của website): $s"
    s=$(q "$REL_LAYOUTS_SQL") || s='không đọc được'
    note "số danh mục dùng ba kiểu danh sách mới (nếu lùi, các danh mục này chỉ hiện danh sách tên bài): $s"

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

    # ---- the lists and the buttons. This release changes how wide the cards stand and what a missing photo looks like, never which
    # cards, buttons or named addresses there are nor their order: the same answer as before is expected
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
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Riêng màn «Địa điểm & chi nhánh»: ĐỪNG lưu, tải lại trang rồi nhập lại; lưu từ trang mở sẵn có thể làm mất phần còn lại của địa điểm."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       Chỉ xem, không bấm «Lưu» hay «Xuất bản» ở chỗ nào đang hiện cho khách, không gửi biểu mẫu nào."
    echo "       1. mở trang chủ, một bài viết, một sản phẩm và trang danh sách sản phẩm trên điện thoại và trên máy tính: nội dung đủ như trước. Đúng ở bản này: chân trang ghi «Trụ sở chính» thay cho «Trụ sở», danh sách có thể đổi số cột, logo đối tác nằm giữa và đều hàng, thẻ thiếu ảnh hiện nền màu nhạt có hình bức ảnh"
    echo "       2. mở trang Liên hệ: bản đồ chọn địa điểm (nếu có) mở ra ở trụ sở chính, bấm sang các nơi khác thì bản đồ, địa chỉ, số điện thoại đổi theo. Trụ sở chính hiện hai lần là do đã được nhập thêm ở «Địa điểm & chi nhánh»: ghi lại để hỏi chủ website (mới ở bản này)"
    echo "       3. bằng tài khoản quản lý cài đặt của website: Cài đặt › «Thông tin chung», có ô «Tên gọi của địa chỉ này», đang trống; các ô khác như trước (mới ở bản này)"
    echo "       4. cũng ở đó, bấm «Địa điểm khác»: dòng đầu là trụ sở chính, chỉ xem, rồi tới đúng các địa điểm đang có. Mở một địa điểm: tên, địa chỉ, số điện thoại, bản đồ đúng. Nơi trùng địa chỉ trụ sở có dòng nhắc; đừng bấm «Xoá nơi này» (mới ở bản này)"
    echo "       5. màn «Danh mục»: mở một danh mục, phần chọn kiểu danh sách có thêm «Danh sách dọc có ảnh nhỏ», «Lưới 2 cột ảnh lớn» ở danh mục bài viết, «Danh sách có bảng giá» ở danh mục sản phẩm; kiểu đang chọn như cũ (mới ở bản này)"
    echo "       6. mở một trang ĐÃ ĐĂNG, không phải trang chủ hay trang pháp lý (trang đã đăng không tự lưu; bản nháp thì có), bấm «Mở trình dựng toàn màn hình»: «Khung trang» như đang chọn, có thêm «Ảnh tràn lên đầu trang» và «Trang quảng cáo». Bấm thử hai lựa chọn đó: khung xem trước đổi theo. Chọn lại như cũ rồi rời trang, không lưu; lần sau mở lại mà được hỏi khôi phục thì chọn bỏ (mới ở bản này)"
    echo "       7. cũng trong trình dựng, bấm «Khối dựng sẵn»: có hình xem trước, ô tìm khối và các nhóm. Gõ «bảng giá»: có kết quả. Đóng hộp, không chọn khối nào (mới ở bản này)"
    echo "       8. màn «Trình đơn» mở được, các mục như trước"
    echo "       9. bằng tài khoản quản trị nền tảng: «Đầu trang & chân trang» mở được, mọi ô như trước. Chỉ xem"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc; dòng «$REL_PRICE_MSG» và «$REL_NO_PRICE_MSG» chỉ nói về số chi phí ghi lại, AI vẫn chạy; dòng «$REL_LOCK_MSG» là một lần khóa màn hình chưa được nhận, trang tự gửi lại; dòng «$REL_LEGAL_MSG» và «$REL_LIBRARY_MSG» là một mục chưa mở được, đêm sau thử lại; dòng «$REL_LOADING_MSG» là máy chủ đệm khởi động lại lâu hơn mức chờ; dòng «$REL_CEILING_MSG» là một thư báo về trần chi AI chưa gửi được, trần vẫn có tác dụng; dòng «$REL_SWEEP_MSG» là tệp xuất quá hạn của một website chưa xóa được, giờ sau thử lại; dòng «$REL_STORE_MSG» là một tệp xuất chưa cất được vào kho, người bấm đã được báo; dòng «$REL_PLACES_MSG» là không đếm được chỗ chờ, màn hình sẽ báo bận: nhắn AI ngay; dòng «$REL_RUN_MSG» là việc đổi đường dẫn của một website chờ lâu vì có người đang sửa, nó vẫn thử tiếp; dòng «$REL_MAIL_MSG» là máy chủ thư trả lời quá chậm, thư trong hàng chờ được gửi lại):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: chọn ảnh từ Google Drive, khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 9cfa8f3f back
    local s forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Năm cột mới (nếu bước 4 đã xong) ở lại trong cơ sở dữ liệu; mã cũ không dùng tới. Việc lùi không làm mất dữ liệu nào."
    s=$(q "$REL_MANY_SQL") || s='không đọc được'
    note "!! Số website có hơn 12 địa điểm: $s. Các website đó đang hiện 12 địa điểm đầu, và màn «Địa điểm & chi nhánh» không cho lưu khi danh sách còn hơn 12. ĐỪNG xóa địa điểm nào để lưu cho được: tất cả vẫn được giữ, lên lại là đủ."
    note "Trụ sở chính không còn trên bản đồ chọn địa điểm, chân trang lại ghi «Trụ sở». Website nào đã xóa nơi trùng với trụ sở chính ở bản mới thì trụ sở chỉ còn ở chân trang. «Tên gọi của địa chỉ này» vẫn được giữ, chưa hiện."
    s=$(q "$REL_FRAMES_SQL") || s='không đọc được'
    note "Số trang có đầu trang hay chân trang kiểu mới: $s. Các trang đó đang hiện đầu trang, chân trang của website. Lựa chọn vẫn được giữ cho lần lên lại."
    s=$(q "$REL_LAYOUTS_SQL") || s='không đọc được'
    note "Số danh mục dùng ba kiểu danh sách mới: $s. Các danh mục đó đang hiện danh sách tên bài. Lựa chọn vẫn được giữ, miễn là không ai chọn kiểu khác ở màn «Danh mục»."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, trang của website và các màn quản trị có thể đã báo lỗi: mở lại là được."
    note "Ai đang mở sẵn trang quản trị thì lưu rồi tải lại trang đó. Riêng màn «Địa điểm & chi nhánh»: ĐỪNG lưu, tải lại trang rồi nhập lại; lưu từ trang mở sẵn có thể làm mất phần còn lại của địa điểm. Khi lên lại bản này cũng vậy."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Muốn lùi xa hơn 9cfa8f3f thì đọc đầu tệp khai báo của bản đó trước (e74b9db2-9cfa8f3f.sh)."
    note "Lên lại: chạy dòng tmux với $forward."
}
