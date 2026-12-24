# Release file: prod 8c2b5dc5 → 6e88b3d4 (main on 25/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/8c2b5dc5-6e88b3d4.sh
# Range (`git log 8c2b5dc5..6e88b3d4`):
#
# Migrations, seven, all before the new code, each in one transaction that gives up after 5 s of waiting for a lock:
#   2141, two: one column on `billing_checkout_lines`, promotion_discount_vnd, 0 for every row and without a rewrite, a check
#     on it, and a guard at commit: what a promotion takes off an order's lines is what its use records. The second only
#     reads the older lines against that check. The old code writes its lines as before: 0 passes both. Locks the
#     order lines, reads too, and the uses of promotions against writing, for an instant.
#   2143 `platform_notifications`, empty: the notices of the platform's own staff. No row security and no site_id, on
#     purpose: it belongs to the platform, not to a website. app_user adds, reads and deletes, and changes only read_at.
#     Locks users for a moment (reads go on). Nothing in this range writes a row yet.
#   2155 one column on `user_passkeys`, is_first_factor, false for every row and without a rewrite of the table. The old
#     code never names it. Locks that table alone, reads too, for an instant.
#   2171 `platform_invitations`, empty: who is invited to the platform's staff. No row security and no site_id, for the
#     same reason. app_user adds, reads and deletes, and changes ten named columns, never the address invited.
#     Locks users for a moment (reads go on).
#   2172 marks rows of the activity log, see below. No column changes.
#   2174 `page_view_daily`, empty: page views per website and day. A website's table: site_id, row security on and
#     forced, one policy. Its rows go with the website. Locks sites for a moment (reads go on).
#   The old code runs with each of them there. PgBouncer restarts (about 3 s) after the first 2141, 2143, 2155, 2171 and 2174, and once
#   more in step 7.
#
# The mark (approved by the owner for exactly four rows). A row of the activity log which the platform's staff wrote on a
#   website says so itself from now on: `by_platform: true` in its details. The website's own log then names the platform,
#   the platform's log still names the person. What this file holds to:
#   - Steps 0 and 3 count the rows with the condition of 2172. Not exactly four: stop, before the first migration.
#   - Step 4 looks once more before its first migration: the same four, and no older row beside them.
#   - Step 3 keeps, in the state folder: the time, the four ids, a fingerprint of the four without the mark, and a
#     fingerprint of every other row older than ten minutes.
#   - Steps 4 and 8 compare: the four are marked, are otherwise the same and still lead to a person; no other row of that
#     age changed and none is missing.
#   - What the staff does while the release runs: before 2172 it is marked by 2172 itself, by the same rule; after it and
#     before the reload, by `audit:mark-staff-rows --since=<the time kept in step 3>` in step 7. A second count must be 0.
#     That time is written once, when step 3 passes, so a resume from any later step uses the same one.
#   - The command takes a time at most seven days back: step 5 stops while the old code still serves when six have passed.
#   Until that command has run, a minute or two after the reload, a website's log names the person on such rows.
#   The log of this run shows ids and counts only.
#
# Schedule, five jobs more. None finds anything to delete at first:
#   page-views:flush every 5 minutes · page-views:prune 07:00 VN (400 days) · platform-notifications:prune 07:00 VN (90 days)
#   · staff:prune-invitations 10:55 VN (90 days after the end of an invitation)
#   · storage:notify-near-limit 04:35 VN: tells the people of a website that has used 80 % or 95 % of its storage, once per
#     mark, in the bell and by mail as each has chosen. Only those who may both change its settings and open its library.
#     The first run tells every website past a mark already: step 0 prints how many.
# A nightly job that goes through the websites now goes on after a fault in one of them, reports it once, and ends with
#   exit code 1. A scheduled background job that fails is now counted and logged. Database faults are now grouped by the
#   line of our own code, so a fault known before may be reported once more as new.
# A request that ends in a fault keeps nothing it wrote, a sign-in made in it included. Refused tries stay in the log.
# Pages: a form that could not be sent asks for its file again. This is a stylesheet and a view: the build of step 6 and the
#   purge of every website at the end of the reload in step 7 cover it.
# A website whose plan has the trial line now shows it in its footer (step 0 prints how many). The platform's ad block needs
#   an address: SIGNUP_TRIAL_AD_URL is not set and sign-up is closed (step 0 stops when it is open), so none shows.
#   SIGNUP_TRIAL_AD_ENABLED keeps its default.
# The mail about a changed sign-in address has a button «Không phải tôi», open 72 hours, which gives the earlier address
#   back. A mail queued by the old code goes out without it. That page and the new-password page of a website now open from
#   any network address, and while the website is paused, suspended or closed otherwise. The other pages of its admin keep
#   their rules (on a paused trial the sign-in, forgotten-password and code pages were open before, and still are).
# A customer who pays for a further website: the server part, behind billing.checkout_enabled. Step 0 stops when that switch
#   is on, or when a website, one in the trash too, is not on its customer's plan (0 of both today). One rule does not ask the
#   switch: a website whose own paid plan ends goes to the free plan when its customer has more websites than the plan
#   allows. There is no subscription today.
# A promotion code on an order: the server part. No screen or caller passes a code yet.
# What a website shows can follow its plan as well (tenancy.writes_by_plan, false in the code): off, no page changes and no
#   query is added.
# The cookie notice: its words are the ones on prod, so no visitor is asked again. New: a line when a choice could not be
#   saved, and a refusal is kept.
# New read-only page «Gói & mức dùng»; staff may open a website again whose trial was paused. The list of «Văn bản» shows
#   only where a plan has that section: none has it until `cms:open-legal-documents` runs, which this file does not.
# The platform's name, tagline and support channels are read in one place (platform_settings, group `brand`), and the console
#   has the screen «Thông tin» for them. Nothing is stored there today: every page and mail shows what the server's
#   configuration says, as before. «Hướng dẫn» in the admin ends with the support channels that are set.
# A tab of a website's admin left open stops working once its website is paused, suspended or closed; an owner
#   or administrator who loads a page of a paused trial's admin opens it again where the trial's rules allow it, as before.
#   Every website is open today.
# A text of a page that is off the website, once rewritten, stays off when the page comes back, until it is published itself
#   or the page goes live at a time set for it.
# Staff may put a website on the free plan back on its customer's paid plan, and an import can take in the pictures of an old
#   WordPress website: the server parts. No screen, command or schedule calls either yet.
# In the code, switched off: writing a post with AI (bs-ai.write_post.enabled, false without its .env name), a passkey in place of the password and its
#   screens (step 0 stops when a stored setting turns it on), sign-up and its Google button, and refusing to publish a page with errors (cms.publish_check.enforce is false:
#   the builder lists them, nothing is refused). From this release a website's owner or the
#   super admin can turn the passkey on for the website, in its advanced settings, and the super admin for the platform, in
#   its sign-in security settings. A sign-in with a passkey left open during the reload is asked for again.
# Rights: the staff screen uses a right that super_admin already had. The engine runs no rbac:sync.
# Packages: no change in composer.lock or pnpm-lock.yaml.
# Restarts in step 7, all by the engine: workers, Horizon, scheduler, PgBouncer. From step 5 until Horizon restarts an old
#   worker could not run the two new kinds of mail, StorageNearLimitNotification and PlatformStaffInvitationNotification.
#   Nothing queues them then: the first comes at 04:35, the second from a screen the old workers do not have.
#
# One-offs: the mark above and nothing else. Still not run: `notifications:search-text --all`, the new edition of the AI
#   writing guide, `cms:open-legal-documents`.
# Rollback to 8c2b5dc5 (code only; tables, columns and marks stay) is safe at any time:
#   - The old code does not read the mark: it goes by who is on the staff at that moment, as before. Rows written after a
#     rollback carry no mark; going up again marks them in step 7, because the rollback makes that step due again, for six days from step 3.
#     After that this file does not go up again (step 5 stops): a new release file is needed.
#   - The two new kinds of mail still queued fail in Horizon and are listed there. A notice «storage is full» already in the
#     bell shows its key instead of a sentence. An invitation's link answers «not found» until the release goes up again, and so does the
#     button «Không phải tôi» of a mail already sent.
#   - The guard on order lines stays: the old code writes 0 there and records no use of a promotion, so it never meets it.
#   - is_first_factor stays as it is and the old code reads it nowhere; a switch turned on meanwhile does nothing there.
#     Before the release goes up again after a rollback, every mark goes back to false (a write the owner approves), and
#     step 5 stops until it is so. A passkey then replaces the password again only after its member has signed in with the
#     password and used that passkey at step two. Signing in with a password does not change.
#   - A name or support channel saved in «Thông tin» stays stored, and the old code shows the server's configuration again
#     until the release goes up once more.
#   - Page views waiting in Valkey are
#     added up when the release goes up again. The five new jobs rest.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:20, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs).
#
# After the release. Step 8 checks: the three tables, the policy, the two columns, the guard, the mark, the session cookie, the new build
#   on both sign-in pages, a page only the new code has, the content security header, Horizon, the app log. People check
#   (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=8c2b5dc5f94b708444df7c0a80cca0594d563c4d
TARGET=6e88b3d4b4aedf75f7bc03342c1a625e0b508a3c
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
# data: only database/page-templates/README.md, a text for people; no template changes and nothing is loaded
DECLARED=(data migration schedule)
REL_MARKING=2172_01_01_000000_mark_what_the_platforms_staff_did_on_websites
REL_VALIDATING=2141_01_01_000100_validate_promotion_discount_of_billing_checkout_lines
MIGRATIONS=(
    2141_01_01_000000_add_promotion_discount_to_billing_checkout_lines
    "$REL_VALIDATING"
    2143_01_01_000000_create_platform_notifications_table
    2155_01_01_000000_add_is_first_factor_to_user_passkeys
    2171_01_01_000000_create_platform_invitations_table
    "$REL_MARKING"
    2174_01_01_000000_create_page_view_daily_table
)
declare -gA MIG_OK=(
    [2141_01_01_000000_add_promotion_discount_to_billing_checkout_lines]="one transaction, lock_timeout 5 s: one whole-number column with a constant default, so no rewrite; a check added without reading the rows; one function and two triggers that look at commit; no row written"
    [$REL_VALIDATING]="one transaction, lock_timeout 5 s: reads the older order lines once against that check, reads and writes go on; no row written"
    [2143_01_01_000000_create_platform_notifications_table]="one transaction, lock_timeout 5 s: one empty table with its keys, a check and three indexes; every right of app_user taken back, then the ones it needs given; no row written"
    [2155_01_01_000000_add_is_first_factor_to_user_passkeys]="one transaction, lock_timeout 5 s: one boolean column with a constant default, so no rewrite of the table; the old code never names it"
    [2171_01_01_000000_create_platform_invitations_table]="one transaction, lock_timeout 5 s: one empty table with its keys, checks and indexes; every right of app_user taken back, then the ones it needs given; no row written"
    [$REL_MARKING]="one transaction, lock_timeout 5 s: one UPDATE that adds a key to the details of the four rows the owner approved; steps 0 and 3 stop on any other number, steps 4 and 8 prove that nothing else changed"
    [2174_01_01_000000_create_page_view_daily_table]="one transaction, lock_timeout 5 s: one empty table with its keys, row security on and forced with its policy, and the rights of app_user; no row written"
)
declare -gA PGB_SKIP=(
    [$REL_VALIDATING]="proves a check on rows, no column: no prepared plan changes its result type"
    [$REL_MARKING]="changes values in rows, no column: no prepared plan changes its result type"
)
SCHEMA_REMOVED_NONE="2141 proves the check it has just added, 2171 sets the type of a column of the table it has just created, 2174 drops a policy of its own table before creating it: nothing that was there before the release goes"
SCHEDULE_ADDED=(page-views:flush page-views:prune platform-notifications:prune staff:prune-invitations storage:notify-near-limit)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(SIGNUP_TRIAL_AD_ENABLED SIGNUP_TRIAL_AD_URL AI_WRITE_POST_ENABLED AI_WRITE_POST_PROVIDER AI_WRITE_POST_MODEL AI_WRITE_POST_TIMEOUT AI_WRITE_POST_BUDGET AI_WRITE_POST_REPAIR AI_WRITE_POST_MAX_TOKENS AI_WRITE_POST_CONCURRENT AI_WRITE_POST_PLATFORM)
ONEOFFS=(staff_rows)

