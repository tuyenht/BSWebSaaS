# Release file: prod fdf1c4cd → c0ba48e7 (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/fdf1c4cd-c0ba48e7.sh
# Runs after ca8dfa8a-fdf1c4cd.sh (step 0 stops unless prod is at fdf1c4cd).
# Range (release 47; the rest is the release 46 file):
#   feat(billing): a website's plan changes from its next period, with no money now (#1510); round 3 Opus 5.5
#   and Fable 5.2 passed (verdicts in the PR comments).
# What changes:
#   - new: SchedulePlanChange (plan/composition/cancel/byHand for the next period) and NoYearlyFigure;
#   - changed: ChangeSitePlan (the change checkout now expires by period end - 1 day; commitment counts only for
#     a custom plan still under it), ApplyPaidCheckout (a paid change keeps the commitment columns),
#     HeldPeriod (price lookup split out as readyPrice), QuoteSiteComposition, CheckoutRefused (3 reasons),
#     OpenCheckout::authorizedSite turns public; 3 refusal texts in each of 4 lang files.
#   None of the changed or new classes (SchedulePlanChange, ChangeSitePlan, ApplyPaidCheckout, HeldPeriod,
#   QuoteSiteComposition, OpenCheckout, NoYearlyFigure), nor ConfirmPayment (ApplyPaidCheckout's only caller), is
#   reached from a screen, route, command, job or listener on prod: grep of app/, routes/, resources/, config/
#   and bootstrap/ finds them only inside app/Modules/Billing (outside it, only doc comments in migrations).
#   No migration, no config, no env, no schedule, no PgBouncer step, no one-off.
# Smoke: the counts of scheduled next-period changes and of item sets must not change from step 0.
# Rollback: the old code (fdf1c4cd) lacks these actions; nothing on prod can call them, so no data needs undoing.
# shellcheck shell=bash disable=SC2034
OLD=fdf1c4cd044a3e89bca28221bcd332d139fd79c6
TARGET=c0ba48e797a77153f2707471a6802be0a08e5b85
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
NEXT_CHANGES_SQL="select count(*) from subscriptions where next_item_id is not null or next_cycle is not null"
ITEM_SETS_SQL="select count(*) from subscription_item_sets"

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    local n s
    n=$(q "$NEXT_CHANGES_SQL")
    s=$(q "$ITEM_SETS_SQL")
    [[ "$n" =~ ^[0-9]+$ && "$s" =~ ^[0-9]+$ ]] || die "đếm thuê bao đổi kỳ sau / bộ gói không ra số: '$n' '$s'"
    printf '%s\n' "$n" > "$STATE/next-changes-before"
    printf '%s\n' "$s" > "$STATE/item-sets-before"
    echo "     thuê bao có đổi gói kỳ sau trước khi lên: ${n}; số bộ gói: ${s}"
}

release_smoke() {
    local n
    need_state next-changes-before 0
    need_state item-sets-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao có đổi gói kỳ sau không đổi so với bước 0" "$(q "$NEXT_CHANGES_SQL")" "$(cat "$STATE/next-changes-before")"
    expect "số bộ gói không đổi so với bước 0" "$(q "$ITEM_SETS_SQL")" "$(cat "$STATE/item-sets-before")"
}

release_rollback() { # data the old code (fdf1c4cd) cannot read
    echo "     Không có dữ liệu cần xử lý: bản này chỉ thêm việc đổi gói từ kỳ sau và chỉnh đơn đổi gói; chưa có màn, đường dẫn hay lệnh nào gọi tới."
}
