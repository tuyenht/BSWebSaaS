# Release file: prod 937219e0 → 8dd37a03 (main on 03/12). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/937219e0-8dd37a03.sh
# Range:
#   chore(media): drop the six «picker_kind_*» texts nothing shows any more (#1209)
#   chore(deploy): release file c0663b79 → 937219e0 (#1212)
#   feat(platform): link Google/Facebook to an operator's own account from the console (#1206)
#   fix(account): platform staff cannot turn the authenticator app off on a website either (#1210)
#   fix(media): every «where it is used» group lists at most 50 places, then «And N more places.» (#1213)
#   No migration, schedule, sanitizer, permission, package, config or .env change. One new route on the
#   console host (POST /oauth/{provider}/start); the shared /oauth/callback gains a console branch.
#   #1206 and #1210 were reviewed by Opus 5.5 and Fable 5.2 (plans/reports/wave-261202/reviews-1206-1210-record.md).
#   Rollback: code only; no data or schema changed (a linked account row is the same row the website page writes).
# shellcheck shell=bash disable=SC2034
OLD=937219e0e904184bfc5ce5819411390fca467dc4
TARGET=8dd37a033eb8db7e70dff136f14995df8478933b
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
    local n
    # the app log since the reload is read by the engine itself in step 8 (#1139)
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
    for p in /sites /sites/01AAAAAAAAAAAAAAAAAAAAAAAA/workflows /account; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://website.baoson.net${p}" || true)
        expect "màn nền tảng ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    done
    # #1206: the console starts a Google/Facebook link only by POST (a GET is not a route there); the website's start is unchanged
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/account?tab=linked' || true)
    expect "tab tài khoản liên kết trên mặt nền tảng trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/oauth/google/start' || true)
    expect "mặt nền tảng không mở liên kết Google bằng GET" "${n}" "404"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/oauth/google/start" || true)
    expect "nút Google trên trang đăng nhập website vẫn dẫn đi như trước" "${n}" "302"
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
