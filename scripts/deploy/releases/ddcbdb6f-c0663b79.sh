# Release file: prod ddcbdb6f → c0663b79 (main on 02/12). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/ddcbdb6f-c0663b79.sh
# Range:
#   chore(deploy): release file 27917246 → ddcbdb6f (#1200)
#   docs(canvas): the publish gate checks each sent file against a fresh read of the canvas (#1202)
#   test(media): guard the wrapping place names and render the drawer's places block for axe (#1203)
#   ci(pest): the shard's test listing gets the shard's 1G (#1201)
#   fix(deploy): read the app's own log file after the reload, not docker logs (#1139)
#   feat(builder): page template library in «Trình dựng» (#1157)
#   feat(builder): clickable frame, insert at the right place, block toolbar (#1173)
#   feat(admin): undo/redo in the page builder, delete without asking, shortcuts (#1174)
#   No migration, schedule, sanitizer, permission, package or .env change. One new build input
#   (resources/css/sf-builder-bridge.css, the builder preview frame's styles). The engine of this
#   release (#1139) reads storage/logs/laravel.log in step 8 instead of docker logs.
#   Rollback: code only; no data or schema changed.
# shellcheck shell=bash disable=SC2034
OLD=ddcbdb6f73239a85750d17c7a264824133f54270
TARGET=c0663b79f78aa5b24953bc6262b5a5aa86f23a4c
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
    # a guest is sent to the login page: this shows the route and the worker answer, it does not render the screen
    local p
    for p in /admin /admin/content /admin/menus /admin/media /admin/taxonomies /admin/settings/general /admin/settings/advanced /admin/settings/permalinks /admin/settings/redirects /admin/notifications /admin/account /admin/settings/workflows; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}${p}" || true)
        expect "màn ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    done
    # the approval-workflow switchboard now lives on the platform console: its pages answer a guest with the login page
    for p in /sites /sites/01AAAAAAAAAAAAAAAAAAAAAAAA/workflows; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://website.baoson.net${p}" || true)
        expect "màn nền tảng ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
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
