# Release file: prod 9e3b48cb → 8d7b439c (main). Data checks only; the engine (scripts/deploy/deploy.sh) does every generic
# step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/9e3b48cb-8d7b439c.sh
# Range (`git log 9e3b48cb..8d7b439c`):
#
# Migrations, eight, all before the new code: the new code names the two new columns, the old code runs with everything there.
#   Each step that needs a lock gives up after 5 s of waiting for it, except the CONCURRENTLY builds of 2173_000100, which
#   wait for open transactions as long as those last. No stored row is written, changed or removed.
#   2157 `user_passkeys.is_discoverable`, a column that may be empty, without a default: whether a passkey can sign in with no
#     address typed. It only chooses words on the account page.
#   2169 `entry_revisions.by_platform`, the same shape: whether the platform's staff saved a version. Versions from before
#     stay empty, and so does what the old code saves until the reload.
#   2173_000000 five functions through which the console reads the log of AI calls of every website, 31 days at most in one
#     read. Four are open to app_user and run as ai_owner, a role that cannot sign in; one new policy lets that role read.
#   2173_000100 an index of that log by time. Outside a transaction: each month's index is built CONCURRENTLY, so AI calls go
#     on being logged. A run cut off half-way can be run again.
#   2175 `site_near_limits`, empty: the plan limits a website has used 80 % or more of. A website's table, row security on and
#     forced; the console reads it through one function. Locks sites for a moment.
#   2190 the list of notice kinds gains one: the check of `site_notifications` is dropped and added again under the same name
#     in one transaction, and validated there. The table is locked while its rows are read (5 at the last count).
#   2200_000000 `ai_topup_requests`, empty: customers' requests for more AI words or images. A table of the platform, without
#     row security, like the subscriptions: the staff read every website's requests. app_user reads and adds rows and changes
#     only what taking and closing a request write; it cannot delete one. Its foreign keys hold SHARE ROW EXCLUSIVE on sites,
#     tenants and users until it commits: writes to the three wait, reads go on. Nothing slow stands in it.
#   2200_000100 one kind more for a website's notices and one for the console's: the checks of `site_notifications` (the second
#     time in this range) and `platform_notifications`, each dropped, added again under the same name and validated in one
#     transaction. Both tables are locked while their rows are read.
#   Who waits: the 5 s limit is for each lock, and a migration keeps the locks it already has. At a busy moment writes to
#   `sites` can wait up to about 15 s in one try of 2200_000000; admin screens that draw the bell, and a visitor who sends a
#   contact form, up to about 10 s in 2200_000100. AI calls wait, for the log
#   they are written to, up to 5 s in 2173_000000 and in each short step of 2173_000100. A public page that is only read does
#   not wait.
#   PgBouncer restarts (about 3 s) after each, and once more in step 7. The two columns need it: a kept plan of a `select *`
#   fails once the table has a column more. For the others it is the engine's rule, and PGB_SKIP stays empty. A background job
#   that holds a connection at that moment can fail; most are tried once, a mail three times: step 8 counts the failed ones
#   from step 4 on.
#
# Rights: three new permissions of the platform, platform.ai.view, platform.ai.manage and platform.ai.requests (to read, take
#   and close customers' requests). The engine runs rbac:sync in step 7 and reloads once more. Afterwards the platform roles
#   `support` and `billing` may view and handle requests, `super_admin` has all three. To view means for `support` the log of AI
#   calls without what they cost, for `billing` the overview and the log with the cost. The default rights of a website's own
#   roles do not change in this range. Until the sync a missing permission counts as not given.
#
# What visitors see from the reload on:
#   - A website that has switched on Tawk.to or Zalo OA, and whose plan has the tracking tools, gets a «Chat» button. Nothing
#     of the provider is loaded before the visitor presses it and agrees. Step 0 prints how many websites that is. On a very
#     low screen, such as a phone held sideways, the panel is drawn closer so that its buttons stay in sight.
#   - A partner block that has the display group of the page builder follows its own number of columns (6 when it says none,
#     5 before). On a phone a grid of logos, which stood still two across, becomes a row of two that slides, unless the block
#     says otherwise; on a tablet it has 3 columns (4 before). Step 0 counts them. A partner block without the group is drawn
#     as before. On a wide screen a team or a card list set to the small slider follows its number of columns too.
#   - The group name over a product photo is white, and «Xem dự án» can be read on a dark band. On photo cards the dark veil
#     now stands behind the words, whatever their length, and a name keeps its colour under the pointer. A block saved before
#     is drawn with the same parts as before.
#   - A website whose «Văn bản» section is off: the search no longer finds the section's categories, and its documents, whose
#     pages answer 404 already, no longer count views.
#   - A form that carries a file keeps its button off for longer while it is sent, 18 seconds more for each whole megabyte.
#   Kept public pages: the purge of every website at the end of the reload in step 7 covers all of it.
#
# What the people of a website see: the page builder (choose what each card shows; add a button, a plan line or a picture on
#   the page itself), page views per day on «Tổng quan», the wording of the passkey page, the product editor asking before it
#   writes over somebody's newer save, invitations that can be withdrawn after an account is taken back (those the account
#   sent to the platform's staff since the doubtful moment are withdrawn by themselves, on record). An invitation is made only
#   while its sender's password is the one they signed in with; after a change they are asked to sign in again. A save that is
#   refused stores nothing at all. Notices, author filters, histories and the invitation mail name people by one rule: the
#   platform's staff read «Nhân viên hỗ trợ», without a name. The notice and the mail about a support sign-in still give the
#   staff member's name, as before.
#   In the page builder «Vẫn đăng» waits while the pointer or the keyboard is on it, a block's name stands above the block and
#   not over its words, the product picker marks what is sold out on a website that hides it, and a page that cannot be shown
#   no longer opens «Mã trang» over the field to correct.
#   Removing a passkey also ends every outside application that person let into a website, and says so beforehand when there
#   is one; outside applications are switched off, so nobody is expected to have any.
#   «Tài khoản» lists two notices more to choose for: a member asking for an upgrade, and «Yêu cầu mua thêm từ AI, ảnh AI đã
#   xong». Nothing sends either yet: no screen lets a member ask, and none lets the staff take or close a request.
#   Signing in: a page left open while its session changed takes the new form token, so the next press works. When one device
#   cannot be signed out the others still are, and the screen says so. A connection lost half-way undoes a change of password
#   or an account taken back as a whole.
#   «Hộp duyệt» keeps the keyboard's place while its list is read again.
#   An admin tab opened before the reload keeps the old script: the list for people says to load it again.
# What the platform's staff see on the console: «Tổng quan» as the first page (a guest still gets the public introduction),
#   and «Điều phối AI», read only, with the log of AI calls and its download. The search finds the platform's staff too, by
#   name or address, for whoever may open the staff screen. Where «Tổng quan» lists websites close to a limit of their plan, it
#   says when they were last measured, and a group that lists fewer rows than it has says so.
#
# The count of page views says from when it counts: the first run of `page-views:flush` on the new code (every five minutes)
#   writes that moment once into platform_settings (page_views/counting_since). Days before it read as not counted.
#
# Switched off, and it stays off:
#   - outside applications (mcp.connections.enabled), whose consent page is drawn here;
#   - writing a post with AI (bs-ai.write_post.enabled). Its panel is in the post editor from this release on. While the switch
#     is off the editor draws no button, card or line of it, for anybody, the platform's staff included, and the server
#     refuses to start a text. With the switch on, a plan that has the writer would open it, and a website whose plan has none
#     could show an invitation to upgrade in its editor: this release is judged for the switch being off;
#   - read-only screens by plan (tenancy.writes_by_plan, a plain false in the code). What the admin does with a post or product
#     that a plan hides («Xem» opens the preview, no link to a page visitors cannot open) waits for the same switch.
#   Steps 0 and 5 stop when one of the first two is on; step 8 reads all three. No new name is read from the server's settings
#   file.
#
# Schedule, one job more: sites:measure-limits 05:40 VN, an hour at most. It writes site_near_limits (rows added, renewed or
#   removed there), one row of platform_settings with the time of measuring (site_limits/measured), and the place it reached,
#   in the cache.
# One-offs: none. The first figures come at 05:40; until then the console's «Tổng quan» says that the limits were never
#   measured. The first time of measuring is written once a whole round has ended with no website failing. The command has no
#   preview, and nothing else waits for it.
#   Still not run: `notifications:search-text --all`, the new edition of the AI writing guide, `cms:open-legal-documents`.
#
# Background work: Horizon has to restart for the bell: of the notices sent by queued jobs only the first of each worker was
#   kept before; from the new code on all are (lost ones do not come back). The engine restarts it in step 7.
#   The mail that asks a website's owner to upgrade is stored in the queue in another form by the commit that added it than by
#   the later one that names people by the rule, and neither form can be read by the other. Prod has run neither, so both go
#   up together: release_git stops when TARGET holds the first form alone. No screen sends that mail yet.
#   The mail that tells a customer the result of a request for more AI words or images is a new class of the queue as well, and
#   nothing sends it yet. What the old code left in the queue is read by the new code: an invitation's name may now be empty,
#   and no other queued class changes its stored form.
# Packages: no change in composer.lock or pnpm-lock.yaml. The front-end build changes (step 6).
#
# Rollback to 9e3b48cb (code only; the engine takes the three permissions back from the roles; tables, columns, functions and
#   the notice kinds stay, and the old code runs with them): possible at any time.
#   - A notice kept by the new code about something the platform's staff did, or somebody who has left, is stored without a
#     name: a sentence that names the person shows the placeholder «:actor» on the old code.
#   - An invitation sent by the platform's staff and still queued carries no name, which the old mail cannot hold: it fails in
#     Horizon and is listed there.
#   - A notice of one of the new kinds: in a website's bell the old code shows the notice's code name in place of a sentence,
#     with no link; in the console's bell it leaves the notice out. A queued mail of a class it does not have fails in Horizon
#     and is listed there. No screen of this release makes any of these. ai_topup_requests stays, and the old code never
#     reads it.
#   - The «Chat» button goes, the ticks for a card, the time of counting and the time of measuring stay stored and unread, of
#     the notices of queued jobs only the first of each worker is kept again, and the new job rests.
#   Undoing a migration (never part of this rollback): the earlier code FIRST, then down(). The new code names both columns.
#   down() of 2157 loses what browsers said about passkeys (it reads «not known» again); of 2169, for good, which versions the
#   platform's staff saved (the versions stay); of 2175 the measured figures (the next night brings them back). The two 2173
#   lose nothing. 2200_000100 and 2190 refuse while a notice of a kind they added exists, and delete none; of 2200_000000 the
#   table goes with every request in it.
#   NEVER further back than da4a5c36: older code loses the sliders' buttons.
# Do not run 03:10–05:50, 06:55–07:15 or 09:35–10:55 VN (backups and the daily jobs, the new one at 05:40 among them). The new
#   job may go on until 06:40. Step 7 cuts off a job that is running; this one takes a transaction per website, and the next
#   night goes on with the websites left.
#
# After the release. Step 8 checks: what the migrations left, who holds the three permissions, the switches, the session
#   cookie, the new build on both sign-in pages, an address only the new code has, the content security header, Horizon, the
#   app log.
#   People check (nobody is signed in here): the list release_smoke prints last.
# shellcheck shell=bash disable=SC2034
OLD=9e3b48cbb2834b8cd92a2c823b20e1b3f09f5378
TARGET=8d7b439c836ebfcc829203bfd2fd6486007fa900
HOST=ckanvinh.vn
# asked in step 0 (old code), step 4 and step 8, each with the same answer, whatever it is: the public pages, the sitemap,
# robots.txt, the search and its suggestions, an unknown address, an address behind the default language's code (/vi/…)
# and another language's home (/en), what a guest gets from the admin, and the admin's language switch
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds)
DECLARED=(migration permission schedule)
MIGRATIONS=(
    2157_01_01_000000_add_is_discoverable_to_user_passkeys
    2169_01_01_000000_add_by_platform_to_entry_revisions
    2173_01_01_000000_let_the_console_read_the_ai_usage_log
    2173_01_01_000100_index_the_ai_usage_log_by_time
    2175_01_01_000000_create_site_near_limits_table
    2190_01_01_000000_add_upgrade_requested_notification_kind
    2200_01_01_000000_create_ai_topup_requests
    2200_01_01_000100_add_ai_topup_notification_kinds
)
declare -gA MIG_OK=(
    [2157_01_01_000000_add_is_discoverable_to_user_passkeys]="one transaction, lock_timeout 5 s: one column that may be empty, without a default, so no rewrite of the table; no row written"
    [2169_01_01_000000_add_by_platform_to_entry_revisions]="one transaction, lock_timeout 5 s: one column that may be empty, without a default, so no rewrite of the table; no row written"
    [2173_01_01_000000_let_the_console_read_the_ai_usage_log]="one transaction, lock_timeout 5 s: five functions owned by ai_owner, closed to PUBLIC, four open to app_user, and one policy that lets ai_owner read the log; no column and no row changes"
    [2173_01_01_000100_index_the_ai_usage_log_by_time]="one index of the log's parent table and one per month, each built CONCURRENTLY and attached; the short steps wait 5 s at most for a lock; it drops only an invalid index of its own name; no column and no row changes"
    [2175_01_01_000000_create_site_near_limits_table]="one transaction, lock_timeout 5 s: one empty table with its keys and checks, row security on and forced with its policy, the rights of app_user, and one function that app_user alone may run; no row written"
    [2190_01_01_000000_add_upgrade_requested_notification_kind]="one transaction, lock_timeout 5 s: the check of the notice kinds dropped, added with one kind more and validated; the table is locked while its few rows are read; no row written"
    [2200_01_01_000000_create_ai_topup_requests]="one transaction, lock_timeout 5 s: one empty table with its keys, checks and indexes, and the rights of app_user, without DELETE; its foreign keys hold SHARE ROW EXCLUSIVE on sites, tenants and users until it commits, so writes to them wait for that short time; no row written"
    [2200_01_01_000100_add_ai_topup_notification_kinds]="one transaction, lock_timeout 5 s: the checks of the kinds of site_notifications and platform_notifications dropped, added with one kind more each and validated; both tables are locked while their few rows are read; no row written"
)
declare -gA MIG_NOTX_OK=(
    [2173_01_01_000100_index_the_ai_usage_log_by_time]="indexes only: no column of any table changes, so no kept plan goes stale while a month's index is built"
)
declare -gA PGB_SKIP=()
SCHEMA_REMOVED_NONE="2190 and 2200_000100 drop site_notifications_kind_check, and 2200_000100 platform_notifications_kind_check too; each is added again under the same name and validated in the same transaction: the snapshot lines con|site_notifications|site_notifications_kind_check|c|validated and con|platform_notifications|platform_notifications_kind_check|c|validated are the same before and after step 4 (steps 0 and 3 check that the old ones are validated). 2173_000000 and 2175 drop only a policy of their own before creating it, and 2173_000100 only an invalid index of its own name: the snapshot loses no line"
SCHEDULE_ADDED=(sites:measure-limits)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
ONEOFFS=()

