# Release file: prod a9ce07f7 → 27917246 (main on 02/12). Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/a9ce07f7-27917246.sh
# Range:
#   chore(deploy): release file 5c4c28ea → a9ce07f7 (#1196)
#   refactor(media): a file is read from its row only, never from a storage key in content (#1141)
#   No migration, schedule, sanitizer, permission, package or .env change.
#   #1141 reads a file from its row only: release_before stops the release (on the old code, before anything
#   changes) while media:refs-by-id still finds a reference that would break; release_smoke checks that the
#   pictures of five pages (and the share tags on /) are still there. Rollback: the old release reads the same data.
# shellcheck shell=bash disable=SC2034
OLD=a9ce07f7d22d22f672f11ef63499e4a901d8caef
TARGET=2791724692db9ddb98ba586764018801fea1662f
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

# Put into the release file that carries the "files are read from their row only" change.
# Read-only on the OLD code, before anything on prod is changed (the command also writes its JSON report under storage/app/media-refs-by-id).
# Stops the release when: a reference still needs converting, a key matches no file, a converted picture would name a file in the Trash,
# a website failed, rows remain to rewrite, or a brand image holds an outside address (shown today, not after the change).
# Counted-only addresses, old keys kept beside the new shape and unknown block types are printed as notes: the change does not read them by key.
media_refs_clean() {
    local x tot label name v n stop=""
    x=$(art media:refs-by-id --site=all 2>&1) || { printf '%s\n' "$x"; die "media:refs-by-id lỗi: chưa đổi gì, nhắn AI"; }
    tot=$(printf '%s\n' "$x" | grep -E '^Total: ' | tail -n 1 || true)
    [ -n "$tot" ] || { printf '%s\n' "$x"; die "media:refs-by-id không in dòng Total: chưa đổi gì, nhắn AI"; }
    for label in 'converted:chỗ cần đổi sang mã' 'unmatched:địa chỉ không khớp tệp nào' 'pictures in the Trash that stop showing:ảnh trong Thùng rác sẽ thôi hiện' 'websites failed:website đếm lỗi'; do
        name=${label#*:}; label=${label%%:*}
        v=$(printf '%s\n' "$tot" | grep -oE "[0-9]+ ${label}" | grep -oE '^[0-9]+' || true)
        [ -n "$v" ] || { printf '%s\n' "$tot"; die "media:refs-by-id: không đọc được số «${label}»: chưa đổi gì, nhắn AI"; }
        [ "$v" = 0 ] || stop="${stop} ${name}: ${v};"
    done
    # grep -c reads its whole input, so no early exit can hide a match (pipefail + grep -q could).
    # Each website prints `  rows to rewrite: entries 3, entry_translations 0, settings.general.brand 0.`
    n=$(printf '%s\n' "$x" | grep -cE '^  rows to rewrite: .* [1-9][0-9]*(,|\.$)' || true)
    [ "$n" = 0 ] || stop="${stop} website còn dòng cần ghi lại: ${n};"
    n=$(printf '%s\n' "$x" | grep -cF 'shown until the contract' || true)
    [ "$n" = 0 ] || stop="${stop} ảnh thương hiệu dùng địa chỉ ngoài thư viện: ${n};"
    if [ -n "$stop" ]; then
        printf '%s\n' "$x"; die "còn chỗ sẽ hỏng sau khi đổi:${stop} chưa đổi gì, nhắn AI"
    fi
    echo "OK   media:refs-by-id: không còn chỗ nào trong phạm vi lệnh đếm sẽ hỏng khi đọc tệp theo mã (mô tả sản phẩm không nằm trong phép đếm)"
    printf '%s\n' "$tot" | grep -oE '[1-9][0-9]* (file addresses left in places only counted|old keys kept beside the new shape|blocks of an unknown type)' \
        | sed -E 's/^([0-9]+) file addresses.*/GHI CHÚ \1 địa chỉ tệp ở chỗ chỉ đếm (không chỗ nào đọc theo địa chỉ)/; s/^([0-9]+) old keys.*/GHI CHÚ \1 địa chỉ cũ nằm cạnh mã (đọc theo mã trước)/; s/^([0-9]+) blocks.*/GHI CHÚ \1 khối loại lạ không đọc được/' || true
}

# What #1141 reads by row, counted on the old code (step 0) and again after the change, straight from the
# app container (the engine's `page`: no edge cache, so step 8 cannot be handed HTML the old code drew).
# Lines "<page> <what> <count>"; files-host pictures on five pages, and on / the brand share picture's size tag,
# a library favicon and a heading mask (0 on av1 today; kept so a site that has them is held to them).
REL_PICS_PAGES=(/ /tin-tuc /san-pham /khanh-thanh-nha-may-so-3 /gioi-thieu)
release_pictures() {
    local p h
    for p in "${REL_PICS_PAGES[@]}"; do
        h=$(page "$p") || die "không gọi được trang ${p}"
        printf '%s img %s\n' "$p" "$(printf '%s\n' "$h" | { grep -oE '<img[^>]+src="https://files\.baoson\.net/[^"]+"' || true; } | wc -l)"
        if [ "$p" = / ]; then
            printf '/ ogsize %s\n' "$(printf '%s\n' "$h" | grep -cF 'property="og:image:width"' || true)"
            printf '/ favicon %s\n' "$(printf '%s\n' "$h" | grep -cE 'rel="icon" href="https://files\.' || true)"
            printf '/ mask %s\n' "$(printf '%s\n' "$h" | grep -cF 'sf-decor-mask:url(' || true)"
        fi
    done
}

release_before() {   # engine step 0, before the dump, the merge and the migrations; a resumed run skips it
    local p what n
    media_refs_clean
    release_pictures > "$STATE/release-pictures"
    while read -r p what n; do
        [ "$what" != img ] || [ "${n:-0}" -ge 1 ] || die "trang ${p} không có ảnh nào từ máy chủ tệp trước khi đổi: chưa đổi gì, nhắn AI"
    done < "$STATE/release-pictures"
    note "đếm trước khi đổi: $(tr '\n' ';' < "$STATE/release-pictures")"
}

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
    for p in /admin /admin/content /admin/menus /admin/media /admin/taxonomies /admin/settings/general /admin/settings/advanced /admin/settings/permalinks /admin/settings/redirects /admin/notifications /admin/account; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}${p}" || true)
        expect "màn ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    done
    # an old .html address answers 404 (not 500) with the storefront's own page
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/khong-co-trang-nay.html" || true)
    expect "địa chỉ cũ .html không có trả lời 404" "${n}" "404"
    # the capability profile's download button still links its PDF
    n=$(page /ho-so-nang-luc) || die "không gọi được trang /ho-so-nang-luc"
    n=$(printf '%s\n' "$n" | grep -cE 'href="https://files\.baoson\.net/[^"]*\.pdf"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "nút tải hồ sơ năng lực còn link PDF" "${n}" "có"
    n=$(has / 'property="og:image"')
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "trang chủ còn thẻ og:image" "${n}" "có"
    # every count above is at least what the old code showed (a resumed run that lost the step-0 file: pictures ≥ 1)
    # counted in the main shell (a stop inside a process substitution would only end that subshell)
    local page what after before
    release_pictures > "$STATE/release-pictures-after"
    [ "$(wc -l < "$STATE/release-pictures-after")" -ge 8 ] || die "đếm ảnh sau khi đổi không đủ dòng"
    while read -r page what after; do
        before=$(awk -v p="$page" -v w="$what" '$1 == p && $2 == w { print $3 }' "$STATE/release-pictures" 2>/dev/null || true)
        [ -n "$before" ] || { [ "$what" = img ] && before=1 || before=0; }
        [ "${after:-0}" -ge "$before" ] && n=đủ || n="thiếu (trước ${before}, sau ${after:-0}; nếu vừa có người sửa nội dung trang này thì có thể do nội dung)"
        expect "trang ${page}: ${what} còn đủ" "${n}" "đủ"
    done < "$STATE/release-pictures-after"
}
