# Release file: prod 96499f1b → e03cd3d0 (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/96499f1b-e03cd3d0.sh
# Runs after 604c1525-96499f1b.sh (step 0 stops unless prod is at 96499f1b).
# Range (release 51; the rest is the release 50 file):
#   feat(billing): staff change a website's plan now, with no checkout and no money (#1520); Opus 5.5 and
#   Fable 5.2 passed on 5f4a8ff8a (verdicts in the PR comments).
# What changes (git diff --name-status 96499f1bb e03cd3d05):
#   - new: ChangeSitePlanNow (action);
#   - changed: SchedulePlanChange (heldRows and setFeatures turn public, for the new action), CheckoutRefused;
#     lang texts in each of 4 files; plus tests and the release 50 file (tooling).
# Nothing calls ChangeSitePlanNow or SchedulePlanChange outside app/Modules/Billing (no screen, route,
#   command or schedule), so nothing on prod runs the new code yet. No migration, no schedule, no config, no
#   env, no PgBouncer step, no one-off.
# Step 0: the switch is absent and no subscription or checkout is in a status those jobs act on.
# Smoke: the release 50 jobs still answer as they did (billing:roll and billing:expire all zeros,
#   billing:renew the switched-off refusal), and subscriptions and checkouts by status do not change from step 0.
# Rollback: code only; nothing writes data in this range.
# shellcheck shell=bash disable=SC2034
OLD=96499f1bb1135568e45e178a3875096e92f7f55f
TARGET=e03cd3d0573d419298276001233bd52ab4c8e4f2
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
# the smoke expects the release 50 jobs to find nothing: step 0 checks there is nothing (any row would be news,
# since nothing on prod can open a checkout or a subscription yet)
RUNNING_SUBS_SQL="select count(*) from subscriptions where status in ('active', 'past_due', 'pending')"
LIVE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

release_before() { # read-only, step 0, old code serving
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao đang chạy, quá hạn hoặc chờ trả" "$(q "$RUNNING_SUBS_SQL")" "0"
    expect "đơn đang mở hoặc đã hết hạn" "$(q "$LIVE_CHECKOUTS_SQL")" "0"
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
