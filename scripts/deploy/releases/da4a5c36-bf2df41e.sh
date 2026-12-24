# Release file: prod da4a5c36 → bf2df41e (main on 23/12). Data checks only; the engine (scripts/deploy/deploy.sh)
# does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/da4a5c36-bf2df41e.sh
# Runs after d403981f-da4a5c36.sh. Range (release 71; 9 commits, `git log da4a5c36..bf2df41e`):
#
# !! A SILENT FAULT BECOMES A LOUD ONE. A query made while a website is set but no transaction is open now throws in web
#   requests: «Tenant query executed outside a transaction» (TenancyServiceProvider). Until now that check read the
#   application Octane booted, which knows no website, so it never fired there; row level security answered such a query
#   with no rows. Commands and queue workers have always had the check. No such query is known: the website is set only
#   inside its own transaction (Tenancy::enter; KeepSiteFeatures and SiteComposition put it back inside the caller's).
#   Step 8 asks the public pages, the search, an unknown address and both sign-in pages, then stops on that message in
#   the app log since the reload. Screens behind a sign-in cannot be asked here: the last lines say what to look for.
#
# What members get back: in a web request, accepting an invitation and adding a post or product right to a custom role
#   failed and were rolled back, and leaving a website (or a new role) did not clear the member's category limits. The
#   listeners now read the request's website (CmsServiceProvider). Limits left behind earlier stay: step 0 counts those
#   of people who left.
# AI words: once the month's words are spent, words the customer bought still work (AiWordQuota::state; it reads columns
#   ai_usage_pool has had since migration 2137, on prod before release 70).
# Sales catalog: a count is at most 999.999.999 (FeatureRegistry::LIMIT_MAX) instead of 2.147.483.647. A stored count
#   above it is not touched, and is refused only when it is saved again: step 0 counts them.
# Screens: «Hoàn tác» on a website's feature says why it could not; a member who may only view leads reads whom to ask.
# Domain checks started from a screen now keep the 20 seconds all their DNS lookups share (CheckDomain): a slow name
#   can end as «not known yet» sooner than before.
#
# Migrations, schedule, permissions, config, env keys, one-offs: none. composer.lock: laravel/pint only, which prod does
#   not install (--no-dev). package.json and pnpm-lock.yaml: @lhci/cli and what it brings, not used by the build.
# Rollback to da4a5c36 is safe (code only). NEVER further back once release 70's slider one-off has run: the older code
#   does not read the moved buttons. This release's "rollback" word goes to da4a5c36 and no further.
# Do not run 03:15–03:35 VN (the nightly re-counts), near 07:00 or 09:15–09:50 VN.
# shellcheck shell=bash disable=SC2034
OLD=da4a5c36e7b1f950f9e10cc359865f3500acdbe3
TARGET=bf2df41e780e703f5460de9275376bae87284743
HOST=ckanvinh.vn
# asked in step 0 (old code) and again in step 8, each with the same answer: the public pages, the sitemap, robots.txt,
# the search and its suggestions, an unknown address (404), and what a guest gets from the admin
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(composer-lock npm)

# a color name this range adds (an error message's edge and icon): it proves the new build; step 8 finds it in public
REL_MARK=--color-toast-danger
BUILD_MARKERS=("resources/css/app.css $REL_MARK")

REL_CONSOLE=website.baoson.net     # the console's host
REL_GUARD_MSG='Tenant query executed outside a transaction'
REL_BACK='Lùi được: thêm "rollback" vào dòng tmux của bản này sẽ về da4a5c36, an toàn (không đổi cơ sở dữ liệu, không có lệnh chạy một lần). KHÔNG lùi xa hơn da4a5c36: đừng dùng "rollback" của bản trước, băng chuyển ảnh sẽ mất nút.'

# ------------------------------------------------------------------------------------------- SQL (all read-only)
# invitations still open | members with category limits on a website they have no role on | customers with bought AI
# words left | catalog counts above the new maximum
REL_FACTS_SQL="select (select count(*) from invitations where accepted_at is null and revoked_at is null and expires_at > now())
    || '|' || (select count(distinct (m.site_id, m.user_id)) from member_category_scopes m where not exists (select 1 from model_has_roles r where r.site_id = m.site_id and r.model_id = m.user_id))
    || '|' || (select count(distinct tenant_id) from ai_credit_lots where book = 'words' and units_left > 0 and expires_at > now())
    || '|' || ((select count(*) from billing_items where greatest(ai_words_monthly, ai_images_monthly, units) > 999999999)
        + (select count(*) from billing_item_grants where case when jsonb_typeof(value) = 'number' then value::numeric > 999999999 else false end))"

# ----------------------------------------------------------------------------------------------------- helpers
# A value that comes from a function that can stop is always assigned first: inside another command's argument the stop
# would end the "$(…)" only, and the run would go on with an empty value.
rel_public() { # rel_public <url>: what a visitor gets, at the public address; anything but a 200 stops
    local s
    s=$(curl -s -m 15 -w '\n%{http_code}' "$1") || die "không gọi được $1"
    [ "${s##*$'\n'}" = 200 ] || die "$1 trả ${s##*$'\n'}, cần 200"
    printf '%s\n' "${s%$'\n'*}"
}

# ------------------------------------------------------------------------------------------------------- hooks
release_guard() { # two lines in the plan; nothing before a step
    [ "$MODE" = plan ] || return 0
    note "!! $REL_BACK"
    note "!! Không chạy lúc 03:15–03:35, gần 07:00, hoặc 09:15–09:50 (giờ Việt Nam)"
}

