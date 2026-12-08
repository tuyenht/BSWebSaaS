# Release file: prod 781105c6 → 999a9b57 (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/781105c6-999a9b57.sh
# Runs after bae95d3b-781105c6.sh (step 0 stops unless prod is at 781105c6).
# Range:
#   chore(deploy): release file bae95d3b → 781105c6 — five plans, An Vinh on «Chuyên nghiệp» (#1279) — release file only
#   docs: screens without a design wait for the owner; no prompts to Claude Design (#1281) — docs only
#   feat(tenancy): languages bought for one website add to the plan's language limit (#1280)
# What changes: #1280 adds the site-only key locales.extra (languages bought for one website); a website's language
#   limit = its own locales.max, else the plan's, else the default, plus locales.extra. Read paths: Entitlement
#   localeLimit, the languages screen, the default-language action, the dashboard step, the plan-change preview
#   (a site_features sub-select run inside each website's tenancy context, under RLS). No migration (site_features
#   already holds any key), no new .env key, no job, no schedule change, no package change. No website has
#   locales.extra yet, so every limit reads as before until a super_admin sets one.
#   Review: Opus 5.5 reviewer on 353b30258, no important findings; round 2 (f45c8d364) tests and docs only
#   (plans/reports/review-1280-locales-extra-261207.md).
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only. A locales.extra row set after the switch stays in site_features; the old code ignores the key
#   (it reads only locales.max), so that website falls back to its plan's limit until the release is redone.
# shellcheck shell=bash disable=SC2034
OLD=781105c64ca8ce54aa2e015b1003f1dba42b0042
TARGET=999a9b572a0c8e4397f461a054902ef980c48eb4
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/settings/languages" || true)
    expect "màn Ngôn ngữ website trả lời khách bằng chuyển sang đăng nhập (#1280)" "${n}" "302"
}

release_rollback() { # data the old code (781105c6) cannot read
    echo "     Không mất dữ liệu: không đổi bảng. Nếu sau khi lên bản này đã đặt locales.extra cho website nào, code cũ bỏ qua khoá đó (chỉ đọc locales.max): website ấy quay về giới hạn của gói cho tới khi lên lại bản này."
}
