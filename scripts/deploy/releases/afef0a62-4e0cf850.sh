# Release file: prod afef0a62 → 4e0cf850 (main on 08/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/afef0a62-4e0cf850.sh
# Runs after 4bd485da-afef0a62.sh (step 0 stops unless prod is at afef0a62).
# Range:
#   chore(deploy): release file 4bd485da → afef0a62 (#1302) — release file only
#   perf(admin): media library move dialogs close in the browser first (#1305) — views, tests
#   perf(admin): close the editor's questions, file dialog and option lists in the browser first (#1304) — views, JS, tests
#   feat(storefront): a news list's own search box finds posts of that category (#1301) — PHP, Blade, CSS, lang, tests
# What changes: more admin dialogs close before the server answers; a news list gets its own «Tìm bài viết» box
#   (a search result page is noindex,follow with the list's canonical). Three lang keys in vi/en/ja/zh, CSS in
#   sf-lists.css (budget line updated in #1301), so step 6 builds. No migration, no job, no schedule, no config
#   key, no content pack.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=afef0a629c55d34e369fb5f46d5720fcde9396df
TARGET=4e0cf850b0fc448b672d431d677c65325d180306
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
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/media" || true)
    expect "thư viện ảnh trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    # a query string the edge has not cached: the search result page of the news list
    n=$(curl -s "https://${HOST}/tin-tuc?q=may&smoke=$(date +%s)" | grep -c 'content="noindex,follow"' || true)
    expect "trang kết quả tìm trong «Tin tức» có noindex,follow" "${n}" "1"
}

release_rollback() { # data the old code (afef0a62) cannot read
    echo "     Không có: bản này chỉ đổi cách đóng hộp thoại ở trang quản trị và thêm ô tìm bài trong danh sách tin, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
