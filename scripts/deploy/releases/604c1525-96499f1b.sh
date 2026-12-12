# Release file: prod 604c1525 → 96499f1b (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/604c1525-96499f1b.sh
# Runs after 932b69bf-604c1525.sh (step 0 stops unless prod is at 604c1525).
# Range (release 50; the rest is the release 49 file):
#   feat(billing): roll a plan's period at its end, and take payment for renewals (#1517); round 2 Opus 5.5
#   and Fable 5.2 passed (verdicts in the PR comments).
# What changes (git diff --name-status 604c15255 96499f1bb):
#   - new: RollPeriod (action), RollPeriods (billing:roll);
#   - changed: ApplyPaidCheckout, CancelSubscription, ConfirmPayment, ExpireBilling and ExpireBillingCommand
#     (a failing row is reported and counted, the rest go on; the answer line ends «; N failed.»), OpenRenewal,
#     RenewSubscriptions, CheckoutRefused, RenewalCheckouts, BillingServiceProvider (registers billing:roll);
#     lang texts in each of 4 files; plus tests and the release 49 file (tooling).
#   - schedule (routes/console.php): adds billing:renew hourlyAt(20) and billing:roll everyFifteenMinutes, both
#     withoutOverlapping(30). billing:expire stays as it is.
# The scheduled writers and what they can ever touch, whatever the dates:
#   - billing:roll: plan subscriptions that are active or past_due (moves them past due, renews or ends them,
#     retiring and adding item sets);
#   - billing:renew: refuses at once while the checkout switch is absent (RenewSubscriptions), so it opens
#     nothing; with the switch on it would read active/past_due plans;
#   - billing:expire: open or expired checkouts and pending subscriptions (release 49).
#   Step 0 stops unless the switch is absent and there are no active, past_due or pending subscriptions and no
#   open or expired checkouts at all, so none of the three can write on its first run or during the deploy (a
#   roll tick at :00/:15/:30/:45, renew at :20 or expire at :00 may run the new code before step 7 restarts
#   the scheduler). No new such row can appear: the
#   only writer of checkouts and first subscriptions is OpenCheckout, and nothing outside app/Modules/Billing
#   calls it or its callers; none of the changed actions has a caller outside app/Modules/Billing.
#   No migration, no config, no env, no PgBouncer step, no one-off.
# Smoke: billing:roll and billing:expire run once answer all zeros, billing:renew answers with the switched-off
#   refusal, and subscriptions and checkouts by status do not change from step 0.
# Rollback: the old code (604c1525) lacks billing:roll; with nothing it could touch at step 0, no data needs
#   undoing (the engine reverts the code; the schedule follows the code).
# shellcheck shell=bash disable=SC2034
OLD=604c15255ca45e0e31342bdc75ded5e5f1caa680
TARGET=96499f1bb1135568e45e178a3875096e92f7f55f
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(schedule)

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=(billing:renew billing:roll)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
# Everything billing:roll, billing:renew and billing:expire could ever touch, whatever its dates.
RUNNING_SUBS_SQL="select count(*) from subscriptions where status in ('active', 'past_due', 'pending')"
LIVE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao đang chạy, quá hạn hoặc chờ trả (billing:roll/expire có thể đụng tới)" "$(q "$RUNNING_SUBS_SQL")" "0"
    expect "đơn đang mở hoặc đã hết hạn (billing:expire có thể đụng tới)" "$(q "$LIVE_CHECKOUTS_SQL")" "0"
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
    out=$(art billing:roll 2>&1) || die "billing:roll lỗi: ${out}"
    expect "billing:roll chạy được và không có gì để làm" "$(grep -cF 'Renewed 0 plan(s); ended 0; 0 past due; 0 with a paid renewal staff must settle; 0 failed.' <<<"$out")" "1"
    out=$(art billing:renew 2>&1) || die "billing:renew lỗi: ${out}"
    expect "billing:renew từ chối vì công tắc đang tắt" "$(grep -cF 'Checkout is switched off (checkout_off)' <<<"$out")" "1"
    out=$(art billing:expire 2>&1) || die "billing:expire lỗi: ${out}"
    expect "billing:expire chạy được và không có gì để làm" "$(grep -cF 'Expired 0 checkout(s); cancelled 0 plan change checkout(s) past their days of grace; expired 0 plan(s) never paid; 0 failed.' <<<"$out")" "1"
    expect "thuê bao | đơn theo trạng thái không đổi so với bước 0" "$(q "$BY_STATUS_SQL")" "$(cat "$STATE/by-status-before")"
}

release_rollback() { # data the old code (604c1525) cannot read
    echo "     Bước 0 đã thấy không có thuê bao đang chạy/quá hạn/chờ trả hay đơn mở/hết hạn nào để billing:roll, billing:renew, billing:expire đụng tới."
    echo "     Bây giờ: thuê bao | đơn theo trạng thái = $(q "$BY_STATUS_SQL") (bước 0: $(cat "$STATE/by-status-before" 2>/dev/null || echo 'chưa ghi')); khác nhau thì đối chiếu trước khi chạy lại."
}