# a name this range adds to the admin's script: it proves the new build
REL_MARK=bsViewsChart
BUILD_MARKERS=("resources/js/app.js $REL_MARK" "resources/css/sf-chat.css sf-chat__btn")
BUILD_DYNAMIC=(resources/js/admin-views-chart.js resources/js/sf-builder-add.js)

REL_CONSOLE=website.baoson.net     # the console's host
REL_COOKIE='__Host-bswebsaas-session secure=1 path=/=1 domain=0'
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_ASK_MAIL=app/Modules/Admin/Notifications/UpgradeRequestedNotification.php
REL_BACK='Lùi được bất cứ lúc nào: thêm "rollback" vào dòng tmux của bản này sẽ về 9e3b48cb; cơ sở dữ liệu giữ nguyên. KHÔNG lùi xa hơn da4a5c36: băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# what the migrations create, when it is there already
REL_THERE_SQL="select coalesce(string_agg(x.name, ' ' order by x.name), 'none') from (
    select n as name from unnest(array['site_near_limits', 'ai_topup_requests', 'ai_usage_events_created_at_id_idx']) n where to_regclass('public.' || n) is not null
    union all select a.attrelid::regclass::text || '.' || a.attname from pg_attribute a where not a.attisdropped
        and ((a.attrelid = 'public.user_passkeys'::regclass and a.attname = 'is_discoverable') or (a.attrelid = 'public.entry_revisions'::regclass and a.attname = 'by_platform'))
    union all select p.proname || '()' from pg_proc p where p.pronamespace = 'public'::regnamespace and (p.proname like 'ai\_usage\_log\_%' or p.proname = 'sites_near_limit')
    union all select p.polname::text from pg_policy p where p.polname = 'ai_usage_events_log_read') x"
