# Release file: prod 5d285c37 → 0d8d9a02 (main). Three migrations, no one-off command; the engine (scripts/deploy/deploy.sh) does
# every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/5d285c37-0d8d9a02.sh
# Range (`git log 5d285c37..0d8d9a02`): #2540, #2544, #2545, #2547, #2549, #2553, #2554, #2557, #2558, #2563, #2565, #2569; and #2546
#   (tests), #2561 (documents), #2555 (the release file before this one).
#
# The database, step 4, while the old code serves. The AI ledger gets room for a call of the platform itself, one of no website and no
#   customer (#2540). Three files, each only adds or loosens; no stored row is rewritten:
#   - 2204_01_01_000000: ai_usage_events.site_id and .tenant_id and ai_usage_monthly.tenant_id may be empty; one CHECK on each of
#     the two tables says when, not validated yet; one policy, for INSERT by ai_owner alone. ai_usage_events has a part for each
#     month (UTC), and all of them take the change. Short locks on both tables, five seconds of waiting at most for each lock, tried up to
#     three times. PgBouncer starts again after each try, about three seconds, while Horizon stands still.
#   - 2204_01_01_000100: one partial unique index, built while the table is in use, and the two CHECKs validated. No column
#     changes, so PgBouncer is left alone. Run again after a stop, it drops its own half-built index first.
#   - 2204_01_01_000200: the function ai_usage_settle_platform, the one way to write such a call. No column changes either.
#   PgBouncer starts again once more in step 7. The first file waits for the seconds 8 to 40 of a minute.
#   No settings name is added or read anew, no package changes, no scheduled command is added or taken away.
#
# While the files change in step 5 and until the reload in step 7, 22 to 52 seconds, old and new code work side by side: a worker
#   keeps the classes it has used and reads the others from the new files, and draws the screens already compiled. On such a worker
#   these can answer with an error:
#   - a page of a website, when that worker had answered only the admin, the search or the sitemap since it started, and no page yet;
#   - a link to a document's file, and the page of a document that has one (its preview too);
#   - in the admin: «Giao diện website» of a website, putting a post back from the Trash, and a screen that nobody had
#     opened since the release before this one.
#   The other pages, and saving, work on either side. At the reload itself pages wait for about two seconds, in some cases eight or
#   more, and work that still needs more than about five seconds may be cut off (measured on a private copy of the server, before
#   its own software was renewed on 28/12). Should the server not take that order, its container starts again and the website is
#   away for a few seconds. Done again when step 7 has ended, it works.
#
# What visitors get:
#   - a website with the section «Thư viện tài liệu»: the section and each of its groups list their published documents, newest
#     first, with kind, size and last change of the file, a search by name and short description, and a button that saves the file; the page of a document
#     shows its file in the page (a PDF in a frame, a picture as it is) and a few of the same group. The file's address is the
#     website's own (/_file/…), and says «not found» as the page does (#2558). Such a section listed its posts as ordinary ones until now, and a
#     post published there without a file stays open. A website without the section answers as before;
#   - a slider or a title band with a colour set («Bộ màu»): a slide without a photo now takes the set, one with a photo keeps its
#     white words; the words of a title band over a photo are white in every set, and in one
#     without a photo the breadcrumb and the thin lines take the set too (#2553). Without a set nothing changes. So a set
#     that somebody chose earlier can show now for the first time;
#   - the heading of a plain list of posts or products: an alignment or a decoration chosen for it is drawn (#2565). With neither the
#     page stays as it was;
#   - a website that chose no density, motion or corner keeps its HTML and its look: nothing is printed for the defaults, and every
#     corner of the stylesheets falls back to the value it had (#2563, #2569).
#
# What the people of a website get:
#   - who has two websites or more that open for them sees the website's name in the frame of the admin; a press opens the list of their own websites, and a
#     row leads to that website's admin, where its own sign-in decides. Who has one website sees no such button. The list holds no
#     other website, and a support visit gets none; a paused website is not opened by asking for it (#2544, #2557);
#   - text typed while the server still answers stays in its field (#2545);
#   - «Giao diện website» sets the brand colour, the density, motion on or off, and the corners, with a preview (#2547, #2563, #2569);
#   - in the page builder, figures, prices, phone numbers and email addresses are typed on the page itself (#2549), and «Trình bày» no
#     longer offers a choice that changes nothing (#2565);
#   - a document of the library carries one file, a PDF or a picture up to 10 MB, and is not published without it, nor saved
#     while it is on the website without one; put back from the Trash without its file it is a draft. One already
#     scheduled without a file is not published at its time, and its people are told; moving or deleting a category is refused when
#     published documents would be left without a file (#2554).
#
# What the platform's staff get: in «Giá & bán hàng», the texts of the plans in another language (the name, «Phù hợp với» and the benefits) can
#   be translated by AI, one cell or all the empty ones. The answers fill the cells, «Lưu» stores them as waiting for approval, and customers do not see them until somebody
#   approves (#2540). It has no switch of its own: it works wherever the server holds a key for AI translation, for staff who may edit prices, and
#   EVERY PRESS COSTS MONEY AT ONCE on the platform's own key: a press for all the empty cells makes at least one paid call for each
#   language, and what is not stored with «Lưu» is lost although it was paid for. It counts against no customer; the cost is in the AI ledger. At most
#   200 calls an hour for a person, and a pause after repeated failures, which `ai:unpause --platform --reason=…` ends.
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
# Rollback to 5d285c37 (code), possible at any time while ordering is off; the three migrations stay, and the rollback itself removes
#   nothing. The older code runs with them: its functions write both ids on every row, it joins the months by customer, which an empty
#   one never matches, and what a website reads of the ledger is of its own id. Had staff translated a plan's texts meanwhile, that call stays
#   recorded: the staff's AI log shows it with «—» for the website, in the exported file too, and its cost is part of the month's total. The
#   code of this release shows it the same way. The texts themselves wait for approval as before.
#   What is not there any more: a document library lists its posts as ordinary ones, without their files, and a kept link to such a file is
#   «not found»; the files stay stored. A notice written meanwhile, that a document without a file was not published, shows its raw key
#   instead of a sentence. A motion or corner choice is not drawn, a density is; all are stored.
#   While the files change back and until the reload more can fail than on the way up, since the classes this release adds are gone
#   from the disk: any screen of the admin, lists, posts, the links of files, and any page of a website on a worker that had
#   opened none since it started. After the reload it works. The pages kept at the edge are dropped, as at every
#   release. It leaves the server's own software (the images of the wave of 28/12) as it is: going back in that is
#   `scripts/deploy/runtime-wave-prod-261228.sh rollback`, apart from this one.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons. Further back than 4c88075f, texts of two blocks saved
#   since then do not show either: the file 306e194c-4c88075f.sh says how to count them first. What the
#   releases before this one add, and what is not shown without them, is in the headers of their files.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs). The job that measures the limits starts
#   at 05:40 and may go on until 06:40: step 7 stops the scheduler, which cuts off a scheduled command within about 10 seconds, and
#   the next night goes on with what is left. Only a queued job, in Horizon, gets up to 100 seconds.
#
# After the release. Step 8 checks: the addresses with the server's file, a list past its end, a redirect with a question, the
#   sitemap and /llms.txt against what they named before, the session cookie, the build on both sign-in pages, the ledger's changes and its
#   number of rows, the addresses of the switcher's list and of the page of a further website for a guest, the
#   switches, Horizon, the failed jobs, the app log, the cards of six lists by their links and order, and the buttons of the
#   blocks on 18 pages by their words and address. Step 6 looks for this release's own strings in the build.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=5d285c3762e73d0162534a2364238cce74569490
TARGET=0d8d9a025523a22022e906b574278cadd8a3fb26
HOST=ckanvinh.vn
# asked in step 0 (old code) and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, llms.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt /llms.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(migration)
MIGRATIONS=(2204_01_01_000000_let_the_ai_ledger_hold_a_platform_call 2204_01_01_000100_keep_one_platform_month_in_the_ai_ledger 2204_01_01_000200_settle_a_platform_call_in_the_ai_ledger)
declare -gA MIG_OK=(
    [2204_01_01_000000_let_the_ai_ledger_hold_a_platform_call]="ba cột của sổ AI được phép trống, kèm hai điều kiện (kiểm ở tệp sau) và một quyền ghi chỉ cho ai_owner; không sửa hay xoá dòng nào"
    [2204_01_01_000100_keep_one_platform_month_in_the_ai_ledger]="một chỉ mục duy nhất, tạo trong lúc bảng vẫn dùng được, rồi kiểm hai điều kiện trên các dòng đã có; không sửa hay xoá dòng nào"
    [2204_01_01_000200_settle_a_platform_call_in_the_ai_ledger]="một hàm mới của sổ AI, chạy bằng quyền của ai_owner và chỉ app_user được gọi; lệnh INSERT nằm trong hàm, tệp không ghi dòng nào"
)
declare -gA MIG_NOTX_OK=(
    [2204_01_01_000100_keep_one_platform_month_in_the_ai_ledger]="tệp không đổi cột nào: chỉ CREATE INDEX CONCURRENTLY rồi VALIDATE, không chặn đọc hay ghi; các cột đã đổi ở tệp trước, PgBouncer khởi động lại xong mới tới tệp này"
)
declare -gA PGB_SKIP=(
    [2204_01_01_000100_keep_one_platform_month_in_the_ai_ledger]="chỉ mục và hai điều kiện, không đổi cột"
    [2204_01_01_000200_settle_a_platform_call_in_the_ai_ledger]="chỉ thêm một hàm, không đổi bảng"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
# the three columns that may be empty from now on: the engine sees each as one line gone and one new
SCHEMA_REMOVED_OK=('col|ai_usage_events|site_id|bigint|notnull' 'col|ai_usage_events|tenant_id|bigint|notnull' 'col|ai_usage_monthly|tenant_id|bigint|notnull')
ONEOFFS_PRE=()
ONEOFFS=()
# the switcher's part, loaded on demand; and a class of each new stylesheet
BUILD_DYNAMIC=(resources/js/admin-site-switcher.js)
BUILD_MARKERS=('resources/css/app.css site-switch-tile' 'resources/css/admin-website-look.css look-pv-frame')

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
REL_BACK='Lùi được bất cứ lúc nào khi khách chưa được tự đặt đơn: thêm "rollback" vào dòng tmux của bản này sẽ về 5d285c37; cơ sở dữ liệu giữ nguyên, ba migration của sổ AI ở lại và mã cũ vẫn chạy được với chúng. KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# only a stored `true` lets customers open an order themselves
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
# the AI ledger. Its events have one part for each month, made ahead: every part takes what the table has
REL_LEDGER_TABLES="(select 'public.ai_usage_events'::regclass::oid as t, true as events union all select inhrelid, true from pg_inherits where inhparent = 'public.ai_usage_events'::regclass
    union all select 'public.ai_usage_monthly'::regclass::oid, false) x"
