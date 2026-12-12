# Release file: prod 932b69bf → 604c1525 (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/932b69bf-604c1525.sh
# Runs after c0ba48e7-932b69bf.sh (step 0 stops unless prod is at 932b69bf).
# Range (release 49; the rest is the release 48 file):
#   feat(billing): open renewal orders, expire unpaid checkouts and plans, stop a plan at its period end
#   (#1514); round 2 Opus 5.5 and Fable 5.2 passed (verdicts in the PR comments).
# What changes (git diff --name-status 932b69bf7 604c15255):
#   - new: CancelSubscription, ExpireBilling, OpenRenewal (actions), ExpireBillingCommand (billing:expire),
#     RenewSubscriptions (billing:renew), RenewalHeldBack, RenewalSkipped, RenewalCheckouts;
#   - changed: ChangeSitePlan, ConfirmPayment, OpenCheckout, SchedulePlanChange, CheckoutRefused,
#     CheckoutCancellation, Catalog (Billing; audit() takes a null actor, logged as «system»),
#     BillingServiceProvider (registers the two commands); one text in each of 4 lang files.
#   - schedule (routes/console.php): adds billing:expire hourly, withoutOverlapping(30). billing:renew is
#     registered as a command but NOT scheduled; step 8 stops if schedule:list adds anything but billing:expire.
# The one live writer is the hourly billing:expire. Its first run would:
#   - mark open checkouts past expires_at as expired;
#   - cancel upgrade/addon checkouts (open or expired) more than 7 days past expires_at;
#   - expire pending subscriptions older than 7 days with no open/expired checkout ending within the last
#     7 days, retiring their item sets and cancelling their checkouts.
#   The command can only ever touch checkouts that are open or expired and subscriptions that are pending.
#   Step 0 stops unless there are none of either at all, whatever their dates, so no row can fall due during
#   the deploy (an hh:00 tick may run the new code before step 7 restarts the scheduler) or later. No new such
#   row can appear: the only writer is OpenCheckout, and nothing outside app/Modules/Billing calls it or its
#   callers (the checkout switch closes customers only; staff skip it). Everything else in the range
#   (staff/customer actions, renewal) has no caller outside app/Modules/Billing and tests; the live Pricing
#   screen reaches Catalog::audit only with a signed-in user.
#   No migration, no config, no env, no PgBouncer step, no one-off.
# Smoke: billing:expire run once answers 0/0/0, and subscriptions and checkouts by status do not change from
#   step 0.
# Rollback: the old code (932b69bf) lacks billing:expire; with nothing it could touch at step 0, it has written
#   nothing.
# shellcheck shell=bash disable=SC2034
OLD=932b69bf766a165b13801893a558c7920f6cb246
TARGET=604c15255ca45e0e31342bdc75ded5e5f1caa680
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(schedule)

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=(billing:expire)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
# Everything billing:expire could ever touch (ExpireBilling::checkouts, ::changeCheckouts, ::stale), whatever its
# dates: open or expired checkouts and pending subscriptions.
LIVE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
PENDING_SUBS_SQL="select count(*) from subscriptions where status = 'pending'"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "đơn đang mở hoặc đã hết hạn (billing:expire có thể đụng tới)" "$(q "$LIVE_CHECKOUTS_SQL")" "0"
    expect "thuê bao đang chờ trả (billing:expire có thể đụng tới)" "$(q "$PENDING_SUBS_SQL")" "0"
    local s
    s=$(q "$BY_STATUS_SQL")
    [[ -n "$s" ]] || die "đếm thuê bao và đơn theo trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/by-status-before"
    echo "     thuê bao | đơn theo trạng thái trước khi lên: ${s}"
}

release_smoke() {
    local n out
    need_state by-status-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    out=$(art billing:expire 2>&1) || die "billing:expire lỗi: ${out}"
    expect "billing:expire chạy được và không có gì để làm" "$(grep -cF 'Expired 0 checkout(s); cancelled 0 plan change checkout(s) past their days of grace; expired 0 plan(s) never paid.' <<<"$out")" "1"
    expect "thuê bao | đơn theo trạng thái không đổi so với bước 0" "$(q "$BY_STATUS_SQL")" "$(cat "$STATE/by-status-before")"
}

release_rollback() { # data the old code (932b69bf) cannot read
    echo "     Không có dữ liệu cần xử lý: bước 0 đã thấy không có đơn mở/hết hạn hay thuê bao chờ trả nào để billing:expire đụng tới; gia hạn chưa được lên lịch."
}
