# Release file: prod 777ecc4f → 2aa85b04 (main on 11/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/777ecc4f-2aa85b04.sh
# Runs after 0aa94fa5-777ecc4f.sh (step 0 stops unless prod is at 777ecc4f).
# Range (release 37; the rest is the release 36 file):
#   feat(billing): billing permissions, the invoice-details writer and the website's billing reader (#1474) — no migration
#   fix(media): log when storage does not keep a file (#1475) — no migration
#   feat(billing): quote custom website plans and service orders on the server (#1476) — migration 2126 + one one-off
#   Billing PRs: Opus 5.5 + Fable 5.2 PASS on the last round (release notes from the TT room, 11/12); #1475 from TT2.
# What changes:
#   - Permissions (#1474): billing.manage (tenant; owner template only, not admin) and platform.billing.view (the
#     billing and support platform roles). The engine runs rbac:sync because this range touches the permission
#     registry; it adds these two and changes no existing grant.
#   - billing_items gains composition_role varchar(16) NOT NULL DEFAULT 'other' with two CHECKs, and the guard
#     function billing_item_identity_guard reads «in force» by clock_timestamp() instead of now() (#1476).
#   - One-off billing:fill-catalog-defaults (after the reload): sets the role of the catalog's feature rows that are
#     still 'other' and adds the ai_costing platform setting if missing; one Audit line when something changed.
#     Expected change: 17 if the catalog is seeded (2 base, 14 task roles, 1 setting), 1 if it holds no catalog.
#   - Media (#1475): a file storage did not keep now writes one warning line, «Media storage did not keep a file».
#   - Nothing reaches customers: no screen or route calls the quotes or the new permissions yet. No route,
#     schedule, job, mail, .env key or Horizon change.
# Locks (one transaction, lock_timeout 5 s; on a lock timeout the engine tries the file 3 times in all, 20 s apart):
#   - 2126: ACCESS EXCLUSIVE on billing_items only, held to commit. The column default is a constant (no rewrite) and
#     the CHECKs read a few dozen rows. A writer of billing_items waits at most about 5 s per try.
# PgBouncer: a new column, so no PGB_SKIP; PgBouncer restarts after 2126.
# Watch: the smoke counts «Media storage did not keep a file» in the log since the reload (expected 0). The manual
#   av1 upload stays a useful check: upload one small image, see its preview, then delete that test image for good.
# Rollback: code only.
#   - The old code (777ecc4f) never selects composition_role, and its inserts get the default 'other', which the
#     CHECKs accept. The new guard body only changes which clock decides that a price is in force.
#   - The two new permissions stay; the old code never checks them. The ai_costing setting stays; the old code
#     never reads it.
#   - A schema rollback (down() of 2126) drops the column with its CHECKs and puts back 2114's guard body verbatim.
# shellcheck shell=bash disable=SC2034
OLD=777ecc4fb24b224c9c03931af159196ebb7a8669
TARGET=2aa85b044828460eb65ca4f5fc80cb88de7b3c77
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration permission)

MIGRATIONS=(2126_01_01_000000_add_composition_role_to_billing_items)
declare -gA MIG_OK=(
    [2126_01_01_000000_add_composition_role_to_billing_items]="one constant-default column with two CHECKs on billing_items, CREATE OR REPLACE of billing_item_identity_guard; one transaction, lock_timeout 5 s; reviewed in #1476 (Opus 5.5, Fable 5.2)"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(catalog_defaults)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
BILLING_PERMISSIONS_SQL="select count(*) from permissions where name in ('billing.manage', 'platform.billing.view')"
ROLE_COLUMN_SQL="select count(*) from information_schema.columns where table_schema = 'public' and table_name = 'billing_items' and column_name = 'composition_role' and data_type = 'character varying' and character_maximum_length = 16 and is_nullable = 'NO' and column_default = '''other''::character varying'"
ROLE_CHECKS_SQL="select count(*) from pg_constraint where conrelid = 'public.billing_items'::regclass and conname in ('billing_items_composition_role_check', 'billing_items_composition_role_kind_check') and convalidated"
IDENTITY_GUARD_SQL="select count(*) from pg_proc where proname = 'billing_item_identity_guard' and prosrc like '%effective_from <= clock_timestamp()%' and prosrc not like '%now()%'"
ROLE_KIND_SQL="select count(*) from billing_items where composition_role <> 'other' and kind <> 'feature'"
AI_COSTING_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'ai_costing'"

oneoff_catalog_defaults() {
    local out n
    case "$1" in
        preview) out=$(art billing:fill-catalog-defaults --preview 2>&1) || die "billing:fill-catalog-defaults --preview thất bại: $(tail -2 <<< "$out")"
            n=$(grep -oE 'Rows to change: [0-9]+' <<< "$out" | grep -oE '[0-9]+$') || die "billing:fill-catalog-defaults --preview không in «Rows to change»: $(tail -2 <<< "$out")"
            echo "$n" ;;
        apply) out=$(art billing:fill-catalog-defaults 2>&1) || die "billing:fill-catalog-defaults thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")"
            expect "billing:fill-catalog-defaults đã đổi đúng số xem trước" "$(grep -oE 'Changed: [0-9]+' <<< "$out" | grep -oE '[0-9]+$')" "$2" ;;
        verify)
            expect "thiết lập ai_costing của thanh toán có mặt" "$(q "$AI_COSTING_SQL")" "1"
            expect "chỉ dòng tính năng mới có vai trò khác 'other'" "$(q "$ROLE_KIND_SQL")" "0" ;;
    esac
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "đủ 2 quyền thanh toán mới" "$(q "$BILLING_PERMISSIONS_SQL")" "2"
    expect "cột composition_role đúng kiểu, mặc định 'other'" "$(q "$ROLE_COLUMN_SQL")" "1"
    expect "2 ràng buộc của composition_role đã VALIDATE" "$(q "$ROLE_CHECKS_SQL")" "2"
    expect "hàm chặn danh mục dùng giờ thật" "$(q "$IDENTITY_GUARD_SQL")" "1"
    expect "chỉ dòng tính năng mới có vai trò khác 'other'" "$(q "$ROLE_KIND_SQL")" "0"
    n=$(log_since | grep -c 'Media storage did not keep a file' || true)
    expect "dòng «kho không giữ tệp» trong nhật ký từ lúc nạp lại" "${n:-0}" "0"
}

release_rollback() { # data the old code (777ecc4f) cannot read
    echo "     Code cũ không đọc cột composition_role, 2 quyền thanh toán mới và thiết lập ai_costing: chúng ở lại; dòng code cũ thêm nhận mặc định 'other', ràng buộc cho qua."
}
