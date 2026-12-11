# Release file: prod e6fa2e1c → 0421580e (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/e6fa2e1c-0421580e.sh
# Runs after f6dc695e-e6fa2e1c.sh (step 0 stops unless prod is at e6fa2e1c).
# Range (release 43; the rest is the release 42 file):
#   feat(billing): staff confirm a bank transfer and the paid order applies its plan (#1502); Opus 5.5 and
#   Fable 5.2 passed (release note in the PR body).
# What changes: an action that records a confirmed bank transfer and applies the paid order's plan, its event,
#   a queued «payment received» mail and the locks around it. Nothing reaches it yet: there is no staff screen,
#   no route and no command, and checkouts stay closed (no billing.checkout_enabled setting on prod).
#   BillingLocks::run changes for every caller: it throws BillingRolledBack when nothing committed and reports,
#   without rethrowing, a failure after the commit. Its other callers (OpenCheckout, CancelCheckout through
#   CheckoutCancellation, SiteComposition::run) have no caller outside tests either; ApplyPaidCheckout uses
#   SiteComposition::applyInTenancy inside ConfirmPayment's run; billing:move-gift-languages only reads the
#   SiteComposition::REASON constant. No
#   migration, no config, no env, no schedule, no PgBouncer step, no one-off.
# Step 0 (release_before; a release without migrations skips release_check): no locales.extra row may be held by
#   anything but the paid plan (set_by null, reason = SiteComposition::REASON). The first-plan payment refuses a
#   website with such a row (SyncSiteFeatures refuses a bought key it does not own) and rolls everything back.
#   Release 42's mover moved 0 websites, so 0 is expected. If it is not 0: stop here; the fix is
#   billing:move-gift-languages (dry run, real run, count again), then launch again.
#   q() runs as the database owner, so RLS does not hide rows: the count covers every website.
# Rollback: the old code (e6fa2e1c) has no such action; nothing on prod can call it, so no data needs undoing.
# shellcheck shell=bash disable=SC2034
OLD=e6fa2e1c47f5fd04383e3bc13dcb4e80259e5651
TARGET=0421580edf0ec3588d299b05b7b600b5d6207ed3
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
FOREIGN_EXTRA_SQL="select count(*) from site_features where feature_key = 'locales.extra' and not (set_by is null and reason is not distinct from 'Gói website khách đã mua')"

release_before() { # read-only, step 0, old code serving
    expect "dòng locales.extra không do gói đã mua ghi (phải 0, nếu không lần trả tiền đầu bị từ chối)" "$(q "$FOREIGN_EXTRA_SQL")" "0"
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "vẫn không có dòng locales.extra lạ" "$(q "$FOREIGN_EXTRA_SQL")" "0"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
}

release_rollback() { # data the old code (e6fa2e1c) cannot read
    echo "     Không có dữ liệu cần xử lý: bản này chỉ thêm việc xác nhận chuyển khoản, chưa có màn, đường dẫn hay lệnh nào gọi tới, và thanh toán vẫn tắt."
}