REL_LEDGER_ROWS_SQL="select (select count(*) from public.ai_usage_events) || ' ' || (select count(*) from public.ai_usage_monthly)"
# what this release adds, counted: two checks on their tables, the index, the policy, the function; and the columns that may be empty
REL_LEDGER_NEW_SQL="select (select count(*) from pg_constraint where conrelid in ('public.ai_usage_events'::regclass, 'public.ai_usage_monthly'::regclass) and conname in ('ai_usage_events_platform_check', 'ai_usage_monthly_platform_check'))
    + (select count(*) from pg_class where oid = to_regclass('public.ai_usage_monthly_platform_period_unique'))
    + (select count(*) from pg_policy where polname = 'ai_usage_events_platform_write')
    + (select count(*) from pg_proc where pronamespace = 'public'::regnamespace and proname = 'ai_usage_settle_platform')
    + (select count(*) from $REL_LEDGER_TABLES join pg_attribute a on a.attrelid = x.t and not a.attnotnull and (a.attname = 'tenant_id' or (x.events and a.attname = 'site_id')))"
# the columns that still refuse to be empty, over the columns not found; 0 of either
REL_LEDGER_COLUMNS_SQL="select count(*) filter (where a.attnotnull) || ' ' || count(*) filter (where a.attname is null)
    from $REL_LEDGER_TABLES cross join (values ('site_id'), ('tenant_id')) c(name) left join pg_attribute a on a.attrelid = x.t and a.attname = c.name and not a.attisdropped where x.events or c.name = 'tenant_id'"
