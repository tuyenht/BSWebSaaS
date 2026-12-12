# Release file: prod ca8dfa8a → fdf1c4cd (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/ca8dfa8a-fdf1c4cd.sh
# Runs after 9f7b1402-ca8dfa8a.sh (step 0 stops unless prod is at ca8dfa8a).
# Range (release 46; the rest is the release 45 file):
#   feat(billing): staff correct an issued e-invoice and its buyer details (#1509); Opus 5.5 and Fable 5.2
#   passed (the billing room's note is in the PR body).
# What changes: four staff actions (CorrectInvoiceBuyer, CorrectIssuedInvoice, FillInvoiceLookup,
#   RequestOriginalAfterAccountFix) and a static helper on SaveBillingAccount that CorrectInvoiceBuyer uses; the
#   e-invoice runbook. None of the four, nor SaveBillingAccount, has a caller outside tests (no screen, route or
#   command), so nothing on prod reaches them. No migration, no lang, no config, no env, no schedule, no
#   PgBouncer step, no one-off.
# Smoke: the einvoices count must not change from step 0.
# Rollback: the old code (ca8dfa8a) lacks these actions; nothing on prod can call them, so no data needs undoing.
# shellcheck shell=bash disable=SC2034
OLD=ca8dfa8a4ca0a37f9475e52c95b54f75b562b447
TARGET=fdf1c4cd044a3e89bca28221bcd332d139fd79c6
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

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
    local n
    need_state einvoices-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "số hoá đơn điện tử không đổi so với bước 0" "$(q "$EINVOICES_SQL")" "$(cat "$STATE/einvoices-before")"
}

release_rollback() { # data the old code (ca8dfa8a) cannot read
    echo "     Không có dữ liệu cần xử lý: bản này chỉ thêm việc sửa hoá đơn điện tử và thông tin người mua; chưa có màn, đường dẫn hay lệnh nào gọi tới."
}