# the checks of the notice kinds, the console's table and the websites': table, validated, every kind it lists in order
REL_KINDS_SQL="select coalesce(string_agg(c.relname::text || ' ' || k.convalidated::int || ' ' || (select coalesce(string_agg(m.kind[1], ',' order by m.kind[1] collate \"C\"), 'none') from regexp_matches(pg_get_constraintdef(k.oid), '''([^'']+)''', 'g') as m(kind)), ' ; ' order by c.relname::text collate \"C\"), 'none')
    from pg_constraint k join pg_class c on c.oid = k.conrelid where k.contype = 'c' and k.conrelid in ('public.site_notifications'::regclass, 'public.platform_notifications'::regclass) and k.conname::text = c.relname::text || '_kind_check'"
REL_KINDS_OLD='platform_notifications 1 promotion.approved,promotion.rejected,promotion.submitted ; site_notifications 1 lead.new,member.access_requested,member.role_changed,security.domain_taken_over,security.new_device_login,security.support_sign_in,security.two_factor_disabled,system.domain_problem,system.storage_near_limit,workflow.assigned,workflow.pending_review,workflow.published,workflow.returned,workflow.scheduled'
# after the last migration that writes a list: site_notifications gains two kinds in this range, platform_notifications one
REL_KINDS_WANT='platform_notifications 1 ai.topup_requested,promotion.approved,promotion.rejected,promotion.submitted ; site_notifications 1 lead.new,member.access_requested,member.role_changed,member.upgrade_requested,security.domain_taken_over,security.new_device_login,security.support_sign_in,security.two_factor_disabled,system.ai_topup_done,system.domain_problem,system.storage_near_limit,workflow.assigned,workflow.pending_review,workflow.published,workflow.returned,workflow.scheduled'
# the counter behind the ids of ai_topup_requests: app_user may take the next one
REL_TOPUP_SEQ_SQL="select coalesce(has_sequence_privilege('app_user', to_regclass('public.ai_topup_requests_id_seq'), 'USAGE')::int::text, 'none')"
# entry_revisions.by_platform: type, never empty, default, app_user may read and add it
REL_REVISION_SQL="select coalesce((select format_type(a.atttypid, a.atttypmod) || ' ' || a.attnotnull::int || ' ' || coalesce(pg_get_expr(d.adbin, d.adrelid), 'none') || ' ' || has_column_privilege('app_user', a.attrelid, a.attnum, 'SELECT')::int || has_column_privilege('app_user', a.attrelid, a.attnum, 'INSERT')::int from pg_attribute a left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum where a.attrelid = 'public.entry_revisions'::regclass and a.attname = 'by_platform' and not a.attisdropped), 'none')"
# each new function: owner (admin: a role that row security does not hold), then runs as its owner, app_user may run it,
# rights of PUBLIC
REL_FUNCTIONS_SQL="select coalesce(string_agg(p.proname || ' ' || (case when r.rolsuper or r.rolbypassrls then 'admin' else r.rolname::text end) || ' ' || p.prosecdef::int || has_function_privilege('app_user', p.oid, 'EXECUTE')::int || (select count(*) from aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a where a.grantee = 0), ' ; ' order by p.proname), 'none')
    from pg_proc p join pg_roles r on r.oid = p.proowner where p.pronamespace = 'public'::regnamespace and (p.proname like 'ai\_usage\_log\_%' or p.proname = 'sites_near_limit')"