# the tables and months without the check, and those where it is not validated; then the two checks as the database reads them
REL_LEDGER_CHECKS_SQL="select count(*) filter (where k.oid is null) || ' ' || count(*) filter (where not k.convalidated) from $REL_LEDGER_TABLES
    left join pg_constraint k on k.conrelid = x.t and k.contype = 'c' and k.conname = case when x.events then 'ai_usage_events_platform_check' else 'ai_usage_monthly_platform_check' end"
REL_LEDGER_WORDS_SQL="select coalesce(string_agg(pg_get_constraintdef(oid), ' ; ' order by conname), 'none') from pg_constraint
    where conrelid in ('public.ai_usage_events'::regclass, 'public.ai_usage_monthly'::regclass) and conname in ('ai_usage_events_platform_check', 'ai_usage_monthly_platform_check')"
REL_LEDGER_WORDS='CHECK ((((site_id IS NOT NULL) AND (tenant_id IS NOT NULL)) OR ((site_id IS NULL) AND (tenant_id IS NULL) AND (plan_id IS NULL) AND (book IS NULL) AND (units_charged = 0)))) ; CHECK (((tenant_id IS NOT NULL) OR ((words_used = 0) AND (words_held = 0) AND (images_used = 0) AND (images_held = 0))))'
REL_LEDGER_INDEX_SQL="select coalesce((select case when indisvalid and indisready and indisunique then 'valid unique ' else 'BAD ' end || pg_get_indexdef(indexrelid) from pg_index where indexrelid = to_regclass('public.ai_usage_monthly_platform_period_unique')), 'none')"
REL_LEDGER_INDEX='valid unique CREATE UNIQUE INDEX ai_usage_monthly_platform_period_unique ON public.ai_usage_monthly USING btree (period) WHERE (tenant_id IS NULL)'
# the policy: for INSERT, permissive, for ai_owner alone, its condition; and row-level security in force on the table and every month
REL_LEDGER_POLICY_SQL="select coalesce((select polcmd::text || ' ' || polpermissive::int || ' ' || (select string_agg(r::regrole::text, ',') from unnest(polroles) r) || ' ' || pg_get_expr(polwithcheck, polrelid)
    from pg_policy where polname = 'ai_usage_events_platform_write' and polrelid = 'public.ai_usage_events'::regclass), 'none')"
