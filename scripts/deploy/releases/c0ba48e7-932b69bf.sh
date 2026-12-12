# Release file: prod c0ba48e7 → 932b69bf (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/c0ba48e7-932b69bf.sh
# Runs after fdf1c4cd-c0ba48e7.sh (step 0 stops unless prod is at c0ba48e7).
# Range (release 48; the rest is the release 47 file):
#   feat(billing): staff request replacement and adjustment e-invoices (#1512); round 3 Opus 5.5 and Fable 5.2
#   passed (verdicts in the PR comments).
# What changes:
#   - new: RequestReplacement, RequestAdjustment, WithdrawInvoiceRequest (staff actions), AdjustmentTurn;
#     changed: InvoiceDesk (helpers added), RecordInvoiceIssued, IssueEInvoiceJob, InvoiceLocks, InvoiceQueue,
#     InvoiceRefused, the sweep command; 17 texts in each of 4 lang files. The original-invoice listener is not
#     in the range (it already went through InvoiceDesk).
#   - schedule (routes/console.php): billing:issue-invoices keeps its name and every-15-minutes slot; its
#     overlap lock goes from the default day to 30 minutes, and the sweep now covers every requested kind, not
#     only originals. Names are unchanged, so step 8 expects nothing added or removed. The lock name does not
#     hold its expiry, so a lock left by a killed sweep under the old day-long expiry would hold off the next
#     sweeps until it ends; on prod the sweep does nothing (below), so that would cost nothing.
#   Live paths on prod: the three staff actions have no caller outside tests (no screen, route or command).
#   The listener runs only on CheckoutPaid, which only ConfirmPayment raises, and nothing outside
#   app/Modules/Billing reaches ConfirmPayment. The sweep runs every 15 minutes, but the bound issuer is the
#   by-hand one (BillingServiceProvider), so it returns before any query.
#   No migration (2123 is live), no config, no env, no PgBouncer step, no one-off.
# Smoke: the sweep answers with the by-hand line, and the einvoices count by kind and status does not
#   change from step 0.
# Rollback: the old code (c0ba48e7) lacks these actions; nothing on prod can call them, so no data needs undoing.
# shellcheck shell=bash disable=SC2034
OLD=c0ba48e797a77153f2707471a6802be0a08e5b85
TARGET=932b69bf766a165b13801893a558c7920f6cb246
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(schedule)

MIGRATIONS=()
declare -gA MIG_OK=()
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

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
EINVOICES_BY_KIND_SQL="select coalesce(string_agg(kind || ':' || status || '=' || n, ',' order by kind, status), 'none') from (select kind, status, count(*) as n from einvoices group by kind, status) t"

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    local s
    s=$(q "$EINVOICES_BY_KIND_SQL")
    [[ -n "$s" ]] || die "đếm einvoices theo loại không ra kết quả"
    printf '%s\n' "$s" > "$STATE/einvoices-by-kind-before"
    echo "     hoá đơn điện tử theo loại và trạng thái trước khi lên: ${s}"
}

release_smoke() {
    local n out
    need_state einvoices-by-kind-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    out=$(art billing:issue-invoices 2>&1) || die "billing:issue-invoices lỗi: ${out}"
    expect "billing:issue-invoices chạy được và bên xuất hoá đơn là nhập tay" "$(grep -c 'issuing by hand' <<<"$out")" "1"
    expect "hoá đơn điện tử theo loại và trạng thái không đổi so với bước 0" "$(q "$EINVOICES_BY_KIND_SQL")" "$(cat "$STATE/einvoices-by-kind-before")"
}

release_rollback() { # data the old code (c0ba48e7) cannot read
    echo "     Không có dữ liệu cần xử lý: bản này chỉ thêm việc yêu cầu hoá đơn thay thế/điều chỉnh; chưa có màn, đường dẫn hay lệnh nào gọi tới."
}