REL_FUNCTIONS_WANT='ai_usage_log_costs ai_owner 110 ; ai_usage_log_counts ai_owner 110 ; ai_usage_log_page ai_owner 110 ; ai_usage_log_range ai_owner 000 ; ai_usage_log_waits ai_owner 110 ; sites_near_limit admin 110'
# the policy that lets ai_owner read the log of AI calls: command (r reads), permissive | the roles | the rule
REL_LOG_POLICY_SQL="select coalesce((select p.polcmd::text || p.polpermissive::int || '|' || (select string_agg(r.rolname::text, ',') from pg_roles r where r.oid = any(p.polroles)) || '|' || pg_get_expr(p.polqual, p.polrelid) from pg_policy p where p.polrelid = 'public.ai_usage_events'::regclass and p.polname = 'ai_usage_events_log_read'), 'none')"
# the log's index by time: valid | every month of the log has its part
REL_LOG_INDEX_SQL="select coalesce((select x.indisvalid::int || '|' || ((select count(*) from pg_inherits i where i.inhparent = x.indexrelid) = (select count(*) from pg_inherits i where i.inhparent = x.indrelid))::int from pg_index x where x.indexrelid = to_regclass('public.ai_usage_events_created_at_id_idx')), 'none')"
# the policy of site_near_limits: name, commands (* all), permissive | the same rule for reading and for writing | the rule
REL_POLICY_SQL="select coalesce((select string_agg(p.polname || ' ' || p.polcmd::text || p.polpermissive::int || '|' || coalesce((pg_get_expr(p.polqual, p.polrelid) = pg_get_expr(p.polwithcheck, p.polrelid))::int::text, '-') || '|' || coalesce(pg_get_expr(p.polqual, p.polrelid), 'none'), ' ; ' order by p.polname) from pg_policy p where p.polrelid = to_regclass('public.site_near_limits')), 'none')"
REL_POLICY_WANT="site_near_limits_site_isolation *1|1|(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)"
# which roles hold the three new permissions
REL_RIGHTS_SQL="select coalesce(string_agg(x.line, ' ' order by x.line collate \"C\"), 'none') from (select r.name || ':' || string_agg(replace(p.name, 'platform.ai.', ''), '+' order by p.name) as line
    from role_has_permissions h join roles r on r.id = h.role_id join permissions p on p.id = h.permission_id where p.name in ('platform.ai.manage', 'platform.ai.requests', 'platform.ai.view') group by r.id, r.name) x"