release_before() { # read-only, step 0, old code serving: numbers for the owner, no value stops the run
    local n a b c d
    n=$(q "$REL_FACTS_SQL") || die "không đọc được số liệu trước khi lên"
    IFS='|' read -r a b c d <<<"$n"
    note "lời mời vào website đang chờ (bản cũ báo lỗi khi nhận, bản mới nhận được): $a"
    note "thành viên đã rời website mà còn giới hạn danh mục cũ (bản này không tự dọn; khác 0 thì nhắn AI): $b"
    note "khách hàng còn chữ AI mua thêm (sau khi lên: hết chữ của tháng vẫn dùng tiếp được): $c"
    note "số lượng trong bảng giá lớn hơn 999.999.999 (bản này không sửa; khi lưu lại số đó thì phải giảm xuống): $d"
    n=$(grep -acF -- "$REL_GUARD_MSG" "$PROD/storage/logs/laravel.log" || true)
    note "dòng «$REL_GUARD_MSG» đã có trong nhật ký app trước khi lên (khác 0: lỗi có từ trước, nhắn AI trước khi chạy tiếp): ${n:-không đọc được}"
}

release_smoke() { # after the engine asked every address of PAGES again
    local css s n out h
    # the sign-in pages as a visitor gets them, on both hosts, name the new build's CSS: a worker reads the build's
    # list of files once in its life, so one that had read the old list would still name the old file
    css=$(jq -er '."resources/css/app.css".file' "$PROD/public/build/manifest.json") || die "bản build không có resources/css/app.css"
    for h in "${HOST}/admin/login" "${REL_CONSOLE}/login"; do
        s=$(rel_public "https://$h") || die "không đọc được trang đăng nhập $h"
        expect "https://$h dùng CSS của bản build mới ($css)" "$([ "$(grep -cF -- "/build/$css" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    done
    s=$(rel_public "https://${HOST}/build/$css") || die "không đọc được tệp CSS mới"
    expect "tệp CSS đang phục vụ có phần mới của bản này ($REL_MARK)" "$([ "$(grep -cF -- "$REL_MARK" <<<"$s" || true)" -ge 1 ] && echo 1 || echo 0)" "1"
    # a POST inside the website's transaction: a body of the wrong shape is refused, nothing stored
    n=$(docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w '%{http_code}' -X POST -H "Host: $HOST" -H 'Content-Type: text/plain' --data-binary '{}' "http://localhost:80/_consent") || die "không gọi được /_consent"
    expect "POST /_consent với thân rỗng (không ghi gì)" "$n" "422"

    s=$(art config:show tenancy.assert 2>&1) || die "config:show lỗi: $(tail -2 <<<"$s")"
    s=$(sed -nE 's/^ *tenancy\.assert[ .]+([a-z]+) *$/\1/p' <<<"$s")
    case "$s" in
        strict|sample) note "bộ kiểm giữ dữ liệu giữa các website tách riêng đang bật (tenancy.assert = $s)" ;;
        *) printf 'LƯU Ý bộ kiểm giữ dữ liệu giữa các website tách riêng có thể đang TẮT (tenancy.assert = %s): dòng kiểm nhật ký dưới đây không chứng minh gì. Nhắn AI.\n' "${s:-không đọc được}" ;;
    esac
    out=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    n=$(grep -acF -- "$REL_GUARD_MSG" <<<"$out" || true)
    if [ "$n" != 0 ]; then
        echo "     giờ của các dòng đó (UTC, tối đa 5 dòng cuối):"
        LC_ALL=C sed -nE "s/^\[([0-9-]{10} [0-9:]{8})\].*${REL_GUARD_MSG}.*/     \1/p" <<<"$out" | tail -n 5
        RESUME=7   # a line already logged stays counted at 8: step 7 reads the log from its own moment
        die "nhật ký app có $n dòng «$REL_GUARD_MSG» từ lúc nạp lại (một lỗi có thể ghi nhiều dòng): có trang hoặc việc chạy nền đang lỗi. Nhắn AI ngay. $REL_BACK"
    fi
    echo "OK   nhật ký app không có dòng «$REL_GUARD_MSG» từ lúc nạp lại"

    note "chưa kiểm: gửi biểu mẫu liên hệ, nhận lời mời, cho thành viên rời website, thêm quyền cho vai trò tự tạo, tải danh sách khách (CSV), tải tệp lên, các màn hình quản trị. Chỗ nào báo lỗi thì nhắn AI"
    # the whole file, not since the reload: lines of an earlier attempt that "7" cleared stay in it
    n=$(grep -acF -- "$REL_GUARD_MSG" "$PROD/storage/logs/laravel.log" || true)
    echo "     Trong vài giờ tới, AI đếm lại dòng lỗi này (lúc này là ${n:-không đọc được}; nhiều hơn là có lỗi mới):"
    echo "       grep -acF '$REL_GUARD_MSG' $PROD/storage/logs/laravel.log"
    echo "     $REL_BACK"
}

release_rollback() { # after the engine has put da4a5c36 back
    local forward='"dump", rồi với "5"'
    [ -s "$STATE/s4-ok" ] || forward='"0"'   # step 5 asks for a finished step 4
    note "Bản cũ lại báo lỗi khi nhận lời mời vào website và khi thêm quyền bài viết hay sản phẩm cho vai trò tự tạo; khách đã hết chữ AI của tháng không dùng được chữ mua thêm."
    note "Dừng ở đây, KHÔNG lùi tiếp về trước da4a5c36: băng chuyển ảnh sẽ mất nút."
    note "Lên lại: chạy dòng tmux với $forward."
}