# a name this range adds to the admin's script: it proves the new build
REL_MARK=schemeAuto
BUILD_MARKERS=("resources/js/app.js $REL_MARK" "resources/css/admin-builder.css pb-libgrp")
BUILD_DYNAMIC=()

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 8c2b5dc5; cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what the migrations create, when it is there already
REL_THERE_SQL="select coalesce(string_agg(x.name, ' ' order by x.name), 'none') from (
    select n as name from unnest(array['platform_notifications', 'platform_invitations', 'page_view_daily']) n where to_regclass('public.' || n) is not null
    union all select 'user_passkeys.' || a.attname from pg_attribute a where a.attrelid = 'public.user_passkeys'::regclass and a.attname = 'is_first_factor' and not a.attisdropped
    union all select 'billing_checkout_lines.' || a.attname from pg_attribute a where a.attrelid = 'public.billing_checkout_lines'::regclass and a.attname = 'promotion_discount_vnd' and not a.attisdropped
    union all select 'billing_promotion_discount_guard()' where to_regprocedure('public.billing_promotion_discount_guard()') is not null) x"
# the policy of page_view_daily: name, commands (* all), permissive | the same rule for reading and for writing | the rule
REL_POLICY_SQL="select coalesce((select string_agg(p.polname || ' ' || p.polcmd::text || p.polpermissive::int || '|' || coalesce((pg_get_expr(p.polqual, p.polrelid) = pg_get_expr(p.polwithcheck, p.polrelid))::int::text, '-') || '|' || coalesce(pg_get_expr(p.polqual, p.polrelid), 'none'), ' ; ' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.page_view_daily')), 'none')"
REL_POLICY_WANT="page_view_daily_site_isolation *1|1|(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)"
# the guard on a promotion's discount: its two triggers, on, asked at commit (deferrable, deferred at first) | the function runs with
# the rights of who writes, its search path fixed | the check is proven for every row
REL_PROMO_SQL="select coalesce((select string_agg(t.tgrelid::regclass || ' ' || t.tgenabled::text || t.tgdeferrable::int || t.tginitdeferred::int, ' ; ' order by t.tgname) from pg_trigger t where not t.tgisinternal and t.tgfoid = to_regprocedure('public.billing_promotion_discount_guard()')), 'none') || '|' || coalesce((select p.prosecdef::int || ' ' || array_to_string(p.proconfig, ',') from pg_proc p where p.oid = to_regprocedure('public.billing_promotion_discount_guard()')), 'none') || '|' || coalesce((select c.convalidated::int::text from pg_constraint c where c.conrelid = 'public.billing_checkout_lines'::regclass and c.conname = 'billing_checkout_lines_promotion_discount_check'), 'none')"
REL_PROMO_WANT='billing_checkout_lines O11 ; billing_promotion_redemptions O11|0 search_path=pg_catalog, pg_temp|1'
# a stored setting that lets a passkey stand in for the password, on the console or on a website
REL_PASSKEY_SQL="select (select count(*) from platform_settings where group_name = 'security' and key = 'passkey_first' and value ->> 'enabled' = 'true') + (select count(*) from site_settings where group_name = 'admin_access' and key = 'passkey_first' and value ->> 'enabled' = 'true')"
# the stored switch that lets customers open a payment themselves; websites on another plan than their customer's
REL_CHECKOUT_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled' and value = 'true'::jsonb"
REL_APART_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is distinct from t.plan_id"
# the rows 2172 marks: its own condition, word for word
REL_STAFF_WHERE="site_id IS NOT NULL
              AND impersonator_id IS NULL
              AND action NOT LIKE 'support.%'
              AND actor_id IN (
                  SELECT held.model_id
                  FROM model_has_roles held
                  JOIN roles ON roles.id = held.role_id AND roles.deleted_at IS NULL
                  WHERE held.site_id = 0 AND held.model_type = 'App\Modules\Identity\Models\User' AND roles.name IN ('super_admin', 'support', 'billing')
              )"