REL_RIGHTS_WANT='billing:requests+view super_admin:manage+requests+view support:requests+view'
# websites that switched a chat on (whether the plan has the tracking tools is not asked here)
REL_CHAT_SQL="select count(distinct site_id) from site_integrations where enabled and provider in ('tawk', 'zalo_oa') and public_id is not null"
# rows with a partner block that has the display group: texts of pages and posts, changes not yet published, shared blocks, a
# website's own blocks around its lists, posts and products, a category's
REL_PARTNERS_AT="'\$.** ? (@.type == \"partners\" && exists(@.props.layout))'"
REL_PARTNERS_SQL="select (select count(*) from entry_translations where jsonb_path_exists(body, $REL_PARTNERS_AT))
    + (select count(*) from entry_drafts where jsonb_path_exists(content, $REL_PARTNERS_AT))
    + (select count(*) from content_block_translations where jsonb_path_exists(body, $REL_PARTNERS_AT))
    + (select count(*) from site_settings where group_name = 'storefront' and key = 'layout_blocks' and jsonb_path_exists(value, $REL_PARTNERS_AT))
    + (select count(*) from taxonomies where jsonb_path_exists(meta, $REL_PARTNERS_AT))"
REL_COUNTING_SQL="select count(*) from platform_settings where group_name = 'page_views' and key = 'counting_since'"
# notices the older code would show without a name
REL_NAMELESS_SQL="select count(*) from site_notifications where jsonb_exists(data, 'by_platform') and not jsonb_exists(data, 'actor')"
# notices in the websites' bells whose kind the older code has no sentence for
REL_NEW_KINDS_SQL="select count(*) from site_notifications where kind in ('member.upgrade_requested', 'system.ai_topup_done')"
# the names of the two switches that a settings file turns on, never a value: written with or without `export`, spaces,
# quotes and a remark behind; false, null, empty, 0 and nothing are off, as the code reads them
REL_ENV_ON='s/^[[:space:]]*(export[[:space:]]+)?(MCP_CONNECTIONS_ENABLED|AI_WRITE_POST_ENABLED)[[:space:]]*=[[:space:]]*/\2=/; t on; d; :on
s/=#.*$/=/; s/[[:space:]]+#.*$//; s/[[:space:]]+$//; s/^([A-Z_]+)=(["\x27])(.*)\2$/\1=\3/I; /^[A-Z_]+=(\((false|null|empty)\)|false|null|empty|0|)$/Id; s/=.*$//; p'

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
rel_console_code() { # rel_console_code <method> <path>: what a guest gets on the console's host, asked inside the container
    docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X "$1" -H "Host: $REL_CONSOLE" -H 'X-Forwarded-Proto: https' "http://localhost:80$2"
}
rel_switches() { # steps 0 and 5, while the old code serves: each was judged for the state named here
    local s x
    # proves that neither part of this range that is not open yet opens at the reload
    for x in 'mcp.connections.enabled|kết nối ứng dụng ngoài' 'bs-ai.write_post.enabled|AI viết bài'; do
        s=$(rel_config "${x%%|*}") || die "không đọc được ${x%%|*}"
        [ "$s" = false ] || die "${x#*|} (${x%%|*}) là '${s:-không đọc được}', trong khi bản này được duyệt cho lúc nó tắt. Website vẫn chạy bản cũ. Nhắn AI: anh quyết tắt rồi chạy lại từ bước này, hay làm tệp khai báo cho lúc nó bật"
        echo "OK   đang tắt: ${x#*|}"
    done
    # names only, never a value. The file is read itself, since a line added after the last reload is not in the
    # configuration the old code runs on, and step 7 would switch it on
    s=$(sed -nE "$REL_ENV_ON" "$PROD/.env" | paste -sd' ') || die "không đọc được tên các khóa trong .env"
    [ -z "$s" ] || die ".env trên máy chủ có dòng $s không phải false, 0 hay để trống, trong khi bản này được duyệt cho lúc các phần đó tắt. Website vẫn chạy bản cũ. Anh bỏ dòng đó khỏi .env rồi chạy lại từ bước này; hoặc nhắn AI làm tệp khai báo cho lúc nó bật"
    echo "OK   kết nối ứng dụng ngoài và AI viết bài sẽ vẫn tắt (.env không bật phần nào)"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_git() { # plan and step 1: the mail that asks for an upgrade is there in the form this release ships
    local n
    n=$(git -C "$1" show "$TARGET:$REL_ASK_MAIL" | grep -cF 'public readonly array $asker' || true)
    expect "thư xin nâng gói ở ${TARGET:0:8} giữ người hỏi theo dạng mới (hai thay đổi phải lên cùng nhau)" "$n" "1"
}

release_guard() { # lines in the plan; then before step 5 while the old code is still there
    if [ "$MODE" = plan ]; then
        note "!! $REL_BACK"
        note "Bản này không sửa và không xoá dữ liệu nào đang có: hai bảng mới, hai cột mới, đều trống; thêm hàm đọc, một chỉ mục và ba loại thông báo"
        note "Từ bước 5 tới lúc nạp lại ở bước 7: worker cũ vẽ tiếp giao diện cũ; chỉ còn một hai giây ngay trước lúc nạp lại trang có thể lỗi"
        note "!! Không chạy lúc 03:10–05:50, 06:55–07:15, 09:35–10:55 (giờ Việt Nam)"
        return 0
    fi
    [ "$CUR" = 5 ] && [ -s "$STATE/s4-ok" ] || return 0   # without a finished step 4, step 5 stops by itself
    [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ] || return 0
    rel_switches   # asked again: hours may have passed since step 0, and going up after a rollback does not ask step 0
}

rel_nothing_there() { # IF NOT EXISTS would keep a table, a column or an index of the same name, whatever its shape
    rel_is "chưa có bảng, cột, chỉ mục, hàm hay quy tắc nào mà bản này tạo" "$REL_THERE_SQL" "none"
    # SCHEMA_REMOVED_NONE holds only when the checks that 2190 and 2200_000100 replace are validated ones, and each of the
    # two writes a whole list: a kind that only the database has would be lost
    rel_is "hai danh sách loại thông báo đang có (1: đã kiểm), chưa có loại nào của bản này" "$REL_KINDS_SQL" "$REL_KINDS_OLD"
}

release_before() { # read-only, step 0, old code serving: a stop here leaves prod as it was
    local n
    # a resume from step 0 after the migrations finds their work there: step 3 passed on its absence
    if [ -s "$STATE/s3-ok" ]; then note "bỏ qua kiểm «chưa có phần mới trong cơ sở dữ liệu»: bước 3 đã qua lúc $(cat "$STATE/s3-ok")"
    else rel_nothing_there; fi
    rel_switches
    n=$(rel_count "website bật khung chat" "$REL_CHAT_SQL") || die "không đếm được website bật khung chat"
    note "website đang bật Tawk.to hoặc Zalo OA: $n"
    [ "$n" = 0 ] || note "!! nút «Chat» sẽ hiện cho khách trên các website đó ngay khi nạp lại ở bước 7, nếu gói có phần theo dõi; chưa muốn hiện thì tắt công cụ đó trong «Tích hợp & Theo dõi» trước"
    n=$(rel_count "chỗ có khối đối tác theo cách hiện mới" "$REL_PARTNERS_SQL") || die "không đếm được chỗ có khối đối tác"
    note "chỗ có khối đối tác đã chọn cách hiện trong trình dựng trang: $n"
    [ "$n" = 0 ] || note "!! các khối đó theo «Số cột» từ lúc nạp lại (không chọn thì 6 cột, trước là 5). Trên điện thoại, lưới logo đứng yên thành băng trượt, mỗi lần hiện hai logo, trừ khi khối đã chọn cách khác; trên máy tính bảng còn 3 cột (trước là 4). Xem lại các trang đó trên cả ba loại máy sau khi lên xong"
    rel_cookies
    n=$(rel_horizon_running)
    expect "Horizon đang chạy (horizon:status) trước khi lên" "$n" "1"
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): $(rel_logged "$REL_GUARD_MSG")"
}

