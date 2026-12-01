# Release file: prod 1aba67b7 → 512321d8 (main on 01/12). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/1aba67b7-512321d8.sh
# Range (library upgrades in a release of their own, so they can be rolled back alone):
#   #1137 composer patch/minor group: laravel/framework 13.43.0 → 13.44.1, octane 2.25.0 → 2.26.0,
#         livewire 4.4.8 → 4.4.10 (security fix), spatie/laravel-permission 8.5.0 → 8.5.1, symfony 8.1 → 8.2
#         (5 security fixes), league/uri, commonmark; hamcrest kept on 2. No major.
#   #1136 npm patch/minor group: vite 8.3.8 → 8.4.0, sweetalert2 11.26.26, @axe-core/cli 4.14.1. No major.
#   #1177 tests only (sites board random addresses). #1171 documents only.
#   No migration, schedule, sanitizer, permission or .env change.
#   After the reload a Livewire page opened before it answers its first click with an error; a reload fixes it.
# shellcheck shell=bash disable=SC2034
OLD=1aba67b72d2613131e15b441754bab0269d489a4
TARGET=512321d8367e83e51401e9a9e7f7d018534e5245
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

DECLARED=(composer-lock npm)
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
    # a guest is sent to the login page: this shows the route and the worker answer, it does not render the screen
    local p
    for p in /admin /admin/content /admin/menus /admin/media /admin/taxonomies /admin/settings/general /admin/settings/advanced /admin/settings/permalinks /admin/settings/redirects; do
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