REL_STAFF_ROWS=4   # what the owner approved; another number is his to decide, never to be changed here to make it pass
# open websites: their use of storage as the notice counts it (media and content), in shares of the plan's room, and
# whether the plan (or the website's own value) grants the trial line
REL_SITES_SQL="select count(*) filter (where u.room > 0 and u.used >= u.room * 0.8) || ' ' || count(*) filter (where u.room > 0 and u.used >= u.room * 0.95) || ' ' || count(*) filter (where u.line) from (
    select coalesce((select sum(c.value) from site_counters c where c.site_id = s.id and c.subject_id = 0 and c.metric in ('media.bytes', 'entries.bytes', 'products.bytes', 'leads.bytes')), 0) as used,
        coalesce((select f.value #>> '{}' from site_features f where f.site_id = s.id and f.feature_key = 'media.storage_mb'), (select p.value #>> '{}' from plan_features p where p.plan_id = coalesce(s.plan_id, t.plan_id) and p.feature_key = 'media.storage_mb'), '500')::numeric * 1048576 as room,
        coalesce((select f.value #>> '{}' from site_features f where f.site_id = s.id and f.feature_key = 'trial.footer_notice'), (select p.value #>> '{}' from plan_features p where p.plan_id = coalesce(s.plan_id, t.plan_id) and p.feature_key = 'trial.footer_notice'), 'false') = 'true' as line
    from sites s join tenants t on t.id = s.tenant_id where s.status = 'active' and s.deleted_at is null) u"

# ----------------------------------------------------------------------------------------------------- helpers
# A value that comes from a function that can stop is always assigned first: inside another command's argument the stop
# would end the "$(…)" only, and the run would go on with an empty value.
rel_is() { # rel_is <label> <sql> <wanted>
    local got
    got=$(q "$2") || die "$1: không đọc được cơ sở dữ liệu"
    expect "$1" "$got" "$3"
}
rel_count() { # rel_count <what> <sql>: one number; anything else stops
    local got
    got=$(q "$2") || die "không đếm được $1"
    [[ "$got" =~ ^[0-9]+$ ]] || die "không đếm được $1 (nhận '$got')"
    echo "$got"
}
rel_column() { # rel_column <table> <column> <wanted>: type, never empty, default, app_user may read, add and change it
    rel_is "cột $1.$2: kiểu, không để trống, mặc định, quyền đọc, thêm, sửa của app_user (1 có, 0 không)" "select coalesce((select format_type(a.atttypid, a.atttypmod) || ' ' || a.attnotnull::int || ' ' || coalesce(pg_get_expr(d.adbin, d.adrelid), 'none') || ' ' || has_column_privilege('app_user', a.attrelid, a.attnum, 'SELECT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'INSERT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'UPDATE')::int from pg_attribute a left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum where a.attrelid = 'public.$1'::regclass and a.attname = '$2' and not a.attisdropped), 'none')" "$3"
}
rel_table() { # rel_table <table> <wanted>: row security on, forced | owned by a role that row security does not hold (the
    # migrating one), not app_user | what app_user may do on the whole table | the columns it may update | rights of PUBLIC,
    # on the table or a column | constraints validated/all | indexes valid/all | columns
    rel_is "bảng $1: RLS bật+buộc | chủ là vai trò quản trị | quyền của app_user | cột app_user được sửa | quyền của PUBLIC | ràng buộc đã kiểm | chỉ mục hợp lệ | số cột" "select coalesce((select c.relrowsecurity::int::text || c.relforcerowsecurity::int
    || '|' || (select (r.rolsuper or r.rolbypassrls)::int from pg_roles r where r.oid = c.relowner)
    || '|' || coalesce((select string_agg(a.privilege_type, ',' order by a.privilege_type) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = to_regrole('app_user')), 'none')
    || '|' || coalesce((select string_agg(t.attname || case when a.privilege_type = 'UPDATE' then '' else ':' || a.privilege_type end, ',' order by t.attnum) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = to_regrole('app_user')), 'none')
    || '|' || ((select count(*) from aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a where a.grantee = 0) + (select count(*) from pg_attribute t, aclexplode(t.attacl) a where t.attrelid = c.oid and a.grantee = 0))
    || '|' || (select count(*) filter (where k.convalidated) || '/' || count(*) from pg_constraint k where k.conrelid = c.oid and k.contype <> 'n')
    || '|' || (select count(*) filter (where x.indisvalid and x.indisready and x.indislive) || '/' || count(*) from pg_index x where x.indrelid = c.oid)
    || '|' || (select count(*) from pg_attribute t where t.attrelid = c.oid and t.attnum > 0 and not t.attisdropped)
    from pg_class c where c.oid = to_regclass('public.$1')), 'none')" "$2"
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

# ---- the mark on the activity log. $STATE/rel-log, written once when step 3 passes: the time (UTC) | the four ids | the
# time before which every other row is compared | what rel_four and rel_others said then
rel_kept() { # rel_kept <line>
    local s
    s=$(sed -n "$1p" "$STATE/rel-log") || s=
    [ -n "$s" ] || die "không còn số liệu nhật ký hoạt động mà bước 3 đã giữ ($STATE/rel-log): không chứng minh được bốn dòng đã đánh dấu còn nguyên. Nhắn AI: so với bản sao lưu của bước 2"
    echo "$s"
}
rel_four() { # rel_four <ids>: "<rows> <rows that lead to a person with a name> <fingerprint of all they hold, the mark left out>"
    # a detail that is no object holds nothing and becomes one with the mark: both read as empty here
    q "select count(*) || ' ' || count(*) filter (where exists (select 1 from users u where u.id = a.actor_id and btrim(u.name) <> '')) || ' ' || coalesce(md5(string_agg((to_jsonb(a) - 'meta')::text || case when jsonb_typeof(a.meta) = 'object' then (a.meta - 'by_platform')::text else '{}' end, ' ' order by a.id)), 'none') from audit_logs a where a.id in ($1)"
}
rel_others() { # rel_others <ids> <time>: "<rows> <fingerprint>" of every other row written before that time
    q "select count(*) || ' ' || coalesce(md5(string_agg(md5(a::text), '' order by a.id, a.created_at)), 'none') from audit_logs a where a.created_at < '$2' and a.id not in ($1)"
}
rel_staff_count() { # steps 0 and 3: exactly the rows the owner approved, and marking them loses nothing
    local n
    n=$(rel_count "dòng nhật ký sẽ được đánh dấu" "select count(*) from audit_logs where $REL_STAFF_WHERE") || die "không đếm được dòng nhật ký sẽ được đánh dấu"
    [ "$n" = "$REL_STAFF_ROWS" ] || die "$n dòng nhật ký hoạt động sẽ được đánh dấu «nền tảng làm», trong khi anh đã duyệt đúng $REL_STAFF_ROWS dòng. Chưa đổi gì trong cơ sở dữ liệu, website vẫn chạy bản cũ. Nhắn AI: xem các dòng khác đi là gì; anh duyệt con số mới thì AI làm tệp khai báo mới"
    echo "OK   đúng $n dòng nhật ký hoạt động sẽ được đánh dấu, như anh đã duyệt"
    rel_is "các dòng đó: chi tiết là đối tượng hoặc rỗng (đánh dấu không mất gì) | đã có dấu từ trước" "select count(*) filter (where jsonb_typeof(meta) = 'object' or meta = '[]'::jsonb) || '|' || count(*) filter (where meta ? 'by_platform') from audit_logs where $REL_STAFF_WHERE" "$REL_STAFF_ROWS|0"
}
rel_keep_log() { # step 3 only
    local since ids cut four others
    since=$(date -u +%FT%TZ)
    ids=$(q "select string_agg(id::text, ',' order by id) from audit_logs where $REL_STAFF_WHERE") || die "không đọc được số của các dòng nhật ký"
    [[ "$ids" =~ ^[0-9]+(,[0-9]+){$((REL_STAFF_ROWS - 1))}$ ]] || die "danh sách dòng nhật ký vừa đổi trong lúc đọc. Chưa đổi gì. Chạy lại từ bước này"
    # an open transaction may still add a row with an earlier time; step 3 has just refused one older than a minute
    cut=$(q "select to_char((now() - interval '10 minutes') at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')") || die "không đọc được giờ của cơ sở dữ liệu"
    four=$(rel_four "$ids") || die "không đọc được bốn dòng nhật ký"
    [[ "$four" =~ ^$REL_STAFF_ROWS\ $REL_STAFF_ROWS\ [0-9a-f]{32}$ ]] || die "các dòng nhật ký sẽ đánh dấu không còn dẫn tới đủ người có tên (nhận '${four% *}', cần '$REL_STAFF_ROWS $REL_STAFF_ROWS'). Chưa đổi gì, website vẫn chạy bản cũ. Nhắn AI"
    others=$(rel_others "$ids" "$cut") || die "không đọc được các dòng nhật ký khác"
    [[ "$others" =~ ^[0-9]+\ ([0-9a-f]{32}|none)$ ]] || die "không lấy được dấu vân tay của các dòng nhật ký khác"
    printf '%s\n' "$since" "$ids" "$cut" "$four" "$others" > "$STATE/rel-log.new"
    mv -f "$STATE/rel-log.new" "$STATE/rel-log"
    echo "OK   đã giữ giờ bắt đầu ($since), số của các dòng ($ids) và dấu vân tay của ${others% *} dòng khác"
}
rel_log_proof() { # after 2172, as often as asked: the four carry the mark and nothing else of the log changed
    local ids cut four others got
    ids=$(rel_kept 2) || die "thiếu số của các dòng đã đánh dấu"
    cut=$(rel_kept 3) || die "thiếu mốc giờ so nhật ký"
    four=$(rel_kept 4) || die "thiếu dấu vân tay của các dòng đã đánh dấu"
    others=$(rel_kept 5) || die "thiếu dấu vân tay của các dòng khác"
    rel_is "dòng nhật ký $ids đã có dấu «nền tảng làm»" "select count(*) from audit_logs where id in ($ids) and meta -> 'by_platform' = 'true'::jsonb" "$REL_STAFF_ROWS"
    got=$(rel_four "$ids") || die "không đọc lại được các dòng đã đánh dấu"
    expect "các dòng đó, ngoài dấu: số dòng, số dòng còn dẫn tới người làm, dấu vân tay" "$got" "$four"
    got=$(rel_others "$ids" "$cut") || die "không đọc lại được các dòng nhật ký khác"
    expect "mọi dòng nhật ký khác có trước $cut: số dòng, dấu vân tay" "$got" "$others"
}
oneoff_staff_rows() { # rows the staff wrote after 2172 while the old workers still served. Through the service that runs
    # the migrations: the web containers may only add to this log
    local since out n
    since=$(rel_kept 1) || die "không còn giờ bắt đầu của bản này"
    case "$1" in
        preview)
            out=$(ops php artisan audit:mark-staff-rows --since="$since" --dry-run 2>&1) || die "không đếm được dòng nhật ký chưa đánh dấu từ $since: $(tail -n 2 <<<"$out"). Code mới đang chạy, trang vẫn mở; tới khi làm xong bước này, nhật ký của website có thể ghi tên người của nền tảng ở vài dòng. Nhắn AI"
            n=$(tr -d '\r' <<<"$out" | sed -nE '/^ *Rows to mark:/,$ s/^ *([0-9]+) *$/\1/p' | tail -n 1)
            [ -n "$n" ] || die "audit:mark-staff-rows --dry-run không in số dòng"
            echo "$n" ;;
        apply)
            out=$(ops php artisan audit:mark-staff-rows --since="$since" 2>&1) || die "chưa đánh dấu được dòng nhật ký từ $since: $(tail -n 2 <<<"$out"). Chạy lại từ bước này được. Nhắn AI"
            n=$(tr -d '\r' <<<"$out" | sed -nE 's/^ *Marked ([0-9]+) row\(s\)\. *$/\1/p')
            [ -n "$n" ] || die "audit:mark-staff-rows không in số dòng đã đánh dấu"
            echo "OK   đã đánh dấu thêm $n dòng nhật ký ghi trong lúc phát hành (xem trước: $2)" ;;
        verify) rel_log_proof ;;
    esac
}

