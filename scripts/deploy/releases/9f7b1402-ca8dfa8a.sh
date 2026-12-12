# Release file: prod 9f7b1402 → ca8dfa8a (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/9f7b1402-ca8dfa8a.sh
# Runs after 0421580e-9f7b1402.sh (step 0 stops unless prod is at 9f7b1402).
# Range (release 45; the rest is the release 44 file):
#   feat(billing): a website's plan moves up mid-period, paid for the days left (#1506);
#   feat(billing): queue original e-invoices for the issuer and record ones issued by hand (#1507).
#   Opus 5.5 and Fable 5.2 passed both (the billing room's notes are in the PR bodies).
# What changes: proration for a mid-period plan change (ChangeSitePlan); an e-invoice queue: a listener on CheckoutPaid queues
#   IssueEInvoiceJob (Horizon restarts at step 7 as usual), staff actions that record an invoice issued by hand,
#   and a new schedule entry billing:issue-invoices (every 15 minutes, withoutOverlapping, routes/console.php).
#   The issuer bound on prod is ManualBkavIssuer (BillingServiceProvider.php:50), a ManualEInvoiceIssuer: the sweep
#   returns before reading anything and nothing calls an outside service. No migration (the einvoices tables
#   already exist), no env key, no config, no PgBouncer step, no one-off.
# Reach on prod: ChangeSitePlan, OpenCheckout, ConfirmPayment, ApplyPaidCheckout, RecordInvoiceIssued and
#   RetryInvoice have no caller outside app/Modules/Billing (no screen, route or command), so no checkout is paid
#   and no invoice is queued. The billing.checkout_enabled setting (absent, checked at step 0 and in the smoke)
#   gates customers only. The one new path that runs is the scheduler's billing:issue-invoices every 15 minutes,
#   which returns at once for the by-hand issuer.
# Smoke: the engine's step 8 compares schedule:list with SCHEDULE_ADDED; this file also runs the sweep once (it
#   must say the issuer is by hand) and checks the einvoices count did not change from step 0.
# Rollback: the old code (9f7b1402) has no sweep or listener; the schedule entry goes with the code. Nothing on
#   prod calls the new paths, so no data needs undoing.
# shellcheck shell=bash disable=SC2034
OLD=9f7b14022d85f2b68964f3419f1125afe2268e5b
TARGET=ca8dfa8a4ca0a37f9475e52c95b54f75b562b447
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(schedule)

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=(billing:issue-invoices)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
EINVOICES_SQL="select count(*) from einvoices"

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    local n
    n=$(q "$EINVOICES_SQL")
    [[ "$n" =~ ^[0-9]+$ ]] || die "đếm einvoices không ra số: '$n'"
    printf '%s\n' "$n" > "$STATE/einvoices-before"
    echo "     số hoá đơn điện tử trên prod trước khi lên: ${n}"
}

release_smoke() {
    local n out
    need_state einvoices-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    out=$(art billing:issue-invoices 2>&1) || die "billing:issue-invoices thất bại: $(tail -2 <<< "$out")"
    n=0; grep -q "issuing by hand" <<< "$out" && n=1
    expect "billing:issue-invoices chạy được và bên xuất hoá đơn là nhập tay" "${n}" "1"
    expect "số hoá đơn điện tử không đổi so với bước 0" "$(q "$EINVOICES_SQL")" "$(cat "$STATE/einvoices-before")"
}

release_rollback() { # data the old code (9f7b1402) cannot read
    echo "     Không có dữ liệu cần xử lý: thanh toán vẫn tắt nên không có đơn nào được áp gói hay xếp hoá đơn; lịch billing:issue-invoices đi theo code cũ (không có)."
}
