# Release file: prod 0421580e → 9f7b1402 (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/0421580e-9f7b1402.sh
# Runs after e6fa2e1c-0421580e.sh (step 0 stops unless prod is at 0421580e).
# Range (release 44; the rest is the release 43 file):
#   feat(billing): staff resolve the money waiting for them after a payment (#1504); release note in the PR body.
# What changes: two actions for staff (ResolveAttention, ResolveAttentionItem) and AttentionQueue, which settle
#   money left waiting after a payment; ConfirmPayment uses AttentionQueue too; seven refusal texts in four
#   languages. Nothing reaches them yet: ResolveAttention and ResolveAttentionItem have no caller outside tests,
#   ConfirmPayment's only caller is ResolveAttentionItem, there is no staff screen, and OpenCheckout still has no
#   caller, so no checkout opens (step 0 and the smoke also check that the billing.checkout_enabled setting, which
#   gates customers only, is absent). No migration, no permission, no config, no env, no schedule, no PgBouncer
#   step, no one-off.
# Rollback: the old code (0421580e) lacks these actions; nothing on prod can call them, so no data needs undoing.
# shellcheck shell=bash disable=SC2034
OLD=0421580edf0ec3588d299b05b7b600b5d6207ed3
TARGET=9f7b14022d85f2b68964f3419f1125afe2268e5b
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

release_before() { # read-only, step 0, old code serving (a release without migrations skips release_check)
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
}

release_rollback() { # data the old code (0421580e) cannot read
    echo "     Không có dữ liệu cần xử lý: bản này chỉ thêm việc xử lý khoản tiền chờ sau thanh toán, chưa có màn, đường dẫn hay lệnh nào gọi tới, và thanh toán vẫn tắt."
}
