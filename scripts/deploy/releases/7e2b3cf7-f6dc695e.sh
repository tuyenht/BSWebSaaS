# Release file: prod 7e2b3cf7 → f6dc695e (main on 12/12). Data and checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/7e2b3cf7-f6dc695e.sh
# Runs after d44c341a-7e2b3cf7.sh (step 0 stops unless prod is at 7e2b3cf7).
# Range (release 41; the rest is the release 40 file):
#   feat(media): the Trash is a place at the foot of the folder column (#1499), board 12 «Thùng rác»; reviewed by
#   Opus 5.5 (and a delta review), CI green on its head.
# What changes: in the admin Media library «Thùng rác» is an item at the foot of the «Thư mục» column (only for
#   someone with a delete right), the folder list scrolls inside a sticky block, and the Filter panel's
#   «Trạng thái» section is gone. Library.php loses the unused clearStatus; two lang keys go. No migration, no
#   config, no env, no queue or schedule change.
# Build: a new lazy chunk admin-media-folders.js (loaded by admin-lazy.js as 'bsMediaFolders'); the engine checks
#   the built manifest has it as a dynamic entry and that the new name lands in the built app.js.
# Rollback: code only; nothing is stored.
# shellcheck shell=bash disable=SC2034
OLD=7e2b3cf7f69489b8d0c9a017fbcfc811477d8229
TARGET=f6dc695e0fc6787c50436111560bbdb063854245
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
BUILD_DYNAMIC=(resources/js/admin-media-folders.js)
BUILD_MARKERS=("resources/js/app.js bsMediaFolders")
ONEOFFS_PRE=()
ONEOFFS=()

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/media" || true)
    expect "thư viện ảnh trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
}

release_rollback() { # data the old code (7e2b3cf7) cannot read
    echo "     Không có dữ liệu mới: chỉ đổi giao diện thư viện ảnh."
}
