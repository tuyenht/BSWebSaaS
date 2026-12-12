# Release file: prod 13323b92 → bf8881c1 (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/13323b92-bf8881c1.sh
# Runs after d92dbefc-13323b92.sh (step 0 stops unless prod is at 13323b92).
# Range (release 55):
#   feat(ai): a platform writing guide for AI translation (#1531; Opus 5.5, 2 rounds, PASS on 7f1474f7b):
#     `ai:writing-guide` stores a Markdown guide in platform_settings (group ai, key writing_guide), audited;
#     when set, the translation prompt carries it in a cached system block. Unset = the prompt as today.
#   fix(ai): prompt-cache tokens recorded and priced in the AI usage ledger (#1533; Opus 5.5 + Fable 5.2,
#     PASS on 375e2673d): cache write 1.25x input, cache read 0.1x, into the existing cache_read_tokens/cache_write_tokens
#     columns (migration 2108, already on prod). Customer word charges and the quota are unchanged.
#   the release 54 file, tooling only.
# No migration, schedule, env or PgBouncer step. config/bs-ai.php gains cache prices per model (repo config,
#   no env key). No billing code; the smoke stays release 54's; step 0 adds one guide check.
# One-off load_writing_guide (after reload, new code serving): copies the private guide (kept outside the
#   repo on this host, pinned by its SHA-256) into prod storage, loads it with the command, removes the copy.
#   Preview 1 = this version is not stored yet. Undo: `ai:writing-guide --clear` (audited); a code rollback
#   leaves an unused row (the old code never reads it).
# Step 0: the two e-invoice gates, the switch is absent, and no subscription or checkout is in a status the
#   jobs act on.
# Smoke: the release 50 jobs still answer as they did (billing:roll and billing:expire all zeros,
#   billing:renew the switched-off refusal), and subscriptions and checkouts by status do not change from step 0.
# Smoke also: e-invoices by kind and status do not change from step 0.
# Rollback: code only; the one-off writes one platform_settings row the old code ignores.
# shellcheck shell=bash disable=SC2034
OLD=13323b927922583b9e3f2ddd64d23f1b2c7beb25
TARGET=bf8881c1006ca2815f5e2642634df0b71b223c64
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(load_writing_guide)

GUIDE_SRC=/opt/bswebsaas/dev/plans/ai/writing-guide-web.md
GUIDE_SHA256=5101bbae01f3d642
GUIDE_VERSION=8df0806854d6
GUIDE_SQL="select count(*) from platform_settings where group_name = 'ai' and key = 'writing_guide' and value->>'version' like '${GUIDE_VERSION}-%'"
GUIDE_OTHER_SQL="select count(*) from platform_settings where group_name = 'ai' and key = 'writing_guide' and value->>'version' not like '${GUIDE_VERSION}-%'"

CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
# the smoke expects the release 50 jobs to find nothing: step 0 checks there is nothing (any row would be news,
# since nothing on prod can open a checkout or a subscription yet)
RUNNING_SUBS_SQL="select count(*) from subscriptions where status in ('active', 'past_due', 'pending')"
LIVE_CHECKOUTS_SQL="select count(*) from billing_checkouts where status in ('open', 'expired')"
PAID_WAITING_INVOICES_SQL="select count(*) from einvoices e join billing_checkouts c on c.id = e.checkout_id where e.status in ('requested', 'failed') and c.status = 'paid'"
PAID_WITHOUT_ISSUED_SQL="select count(*) from billing_checkouts c where c.status = 'paid' and not exists (select 1 from einvoices e where e.checkout_id = c.id and e.kind = 'original' and e.status = 'issued')"
EINVOICES_BY_KIND_SQL="select coalesce(string_agg(kind || ':' || status || '=' || n, ',' order by kind, status), 'none') from (select kind, status, count(*) as n from einvoices group by kind, status) a"
BY_STATUS_SQL="select coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from subscriptions group by status) a), 'none') || ' | ' || coalesce((select string_agg(status || '=' || n, ',' order by status) from (select status, count(*) as n from billing_checkouts group by status) b), 'none')"