release_check() { # step 3, after the dump, right before the first migration
    rel_nothing_there
}

release_schema() { # what the migrations leave: step 4, right after them (old code serving), and again in the smoke. The three
    # permissions are not asked here: rbac:sync comes in step 7
    rel_column user_passkeys is_discoverable 'boolean 0 none 111'
    rel_is "cột entry_revisions.by_platform: kiểu, không để trống, mặc định, quyền đọc và thêm của app_user (1 có, 0 không)" "$REL_REVISION_SQL" "boolean 0 none 11"
    rel_is "hàm mới: chủ | chạy bằng quyền của chủ, app_user được gọi, quyền của PUBLIC" "$REL_FUNCTIONS_SQL" "$REL_FUNCTIONS_WANT"
    rel_is "chính sách để vai trò ai_owner đọc nhật ký AI của mọi website" "$REL_LOG_POLICY_SQL" "r1|ai_owner|true"
    rel_is "chỉ mục nhật ký AI theo thời gian: hợp lệ | đủ mọi tháng" "$REL_LOG_INDEX_SQL" "1|1"
    rel_table site_near_limits '11|1|DELETE,INSERT,SELECT,UPDATE|none|0|5/5|2/2|6'
    rel_is "bảng site_near_limits chỉ cho thấy và ghi dòng của website đang mở" "$REL_POLICY_SQL" "$REL_POLICY_WANT"
    rel_table ai_topup_requests '00|1|INSERT,SELECT|status,handled_by,handled_at,closed_at,result,updated_at|0|15/15|7/7|16'
    rel_is "app_user thêm được dòng vào ai_topup_requests (quyền trên bộ đếm số)" "$REL_TOPUP_SEQ_SQL" "1"
    rel_is "hai danh sách loại thông báo (1: đã kiểm), đủ loại cũ và loại mới" "$REL_KINDS_SQL" "$REL_KINDS_WANT"
}

