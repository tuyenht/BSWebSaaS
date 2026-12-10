# Release file: prod f451e513 → 0aa94fa5 (main on 11/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/f451e513-0aa94fa5.sh
# Runs after 8d0c2b1d-f451e513.sh (step 0 stops unless prod is at f451e513).
# This is the first release run by the engine that stops the scheduler during step 7 and restarts it on every
# exit (#1455, #1459). Tested only against the engine's own stub suite; watch step 7's lines in the log.
# Range (release 35; the rest is docs and the release 34 file):
#   feat(tracking): «Nhờ cài giúp» asks the platform's support team to set tracking up (#1456) — migration 2120
#     (mail_logs kind CHECK gains tracking_help)
#   feat(billing): billing accounts, subscriptions and their items (#1461) — migration 2121: three new empty
#     tables, three guard functions, a trigger on billing_item_prices (Opus 5.5 ×3, Fable 5.2 ×3)
#   feat(media): «Thay tệp» replaces a library file in place (#1182) — new queued job DropFreedObjects, no
#     migration (Opus 5.5, Fable 5.2)
#   fix(admin): a typed name never becomes a link or an image in the domain help mail (#1460)
#   fix(deploy): #1455, #1459 (the engine itself; prod runs the TARGET engine from step 0)
# What changes:
#   - mail_logs accepts the new kind tracking_help (CHECK only, every old kind kept).
#   - New tables billing_accounts, subscriptions and subscription_items, empty (no code writes them yet).
#   - billing_item_prices gains the BEFORE UPDATE OF cancelled_at trigger billing_item_prices_held_guard; no
#     column of an existing table changes.
# Locks:
#   - 2120 takes ACCESS EXCLUSIVE on mail_logs and every monthly partition while ADD CHECK scans the rows.
#   - 2121 takes a brief SHARE ROW EXCLUSIVE on tenants, sites, billing_items and billing_item_prices (writers wait).
#   - Both set lock_timeout 5 s; on a lock timeout the engine tries a file 3 times in all, 20 s apart. After the
#     third, or after a deadlock (2121 locks four parents in one transaction; not retried), that file applies
#     nothing (2120 stays applied if it already ran): re-run step 4.
#   - lock_timeout bounds only the wait for the lock, not 2120's row scan under it: step 0 logs mail_logs' rows.
# PgBouncer: 2120 changes no column (PGB_SKIP); 2121 adds tables, so PgBouncer restarts after it (no PGB_SKIP).
# RLS: no policy is added. subscriptions is listed as an RLS-exempt site_id table (site_id is nullable for
#   account-level packs); billing_accounts and subscription_items carry no site_id (platform-wide tables).
# Smoke for #1182 is manual, after the deploy: on av1, upload one image to the media library and open its drawer;
#   it shows «Thay tệp»; then delete that test image for good. Never replace a real file on prod (pages that
#   cached the old address would break).
# Watch after the deploy:
#   - the prod app log file for MediaRejectedException other than the plain-language refusals;
#   - Horizon failed jobs named DropFreedObjects;
#   - the «Nhờ cài giúp» button is NOT pressed on prod (it mails the support team).
# Rollback: code only.
#   - The old code (f451e513) never names the new tables; they stay.
#   - It writes only the old mail kinds; a tracking_help row would show under its raw text key on «Thư gần đây».
#   - The trigger on billing_item_prices only refuses changing cancelled_at on a price a subscription holds;
#     none exists.
#   - DropFreedObjects jobs queued by the new code wait 15 minutes to 3 days, so they cannot be drained before a
#     rollback: on the old code they fail (class missing) and their R2 objects are kept, never deleted.
#   - A «Nhờ cài giúp» mail still queued fails on the old code (class missing); unless the failed job is retried
#     after rolling forward, it is lost and the customer asks again.
# shellcheck shell=bash disable=SC2034
OLD=f451e513f36aaed4624be0562b0c1df27774cf18
TARGET=0aa94fa5ea1e35ee0066032b82e05d50248a6244
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2120_01_01_000000_add_tracking_help_mail_kind 2121_01_01_000000_create_billing_accounts_and_subscriptions)
declare -gA MIG_OK=(
    [2120_01_01_000000_add_tracking_help_mail_kind]="drops and re-adds mail_logs_kind_check as mail_log_owner with every old kind plus tracking_help, one transaction, lock_timeout 5 s; same shape as 2113; reviewed in #1456"
    [2121_01_01_000000_create_billing_accounts_and_subscriptions]="three new empty tables, their indexes, three guard functions, two triggers on the new tables and one on billing_item_prices; no existing column changes; lock_timeout 5 s in up() and down(); reviewed in #1461 (Opus 5.5 ×3, Fable 5.2 ×3)"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=(
    [2120_01_01_000000_add_tracking_help_mail_kind]="only a CHECK constraint changes, no column: no prepared plan changes its result type"
)
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
MAIL_LOGS_ROWS_SQL="select count(*) from mail_logs"
TRACKING_HELP_KIND_SQL="select count(*) from pg_constraint where conrelid = 'public.mail_logs'::regclass and conname = 'mail_logs_kind_check' and pg_get_constraintdef(oid) like '%''tracking_help''%'"
BILLING_TABLES_SQL="select count(*) from (values ('public.billing_accounts'), ('public.subscriptions'), ('public.subscription_items')) t(n) where to_regclass(t.n) is not null"
BILLING_TRIGGERS_SQL="select count(*) from pg_trigger where not tgisinternal and tgname in ('subscriptions_guard', 'subscription_items_guard', 'billing_item_prices_held_guard')"
BILLING_GUARDS_SQL="select count(*) from pg_proc where proname in ('billing_subscription_guard', 'billing_subscription_item_guard', 'billing_held_price_guard')"
BILLING_GRANTS_SQL="select concat_ws(',', has_table_privilege('app_user', 'public.subscriptions', 'DELETE'), has_table_privilege('app_user', 'public.billing_accounts', 'DELETE'), has_table_privilege('app_user', 'public.subscriptions', 'INSERT'), has_column_privilege('app_user', 'public.subscriptions', 'status', 'UPDATE'), has_column_privilege('app_user', 'public.subscriptions', 'site_id', 'UPDATE'))"
ONE_PLAN_INDEX_SQL="select count(*) from pg_index where indexrelid = to_regclass('public.subscriptions_one_plan_per_site') and indisvalid and indisunique"

release_before() { # read-only, before any migration
    note "mail_logs có $(q "$MAIL_LOGS_ROWS_SQL") dòng (2120 khoá bảng này trong lúc kiểm lại các dòng)"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "mail_logs nhận loại thư tracking_help" "$(q "$TRACKING_HELP_KIND_SQL")" "1"
    expect "đủ 3 bảng gói thuê bao" "$(q "$BILLING_TABLES_SQL")" "3"
    expect "đủ 3 trigger chặn của gói thuê bao" "$(q "$BILLING_TRIGGERS_SQL")" "3"
    expect "đủ 3 hàm chặn của gói thuê bao" "$(q "$BILLING_GUARDS_SQL")" "3"
    expect "quyền của app_user trên bảng gói thuê bao (xoá, xoá, thêm, sửa trạng thái, sửa website)" "$(q "$BILLING_GRANTS_SQL")" "f,f,t,t,f"
    expect "chỉ mục mỗi website một gói chính hợp lệ" "$(q "$ONE_PLAN_INDEX_SQL")" "1"
}

release_rollback() { # data the old code (f451e513) cannot read
    echo "     Code cũ không đọc 3 bảng gói thuê bao mới: bảng ở lại, đang trống. Dòng thư tracking_help (nếu có) hiện ở «Thư gần đây» bằng mã chữ thô (không lỗi). Việc DropFreedObjects đang chờ (15 phút tới 3 ngày) sẽ lỗi trên code cũ (thiếu lớp): tệp cũ trên R2 được giữ, không bị xoá. Thư «Nhờ cài giúp» còn trong hàng sẽ lỗi và mất: khách gửi lại."
}
