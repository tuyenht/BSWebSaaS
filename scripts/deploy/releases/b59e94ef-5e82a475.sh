# Release file: prod b59e94ef → 5e82a475 (main on 30/11). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/b59e94ef-5e82a475.sh
# Range:
#   feat(admin): lists and leads inbox follow their boards (#1143)
#   feat(admin): no-permission cards, shared plan lock and option row (#1150)
#   feat(admin): shared slug field, settings on the language bar, image sheet in the writing frame (#1149)
#   feat(admin): phone image picker, storefront old-page 404, redirect CSV import (#1147)
#   chore(deploy): release file (#1148)
#   No migration, package or .env change. New: config/livewire.php (temporary uploads: 1 MB, own local
#   disk `livewire-tmp` in config/filesystems.php, throttle) and the hourly `uploads:purge-temporary`.
OLD=b59e94efe4231517b607b7742bb536c1b380b665
TARGET=5e82a4754b06b14152f57e223662093b5c4b3bcd
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# sanitizer: #1149 widens the full profile for the image sheet (figure, figcaption, data-size and
# data-align from fixed lists); Opus and Fable 5.2 reviewed it (58 hostile inputs, none got through).
# Stored content is not rewritten: the engine's resanitize runs as a dry run only.
# schedule: #1147 adds the hourly uploads:purge-temporary.
DECLARED=(sanitizer schedule)
MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=(uploads:purge-temporary)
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
    for p in /admin /admin/content /admin/settings/redirects /admin/settings/general /admin/forms /admin/media; do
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