# ------------------------------------------------------------------------------------------------------- hooks
rel_marking_guard() { # before step 4: step 3 counted, but a stop in between may have lasted; the count holds until 2172 ran
    local n s since ids
    n=$(rel_count "migration $REL_MARKING đã chạy" "select count(*) from migrations where migration = '$REL_MARKING'") || die "không đọc được bảng migrations"
    [ "$n" = 0 ] || return 0
    since=$(rel_kept 1) || die "không còn giờ bắt đầu của bản này"
    ids=$(rel_kept 2) || die "thiếu số của các dòng sẽ đánh dấu"
    s=$(q "select count(*) filter (where id in ($ids)) || ' ' || count(*) filter (where id not in ($ids) and created_at < '$since') || ' ' || count(*) filter (where id not in ($ids) and created_at >= '$since') from audit_logs where $REL_STAFF_WHERE") || die "không đếm lại được dòng nhật ký sẽ đánh dấu"
    [[ "$s" =~ ^$REL_STAFF_ROWS\ 0\ ([0-9]+)$ ]] || die "các dòng nhật ký sẽ đánh dấu không còn đúng $REL_STAFF_ROWS dòng anh đã duyệt (dòng đã duyệt | dòng cũ khác | dòng mới = $s): từ bước 3 tới giờ có người vào hay rời nhóm nhân sự nền tảng. Chưa đánh dấu dòng nào, website vẫn chạy bản cũ. Nhắn AI"
    echo "OK   vẫn đúng $REL_STAFF_ROWS dòng đã duyệt; dòng nhân sự nền tảng ghi từ lúc bắt đầu, sẽ đánh dấu cùng lúc: ${BASH_REMATCH[1]}"
}
release_guard() { # lines in the plan; then before step 4, and before step 5 while the old code is still there
    local since
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Dữ liệu được sửa: đúng $REL_STAFF_ROWS dòng nhật ký hoạt động nhận thêm một dấu, đếm trước migration đầu tiên; khác số đó thì dừng"
        note "Từ bước 5 tới lúc nạp lại ở bước 7: worker cũ vẽ tiếp giao diện cũ; chỉ còn một hai giây ngay trước lúc nạp lại trang có thể lỗi"
        note "!! Không chạy lúc 03:10–05:20, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    if [ "$CUR" = 4 ] && [ -s "$STATE/s3-ok" ]; then rel_marking_guard; return 0; fi   # without step 3, step 4 stops by itself
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    # a mark counts only when the new code has kept it all along: none on the way up, and none again after a rollback
    rel_is "không khoá đăng nhập nào được đánh dấu thay mật khẩu (có số khác 0 sau khi lùi bản: đưa cột is_first_factor về false trước)" "select count(*) from user_passkeys where is_first_factor" "0"
    # proves that step 7 can still mark what was written since step 3: the command refuses a time over seven days back
    since=$(rel_kept 1) || die "không còn giờ bắt đầu của bản này"
    since=$(( ($(date +%s) - $(date -d "$since" +%s)) / 3600 ))
    [ "$since" -lt 144 ] || die "bước 3 đã qua $since giờ, quá 6 ngày: bước 7 sẽ không đánh dấu hết được các dòng nhật ký ghi từ đó. Website vẫn chạy bản cũ và chạy đủ. Nhắn AI: làm tệp khai báo mới"
    echo "OK   bước 3 mới qua $since giờ: bước 7 còn đánh dấu được mọi dòng nhật ký ghi từ đó"
}

