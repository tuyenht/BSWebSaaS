# Release file: prod f3ec8015 → bae95d3b (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/f3ec8015-bae95d3b.sh
# Runs after e00a7162-f3ec8015.sh (step 0 stops unless prod is at f3ec8015).
# Range:
#   chore(deploy): release file e00a7162 → f3ec8015 (#1276) — release file only
#   fix(mail): a link in a mail template reads on the white card even when the website colour is light (#1277)
# What changes: one line of the mail template renderer and its test. No migration, no new .env key, no job,
#   no schedule change, no package change.
#   - #1277: a link's colour in a mail template is deepened (hue kept) until it reads 4.5:1 on the white
#     card; An Vinh's amber #f59e0b becomes #9f6707. Only mail rendered after the switch changes.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=f3ec80152efebb22f0b5b7734b3989e740bc612f
TARGET=bae95d3b4eddcc430133c97fdc7af5e493b18b30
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
}

release_rollback() { # data the old code (f3ec8015) cannot read
    echo "     Không có: bản này chỉ đổi màu liên kết trong thư và kiểm thử, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
