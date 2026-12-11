# Release file: prod 0aa94fa5 → 777ecc4f (main on 11/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/0aa94fa5-777ecc4f.sh
# Runs after f451e513-0aa94fa5.sh (step 0 stops unless prod is at 0aa94fa5).
# Range (release 36; the rest is the release 35 file):
#   fix(media): a presigned upload stores the bytes it checked (#1465) — no migration (Opus 5.5, Fable 5.2)
#   feat(billing): checkouts and their lines (#1464) — migration 2122
#   feat(billing): e-invoices of paid checkouts and their issuing queue (#1467) — migration 2123
#   feat(billing): payment gateway and e-invoice contracts (#1468) — no migration
#   feat(billing): harden the billing account, subscription and checkout line guards (#1469) — migration 2124
#   feat(billing): staff queue of payments to handle by hand (#1470) — migration 2125
#   feat(billing): pay by bank transfer (VietQR) and request e-invoices by hand (#1471) — no migration
#   Every billing PR: Opus 5.5 + Fable 5.2 PASS on its last round (release note from the TT room, 11/12).
# What changes:
#   - Media uploads (the library, «Thay tệp», the picker and add-by-URL): the worker now writes the final object from the bytes it checked (a PUT
#     of at most 10 MB) instead of copying inside R2, so each upload sends a little more from the app to R2. A body
#     over the limit is refused with the existing «too_large».
#   - New empty tables billing_checkouts, billing_checkout_lines, einvoices and billing_attention_items, with their
#     guard functions and triggers. billing_accounts gains three not-blank CHECKs (release_check proves before
#     migrating that no row would break them).
#   - Guard function bodies replaced: billing_held_price_guard (trigger on billing_item_prices) and
#     billing_subscription_guard (both from release 35).
#   - Nothing reaches customers: no screen and no code path opens a checkout yet, so VietQR and e-invoices cannot
#     be reached. The provider binds the gateway and e-invoice contracts and registers the staff command
#     billing:transfer-account (run by hand only; this release does not run it). No route, schedule, job, mail,
#     .env key, Horizon or permission change.
# Locks (each migration is one transaction with lock_timeout 5 s; on a lock timeout the engine tries a file 3
#   times in all, 20 s apart; after the third, or after a deadlock, that file applies nothing: re-run step 4):
#   - 2122: SHARE ROW EXCLUSIVE on tenants, sites, subscriptions, users, billing_items and billing_item_prices,
#     taken one after another and held to commit (nothing is scanned). lock_timeout bounds each wait, so a
#     writer of tenants may wait for its tenants wait and the five later ones too: usually short, at worst about
#     30 s per try (six waits of up to 5 s), up to 3 tries.
#   - 2123: on users and billing_checkouts. 2125: on users and billing_checkouts.
#   - 2124: ACCESS EXCLUSIVE on billing_accounts while its three CHECKs are validated (an empty table).
# PgBouncer: new tables and a new column, so no PGB_SKIP; PgBouncer restarts after each of the four files.
# Smoke for #1465 is manual, after the deploy: on av1, upload one small image to the media library; it appears with
#   its preview; then delete that test image for good. Never replace a real file on prod.
# A failing R2 PUT is not logged (the r2 disk does not report; the refusal goes back to the uploader: a 422 for a
#   device upload, an error toast for «Thay tệp», a field error for add-by-URL), so the manual upload above is the only check of
#   #1465.
# Rollback: code only.
#   - The old code (0aa94fa5) never names the four new tables or the new column; they stay, empty.
#   - The old code never writes billing_accounts or subscriptions, so the new CHECKs never stop it. It does fire
#     the replaced billing_held_price_guard when it cancels a scheduled price (cancelled_at), and that guard only
#     reads subscriptions, checkouts and checkout lines, all empty, so it never refuses.
#   - A schema rollback (down() 2125 → 2122) restores every replaced guard body verbatim; it is safe only while
#     the new tables are empty, which holds until a later release opens checkouts.
# shellcheck shell=bash disable=SC2034
OLD=0aa94fa5ea1e35ee0066032b82e05d50248a6244
TARGET=777ecc4fb24b224c9c03931af159196ebb7a8669
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2122_01_01_000000_create_billing_checkouts 2123_01_01_000000_create_einvoices 2124_01_01_000000_harden_billing_guards 2125_01_01_000000_create_billing_attention_items)
declare -gA MIG_OK=(
    [2122_01_01_000000_create_billing_checkouts]="two new empty tables with guard functions and triggers; CREATE OR REPLACE of billing_held_price_guard; one transaction, lock_timeout 5 s; reviewed in #1464 (Opus 5.5, Fable 5.2)"
    [2123_01_01_000000_create_einvoices]="one new empty table with its guard function; one transaction, lock_timeout 5 s; reviewed in #1467 (Opus 5.5, Fable 5.2)"
    [2124_01_01_000000_harden_billing_guards]="three CHECKs on the empty billing_accounts (NOT VALID + VALIDATE), a column on the new billing_checkouts, CREATE OR REPLACE of three guard functions; one transaction, lock_timeout 5 s; reviewed in #1469 (Opus 5.5, Fable 5.2)"
    [2125_01_01_000000_create_billing_attention_items]="one new empty table with its guard function; CREATE OR REPLACE of billing_checkout_guard; one transaction, lock_timeout 5 s; reviewed in #1470 (Opus 5.5, Fable 5.2)"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
ACCOUNTS_BLANK_SQL="select count(*) from billing_accounts where (buyer_name ~ '[^[:space:]]' and invoice_email ~ '[^[:space:]]' and (buyer_kind <> 'company' or address ~ '[^[:space:]]')) is false"
CHECKOUT_TABLES_SQL="select count(*) from pg_class where oid in (to_regclass('public.billing_checkouts'), to_regclass('public.billing_checkout_lines'), to_regclass('public.einvoices'), to_regclass('public.billing_attention_items'))"
CHECKOUT_TRIGGERS_SQL="select count(*) from pg_trigger where not tgisinternal and tgrelid in (to_regclass('public.billing_checkouts'), to_regclass('public.billing_checkout_lines'), to_regclass('public.einvoices'), to_regclass('public.billing_attention_items'))"
ACCOUNT_CHECKS_SQL="select count(*) from pg_constraint where conrelid = 'public.billing_accounts'::regclass and conname like 'billing_accounts_%not_blank_check' and convalidated"
OPENED_XACT_SQL="select count(*) from pg_attribute where attrelid = 'public.billing_checkouts'::regclass and attname = 'opened_xact' and atttypid = 'xid8'::regtype"
CHECKOUT_GUARD_SQL="select count(*) from pg_proc where proname = 'billing_checkout_guard' and prosrc like '%billing_reference:%'"
SUBSCRIPTION_GUARD_SQL="select count(*) from pg_proc where proname = 'billing_subscription_guard' and prosrc like '%clock_timestamp()%'"
CHECKOUT_DELETE_GRANTS_SQL="select count(*) from (values ('public.billing_checkouts'), ('public.billing_checkout_lines'), ('public.einvoices'), ('public.billing_attention_items')) t(n) where has_table_privilege('app_user', t.n, 'DELETE')"
CHECKOUT_ROWS_SQL="select (select count(*) from billing_checkouts) + (select count(*) from einvoices) + (select count(*) from billing_attention_items)"

release_check() { # read-only, step 3 (after the dump, before migrate): 2124 validates three CHECKs on billing_accounts
    # a stop here changes nothing: the account rows that would fail are fixed by hand, then the deploy line runs again
    expect "tài khoản thanh toán thiếu tên, email hoá đơn hoặc địa chỉ công ty (2124 sẽ chặn)" "$(q "$ACCOUNTS_BLANK_SQL")" "0"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "đủ 4 bảng thanh toán và hoá đơn mới" "$(q "$CHECKOUT_TABLES_SQL")" "4"
    expect "đủ 6 trigger trên các bảng đó" "$(q "$CHECKOUT_TRIGGERS_SQL")" "6"
    expect "3 ràng buộc không để trống của tài khoản thanh toán đã VALIDATE" "$(q "$ACCOUNT_CHECKS_SQL")" "3"
    expect "cột opened_xact kiểu xid8" "$(q "$OPENED_XACT_SQL")" "1"
    expect "hàm chặn đơn thanh toán có khoá theo mã tham chiếu" "$(q "$CHECKOUT_GUARD_SQL")" "1"
    expect "hàm chặn gói thuê bao dùng giờ thật" "$(q "$SUBSCRIPTION_GUARD_SQL")" "1"
    expect "app_user không có quyền xoá trên 4 bảng mới" "$(q "$CHECKOUT_DELETE_GRANTS_SQL")" "0"
    expect "4 bảng mới đang trống" "$(q "$CHECKOUT_ROWS_SQL")" "0"
}

release_rollback() { # data the old code (0aa94fa5) cannot read
    echo "     Code cũ không đọc 4 bảng thanh toán mới và cột opened_xact: chúng ở lại, đang trống. Code cũ không ghi tài khoản thanh toán hay gói thuê bao; khi huỷ giá hẹn giờ nó chạy hàm chặn giá mới, nhưng hàm này chỉ đọc các bảng đang trống nên không chặn."
}
