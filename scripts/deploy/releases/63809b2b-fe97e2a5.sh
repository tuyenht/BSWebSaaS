# Release file: prod 63809b2b → fe97e2a5 (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/63809b2b-fe97e2a5.sh
# Runs after 19de7542-63809b2b.sh (step 0 stops unless prod is at 63809b2b).
# Range:
#   content(an-vinh): capability posts open with the photo title band the board draws (#1288) — content pack + tests
#   chore(deploy): release file 19de7542 → 63809b2b (#1290) — release file only
#   test: sign Facebook deletion requests with the frozen second the controller reads (#1291) — tests only
# What changes: database/content-packs/an-vinh/posts.json only (the five capability posts open with a page_header
#   block over media slots that already exist: cad-1, edm-1, inspect-1, cnc-1, weld-1). No migration, no job, no
#   schedule, no config key, no CSS/JS, no PHP outside tests (#1291 fixes a test that failed when the clock ticked).
# The pack is not loaded here: after the deploy, plans/tools/anvinh-capability-band-load-261207.sh preview (read
#   only), then its apply (pg_dump first, then site:load-content with the printed plan; a post an admin edited is
#   skipped), then verify: each of the five posts has page-band__bg and no post-cover.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes (the pack load is a separate step with its own dump).
# shellcheck shell=bash disable=SC2034
OLD=63809b2b9352e815c979c0094d8eddcecddb9843
TARGET=fe97e2a5d83a41f58d7c7b642ddc7b887ae50d85
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(content-pack)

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
    # the pack is loaded after the deploy (separate script): the post still answers on the old content
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/gia-cong-phay-tien-cnc" || true)
    expect "bài năng lực /gia-cong-phay-tien-cnc trả lời" "${n}" "200"
}

release_rollback() { # data the old code (63809b2b) cannot read
    echo "     Không có: bản này chỉ đổi tệp gói nội dung An Vinh (chưa nạp), không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
