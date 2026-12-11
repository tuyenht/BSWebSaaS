# Release file: prod ea6b7c48 → d44c341a (main on 11/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/ea6b7c48-d44c341a.sh
# Runs after 2aa85b04-ea6b7c48.sh (step 0 stops unless prod is at ea6b7c48).
# Range (release 39; the rest is docs and the release 38 file):
#   feat(billing): open a checkout for a custom plan, holding its features as a set (#1483)
#   feat(billing): put a paid plan on one website and count what custom plans hold as they change (#1486)
#   Both: Opus 5.5 + Fable 5.2 PASS on the last round. They ship together, never #1483 alone: #1483 opens
#   custom-plan checkouts whose item counters only #1486 moves (release note of #1486).
# What changes:
#   - No migration, no schedule change, no .env key. Lang keys added (four languages).
#   - Custom-plan checkouts can be opened by code, but no route, screen or job calls OpenCheckout. For customers
#     it is also behind the platform switch billing.checkout_enabled (staff pass before it, OpenCheckout.php:544-546);
#     release_before (step 0) proves the switch absent (off).
#   - A website paying for a plan of its own keeps it when staff change the customer's plan.
#   - Item counters follow new counting rules (ItemCounters, billing:reconcile-counters, Catalog::withCustomers).
#   - Seen by platform staff only: a plain refusal when editing the custom plan on the Pricing board. Customers
#     see nothing new.
# One-off after the reload: billing:reconcile-counters. Preview = its --dry-run count (0 on a scratch DB; step 0
#   prints prod's subscription count, one of what the preview counts from, with each website's own plan and a
#   missing counter row). A non-zero preview is applied by the real run,
#   which logs each corrected item; with 0 the real run has nothing to correct (ReconcileItemCounters returns
#   before any write). The command already runs nightly at 20:25 UTC (routes/console.php:93, unchanged).
# Locks: the real run (only when the preview is not 0) takes billing_item_counters rows FOR UPDATE in item_id order
#   for its one transaction (ReconcileItemCounters.php:46-48); the dry run takes none.
# PgBouncer: no restart (no migration).
# Rollback: code only. The old code (ea6b7c48) reads the same schema; its own nightly billing:reconcile-counters
#   recounts the plan items' counters by its rules.
# shellcheck shell=bash disable=SC2034
OLD=ea6b7c48de5b9b9dd691fb586e7285e7d04827a0
TARGET=d44c341a886f06a5eabf4938f15de88bf05241d0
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
ONEOFFS=(reconcile_counters)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
CUSTOM_PLAN_SQL="select count(*) from billing_items i join plans p on p.id = i.plan_id where i.is_composition and i.code = 'plan.custom' and p.key = 'custom' and not i.is_sold and not p.is_active"
SUBSCRIPTION_ITEMS_SQL="select count(*) from subscription_items"
SUBSCRIPTIONS_SQL="select count(*) from subscriptions"

oneoff_reconcile_counters() {
    local out n
    case "$1" in
        preview) out=$(art billing:reconcile-counters --dry-run 2>&1) || die "billing:reconcile-counters --dry-run thất bại: $(tail -2 <<< "$out")"
            n=$(grep -oE '[0-9]+ item counter\(s\) drifted' <<< "$out" | grep -oE '^[0-9]+') || die "billing:reconcile-counters --dry-run không in «item counter(s) drifted»: $(tail -2 <<< "$out")"
            echo "$n" ;;
        apply) out=$(art billing:reconcile-counters 2>&1) || die "billing:reconcile-counters thất bại: $(tail -2 <<< "$out")"
            sed 's/^/     /' <<< "$out"
            expect "billing:reconcile-counters đã sửa đúng số xem trước" "$(grep -oE 'Corrected [0-9]+' <<< "$out" | grep -oE '[0-9]+$')" "$2" ;;
        verify)
            expect "gói tuỳ chỉnh vẫn có mặt, không bán, không bật" "$(q "$CUSTOM_PLAN_SQL")" "1" ;;
    esac
}

release_before() { # read-only, step 0 (a release without migrations skips release_check): checkouts stay closed to customers
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "gói tuỳ chỉnh có mặt, không bán, không bật (bản 38)" "$(q "$CUSTOM_PLAN_SQL")" "1"
    local n
    n=$(q "$SUBSCRIPTIONS_SQL")
    echo "     số subscriptions trên prod (lệnh đối soát đếm cả từ đây): ${n}"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "subscription_items vẫn trống" "$(q "$SUBSCRIPTION_ITEMS_SQL")" "0"
    expect "gói tuỳ chỉnh vẫn có mặt, không bán, không bật" "$(q "$CUSTOM_PLAN_SQL")" "1"
    expect "bộ đếm mục thanh toán không lệch" "$(oneoff_reconcile_counters preview)" "0"
}

release_rollback() { # data the old code (ea6b7c48) cannot read
    echo "     Không có dữ liệu mới: code cũ đọc cùng cấu trúc bảng. Bộ đếm của các gói được lệnh đối soát đêm của code cũ đếm lại theo cách cũ."
}
