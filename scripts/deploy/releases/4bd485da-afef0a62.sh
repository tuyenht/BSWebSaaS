# Release file: prod 4bd485da → afef0a62 (main on 08/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/4bd485da-afef0a62.sh
# Runs after fe97e2a5-4bd485da.sh (step 0 stops unless prod is at 4bd485da).
# Range:
#   chore(deploy): release file fe97e2a5 → 4bd485da (#1297) — release file only
#   perf(admin): close dialogs in the browser first and redraw only the image picker (#1298) — PHP, views, JS, tests
# What changes: admin dialogs close in the browser before the server answers; the «Chọn ảnh» picker redraws on its
#   own (island) instead of the whole screen. app.js grows about 0.9 KB (asset-budget line updated in #1298), so
#   step 6 builds. No migration, no job, no schedule, no config key, no content pack.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=4bd485da0ddac54246ef7279739729eee8cc7ec8
TARGET=afef0a629c55d34e369fb5f46d5720fcde9396df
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
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/media" || true)
    expect "thư viện ảnh trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
}

release_rollback() { # data the old code (4bd485da) cannot read
    echo "     Không có: bản này chỉ đổi cách đóng hộp thoại và vẽ lại hộp «Chọn ảnh» ở trang quản trị, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