release_smoke() { # after the engine asked every address of PAGES again
    local js s n out u x
    release_schema

    # ---- the new build: a worker reads the build's list of files once in its life, so one that had read the old list
    # would still name the old file. Step 7 cures it, and an answer of the old code below too
    RESUME=7
    rel_is "vai trò giữ ba quyền mới của «Điều phối AI»" "$REL_RIGHTS_SQL" "$REL_RIGHTS_WANT"
    rel_cookies
    js=$(jq -er '."resources/js/app.js".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/js/app.js"
    for u in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$u") || die "không đọc được trang đăng nhập $u"
        expect "https://$u dùng JS của bản build mới ($js)" "$([ "$(grep -cF -- "/build/$js" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$js") || die "không đọc được tệp JS mới"
    expect "tệp JS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # an address only the new code has: a guest is sent to sign in; the old code answers 404
    s=$(rel_console_code GET /ai) || die "không gọi được /ai trên trang nền tảng"
    expect "«Điều phối AI» trên trang nền tảng chuyển khách sang đăng nhập (code cũ trả 404)" "$s" "302"
    s=$(rel_console_code GET /) || die "không gọi được trang đầu của trang nền tảng"
    expect "trang đầu của trang nền tảng vẫn là trang giới thiệu cho khách" "$s" "200"
    # the switches as the new code reads them
    for x in mcp.connections.enabled bs-ai.write_post.enabled tenancy.writes_by_plan; do
        s=$(rel_config "$x") || die "không đọc được $x"
        [ "$s" = false ] || die "$x là '${s:-không đọc được}', phải là false: phần này chưa được duyệt để mở. Nhắn AI ngay. $REL_BACK"
        echo "OK   đang tắt: $x"
    done
    RESUME=
    # the content security header, one and in force, on a page a visitor gets
    s=$(curl -s -m 15 -I "https://${HOST}/") || die "không gọi được https://${HOST}/"
    s=$(tr -d '\r' <<<"$s" | grep -i '^content-security-policy:' || true)
    expect "trang chủ: số dòng Content-Security-Policy | số dòng mở đầu bằng default-src 'self'" "$(grep -c . <<<"$s" || true)|$(grep -ciE "^content-security-policy: *default-src 'self';" <<<"$s" || true)" "1|1"
    n=$(rel_count "mốc bắt đầu đếm lượt xem" "$REL_COUNTING_SQL") || die "không đọc được mốc bắt đầu đếm lượt xem"
    note "mốc bắt đầu đếm lượt xem đã ghi (1 có; 0 thì lượt chạy 5 phút một lần tới sẽ ghi): $n"

    # ---- background work
    n=$(rel_horizon_running)
    expect "Horizon đang chạy sau khi khởi động lại" "$n" "1"
    # the name is read as text: a payload may hold characters that a jsonb cast refuses
    # from the end of step 3 on, for PgBouncer restarts in step 4. The engine writes that moment in the machine's own time, without a zone
    u=$(date -d "$(cat "$STATE/s3-ok" 2>/dev/null)" +%s 2>/dev/null) && [ -s "$STATE/s3-ok" ] && u=$(date -u -d "@$u" +%FT%TZ) || u=$(cat "$STATE/t7")
    s=$(q "select coalesce(string_agg(x.name || '=' || x.n, ' ' order by x.name), '0') from (select coalesce(substring(payload from '\"displayName\":\"([^\"]*)\"'), '?') as name, count(*) as n from failed_jobs where failed_at >= '$u' group by 1) x") || die "không đếm được việc nền bị lỗi"
    note "việc nền bị lỗi từ lúc bắt đầu bước 4 (khác 0: nhắn AI xem trong Horizon): $s"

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
    echo "     !! Ai đang mở sẵn trang quản trị từ trước lúc nạp lại thì tải lại trang đó, nhất là trang soạn bài và trình dựng trang (lưu trước nếu đang viết dở). Chưa tải lại thì vài nút có thể không chạy."
    echo "     Chưa kiểm, nhờ người thử (chỗ nào báo lỗi thì nhắn AI):"
    echo "       1. trình dựng trang, trên một trang nháp: ở khối đầu trang hoặc băng ảnh chưa có nút, bấm «Thêm nút» ngay trên trang rồi gõ chữ; ở bảng giá bấm «Thêm hạng mục»"
    echo "       2. cũng trang nháp đó: khối sản phẩm và khối tin có phần «Hiện trên mỗi thẻ»; bỏ chọn một mục thì thẻ trên trang mất đúng phần đó, chọn lại thì hiện lại; tên của khối đang chọn nằm phía trên khối, không che chữ"
    echo "       3. trang nền tảng, đăng nhập bằng tài khoản của nền tảng: trang đầu là «Tổng quan», có số khách hàng và số website; phần «Cần chú ý», nếu có, mở đúng website cần xem; gõ tên một người của nền tảng vào ô tìm trên cùng thì thấy người đó (tài khoản được mở trang nhân sự)"
    echo "       4. trang nền tảng, «Điều phối AI» › «Nhật ký»: có các lượt gọi AI (chưa ai dùng AI trong những ngày đang chọn thì danh sách trống), lọc được, tải được tệp"
    echo "       5. «Tổng quan» của một website: thẻ «Lượt xem website» có biểu đồ; những ngày trước khi bắt đầu đếm ghi là chưa đếm, không phải 0"
    echo "       6. gửi một bài cho người khác duyệt: chuông của người duyệt có thông báo, ghi đúng tên người gửi; người của nền tảng làm thì ghi «Nhân viên hỗ trợ»"
    echo "       7. trang tài khoản, phần passkey: lời hướng dẫn đọc hiểu được; đăng xuất rồi đăng nhập lại bằng passkey vẫn vào được"
    echo "       8. mở một sản phẩm, sửa một chữ rồi lưu, sửa lại như cũ rồi lưu lần nữa: cả hai lần lưu được ngay, không bị hỏi gì khi không ai khác vừa sửa"
    echo "       9. website bật Tawk.to hoặc Zalo OA, nếu có, mở bằng cửa sổ ẩn danh: có nút «Chat», bấm thì được hỏi trước rồi mới mở khung chat; xoay ngang điện thoại vẫn thấy đủ các nút"
    echo "      10. trang chủ và một trang sản phẩm, trên điện thoại và máy tính: logo đối tác, thẻ sản phẩm và thẻ dự án vẫn đẹp, chữ trên ảnh đọc rõ (logo đối tác xem thêm trên máy tính bảng)"
    echo "      11. bấm «Thêm bài viết»: trang soạn bài như trước, KHÔNG có nút «Viết mới» hay khung mời trợ lý AI viết (phần này đang tắt)"
    echo "     Trong vài giờ tới, AI đếm lại các loại dòng này (nhiều hơn số lúc này là có lỗi mới):"
    for s in "$REL_GUARD_MSG" 'The request ended in a fault' 'Scheduled background command failed' 'The work for website'; do
        echo "       grep -acF '$s' $PROD/storage/logs/laravel.log   (lúc này: $(rel_logged "$s"))"
    done
    echo "     Sau 05:40 giờ Việt Nam lần tới, AI xem lịch mới đã chạy (có dòng DONE, không có FAIL). Tới lúc đó «Tổng quan» của trang nền tảng ghi hạn mức website chưa đo lần nào; đo xong trọn một lượt không lỗi thì hết dòng đó, và có website gần chạm hạn mức thì ghi kèm «Đo lúc …»:"
    echo "       docker logs --since 26h ${PREFIX}scheduler 2>&1 | grep -aE 'sites:measure-limits' | tail -n 4"
    echo "     Đang tắt, chờ anh quyết mới bật: kết nối ứng dụng ngoài, AI viết bài, chỉ xem khi gói không có tính năng. Khách chưa gửi được yêu cầu mua thêm từ AI, ảnh AI: màn hình chưa có."
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put 9e3b48cb back
    local forward='"dump", rồi với "5"' n
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    n=$(q "$REL_NAMELESS_SQL") || n=
    [ "$n" = 0 ] || printf 'LƯU Ý %s thông báo trong chuông không lưu tên người làm: bản cũ có thể hiện chữ «:actor» ở chỗ đó cho tới khi lên lại.\n' "${n:-Không đếm được}"
    n=$(q "$REL_NEW_KINDS_SQL") || n=
    [ "$n" = 0 ] || printf 'LƯU Ý %s thông báo thuộc loại mới trong chuông của website: bản cũ hiện một mã chữ thay cho câu, cho tới khi lên lại. Không xoá.\n' "${n:-Không đếm được}"
    note "Bản cũ chạy đủ trên cơ sở dữ liệu hiện tại; bảng, cột, hàm và loại thông báo mới để yên: bản cũ không đọc tới."
    note "Nút «Chat» không còn trên website; phần đã chọn cho thẻ trong trình dựng trang vẫn được giữ nhưng bản cũ không dùng."
    note "Thư mời do người của nền tảng gửi mà còn trong hàng đợi thì không gửi được (Horizon ghi là lỗi): gửi lại lời mời đó."
    note "Lịch đo hạn mức nghỉ tới khi lên lại."
    note "Ai đang mở sẵn trang quản trị thì tải lại trang đó."
    note "Dừng ở đây; KHÔNG lùi quá da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
