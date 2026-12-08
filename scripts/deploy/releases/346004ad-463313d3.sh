# Release file: prod 346004ad → 463313d3 (main on 01/12). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/346004ad-463313d3.sh
# Range:
#   fix(admin): shared seg reads aria-checked, leads search row, drop unused lang keys (#1156)
#   test(concurrency): hammer tells the no-permission card from the content list (#1155)
#   chore(deploy): release file (#1153)
#   Views, app.css, lang and tests only. No migration, schedule, sanitizer, permission, package
#   or .env change.
OLD=346004ada9816d7a000ac8ba4a855ee503849cd6
TARGET=463313d395752941ca128761a74d08d89e892f0d
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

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
    local n since
    # errors the app wrote to its own log (UTC) in the last 20 minutes: time and level only, a message can
    # hold personal data. Printed for the report, not a stop: a visitor's bad request can log one too
    since=$(date -u -d '20 minutes ago' '+[%Y-%m-%d %H:%M:%S]')
    n=$(LC_ALL=C awk -v s="$since" 'substr($0,1,21) >= s && /^\[[0-9-]+ [0-9:]+\] (production|laravel)\.(ERROR|CRITICAL|ALERT|EMERGENCY):/ { print $1, $2, $3 }' "$PROD/storage/logs/laravel.log" 2>/dev/null | tee /dev/stderr | grep -c . || true)
    note "lỗi trong storage/logs/laravel.log 20 phút qua: ${n:-0}"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/login' || true)
    expect "trang đăng nhập website.baoson.net trả lời" "${n}" "200"
    # the screens this release changed still answer (a guest is sent to the login page)
    local p
    for p in /admin /admin/content /admin/settings/redirects /admin/settings/general /admin/forms /admin/media /admin/blocks; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}${p}" || true)
        expect "màn ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    done
    # an old .html address answers 404 (not 500) with the storefront's own page
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/khong-co-trang-nay.html" || true)
    expect "địa chỉ cũ .html không có trả lời 404" "${n}" "404"
    # the capability profile's download button still links its PDF
    n=$(curl -s "https://${HOST}/ho-so-nang-luc" | grep -c 'href="https://files.baoson.net/[^"]*\.pdf"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "nút tải hồ sơ năng lực còn link PDF" "${n}" "có"
    n=$(curl -s "https://${HOST}/" | grep -c 'property="og:image"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "trang chủ còn thẻ og:image" "${n}" "có"
}
