# Release file: prod bc98fb1e → b59e94ef (main on 30/11). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/bc98fb1e-b59e94ef.sh
# Range:
#   fix(errors): an upload sent to a screen that takes no files is a bad request, not a fault (#1145)
#   chore(deploy): release file (#1142)
#   bootstrap/app.php (exception handling) and one test only. No migration, route, schedule,
#   permission, package or .env change.
OLD=bc98fb1ef7495bbcda29467032f8a706514c283e
TARGET=b59e94efe4231517b607b7742bb536c1b380b665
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
    # the two screens the upload probes hit still answer
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/forgot-password" || true)
    expect "trang quên mật khẩu av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/forgot-password' || true)
    expect "trang quên mật khẩu website.baoson.net trả lời" "${n}" "200"
    # the capability profile's download button still links its PDF
    n=$(curl -s "https://${HOST}/ho-so-nang-luc" | grep -c 'href="https://files.baoson.net/[^"]*\.pdf"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "nút tải hồ sơ năng lực còn link PDF" "${n}" "có"
    n=$(curl -s "https://${HOST}/" | grep -c 'property="og:image"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "trang chủ còn thẻ og:image" "${n}" "có"
}
