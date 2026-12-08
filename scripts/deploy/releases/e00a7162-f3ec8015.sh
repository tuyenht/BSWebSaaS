# Release file: prod e00a7162 → f3ec8015 (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/e00a7162-f3ec8015.sh
# Runs after c197366f-e00a7162.sh (step 0 stops unless prod is at e00a7162).
# Range:
#   chore(deploy): release file c197366f → e00a7162 (#1273) — release file only
#   fix(mail): a website's mail opens with its logo centred above the card; greeting stays dark (#1275)
# What changes: mail views, admin mail preview, four lang files and tests. No migration, no new .env key,
#   no job, no schedule change, no package change.
#   - #1275: the website's logo (or its name) sits centred above the mail card; the greeting stays dark;
#     the colour swatch label reads «Màu nút & liên kết». Mail queued before the switch renders with the
#     new views when its job runs (the views are looked up at render time; no view name is stored in a job).
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=e00a7162c4a55e268f63d354febb10251f918042
TARGET=f3ec80152efebb22f0b5b7734b3989e740bc612f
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

release_rollback() { # data the old code (e00a7162) cannot read
    echo "     Không có: bản này chỉ đổi mẫu thư, chữ và kiểm thử, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
