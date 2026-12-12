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
#     BillingServiceProvider (registers the two commands); texts in each of 4 lang files.
#   - schedule (routes/console.php): adds billing:expire hourly, withoutOverlapping(30). billing:renew is
#     registered as a command but NOT scheduled; step 8 stops if schedule:list adds anything but billing:expire.
# The one live writer is the hourly billing:expire. Its first run would:
#   - mark open checkouts past expires_at as expired;
#   - cancel upgrade/addon checkouts (open or expired) more than 7 days past expires_at;
#   - expire pending subscriptions older than 7 days with no open/expired checkout ending within the last
#     7 days, retiring their item sets and cancelling their checkouts.
#   Step 0 counts each of the three with the command's own predicates (ExpireBilling) and stops unless all are
#   0, so the first run finds nothing; checkouts stay closed (the switch is checked absent), so none can appear
#   before it. Everything else in the range (staff/customer actions, renewal) has no caller outside
#   app/Modules/Billing and tests; the live Pricing screen reaches Catalog::audit only with a signed-in user.
#   No migration, no config, no env, no PgBouncer step, no one-off.
# Smoke: subscriptions and checkouts by status do not change from step 0.
# Rollback: the old code (932b69bf) lacks billing:expire; with step 0's counts at 0 it has written nothing.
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
# What billing:expire's first run would touch (ExpireBilling::checkouts, ::changeCheckouts, ::stale).
DUE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status = 'open' and expires_at <= now()"
LATE_CHANGES_SQL="select count(*) from billing_checkouts where purpose in ('upgrade', 'addon') and status in ('open', 'expired') and expires_at < now() - make_interval(days => 7)"
STALE_PENDING_SQL="select count(*) from subscriptions s where s.status = 'pending' and s.created_at <= now() - make_interval(days => 7) and not exists (select 1 from billing_checkouts c where c.subscription_id = s.id and c.status in ('open', 'expired') and c.expires_at > now() - make_interval(days => 7))"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "đơn đang mở đã quá hạn trả (billing:expire sẽ chuyển sang hết hạn)" "$(q "$DUE_CHECKOUTS_SQL")" "0"
    expect "đơn nâng gói/mua thêm quá hạn hơn 7 ngày (billing:expire sẽ huỷ)" "$(q "$LATE_CHANGES_SQL")" "0"
    expect "thuê bao chờ trả quá 7 ngày (billing:expire sẽ cho hết hạn)" "$(q "$STALE_PENDING_SQL")" "0"
    local s
    s=$(q "$BY_STATUS_SQL")
    [[ -n "$s" ]] || die "đếm thuê bao và đơn theo trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/by-status-before"
    echo "     thuê bao | đơn theo trạng thái trước khi lên: ${s}"
}

release_smoke() {
    local n
    need_state by-status-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao | đơn theo trạng thái không đổi so với bước 0" "$(q "$BY_STATUS_SQL")" "$(cat "$STATE/by-status-before")"
}

release_rollback() { # data the old code (932b69bf) cannot read
    echo "     Không có dữ liệu cần xử lý: bước 0 đã thấy billing:expire không có gì để làm; gia hạn chưa được lên lịch."
}
