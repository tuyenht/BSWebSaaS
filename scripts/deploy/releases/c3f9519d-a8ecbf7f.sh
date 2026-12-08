# Release file: prod c3f9519d → a8ecbf7f (main on 06/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/c3f9519d-a8ecbf7f.sh
# Range:
#   chore(deploy): release file 7b3a24f0 → c3f9519d (#1252) — release file only
#   docs(claude): a server-task deploy still needs the owner's OK for that release (#1254) — docs only
#   docs(claude): the owner designs every screen; sessions never design on their own (#1256) — docs only
#   fix(packs): a content pack names its pictures by slot only, in bodies as in block slots (#1211)
#   fix(cms): a save that leaves a page body alone keeps it byte for byte (#1258, closes #1257)
# What changes: PHP and tests only. No migration, no package, no job, no new .env key, no asset change.
#   - #1211: importing a content pack refuses a picture named by anything but its slot, in page bodies as in
#     block slots (PackValidator). Packs already imported are not touched.
#   - #1258: a status, title or empty save of a page/post language no longer runs its stored body through the
#     sanitizer again, so a body stored under an older rule set is no longer rewritten without a revision.
#     A body that is set is still cleaned (ADR-19).
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=c3f9519d1d31267148c5dee823544e668cc113dd
TARGET=a8ecbf7f0080ad27c4fba1ba382a22584c9de127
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
release_rollback() { # data the old code (c3f9519d) cannot read
    echo "     Không có: bản này không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
