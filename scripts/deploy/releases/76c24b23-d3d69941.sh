# Release file: prod 76c24b23 → d3d69941 (main). No migration, no one-off command; the engine (scripts/deploy/deploy.sh) does
# every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/76c24b23-d3d69941.sh
# Range (`git log 76c24b23..d3d69941`): #2640, #2643, #2645, #2648, #2649, #2650, #2652, #2655, #2656, #2657, #2659, #2660, #2663,
#   #2664, #2667, #2670, #2673, #2674, #2675, #2676, #2677, #2681, #2690, #2692; and two release files: #2637 (the one before this) and #2679 (to bb607183,
#   never launched: this file takes its place, so that #2648 goes up together with #2677). 76c24b23 is c05281d8 with the server's own limits, put up apart from the engine
#   (scripts/deploy/server-limits-prod-261230.sh).
#
# The database does not change and PgBouncer is not started again. No PHP or npm package changes, no image, no file of the server or
#   of Cloudflare, no name of the settings file (.env) is added or read anew (config/media.php and config/oauth.php get
#   fixed values only). One queued mail is new, on the queue of the fault notices, which is there already (#2681): it tells the platform's
#   operator that an AI provider comes near its daily ceiling or has reached it, where such a ceiling is entered and those notices are on. Four stored settings are new, each a row made only when somebody saves the choice: platform_settings
#   security/sign_in_rules (#2673), read at a sign-in and where a password is set, and picture_sources/google (#2656), the keys of the
#   Google app; a website's idle_lock (#2649) and storefront/terms_page (#2676), read with its other settings. The footer now also reads the older tracking/consent_policy_page where there is no cookie notice. Seven addresses are added: /admin/settings/header-footer, and six for choosing pictures in Google Drive, all under
#   /admin/media/sources: return (a page), and drive, status, files, import and forget (posts of a signed-in member).
# Declared: schedule. Two daily commands are added, both for websites whose plan includes the section and that do not have it yet:
#   - cms:open-legal-documents, 02:07 VN: the section «Văn bản» with its ready kinds. The command is older, its daily run is new;
#   - cms:open-document-library, 02:22 VN: the section «Thư viện tài liệu».
#   What a run makes is a category with its public list, in every language of that website, and the entry in the menu of
#   the admin. A section already there is left as it is. From this release on the section is also made at once when the feature is turned
#   on for one website (#2645, #2655). Step 8 runs both with --dry-run and prints their counts: that way they read
#   only, each website in a transaction of its own (needed() instead of handle() in OpenFeatureSections). This file never runs them for
#   real: the first night after the release does.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds in the releases before this one, old and new code
#   work side by side: a worker keeps the classes it has used, reads the other classes from the new files, and draws the
#   screens already compiled. On such a worker these can answer with an error, and nothing is stored then:
#   - a page visitors read that holds the map of the branches, where the worker had drawn no such map since it started; rarely
#     another page, the search or the counting of a view, on a worker that had only just started or had served little but sign-ins;
#   - publishing a post, saving one with another main category, and moving a category;
#   - in the admin «Bảo mật & Nâng cao» (#2659), where the worker had not drawn it since it started, and the tab «Bảo mật» of
#     «Tài khoản của tôi» (#2673), where the worker had not opened that page since it started;
#   - the page that sets a new password from the email of a reset (#2690), where the worker had not shown it since it started. Its link
#     stays good: it is opened again after step 7;
#   - rarely, «Điều phối AI» on the console (#2681);
#   - rarely, a help of the AI (#2675), in a page or in the background, on a worker that had loaded only a part of its code: it stops before
#     the provider is called, so nothing is charged. One case comes after the call: the platform's own translation of the plans'
#     texts. Its cost is then not in the ledger, its texts are not used, and the app log has the error.
#   Between the clearing of the screens and the reload, seconds, also: the public pages, with either style of footer, of a website
#   without the cookie notice (#2676), and those with the new style of footer in any case, unless Cloudflare still
#   keeps them; the first page of the public sign-up (#2673); and in the admin «Bảo mật & Nâng cao» and the tab «Bảo mật» of «Tài khoản
#   của tôi» on the other workers too, «Tích hợp & Theo dõi», and the platform's «Bảo mật đăng nhập» and «Điều phối AI». A feature turned on for a website in that time
#   gets its section from the next daily run.
#   Signing in works all the while: an old worker counts five wrong tries, a new class reads the setting, five as long as nobody chose
#   otherwise. So does setting a password from an invitation, and from the email of a reset where its page opens: at least 10 characters, as before. A hint about
#   its length may show «:min» in place of the number. An AI call an old worker records has no channel and no key, as before.
#   Nothing is saved on a settings screen in that time. A worker that had used another of these screens, and not the one that is saved, does not
#   take the stored values yet (#2692, below): a page of «Tích hợp & Theo dõi» opened before the release then takes the stored code of the
#   Cloudflare counter away, and more rarely one of «Bảo mật & Nâng cao» the website's choice of its privacy page. Step 8 compares the
#   counter on the home page; a person looks at the counter's code of each website that uses it, and at the privacy page.
#   At the reload itself pages wait for about two seconds, in some cases eight or more, and work that still needs more than about
#   five seconds may be cut off (measured on a private copy of the server, before its own software was renewed on 28/12). Should
#   the server not take that order, its container starts again and the website is away for a few seconds. Done again when step 7
#   has ended, it works.
#
# What visitors get:
#   - the bar on top of the pages (#2640): the FIRST address, the first phone number and the first email of that bar, where nobody
#     chose otherwise, are now those of «Thông tin chung», so words typed there long ago may change. A second one of a kind keeps
#     its own words, and so do words in front of a colon. Step 8 shows what changed;
#   - the map of the branches: «Gọi điện» dials the branch's own number where it has one (#2648);
#   - the new style of footer: the last year follows the website's own clock; where the contacts are switched off the address goes too, not
#     only the phone and the email (#2648);
#   - the counter of Cloudflare Web Analytics is on the pages only while the website's plan includes the tracking tools (#2648);
#   - a page asked for while the cache server is still reading its data back after a restart waits for it, up to about two seconds, instead
#     of an error (#2652). It holds for the background work too, whose workers step 7 starts again;
#   - the box under a search field suggests a category only when it has something to read, as the sitemap does (#2660);
#   - on a website under maintenance (#2659, #2664): whoever comes from a network address its owner listed sees the website, and no
#     shared cache keeps those answers; nobody is listed until the owner does it. /llms.txt closes with the pages (503);
#   - the year at the foot of the pages turns with the website's own clock, not seven hours late; on the platform's own pages
#     and in its emails with Vietnam's (#2670);
#   - at the foot of the pages (#2676): the link «Chính sách bảo mật» where the website has chosen its privacy page, now also without the
#     cookie notice, so it can appear at once with this release; and «Điều khoản sử dụng» once a page is chosen for it. A website that
#     chose none keeps its footer.
#
# What the people of a website get:
#   - «Tự khóa màn hình quản trị khi không dùng» on «Bảo mật & Nâng cao» (#2649): off until the owner of the website chooses 15,
#     30 or 60 minutes, and then for every member of it. NOBODY IS LOCKED BY THIS RELEASE. An account with neither a password nor
#     the authenticator app is not locked, nor is a support visit;
#   - the page builder can be used on a phone with the text enlarged (#2650);
#   - two people working on the same category or its posts at once: one waits, or is told to try again, where the rule about the
#     file of a document could be missed before (#2643);
#   - an owner of a new website for whom nobody chose a password has none, and «Đổi mật khẩu» says how to get one (#2657).
#     Accounts already there do not change;
#   - under the switch of the maintenance on «Bảo mật & Nâng cao», while it is on: a box for the addresses that still see the
#     website (#2659), empty at first;
#   - on that screen too: «Trang pháp lý», the choice of the website's privacy page and of its terms (#2676). The privacy page is the one
#     the cookie notice's screen chooses; putting that screen back to its first state now leaves the choice;
#   - its two lists of addresses (#2667): two tabs no longer undo each other's changes, an address of Cloudflare's own is not
#     taken newly, and on a domain behind the website's own Cloudflare the screen says that it cannot tell the visitor's address, and
#     the limit of the admin is not switched on there. A limit that is on stays as it is saved;
#   - no page, post, category or product can take an address in /fonts or /build any more: the web server has browsers keep what
#     answers there for weeks. One that stands there keeps its address (#2664);
#   - the page of an invitation says how long the new password must be before anything is typed, and what is wrong right under the field;
#     the cursor goes to the first field that is wrong (#2690). The platform's own staff get the same page;
#   - a settings page that was open while a release went up takes what is stored for the fields it does not know, so a save from it changes
#     only what was changed on it (#2692).
# What the platform's staff get:
#   - a new screen «Đầu trang & chân trang» in the admin of a website (#2648), for the platform's super admins alone (#2677): inside a
#     support session, as a member who may change settings. A website's own accounts, its owner included, have no entry of it in the
#     menu, and its address tells them that it is not open to websites yet. Where the website still has the older style of header or footer, the first
#     save there changes how it looks; the screen asks before, and has no button for the way back;
#   - on «Bảo mật đăng nhập» (#2673), for super admins: the least length of a new password (10 to 64, 10 until changed) and the wrong
#     tries before a wait (3 to 10, 5 until changed), for every website and the console. A password in use is never asked to change;
#   - the AI cost ledger names the channel and the stored key of a call where they are certain, and prices it by that channel (#2675).
#     Rows already there do not change;
#   - on «Điều phối AI», tab «Nhà cung cấp»: what each provider cost today beside its daily ceiling (#2681). The column is older and empty for
#     every provider (looked at on 01/01); the field to enter it is new, and from this release on it counts: near the ceiling the operator gets a mail, and at the ceiling the AI of that provider stops until 7:00 VN
#     (00:00 UTC). A provider without a ceiling is never stopped. A CEILING AT OR BELOW TODAY'S COST STOPS THE PROVIDER AT ONCE, and the
#     screen says only «Đã lưu»: nobody enters a small one to try it.
#
# Pages of the admin opened before the reload:
#   Saved after it, the settings screens take what is stored for the fields such a page does not know (#2692): the Cloudflare counter on
#   «Tích hợp & Theo dõi»; the minutes of the lock, the two legal pages and the addresses of the maintenance on «Bảo mật & Nâng cao»; the
#   two numbers on «Bảo mật đăng nhập». Nothing of these has to be loaded again first. On «Bảo mật & Nâng cao» the list of addresses for the
#   admin is written whole where it was changed, as before. The box of a provider on «Điều phối AI» opened before the reload saves
#   nothing: it asks to be opened again.
#   A page of the admin opened before the reload does not lock by itself either.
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
# Off as well, by itself and without a stop:
#   - choosing pictures in Google Drive (#2656, #2663): in the box for choosing a picture its tile stays grey and cannot be pressed,
#     as before, and the six addresses give a member nothing, until staff enter the keys of a Google app of its own with
#     `media:google-picture-keys` (docs/design_handoff_media_picker/OAUTH-SETUP.md). Those keys are kept encrypted in
#     platform_settings, never in the settings file. It is a step of its own, first with a test app; this file does not do it. Step 8
#     says how it stands and does not stop for it.
#
# Rollback to 76c24b23 (code), possible at any time while ordering is off; the rollback itself removes nothing, and the server's own
#   limits stay. What the older code does with what was stored meanwhile:
#   - the sections made by the daily commands or with the feature stay, are shown and can be worked in. No more are made by themselves;
#   - the choice of the minutes is kept and does nothing; it counts again once this release is back. «Khóa màn hình» itself stays. A page of
#     the admin opened under this release goes on locking itself until it is loaded again, and is opened as before;
#   - a header or footer saved on the new screen keeps the new style. On top, an item set to «Thông tin chung» without words of its own
#     is not shown, and the others show the words stored with them. A footer that this screen made shows no columns of links
#     until a menu is put at «Chân trang». «Gọi điện» dials the company's number;
#   - the address is in the footer again where the contacts are switched off, and the Cloudflare counter is on the pages whatever the plan. A
#     code of it that was taken away meanwhile does not come back;
#   - the addresses that see a website under maintenance are kept and count for nothing: those people see the closed page like
#     anyone. The first change of the maintenance saved there drops the list. /llms.txt answers under maintenance again;
#   - keys entered for Google Drive stay, encrypted, and nothing reads them: its tile is grey again, and a choice under way ends with an
#     error. Pictures that came from there are files of the library like any other;
#   - the length of a new password is 10 again and the wrong tries before a wait are 5, whatever was chosen; the choice is kept and
#     counts once this release is back. A password set meanwhile works;
#   - the chosen privacy page stays and is linked beside the cookie notice and in the forms, not in other footers; putting the cookie
#     notice's screen back to its first state removes it again. The chosen terms page is kept and linked nowhere;
#   - the two lists of addresses keep their form and are read as before; two tabs can undo each other again;
#   - lines of the AI cost ledger that name a channel and a key stay and are shown under their provider: the older tables and screens
#     have both. New lines name neither, and a cost is priced as before;
#   - a daily ceiling entered for an AI provider is kept and stops nothing: a provider it had stopped is used again within about a
#     minute. A mail about a ceiling that still waits in the queue is not sent and ends among the failed jobs;
#   - A PAGE OF «Bảo mật & Nâng cao» OPENED UNDER THIS RELEASE is loaded again before anything is saved on it: any save from it writes the
#     maintenance as that page shows it, its switch included, and drops the list of its addresses. The other settings screens write only
#     what was changed, and a field the older code lacks gives an error when it is changed;
#   - «Nhật ký hoạt động» names the new kinds of line «Thao tác khác»; an owner without a password signs in as before, and «Đổi mật khẩu» no longer
#     says how to get one. Of the queued work of this release only that mail can be left behind.
#   While the files change back and until the reload, the files this release adds are gone from the disk. An error can then come from
#   «Đầu trang & chân trang»; from the page of a reset and those of an invitation; from «Bảo mật & Nâng cao» and «Điều phối AI», on a worker
#   that had not shown them since it started; from setting a new password on the account page and the public sign-up, on a worker
#   where nobody had signed in or done such a thing since it started; from every screen of a website's admin, on a worker that had served none since it started; from the
#   box for choosing a picture, the admin of a website that limits it to some addresses and the closed page of one under maintenance,
#   each on a worker that had served no such thing; from the public pages, on a worker that had served no public page; and from a help
#   of the AI, on a worker that had recorded none: its text is lost and nothing is charged, but the cost of a call already
#   made is then not in the ledger. After the
#   reload it works.
#   The build is made anew within that time. Should that fail, the run stops there: run "rollback" again at once.
#   The pages kept at the edge are dropped, as at every release. The rollback leaves the server's own software (the images of the wave
#   of 28/12) and its limits as they are: going back in those is `scripts/deploy/runtime-wave-prod-261228.sh rollback` and
#   `scripts/deploy/server-limits-prod-261230.sh rollback`, apart from this one.
#   Further back than c05281d8 there is no «Khóa màn hình» (ff78d16c-c05281d8.sh). Further back than ff78d16c, a website that asks its
#   members for the authenticator app no longer does: they work without it, and may turn their own app off meanwhile; its row stays
#   and counts again once ff78d16c or later is back (7f1d94e9-ff78d16c.sh).
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What the
#   releases before this one add, and what is not shown without them, is in the headers of their files.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). One daily job starts at 05:40 and may go on
#   until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and the next night
#   goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: the addresses with the server's file, a list past its end, a redirect with a question, the
#   sitemap and /llms.txt against what they named before, the session cookie, the build and the stylesheet on both sign-in pages, what a guest gets from
#   «Tài khoản của tôi», «Đầu trang & chân trang», the switcher's list and the page of a further website, that the workers know the two
#   addresses of the lock and the six of Google Drive, whether Google Drive is off, the wait for the cache server in the
#   configuration, the AI providers against the state before, the switches, Horizon, the failed jobs, the app log, the cards of six lists by their links and order, the buttons of the blocks at 20
#   addresses (18 pages, /llms.txt and an unknown one) by their words and address, the items of the bar on top and the Cloudflare
#   counter of the home page against the state before, and the two daily commands with --dry-run. Step 6 looks for this release's own
#   strings in the build.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=76c24b236287deb4a25841a6659e0625f6a81d8b
TARGET=d3d69941ef0ee5b5cfd504265d5c4221bcf845c3
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the list of official
# documents (/van-ban, on a website that has one), the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /van-ban /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi' /admin/account /admin/websites/mine /admin/settings/advanced /admin/settings/plan-usage)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
# schedule: two daily commands in routes/console.php; step 8 compares the real list with the names below
DECLARED=(schedule)
MIGRATIONS=()
SCHEDULE_ADDED=(cms:open-document-library cms:open-legal-documents)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS_PRE=()
ONEOFFS=()
# loaded only when somebody opens the pane of Google Drive (#2663)
BUILD_DYNAMIC=(resources/js/media-picker-gdrive.js)
# the name the time of the last use is kept under in the browser (the lock after a time without use), and the width from which the
# page builder's bar changes on a phone with the text enlarged
BUILD_MARKERS=('resources/js/app.js bs-admin-use' 'resources/css/admin-builder.css 240.02px')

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
REL_LEGAL_MSG='Opening the legal documents section failed for a site'     # only when the feature is turned on for one website; the next daily run tries it again
REL_LIBRARY_MSG='Opening the document library failed for a site'     # as above
REL_LOADING_MSG='is loading the dataset in memory'     # the cache server took longer to read its data back than a request waits
REL_CEILING_MSG='AI ceiling notice could not be sent'     # the mail about a provider's daily ceiling failed three times; the ceiling itself counts
# counted in the whole app log in step 0 and again in step 8
REL_LINES=("$REL_GUARD_MSG" "$REL_LOST_MSG" "$REL_FAULT_MSG" "$REL_BAND_MSG" "$REL_DNS_MSG" "$REL_READS_MSG" "$REL_CACHE_MSG" "$REL_PRICE_MSG" "$REL_NO_PRICE_MSG" "$REL_LOCK_MSG" "$REL_LEGAL_MSG" "$REL_LIBRARY_MSG" "$REL_LOADING_MSG" "$REL_CEILING_MSG" 'Scheduled command [' 'Scheduled background command failed' 'The work for website')
REL_NIGHT_LINES='«Scheduled command [» và «The work for website»'     # what a daily run of the two section commands logs when it fails
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về 76c24b23; cơ sở dữ liệu không đổi. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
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
rel_topbar() { # the items of the bar on top of the home page, in order: where each leads, then its words. Empty without a bar
    local s
    s=$(rel_inside "$HOST" / body) || die "không gọi được trang chủ trong máy chủ"
    tr '\n' ' ' <<<"$s" | sed 's/<li class="sf-topbar__item/\n&/g; s/<\/ul>/\n&/g' | sed -n '/^<li class="sf-topbar__item/p' \
        | sed -E 's/<a [^>]*href="([^"]*)"[^>]*>/ \1 /; s/<[^>]*>/ /g; s/[[:space:]]+/ /g; s/^ //; s/ $//'
}
rel_beacon() { # whether the home page holds the counter of Cloudflare Web Analytics (1) or not (0); never its code
    local s
    s=$(rel_inside "$HOST" / body) || die "không gọi được trang chủ trong máy chủ"
    [ "$(grep -cF 'data-sf-beacon=' <<<"$s" || true)" = 0 ] && echo 0 || echo 1
}
rel_counts() { # rel_counts <what rel_lists wrote>: the same as numbers, "/ 24; /tin-tuc 8"
    awk '{ sub(/:$/, "", $1); printf "%s%s %d", (NR > 1 ? "; " : ""), $1, NF - 1 }' <<<"$1"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Cơ sở dữ liệu không đổi, không có gì phải khởi động lại ở phần đó"
        note "!! Mỗi đêm có thêm hai việc: 02:07 mở mục «Văn bản», 02:22 mở mục «Thư viện tài liệu» cho website nào gói có mục đó mà chưa có. Từ đêm đầu tiên sau bản này các website đó có thêm mục mới trong menu quản trị và trang danh sách của mục đó. Bước 8 chỉ chạy thử (--dry-run, không ghi gì) và in con số"
        note "Người xem website: địa chỉ, số điện thoại, email ở thanh trên cùng lấy theo «Thông tin chung», chỉ mục đầu tiên của mỗi loại và trừ mục đã chọn tự nhập; nút «Gọi điện» trên bản đồ chi nhánh gọi số riêng của chi nhánh nếu có; chân trang kiểu mới đã tắt phần liên hệ thì ẩn cả địa chỉ; mã đo lượt xem Cloudflare chỉ có trên trang khi gói của website có công cụ đo; website đã chọn trang Chính sách bảo mật thì chân trang có liên kết tới trang đó, kể cả khi không bật thông báo cookie; ô tìm kiếm chỉ gợi ý chuyên mục đã có nội dung; website đang bảo trì đóng cả /llms.txt; năm ở chân trang theo giờ của website"
        note "Màn mới «Đầu trang & chân trang» chỉ dành cho quản trị nền tảng cao nhất, mở trong phiên hỗ trợ; tài khoản của website, kể cả Chủ website, không thấy mục đó. Website còn kiểu cũ thì lần lưu đầu tiên ở đó đổi kiểu hiển thị (màn hỏi trước, chưa có nút đổi lại)"
        note "«Bảo mật đăng nhập» của nền tảng có thêm hai số: độ dài tối thiểu của mật khẩu mới (đang là 10) và số lần sai trước khi phải chờ (đang là 5). Chưa ai đổi thì mọi thứ như cũ; mật khẩu đang dùng không phải đổi. Sổ chi phí AI ghi thêm kênh và khóa của từng lần gọi"
        note "!! «Điều phối AI», thẻ «Nhà cung cấp», có thêm số đã chi hôm nay bên cạnh trần mỗi ngày. Từ bản này trần đó có tác dụng: chi tới trần thì AI của nhà cung cấp đó ngừng tới 7:00 sáng (giờ Việt Nam); chưa nhập trần thì không ngừng. Đừng nhập thử một trần nhỏ: trần không cao hơn số đã chi hôm nay làm AI ngừng ngay, mà màn chỉ báo «Đã lưu»"
        note "Trang nhận lời mời ghi sẵn mật khẩu mới phải dài bao nhiêu và báo lỗi ngay dưới ô sai"
        note "«Bảo mật & Nâng cao» có thêm «Trang pháp lý» (chọn trang Chính sách bảo mật và Điều khoản sử dụng) và «Tự khóa màn hình quản trị khi không dùng», đang tắt cho tới khi Chủ website chọn. Bản này không tự khóa ai. Khi bật bảo trì, có thêm ô «Máy vẫn xem được website khi bảo trì», đang để trống. Đường dẫn nằm trong /fonts và /build không đặt được cho trang mới; trang đã ở đó giữ nguyên"
        note "Chọn ảnh từ Google Drive có trong bản này nhưng đang tắt: ô «Google Drive» trong hộp «Chọn ảnh» vẫn mờ như trước cho tới khi nhập khóa Google bằng lệnh riêng. Bản này không nhập khóa"
        note "!! Từ bước 5 tới khi bước 7 xong, đừng ai lưu gì ở các màn cài đặt: lưu đúng lúc đó từ một trang mở sẵn có thể làm mất mã đo lượt xem Cloudflare hoặc trang Chính sách bảo mật đã chọn. Sau bước 7 thì lưu bình thường, kể cả từ trang mở sẵn"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây ở các bản trước) mã cũ và mã mới chạy cạnh nhau. Trang khách xem có bản đồ chi nhánh có thể báo lỗi, hiếm khi là trang khác; trong quản trị, đăng bài, đổi chuyên mục chính của bài, chuyển chuyên mục, màn «Bảo mật & Nâng cao», thẻ «Bảo mật» của «Tài khoản của tôi», trang đặt lại mật khẩu mở từ email (mở lại liên kết sau bước 7 là được) và hiếm khi là màn «Điều phối AI» hay một lần nhờ AI có thể báo lỗi, khi đó chưa lưu gì, chưa trừ lượt AI. Đăng nhập vẫn bình thường. Vài giây ngay trước lúc nạp lại, thêm các trang khách xem mà Cloudflare không còn giữ sẵn (website không bật thông báo cookie, hoặc có chân trang kiểu mới), trang đăng ký mở website, màn «Tích hợp & Theo dõi», «Bảo mật đăng nhập» và «Điều phối AI»; mở lại sau bước 7 là được. Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "Nếu lùi: từ lúc tệp đổi về tới lúc nạp lại, màn quản trị của website mở mới, hộp «Chọn ảnh», việc đặt mật khẩu mới, trang đăng ký mở website và trang khách xem có thể báo lỗi; nạp lại xong thì mở lại là được. Bước dựng giao diện nằm trong khoảng đó: nếu hỏng thì chạy «rollback» lại ngay"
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
    s=$(rel_topbar) || die "không đọc được thanh trên cùng của trang chủ"
    printf '%s\n' "$s" > "$STATE/topbar-before"
    note "số mục ở thanh trên cùng của trang chủ lúc này: $(grep -c . <<<"$s" || true)"
    s=$(rel_beacon) || die "không đọc được trang chủ"
    printf '%s\n' "$s" > "$STATE/beacon-before"
    note "trang chủ có mã đo lượt xem Cloudflare lúc này (1 có, 0 không): $s"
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
    local css js s n out u cmd name at seen new failed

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
        # a file of public/, outside the build: the number is the one of this release (#2690)
        expect "https://$u dùng tệp giao diện auth.css của bản này (?v=27)" "$([ "$(grep -cF -- '/assets/css/auth.css?v=27' <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_inside "$HOST" /admin/websites/new status) || die "không gọi được trang «Tạo website mới» trong máy chủ"
    # the same as an older page behind the same gates gives, whatever a website's own settings make of it
    n=$(rel_inside "$HOST" /admin/settings/billing status) || die "không gọi được trang thanh toán của quản trị trong máy chủ"
    expect "người chưa đăng nhập mở /admin/websites/new được trả như trang thanh toán của quản trị" "$s" "$n"
    # a guest is led to the sign-in page. A 200 or an error here is a fault, whatever the page above answers
    for u in /admin/websites/mine /admin/account /admin/settings/header-footer; do
        s=$(rel_leads "$HOST" "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập hỏi $u được đưa tới trang đăng nhập" "$s" "302 /admin/login"
    done
    # where a choice of pictures in Google Drive ends: the same gates as the sign-in page, and a small page for a guest too
    n=$(rel_inside "$HOST" /admin/login status) || die "không gọi được trang đăng nhập trong máy chủ"
    s=$(rel_inside "$HOST" /admin/media/sources/return status) || die "không gọi được /admin/media/sources/return trong máy chủ"
    expect "người chưa đăng nhập mở /admin/media/sources/return được trả như trang đăng nhập" "$s" "$n"
    # the lock of the screen and Google Drive: their addresses answer as an older one behind the same first gates, so the workers
    # know them
    n=$(rel_posted /admin/session/ping) || die "không gọi được /admin/session/ping trong máy chủ"
    for u in /admin/session/lock /admin/session/unlock /admin/media/sources/{drive,status,files,import,forget}; do
        s=$(rel_posted "$u") || die "không gọi được $u trong máy chủ"
        expect "người chưa đăng nhập gửi tới $u bị từ chối như ở /admin/session/ping" "$s" "$n"
    done
    # the wait for a cache server that is still reading its data back: the app's two connections, and Horizon's copy of the first
    for u in default cache horizon; do
        s=$(rel_config "database.redis.$u.loading_wait") || die "không đọc được database.redis.$u.loading_wait"
        expect "số giây chờ máy chủ đệm đọc lại dữ liệu (database.redis.$u.loading_wait)" "$s" "2"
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

    # ---- the bar on top and the counter: differences are said, never a stop. The bar's words follow «Thông tin chung» now
    s=$(rel_topbar) || die "không đọc được thanh trên cùng của trang chủ"
    n=$(cat "$STATE/topbar-before" || true)
    if [ "$s" = "$n" ]; then echo "OK   thanh trên cùng của trang chủ giữ đúng chữ và liên kết như trước khi lên: $(grep -c . <<<"$s" || true) mục"
    else
        if [ "$(grep -c . <<<"$s" || true)" = "$(grep -c . <<<"$n" || true)" ]; then echo "     Thanh trên cùng của trang chủ đổi chữ hoặc liên kết (< trước, > lúc này). Đúng khi phần > khớp với «Thông tin chung» của website; không khớp thì nhắn AI:"
        else echo "LƯU Ý số mục ở thanh trên cùng của trang chủ khác trước khi lên (< trước, > lúc này). Đúng khi vừa có người sửa, hoặc mục mới hiện lấy từ «Thông tin chung»; không phải vậy thì nhắn AI:"; fi
        diff <(printf '%s\n' "$n") <(printf '%s\n' "$s") | grep '^[<>]' | sed -n '1,20s/^/       /p' || true
    fi
    s=$(rel_beacon) || die "không đọc được trang chủ"
    n=$(cat "$STATE/beacon-before" || true)
    if [ "$s" = "$n" ]; then echo "OK   mã đo lượt xem Cloudflare trên trang chủ như trước khi lên (1 có, 0 không): $s"
    else echo "LƯU Ý mã đo lượt xem Cloudflare trên trang chủ: lúc này '$s', trước khi lên '$n' (1 có, 0 không). Đúng khi vừa có người đổi nó hoặc gói của website không có công cụ đo; không phải vậy thì nhập lại ở «Tích hợp & Theo dõi» rồi nhắn AI."; fi

    # ---- the two new daily commands, counted only: --dry-run writes nothing. The first night runs them for real. The numbers are
    # said, not compared: they follow the plans
    for u in 'cms:open-legal-documents|Văn bản|02:07' 'cms:open-document-library|Thư viện tài liệu|02:22'; do
        IFS='|' read -r cmd name at <<<"$u"
        out=$(art "$cmd" --dry-run 2>&1 || true)   # a website that failed ends it with an error: its count says so
        s=$(sed -nE 's/^Checked ([0-9]+) website\(s\); would create the section on ([0-9]+); failed on ([0-9]+)\.$/\1 \2 \3/p' <<<"$out")
        # not a stop: only a count is missing, the website serves as it should
        if ! [[ "$s" =~ ^[0-9]+\ [0-9]+\ [0-9]+$ ]]; then
            echo "LƯU Ý chạy thử $cmd --dry-run không ra dòng kết quả: $(tail -n 2 <<<"$out"). Website không bị ảnh hưởng; nhắn AI chạy thử lại trước $at."
            continue
        fi
        read -r seen new failed <<<"$s"
        note "chạy thử việc mở mục «$name» ($cmd, không ghi gì): xem $seen website, sẽ mở ở $new website trong lần chạy $at sắp tới, lỗi ở $failed website"
        [ "$failed" = 0 ] || echo "LƯU Ý chạy thử việc mở mục «$name» bị lỗi ở $failed website: lần chạy $at có thể chưa mở được ở đó. Nhắn AI xem nhật ký app."
    done

    # ---- what only a person can check
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy, và tab đó không tự khóa khi website đã chọn số phút."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. đăng nhập một lần bằng email và mật khẩu đúng, trong cửa sổ ẩn danh, qua cả bước mã xác nhận nếu có: vào được như mọi khi. Thành viên của một website đăng nhập ở trang quản trị của website đó; nhân sự nền tảng đăng nhập ở https://$REL_CONSOLE/login, không ở trang của website. Rồi đăng xuất, ở trang đăng nhập bấm «Quên mật khẩu?», mở liên kết trong thư: dưới ô mật khẩu mới ghi «Ít nhất 10 ký tự»; chỉ xem rồi đóng trang, mật khẩu cũ vẫn dùng (sửa ở bản này)"
    echo "       2. trong trang quản trị, mở lần lượt ba mục ở thanh bên rồi bấm Quay lại của trình duyệt: mỗi lần hiện đúng trang, không trắng, không phải tải lại. Rồi mở một bài nháp, sửa một chữ, lưu, tải lại trang: chữ mới còn đó; mở hộp «Chọn ảnh»: «Ảnh trong máy» vẫn dùng được như trước"
    echo "       3. trang chủ của từng website: địa chỉ, số điện thoại và email ĐẦU TIÊN ở thanh trên cùng đúng với «Thông tin chung» trong quản trị, trừ mục đã chọn «Tự nhập» (số điện thoại hay email thứ hai giữ chữ riêng của nó, đó không phải lỗi); năm ở cuối trang là năm nay. Website đã chọn trang Chính sách bảo mật thì chân trang có liên kết «Chính sách bảo mật», bấm vào mở đúng trang đó (mới ở bản này)"
    echo "       4. cũng trên website: trang có bản đồ chi nhánh, nút «Gọi điện» gọi đúng số của từng chi nhánh, chưa nhập số riêng thì là số của công ty; ô tìm kiếm, gõ vài chữ của tên một sản phẩm hoặc bài thì gợi ý hiện ra, bấm vào mở đúng trang (sửa ở bản này)"
    echo "       5. bằng tài khoản Chủ website: menu Cài đặt không có mục «Đầu trang & chân trang». Cài đặt › «Bảo mật & Nâng cao»: «Tự khóa màn hình quản trị khi không dùng» đang ở «Tắt»; «Trang pháp lý», ô «Trang Chính sách bảo mật» đang đúng trang website đã chọn trước đây, chưa chọn bao giờ thì ghi «Chưa chọn» (mới ở bản này). Website có dùng bộ đếm lượt xem của Cloudflare: ở «Tích hợp & Theo dõi», mã của nó vẫn còn"
    echo "       6. quản trị nền tảng cao nhất vào website bằng phiên hỗ trợ: có mục «Đầu trang & chân trang», mở được, đúng nội dung đang có trên website. Chỉ xem, đừng lưu thử: website còn kiểu cũ thì lần lưu đầu tiên đổi kiểu hiển thị (mới ở bản này)"
    echo "       7. ở https://$REL_CONSOLE, bằng tài khoản quản trị nền tảng cao nhất, chỉ xem: màn «Bảo mật đăng nhập» có độ dài mật khẩu tối thiểu là 10, số lần sai là 5; màn «Điều phối AI», thẻ «Nhà cung cấp», cột «Chi hôm nay / trần» có số của từng nhà cung cấp. Đừng nhập thử một trần nhỏ: trần không cao hơn số đã chi hôm nay làm AI ngừng ngay (mới ở bản này)"
    echo "       8. sáng hôm sau: website mà gói có «Văn bản» hoặc «Thư viện tài liệu» thấy mục đó trong menu quản trị (mới ở bản này)"
    echo "     Sau ít nhất một ngày, xem lượt đọc của các công cụ AI đã được đếm chưa: bảng của lệnh này nêu tên từng công cụ (đầu tháng thì đổi 1 thành 2 để thấy cả tháng trước); vẫn ghi «nothing counted» thì nhắn AI:"
    echo "       docker exec ${PREFIX}app php artisan ai-reads:report --months=1"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc; dòng «$REL_PRICE_MSG» và «$REL_NO_PRICE_MSG» chỉ nói về số chi phí ghi lại, AI vẫn chạy; dòng «$REL_LOCK_MSG» là một lần khóa màn hình chưa được nhận, trang tự gửi lại; dòng «$REL_LEGAL_MSG» và «$REL_LIBRARY_MSG» chỉ có khi bật tính năng cho một website mà chưa mở được mục đó, đêm sau thử lại; dòng «$REL_LOADING_MSG» là máy chủ đệm khởi động lại lâu hơn mức chờ; dòng «$REL_CEILING_MSG» là một thư báo về trần chi AI chưa gửi được, trần vẫn có tác dụng):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Sau 02:25 đêm đầu tiên, đếm lại hai dòng $REL_NIGHT_LINES: đó là dòng được ghi khi lần chạy đêm mở «Văn bản» hoặc «Thư viện tài liệu» bị lỗi (việc hẹn giờ khác bị lỗi cũng ghi như vậy, nên nhiều hơn thì nhắn AI xem là việc nào)."
    echo "     Đang tắt, chờ anh quyết mới bật: chọn ảnh từ Google Drive, khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 76c24b23 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Mục «Văn bản» và «Thư viện tài liệu» đã mở vẫn còn, vẫn hiện và dùng được; không có mục nào tự mở thêm."
    note "«Tự khóa màn hình quản trị khi không dùng» không còn tác dụng, lựa chọn vẫn được giữ cho lần lên lại. «Khóa màn hình» bấm tay vẫn dùng được."
    note "!! Nhìn lại đầu trang và chân trang của từng website: thanh trên cùng hiện lại chữ đã lưu ở đó, mục đặt «Thông tin chung» mà không có chữ riêng thì không hiện; chân trang vừa làm ở màn «Đầu trang & chân trang» không có cột liên kết cho tới khi có trình đơn đặt ở vị trí «Chân trang»; chân trang đã tắt phần liên hệ hiện lại địa chỉ; «Gọi điện» trên bản đồ gọi số của công ty."
    note "Mã đo lượt xem Cloudflare đã lưu hiện trên trang dù gói có công cụ đo hay không; mã đã mất thì phải nhập lại."
    note "Danh sách «Máy vẫn xem được website khi bảo trì» không còn tác dụng: website đang bảo trì thì người ở các địa chỉ đó cũng thấy trang báo bảo trì; lưu phần bảo trì lúc này sẽ mất danh sách. Ô «Google Drive» trong hộp «Chọn ảnh» mờ trở lại; khóa đã nhập và ảnh đã lấy về vẫn còn."
    note "Mật khẩu mới lại cần ít nhất 10 ký tự và sai 5 lần thì phải chờ, dù ở «Bảo mật đăng nhập» đã chọn số khác; lựa chọn vẫn được giữ cho lần lên lại. Trang Chính sách bảo mật đã chọn vẫn còn, chỉ hiện cạnh thông báo cookie và trong biểu mẫu; liên kết «Điều khoản sử dụng» ở chân trang không còn hiện. Sổ chi phí AI giữ nguyên các dòng đã ghi."
    note "Trần chi tiêu mỗi ngày đã nhập ở «Điều phối AI» vẫn được giữ nhưng không còn tác dụng: nhà cung cấp đang ngừng vì chạm trần sẽ chạy lại. Thư báo về trần còn đang chờ thì không gửi nữa, có thể nằm trong danh sách việc nền bị lỗi."
    note "!! Ai đang mở sẵn màn «Bảo mật & Nâng cao» thì tải lại trang rồi mới lưu: lưu từ trang cũ sẽ ghi lại phần bảo trì, kể cả đang bật hay tắt, đúng như trang đó đang hiện."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, màn quản trị mở mới, hộp «Chọn ảnh», việc đặt mật khẩu mới, trang đăng ký mở website và trang khách xem có thể đã báo lỗi: mở lại là được."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi xa hơn c05281d8 thì không còn «Khóa màn hình»; lùi xa hơn ff78d16c thì website đã bật «Bắt buộc thành viên bật xác thực 2 lớp» không còn bắt buộc, và trong lúc đó thành viên tự tắt được ứng dụng của mình; đọc đầu các tệp khai báo của những bản đó trước."
    note "Lên lại: chạy dòng tmux với $forward."
}
