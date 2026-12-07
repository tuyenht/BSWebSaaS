# Release file: prod fe97e2a5 → 4bd485da (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/fe97e2a5-4bd485da.sh
# Runs after 63809b2b-fe97e2a5.sh (step 0 stops unless prod is at fe97e2a5).
# Range:
#   chore(deploy): release file 63809b2b → fe97e2a5 (#1293) — release file only
#   docs(rules): time-limit edge cases in tests need a frozen clock (#1294) — docs only
#   fix(storefront): a post's opening title band spans the page above its columns (#1295) — PHP + theme + tests
# What changes: a post whose body opens with a title band (page_header) prints that band full width above the text
#   and its side column (PageRenderer splits it off; themes/default/layouts/post.blade.php prints it), instead of
#   inside the text column. No migration, no job, no schedule, no config key, no CSS/JS, no content pack.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=fe97e2a5d83a41f58d7c7b642ddc7b887ae50d85
TARGET=4bd485da0ddac54246ef7279739729eee8cc7ec8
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
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/gia-cong-phay-tien-cnc" || true)
    expect "bài năng lực /gia-cong-phay-tien-cnc trả lời" "${n}" "200"
    # the title band now comes before the post body (it used to sit inside it); still one h1 and one priority image
    local html band body
    html=$(curl -s "https://${HOST}/gia-cong-phay-tien-cnc" || true)
    band=$(grep -bo '<section class="page-band' <<<"${html}" | head -1 | cut -d: -f1)
    body=$(grep -bo 'class="post__body' <<<"${html}" | head -1 | cut -d: -f1)
    expect "dải tiêu đề nằm trước thân bài" "$([[ -n "${band}" && -n "${body}" && "${band}" -lt "${body}" ]] && echo yes || echo no)" "yes"
    expect "một thẻ h1" "$(grep -o '<h1' <<<"${html}" | wc -l | tr -d ' ')" "1"
    expect "một ảnh ưu tiên tải" "$(grep -o 'fetchpriority="high"' <<<"${html}" | wc -l | tr -d ' ')" "1"
}

release_rollback() { # data the old code (fe97e2a5) cannot read
    echo "     Không có: bản này chỉ đổi cách in dải tiêu đề của bài, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
