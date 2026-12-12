# Release file: prod bf8881c1 → c10733b7 (main on 12/12). Data checks only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/bf8881c1-c10733b7.sh
# Runs after 13323b92-bf8881c1.sh (step 0 stops unless prod is at bf8881c1).
# Range (release 56):
#   fix(forms): an existing contact form gets the default examples it lacks (#1535; Opus 5.5 PASS on
#     e9d41e9bd): a default field (name, phone, email, message) of a form not changed on the forms screen
#     gets the example languages it has none of; an example a site wrote is never rewritten. av1's name
#     field shows no example today (checked on /lien-he 12/12 21:3x).
#   the release 55 file, tooling only.
# No migration, schedule, config, env or PgBouncer step. No billing code; step 0 and the smoke stay release 55's.
# One-off sync_contact_examples (after reload): the existing `forms:sync-contact-fields` over every site.
#   Preview = contact-form name fields with no Vietnamese example (a plain-text example is the site's, left
#   alone) on forms not changed on the forms screen.
#   Rollback: code only; the added examples stay (the old code renders them the same way).
# Step 0: the two e-invoice gates, the switch is absent, and no subscription or checkout is in a status the
#   jobs act on.
# Smoke: the release 50 jobs still answer as they did (billing:roll and billing:expire all zeros,
#   billing:renew the switched-off refusal), and subscriptions and checkouts by status do not change from step 0.
# Smoke also: e-invoices by kind and status do not change from step 0.
# Rollback: code only; the one-off adds examples to form fields, which the old code renders as well.
# shellcheck shell=bash disable=SC2034
OLD=bf8881c1006ca2815f5e2642634df0b71b223c64
TARGET=c10733b7136360f39903a84471c3a9641625655b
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
ONEOFFS=(sync_contact_examples)

NAMELESS_EXAMPLE_SQL="select count(*) from form_fields f join forms m on m.id = f.form_id where m.key = 'contact' and f.key = 'name' and coalesce(m.settings->>'edited', 'false') <> 'true' and coalesce(jsonb_typeof(f.options->'placeholder'), 'object') = 'object' and f.options->'placeholder'->>'vi' is null"
GUIDE_VERSION=8df0806854d6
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
    # the guide release 55 loaded is still the one stored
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

oneoff_sync_contact_examples() {
    local x
    case "$1" in
        preview) q "$NAMELESS_EXAMPLE_SQL" ;;
        apply) x=$(art forms:sync-contact-fields 2>&1) || { printf '%s\n' "$x"; die "forms:sync-contact-fields lỗi (website hỏng được ghi ở trên): chạy lại an toàn, nhắn AI"; }
            printf '%s\n' "$x"
            echo "OK   đã thêm chữ gợi ý còn thiếu cho biểu mẫu liên hệ (xem trước: $2 ô họ tên)" ;;
        verify) expect "ô họ tên chưa có chữ gợi ý ở biểu mẫu chưa sửa" "$(q "$NAMELESS_EXAMPLE_SQL")" "0"
            # av1's form may have been changed on the forms screen (then it keeps no example): reported, not gated
            note "trang liên hệ av1 có chữ gợi ý «Nguyễn Văn An» ở ô họ tên: $(has /lien-he 'placeholder="Nguyễn Văn An"')" ;;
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