release_before() { # read-only, step 0, old code serving
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    expect "thuê bao đang chạy, quá hạn hoặc chờ trả" "$(q "$RUNNING_SUBS_SQL")" "0"
    expect "đơn đang mở hoặc đã hết hạn" "$(q "$LIVE_CHECKOUTS_SQL")" "0"
    expect "hoá đơn điện tử chờ xuất (requested/failed) của đơn đã trả" "$(q "$PAID_WAITING_INVOICES_SQL")" "0"
    expect "đơn đã trả chưa có hoá đơn gốc đã xuất" "$(q "$PAID_WITHOUT_ISSUED_SQL")" "0"
    # none, or this reviewed version (a run from step 0 after a code rollback finds the row the one-off wrote)
    expect "không có hướng dẫn viết cho AI của phiên bản khác" "$(q "$GUIDE_OTHER_SQL")" "0"
    local s
    s=$(q "$EINVOICES_BY_KIND_SQL")
    [[ -n "$s" ]] || die "đếm hoá đơn điện tử theo loại và trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/einvoices-before"
    echo "     hoá đơn điện tử theo loại:trạng thái trước khi lên: ${s}"
    s=$(q "$BY_STATUS_SQL")
    [[ -n "$s" ]] || die "đếm thuê bao và đơn theo trạng thái không ra kết quả"
    printf '%s\n' "$s" > "$STATE/by-status-before"
    echo "     thuê bao | đơn theo trạng thái trước khi lên: ${s}"
}

oneoff_load_writing_guide() {
    local x copy="storage/app/ai-writing-guide-$GUIDE_VERSION.md"
    case "$1" in
        preview) x=$(q "$GUIDE_SQL"); echo $(( 1 - x )) ;;
        apply) [ -s "$GUIDE_SRC" ] || die "không thấy tệp hướng dẫn viết $GUIDE_SRC: nhắn AI"
            [ "$(sha256sum "$GUIDE_SRC" | cut -c1-16)" = "$GUIDE_SHA256" ] || die "tệp hướng dẫn viết đã đổi so với bản đã soát ($GUIDE_SHA256): nhắn AI"
            install -m 0644 "$GUIDE_SRC" "$PROD/$copy"
            x=$(art ai:writing-guide "/app/$copy" 2>&1) || { rm -f "$PROD/$copy"; printf '%s\n' "$x"; die "ai:writing-guide lỗi (đã xoá bản sao tạm, chưa ghi gì): nhắn AI"; }
            rm -f "$PROD/$copy"
            printf '%s\n' "$x"
            grep -qF "version $GUIDE_VERSION-" <<< "$x" || die "ai:writing-guide không in đúng phiên bản $GUIDE_VERSION: nhắn AI"
            echo "OK   đã nạp hướng dẫn viết cho AI, phiên bản $GUIDE_VERSION (xem trước: $2)" ;;
        verify) rm -f "$PROD/$copy"   # a run that died between the load and the cleanup leaves the copy
            expect "hướng dẫn viết cho AI đúng phiên bản đã soát" "$(q "$GUIDE_SQL")" "1"
            expect "bản sao tạm của hướng dẫn đã xoá" "$([ -e "$PROD/$copy" ] && echo 1 || echo 0)" "0"
            art ai:writing-guide 2>&1 | tail -n 1 ;;
    esac
}
release_smoke() {
    local n out
    need_state by-status-before 0
    need_state einvoices-before 0
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "công tắc mở đơn thanh toán vẫn chưa có" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
    out=$(art billing:roll 2>&1) || die "billing:roll lỗi: ${out}"
    expect "billing:roll chạy được và không có gì để làm" "$(grep -cF 'Renewed 0 plan(s); ended 0; 0 past due; 0 with a paid renewal staff must settle; 0 failed.' <<<"$out")" "1"
    out=$(art billing:renew 2>&1) || die "billing:renew lỗi: ${out}"
    expect "billing:renew từ chối vì công tắc đang tắt" "$(grep -cF 'Checkout is switched off (checkout_off)' <<<"$out")" "1"
    out=$(art billing:expire 2>&1) || die "billing:expire lỗi: ${out}"
    expect "billing:expire chạy được và không có gì để làm" "$(grep -cF 'Expired 0 checkout(s); cancelled 0 plan change checkout(s) past their days of grace; expired 0 plan(s) never paid; 0 failed.' <<<"$out")" "1"
    expect "thuê bao | đơn theo trạng thái không đổi so với bước 0" "$(q "$BY_STATUS_SQL")" "$(cat "$STATE/by-status-before")"
    expect "hoá đơn điện tử theo loại:trạng thái không đổi so với bước 0" "$(q "$EINVOICES_BY_KIND_SQL")" "$(cat "$STATE/einvoices-before")"
}