rel_nothing_there() { # IF NOT EXISTS would keep a table or a column of the same name, whatever its shape
    rel_is "chưa có bảng hay cột nào mà bản này tạo" "$REL_THERE_SQL" "none"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n s
    # a resume from step 0 after the migrations finds their work there: step 3 passed on its absence, and on the four rows
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu» và đếm dòng nhật ký: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; rel_staff_count; fi
    # proves that nobody signs in with a passkey alone from the reload on: only a stored `true` turns that on
    n=$(rel_count "công tắc đăng nhập chỉ bằng passkey" "$REL_PASSKEY_SQL") || die "không đọc được công tắc đăng nhập chỉ bằng passkey"
    [ "$n" = 0 ] || die "công tắc cho đăng nhập chỉ bằng passkey đang BẬT ở $n nơi, trong khi bản này được duyệt cho lúc nó tắt. Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: tìm ai đã ghi cài đặt đó; anh quyết tắt rồi chạy lại từ bước 0, hay làm tệp khai báo cho lúc nó bật"
    echo "OK   đăng nhập chỉ bằng passkey đang tắt ở mọi nơi"
    # proves that sign-up with Google and the ad block on trial websites stay unseen: both follow this switch
    s=$(rel_config signup.enabled) || die "không đọc được signup.enabled"
    [ "$s" = false ] || die "khách tự đăng ký (signup.enabled) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt: khi mở, trang đăng ký có thêm nút Google và website dùng thử có thể hiện quảng cáo của nền tảng. Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: anh quyết đóng đăng ký rồi chạy lại từ bước 0, hay làm tệp khai báo cho lúc nó mở"
    echo "OK   khách tự đăng ký đang đóng (signup.enabled = false)"
    # proves that no further website waiting for its payment can be made, and that the new rule on such websites finds none
    n=$(rel_count "công tắc khách tự thanh toán" "$REL_CHECKOUT_SQL") || die "không đọc được công tắc khách tự thanh toán"
    [ "$n" = 0 ] || die "công tắc cho khách tự thanh toán đang BẬT, trong khi bản này được duyệt cho lúc nó tắt. Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: anh quyết tắt rồi chạy lại từ bước 0, hay làm tệp khai báo cho lúc nó bật"
    echo "OK   khách tự thanh toán đang tắt"
    n=$(rel_count "website có gói khác gói của khách" "$REL_APART_SQL") || die "không đếm được website có gói khác gói của khách"
    [ "$n" = 0 ] || die "$n website có gói khác gói của khách, trong khi bản này được duyệt cho lúc không có website nào như vậy: bản mới coi website ở gói miễn phí là đang chờ thanh toán. Website vẫn chạy bản cũ, chưa đổi gì. Nhắn AI: chạy tenancy:backfill-site-plans --dry-run và xem các website đó"
    echo "OK   mọi website đang theo đúng gói của khách"
    s=$(q "$REL_SITES_SQL") || die "không đếm được website theo dung lượng và gói dùng thử"
    [[ "$s" =~ ^([0-9]+)\ ([0-9]+)\ ([0-9]+)$ ]] || die "không đếm được website theo dung lượng và gói dùng thử (nhận '$s')"
    note "website đã dùng từ 80% dung lượng: ${BASH_REMATCH[1]} (trong đó từ 95%: ${BASH_REMATCH[2]}): 04:35 sáng tới, người quản lý của các website này nhận một thông báo, trong chuông và qua thư nếu họ để bật"
    note "website có dòng dùng thử ở chân trang từ bản này: ${BASH_REMATCH[3]}"
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_check() { # step 3, after the dump, right before the first migration
    rel_nothing_there
    rel_staff_count
    rel_keep_log
}

release_schema() { # what the migrations leave: step 4, right after them (old code serving), and again in the smoke
    # the first two carry no row security on purpose: they are the platform's, no website's
    rel_table platform_notifications '00|1|DELETE,INSERT,SELECT|read_at|0|4/4|5/5|7'
    rel_table platform_invitations '00|1|DELETE,INSERT,SELECT|name,role,token_hash,invited_by,expires_at,sent_at,accepted_at,accepted_user_id,revoked_at,updated_at|0|8/8|6/6|14'
    rel_is "app_user thêm được dòng vào platform_notifications và platform_invitations (quyền trên bộ đếm số)" "select has_sequence_privilege('app_user', pg_get_serial_sequence('platform_notifications', 'id'), 'USAGE')::int || '|' || has_sequence_privilege('app_user', pg_get_serial_sequence('platform_invitations', 'id'), 'USAGE')::int" "1|1"
    rel_table page_view_daily '11|1|DELETE,INSERT,SELECT,UPDATE|none|0|4/4|2/2|5'
    rel_is "bảng page_view_daily chỉ cho thấy và ghi dòng của website đang mở" "$REL_POLICY_SQL" "$REL_POLICY_WANT"
    rel_column user_passkeys is_first_factor 'boolean 1 false 111'
    rel_column billing_checkout_lines promotion_discount_vnd 'bigint 1 0 110'
    rel_is "giảm giá khuyến mại trên dòng đơn: hai chốt kiểm lúc ghi xong | hàm của chốt | ràng buộc đã kiểm mọi dòng" "$REL_PROMO_SQL" "$REL_PROMO_WANT"
    rel_log_proof
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u
    release_schema
    # an old worker's last request may have ended after step 7 counted; a mark left out would name a person to a website
    n=$(oneoff_staff_rows preview) || die "không đếm lại được dòng nhật ký chưa đánh dấu"
    if [ "$n" != 0 ]; then
        rm -f "$STATE/oneoff-staff_rows"   # so that step 7 marks once more
        RESUME=7
        die "$n dòng nhật ký do nhân sự nền tảng ghi trên website chưa có dấu: nhật ký của website đó đang ghi tên người. Chạy lại từ bước 7 sẽ đánh dấu chúng"
    fi
    echo "OK   không dòng nhật ký nào của nhân sự nền tảng trên website còn thiếu dấu"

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
    # an address only the new code knows: a guest is sent to the sign-in, the old code answers 404
    s=$(curl -s -m 15 -o /dev/null -w '%{http_code}' "https://${REL_CONSOLE}/staff") || die "không gọi được https://${REL_CONSOLE}/staff"
    expect "https://${REL_CONSOLE}/staff, trang chỉ code mới có, đưa khách tới trang đăng nhập" "$s" "302"
    RESUME=
    # the content security header, one and in force, on a page a visitor gets
    s=$(curl -s -m 15 -I "https://${HOST}/") || die "không gọi được https://${HOST}/"
    s=$(tr -d '\r' <<<"$s" | grep -i '^content-security-policy:' || true)
    expect "trang chủ: số dòng Content-Security-Policy | số dòng mở đầu bằng default-src 'self'" "$(grep -c . <<<"$s" || true)|$(grep -ciE "^content-security-policy: *default-src 'self';" <<<"$s" || true)" "1|1"

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    s=$(q "select coalesce(string_agg(x.name || '=' || x.n, ' ' order by x.name), '0') from (select coalesce(payload::jsonb ->> 'displayName', '?') as name, count(*) as n from failed_jobs where failed_at >= '$(cat "$STATE/t7")' group by 1) x") || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc nạp lại (khác 0: nhắn AI xem trong Horizon): $s"

    # ---- the app log since the reload
    s=$(rel_config tenancy.assert) || die "không đọc được tenancy.assert"
    case "$s" in
        strict|sample) note "bộ kiểm giữ dữ liệu giữa các website tách riêng đang bật (tenancy.assert = $s)" ;;
        *) printf 'LƯU Ý bộ kiểm giữ dữ liệu giữa các website tách riêng có thể đang TẮT (tenancy.assert = %s): dòng kiểm nhật ký dưới đây không chứng minh gì. Nhắn AI.\n' "${s:-không đọc được}" ;;
    esac
    out=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    n=$(grep -acF -- "$REL_GUARD_MSG" <<<"$out" || true)
    if [ "$n" != 0 ]; then
        echo "     giờ của các dòng đó (UTC, tối đa 5 dòng cuối):"
        LC_ALL=C sed -nE "s/^\[([0-9-]{10} [0-9:]{8})\].*${REL_GUARD_MSG}.*/     \1/p" <<<"$out" | tail -n 5
        RESUME=7   # a line already logged stays counted at 8: step 7 reads the log from its own moment
        die "nhật ký app có $n dòng «$REL_GUARD_MSG» từ lúc nạp lại (một lỗi có thể ghi nhiều dòng): có trang hoặc việc chạy nền đang lỗi. Nhắn AI ngay. $REL_BACK"
    fi
    echo "OK   nhật ký app không có dòng «$REL_GUARD_MSG» từ lúc nạp lại"

    # ---- what only a person can check
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. trang quản trị của nền tảng: đăng nhập bằng mật khẩu và mã; chuông thông báo mở được (chưa có thông báo nào là đúng)"
    echo "       2. «Nhân sự vận hành»: danh sách đủ người, đúng nhóm. Mời thử một địa chỉ của mình rồi huỷ lời mời"
    echo "       3. nhật ký hoạt động: ở trang nền tảng, việc nhân sự nền tảng làm trên website vẫn ghi tên người; ở trang quản trị của website, cùng việc đó ghi là nền tảng làm"
    echo "       4. trình dựng trang: kéo một khối tới chỗ khác; sao chép một khối rồi dán ở trang khác; mục «Kiểm tra trước khi đăng» chỉ nhắc, vẫn đăng được"
    echo "       5. mẫu thư của website: dịch bằng AI một mẫu; đọc lại bản dịch"
    echo "       6. thư viện ảnh: AI điền mô tả ảnh còn trống ở ngôn ngữ khác"
    echo "       7. trang liên hệ trên điện thoại: gửi thử một biểu mẫu có tệp đính kèm, nếu website có"
    echo "       8. «Tùy chỉnh giao diện» của trang quản trị: đổi cỡ chữ, chọn «Theo máy»; tải lại trang vẫn giữ"
    echo "       9. «Gói & mức dùng» và «Nhật ký» của trang đó mở được; «Chuyên mục»: mở hộp xoá một chuyên mục (không cần xoá) xem số bài đúng"
    echo "      10. trang chủ trên điện thoại, cửa sổ ẩn danh: bảng xin phép cookie hiện một lần, «Từ chối» được ghi nhớ khi sang trang khác"
    echo "      11. trang nền tảng, «Website»: có mục «Tạm dừng» (chưa có website nào trong đó là đúng)"
    echo "      12. trang nền tảng, «Cài đặt» › «Thông tin»: tên nền tảng và các kênh hỗ trợ hiện đúng (chưa cần sửa); trong trang quản trị một website, cuối «Hướng dẫn» có các kênh đó"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới; lỗi cơ sở dữ liệu đã biết có thể được báo lại một lần như lỗi mới):"
    for s in "$REL_GUARD_MSG" 'The request ended in a fault' 'Scheduled background command failed' 'The work for website'; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$s"))"
    done
    echo "     Sau vài phút, và sau 10:55 (giờ Việt Nam) lần tới, AI xem năm lịch mới đã chạy (có dòng DONE, không có FAIL):"
    echo "       docker logs --since 24h ${PREFIX}scheduler 2>&1 | grep -aE 'page-views:|platform-notifications:prune|staff:prune-invitations|storage:notify-near-limit' | tail -n 8"
    echo "     Chưa làm trong bản này: tìm trong «Thông báo» theo tên vai trò hay màn hình chưa ra các báo cũ (cần lệnh notifications:search-text --all, bước riêng); hướng dẫn viết cho AI bản mới cũng chưa đưa lên."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 8c2b5dc5 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    rm -f "$STATE/oneoff-staff_rows"   # the old code writes rows without the mark: going up again must mark them
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; bảng, cột mới và dấu trên nhật ký để yên: bản cũ không đọc tới."
    note "Dòng nhật ký ghi từ giờ chưa có dấu; lên lại trong vòng 6 ngày kể từ bước 3 thì bước 7 đánh dấu tiếp."
    note "Thư mời nhân sự và thông báo sắp đầy dung lượng còn trong hàng đợi thì không gửi được (Horizon ghi là lỗi). Liên kết trong thư mời, và nút «Không phải tôi» trong thư báo đổi email, chỉ mở được khi lên lại."
    note "Năm lịch chạy mới nghỉ tới khi lên lại; lượt xem trang đang chờ cộng thì giữ nguyên tới lúc đó."
    note "Tên nền tảng và kênh hỗ trợ đã lưu ở «Thông tin» vẫn còn, nhưng bản cũ hiện lại theo cấu hình máy chủ tới khi lên lại."
    note "TRƯỚC KHI lên lại: đưa cột is_first_factor của mọi khoá đăng nhập (user_passkeys) về false; việc này ghi dữ liệu nên chủ nền tảng duyệt. Bước 5 dừng tới khi làm xong. Sau đó, muốn dùng khoá đăng nhập thay mật khẩu thì đăng nhập bằng mật khẩu rồi dùng chính khoá đó ở bước hai một lần; đăng nhập bằng mật khẩu thì như cũ."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