REL_LEDGER_POLICY="a 1 ai_owner ((site_id IS NULL) AND (tenant_id IS NULL) AND (NULLIF(current_setting('app.current_site_id'::text, true), ''::text) IS NULL))"
REL_LEDGER_RLS_SQL="select count(*) filter (where not (c.relrowsecurity and c.relforcerowsecurity)) || ' ' || (count(*) filter (where c.oid is not null) > 1)::int from $REL_LEDGER_TABLES join pg_class c on c.oid = x.t where x.events"
# the function: how many of that name, its owner, whose rights it runs with, what it answers, and who may call it. A function whose list of
# rights is empty is open to everybody
REL_LEDGER_FUNCTION_SQL="select count(*) || ' ' || coalesce(string_agg(p.proowner::regrole::text || ' definer=' || p.prosecdef::int || ' returns=' || p.prorettype::regtype || ' args=' || p.pronargs
    || ' app_user=' || has_function_privilege('app_user', p.oid, 'EXECUTE')::int || ' public=' || exists (select 1 from aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) g where g.grantee = 0)::int, ' ; '), 'none')
    from pg_proc p where p.pronamespace = 'public'::regnamespace and p.proname = 'ai_usage_settle_platform'"
REL_LEDGER_FUNCTION='1 ai_owner definer=1 returns=text args=16 app_user=1 public=0'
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
rel_rows() { # the ledger's rows: "<events> <months>"; anything else stops
    local got
    got=$(q "$REL_LEDGER_ROWS_SQL") || die "không đếm được sổ AI"
    [[ "$got" =~ ^[0-9]+\ [0-9]+$ ]] || die "không đếm được sổ AI (nhận '$got')"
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
    local s old='Website vẫn chạy bản cũ (bước 4 xong rồi thì sổ AI đã đổi, bản cũ vẫn dùng được). Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật'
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
        note "Bước 4 có ba migration, đều của sổ ghi lượt gọi AI: ba cột được phép trống, một chỉ mục, một hàm; không sửa hay xoá dòng nào. PgBouncer khởi động lại sau tệp đầu (bảng đang bận thì thử lại, nhiều nhất ba lần) và thêm một lần ở bước 7. Mỗi lần khoảng 3 giây, trong lúc đó một trang có thể báo lỗi, đợi vài giây rồi tải lại là được"
        note "!! Từ bản này, nhân sự nền tảng bấm «Dịch bằng AI» ở «Giá & bán hàng», thẻ «Tên theo ngôn ngữ» là tốn tiền ngay, tính vào khóa AI của nền tảng. Nút dịch tên, phần «Phù hợp với» và lợi ích của gói; bấm dịch mọi ô còn trống thì mỗi ngôn ngữ là ít nhất một lượt gọi tính tiền; chưa bấm «Lưu» mà rời trang thì mất bản dịch, tiền vẫn tính. Phần này không có công tắc riêng: máy chủ có khóa AI dịch thì nút chạy. Bản dịch chờ duyệt, khách chưa thấy"
        note "Từ bước 5 tới lúc nạp lại ở bước 7 (22 đến 52 giây) mã cũ và mã mới chạy cạnh nhau: vài lượt mở một trang của website, trang hay đường dẫn tệp của một văn bản; trong quản trị là «Giao diện website», lấy bài lại từ Thùng rác và những màn lâu chưa ai mở, có thể báo lỗi; mở lại sau bước 7 là được. Lúc nạp lại: các trang chờ khoảng hai giây, có khi tám giây hoặc hơn; việc còn cần hơn khoảng năm giây có thể bị ngắt, làm lại là được"
        note "Nếu lùi: từ lúc tệp đổi về tới lúc nạp lại, mọi màn quản trị, trang danh sách, trang bài viết, đường dẫn tệp và vài trang khác có thể báo lỗi; nạp lại xong thì mở lại là được"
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
    local s
    rel_is "ba migration của sổ AI đã ghi là chạy rồi" "select count(*) from migrations where migration in ($(printf "'%s'," "${MIGRATIONS[@]}" | sed 's/,$//'))" 0
    rel_is "phần mới của sổ AI đã có sẵn trong cơ sở dữ liệu" "$REL_LEDGER_NEW_SQL" 0
    s=$(rel_rows) || die "không đếm được sổ AI"
    printf '%s\n' "$s" > "$STATE/ledger-before"
    note "sổ AI lúc này: ${s% *} lượt gọi, ${s#* } dòng tháng (bước 4 và bước 8 so với số này)"
}

release_schema() { # step 4, right after the migrations (old code serving), and again in the smoke
    local s n
    rel_is "ba cột của sổ AI được phép trống, ở mọi tháng (cột còn bắt buộc, cột không thấy)" "$REL_LEDGER_COLUMNS_SQL" "0 0"
    rel_is "hai điều kiện của sổ AI đã kiểm, ở mọi tháng (bảng thiếu, bảng chưa kiểm)" "$REL_LEDGER_CHECKS_SQL" "0 0"
    rel_is "nội dung hai điều kiện của sổ AI" "$REL_LEDGER_WORDS_SQL" "$REL_LEDGER_WORDS"
    rel_is "chỉ mục giữ một dòng tháng của nền tảng" "$REL_LEDGER_INDEX_SQL" "$REL_LEDGER_INDEX"
    rel_is "quyền ghi lượt gọi của nền tảng, chỉ cho ai_owner" "$REL_LEDGER_POLICY_SQL" "$REL_LEDGER_POLICY"
    rel_is "sổ AI vẫn tách riêng từng website ở mọi tháng (bảng không bật, đã thấy các tháng)" "$REL_LEDGER_RLS_SQL" "0 1"
    rel_is "hàm ghi lượt gọi của nền tảng" "$REL_LEDGER_FUNCTION_SQL" "$REL_LEDGER_FUNCTION"
    s=$(rel_rows) || die "không đếm được sổ AI"
    n=$(cat "$STATE/ledger-before") || die "thiếu số dòng của sổ AI trước khi đổi ($STATE/ledger-before)"
    [[ "$n" =~ ^[0-9]+\ [0-9]+$ ]] || die "số dòng của sổ AI trước khi đổi không đọc được ('$n')"
    if [ "${s% *}" -ge "${n% *}" ] && [ "${s#* }" -ge "${n#* }" ]; then echo "OK   sổ AI không mất dòng nào: ${s% *} lượt gọi, ${s#* } dòng tháng (trước: ${n% *} và ${n#* })"
    else die "sổ AI ÍT dòng hơn trước: ${s% *} lượt gọi, ${s#* } dòng tháng (trước: ${n% *} và ${n#* }). Nhắn AI ngay, đừng chạy tiếp"; fi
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
    # new address: a guest is led to the sign-in page. A 200 or an error here is a fault, whatever the page above answers
    s=$(rel_leads "$HOST" /admin/websites/mine) || die "không gọi được danh sách website của người dùng trong máy chủ"
    expect "người chưa đăng nhập hỏi /admin/websites/mine được đưa tới trang đăng nhập" "$s" "302 /admin/login"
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
    echo "       4. người chỉ có một website mở trang quản trị: không thấy nút đổi website, khung trang như trước. Người có từ hai website đang mở được: thấy tên website ở đầu thanh bên (thanh bên thu gọn: ô chữ viết tắt; trình đơn nằm ngang: ở thanh trên cùng; điện thoại: mở trình đơn), bấm vào thì mở «Chuyển website», chỉ có đúng các website của mình; bấm một website khác thì tới trang quản trị của nó, có thể phải đăng nhập (mới ở bản này)"
    echo "       5. một website không có mục «Thư viện tài liệu»: trang chủ, một bài viết, ô tìm kiếm và /sitemap.xml ra như trước"
    echo "       6. website có mục «Thư viện tài liệu» (chưa có website nào thì bỏ qua): trang của mục liệt kê tài liệu mới nhất trước, tìm theo tên được, bấm «Tải về» thì lưu được tệp, bấm tên thì mở trang tài liệu có tệp trong trang (mới ở bản này)"
    echo "       7. ở website có mục «Văn bản», mở một văn bản đã đăng có tệp. Trên máy tính: tệp PDF hiện trong khung ngay trong trang; tệp là ảnh quét thì hiện thẳng tấm ảnh, không có khung, như vậy là đúng. «Toàn màn hình» (điện thoại: «Xem tệp …», kèm loại và cỡ) mở tệp ở thẻ mới; «Tải về» lưu tệp về máy, trang đang xem vẫn ở đó. Vừa sửa văn bản xong thì trang có thể còn hiện bản cũ tới năm phút: đợi rồi tải lại. Chưa có văn bản nào kèm tệp thì bỏ qua"
    echo "       8. trang nào có băng chuyển ảnh, băng tiêu đề đầu trang hay danh sách bài đơn giản: xem lại màu và chữ. Màu đã chọn ở «Bộ màu» từ trước nay mới hiện trên tấm không có ảnh, kiểu căn và trang trí của tiêu đề danh sách cũng vậy; không ưng thì chọn lại trong trình dựng. Khối chưa chọn gì thì như cũ (đổi ở bản này)"
    echo "       9. chủ website mở Cài đặt, «Giao diện website»: màu thương hiệu đúng màu đang dùng, mật độ «Vừa», góc «Bo nhẹ», hiệu ứng chuyển động đang bật; đổi thử thì khung xem trước đổi theo; thoát ra không lưu thì website như cũ (mới ở bản này)"
    echo "       10. trong trình dựng của một trang nháp có khối số liệu hoặc bảng giá: bấm vào con số ngay trên trang, gõ số khác, Enter: số mới còn đó sau khi lưu và tải lại (mới ở bản này)"
    echo "       11. nhân sự nền tảng có quyền sửa giá mở «Giá & bán hàng», thẻ «Tên theo ngôn ngữ»: trang mở được, có nút «Dịch bằng AI … ô còn trống» hoặc «Không còn ô trống». Đừng bấm thử nếu chưa muốn dùng: mỗi lần bấm là tốn tiền ngay (mới ở bản này)"
    echo "     Sau ít nhất một ngày, xem lượt đọc của các công cụ AI đã được đếm chưa: bảng của lệnh này nêu tên từng công cụ (đầu tháng thì đổi 1 thành 2 để thấy cả tháng trước); vẫn ghi «nothing counted» thì nhắn AI:"
    echo "       docker exec ${PREFIX}app php artisan ai-reads:report --months=1"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; riêng dòng «$REL_DNS_MSG» thường do máy chủ tên miền không trả lời, không phải do bản này; dòng «$REL_READS_MSG» chỉ là thiếu một số đếm, trang vẫn tới người đọc):"
    for s in "${REL_LINES[@]}"; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (trước khi lên: $(rel_logged_before "$s"), lúc này: $(rel_logged "$s"))"
    done
    echo "     Đang tắt, chờ anh quyết mới bật: khách tự đặt đơn thanh toán, AI viết bài, AI viết lại đoạn văn, AI soát chữ, AI học văn phong, kết nối Claude Code, chỉ xem khi gói không có tính năng."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 5d285c37 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; ba migration của sổ AI ở lại. Lượt dịch nội dung gói đã gọi vẫn còn trong sổ: nhật ký AI của nhân sự ghi «—» ở cột website, chi phí vẫn nằm trong tổng của tháng."
    note "Mục «Thư viện tài liệu» lại hiện như mục bài viết thường, không có tệp; tệp, màu, mật độ, góc và lựa chọn chuyển động đã lưu vẫn còn nguyên. Thông báo «chưa đăng vì chưa có tệp» viết trong lúc chạy bản mới sẽ hiện một mã chữ thay cho câu."
    note "Từ lúc tệp đổi về tới lúc nạp lại vừa rồi, vài trang hoặc lần lưu có thể đã báo lỗi: làm lại là được."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút. Lùi xa hơn 5d285c37 thì đọc đầu các tệp khai báo của những bản đó trước."
    note "Lên lại: chạy dòng tmux với $forward."
}
