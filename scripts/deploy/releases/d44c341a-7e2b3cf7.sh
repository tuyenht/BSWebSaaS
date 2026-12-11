# Release file: prod d44c341a → 7e2b3cf7 (main on 12/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/d44c341a-7e2b3cf7.sh
# Runs after ea6b7c48-d44c341a.sh (step 0 stops unless prod is at d44c341a).
# Range (release 40; the rest is docs, tests and the release 39 file):
#   feat(billing): price a feature or service by tier, an extra language 199 000 then 149 000 (#1491) — migration 2130
#   reviewed in #1491 by Opus 5.5 and Fable 5.2 (release note in the PR body).
# What changes:
#   - Migration 2130 adds billing_item_prices.created_xact and its BEFORE INSERT trigger, the new table
#     billing_item_price_tiers (its guard trigger, grants SELECT, INSERT to app_user), the function
#     billing_tier_amount, and tier_saving_vnd (NOT NULL DEFAULT 0, constant default, no rewrite) with a CHECK on
#     subscription_items and billing_checkout_lines. It also replaces the bodies of the two line guards,
#     billing_subscription_item_guard and billing_checkout_line_guard, so a line is priced at its tiered amount.
#     No column, index or constraint is dropped or changed, so SCHEMA_REMOVED_OK stays empty (the engine's catalog
#     snapshot, which covers those and not functions, loses no line across 2130 on a scratch DB).
#   - One-off billing:fill-price-tiers (after the reload) adds feature.lang's price row from now (199 000 ₫, from the
#     second language 149 000 ₫), its tier, its cost row (14 000 ₫) and the grant ai.translation_first_words = 50 000.
#     The billing room's note: the preview must be exactly 4; any other count stops the run before writing.
#     Step 0 checks the three things that make it 4 (feature.lang's price in force is the seeded 199 000 ₫ by
#     nobody, renewal, nothing scheduled; its cost in force is by nobody and below 14 000 ₫; no first-translation
#     grant yet; the tier follows the price), so a prod that differs stops before any change, not after the reload.
#   - Seen by platform staff on the Pricing board: tiered prices and a new refusal when a price is set below a tier.
#     Customers cannot buy yet (checkouts are opened by nothing), so no price notice is needed.
# Locks: 2130 runs in one transaction, lock_timeout 5 s, LOCK TABLE billing_item_prices, billing_checkout_lines,
#   subscription_items ACCESS EXCLUSIVE in that order, held to commit (small or empty tables). Readers and writers
#   of those tables, and writers of rows that reference billing_item_prices, queue behind it; three lock waits of
#   up to 5 s each, so about 15 s at worst per try. On a lock timeout the whole transaction rolls back and the
#   engine tries 3 times in all, 20 s apart.
# PgBouncer: new columns, so no PGB_SKIP; PgBouncer restarts after the file.
# Rollback: code only. The old code (d44c341a) never reads the new columns or table; the new price row for
#   feature.lang stays and the old code reads its 199 000 ₫ without the tier. Two things stay that the old code
#   meets: (1) feature.lang's grant ai.translation_first_words, a key the old FeatureRegistry does not know, so the
#   old code refuses (unknown_feature, no write) to save or re-derive a plan that has feature.lang as a component,
#   or every composed plan if feature.lang is included everywhere (step 0 prints both counts); (2) the replaced
#   subscription line guard refuses an old-code line of feature.lang with qty 2 or more and no tier saving, which
#   makes the old checkout (it writes both line tables in one transaction) fail whole; a path nothing reaches (no
#   caller opens a checkout). The replaced checkout line guard checks only a non-zero tier saving.
#   A schema rollback (migrate:rollback of 2130) refuses once any line carries a tier saving.
# shellcheck shell=bash disable=SC2034
OLD=d44c341a886f06a5eabf4938f15de88bf05241d0
TARGET=7e2b3cf7f69489b8d0c9a017fbcfc811477d8229
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2130_01_01_000000_create_billing_item_price_tiers)
declare -gA MIG_OK=(
    [2130_01_01_000000_create_billing_item_price_tiers]="LOCK TABLE on three billing tables in a fixed order, column adds with constant defaults, a new table, guard triggers and grants; one transaction, lock_timeout 5 s; reviewed in #1491 (Opus 5.5, Fable 5.2)"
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
ONEOFFS=(price_tiers)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
TIERS_TABLE_SQL="select count(*) from pg_class where oid = to_regclass('public.billing_item_price_tiers')"
NEW_COLUMNS_SQL="select count(*) from pg_attribute where not attisdropped and ((attrelid = 'public.billing_item_prices'::regclass and attname = 'created_xact') or (attrelid = 'public.subscription_items'::regclass and attname = 'tier_saving_vnd') or (attrelid = 'public.billing_checkout_lines'::regclass and attname = 'tier_saving_vnd'))"
NEW_TRIGGERS_SQL="select count(*) from pg_trigger where tgname in ('billing_item_prices_xact', 'billing_item_price_tiers_guard')"
SAVING_CHECKS_SQL="select count(*) from pg_constraint where contype = 'c' and convalidated and conname in ('subscription_items_tier_saving_check', 'billing_checkout_lines_tier_saving_check')"
TIERS_DELETE_GRANT_SQL="select count(*) where has_table_privilege('app_user', 'public.billing_item_price_tiers', 'DELETE') or has_table_privilege('app_user', 'public.billing_item_price_tiers', 'UPDATE')"
LANG_TIER_SQL="select count(*) from billing_item_price_tiers t join billing_item_prices p on p.id = t.price_id join billing_items i on i.id = p.item_id where i.code = 'feature.lang'"
LANG_PRICE_SEEDED_SQL="select count(*) from (select p.created_by, p.apply_to, p.price_vnd from billing_item_prices p join billing_items i on i.id = p.item_id where i.kind = 'feature' and i.code = 'feature.lang' and p.cancelled_at is null and p.effective_from <= clock_timestamp() order by p.effective_from desc, p.id desc limit 1) r where r.created_by is null and r.apply_to = 'renewal' and r.price_vnd = 199000 and not exists (select 1 from billing_item_prices f join billing_items j on j.id = f.item_id where j.kind = 'feature' and j.code = 'feature.lang' and f.cancelled_at is null and f.effective_from > clock_timestamp())"
LANG_COST_LOW_SQL="select count(*) from (select c.created_by, c.cost_vnd from billing_item_costs c join billing_items i on i.id = c.item_id where i.kind = 'feature' and i.code = 'feature.lang' and c.effective_from <= clock_timestamp() order by c.effective_from desc, c.id desc limit 1) r where r.created_by is null and r.cost_vnd < 14000"
LANG_EVERYWHERE_SQL="select count(*) from billing_items where code = 'feature.lang' and is_included_everywhere"
PLAN_LANG_SQL="select count(*) from billing_plan_items pi join billing_items i on i.id = pi.feature_item_id where i.code = 'feature.lang'"
LANG_GRANT_SQL="select count(*) from billing_item_grants g join billing_items i on i.id = g.item_id where i.code = 'feature.lang' and g.feature_key = 'ai.translation_first_words'"

oneoff_price_tiers() {
    local out n
    case "$1" in
        preview) out=$(art billing:fill-price-tiers --preview 2>&1) || die "billing:fill-price-tiers --preview thất bại: $(tail -2 <<< "$out")"
            n=$(grep -oE 'Rows to change: [0-9]+' <<< "$out" | grep -oE '[0-9]+$') || die "billing:fill-price-tiers --preview không in «Rows to change»: $(tail -2 <<< "$out")"
            [ "$n" = 0 ] || sed 's/^/     /' <<< "$out" >&2
            echo "$n" ;;
        apply)
            expect "billing:fill-price-tiers xem trước đúng 4 dòng (phòng TT: số khác thì dừng)" "$2" "4"
            out=$(art billing:fill-price-tiers 2>&1) || die "billing:fill-price-tiers thất bại: $(tail -2 <<< "$out")"
            echo "     $(grep -E '^Changed' <<< "$out")"
            expect "billing:fill-price-tiers đã đổi đúng số xem trước" "$(grep -oE 'Changed: [0-9]+' <<< "$out" | grep -oE '[0-9]+$')" "$2" ;;
        verify)
            expect "giá ngôn ngữ thêm có bậc" "$(q "$LANG_TIER_SQL")" "1"
            expect "ngôn ngữ thêm có quyền dịch lần đầu" "$(q "$LANG_GRANT_SQL")" "1" ;;
    esac
}

release_before() { # step 0, prod still at OLD: what makes billing:fill-price-tiers preview exactly 4
    expect "giá ngôn ngữ thêm đang là giá gieo sẵn 199.000 ₫, không ai sửa, không hẹn đổi" "$(q "$LANG_PRICE_SEEDED_SQL")" "1"
    expect "chi phí ngôn ngữ thêm đang là bản gieo sẵn, dưới 14.000 ₫" "$(q "$LANG_COST_LOW_SQL")" "1"
    expect "ngôn ngữ thêm chưa có quyền dịch lần đầu" "$(q "$LANG_GRANT_SQL")" "0"
    local n
    n=$(q "$PLAN_LANG_SQL")
    echo "     số thành phần gói là ngôn ngữ thêm trên prod (code cũ không lưu lại được các gói này nếu quay lui): ${n}"
    n=$(q "$LANG_EVERYWHERE_SQL")
    echo "     ngôn ngữ thêm «có ở mọi gói» (1 = nếu quay lui, code cũ không lưu lại được mọi gói ghép): ${n}"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "bảng billing_item_price_tiers có mặt" "$(q "$TIERS_TABLE_SQL")" "1"
    expect "đủ 3 cột mới" "$(q "$NEW_COLUMNS_SQL")" "3"
    expect "đủ 2 trigger mới" "$(q "$NEW_TRIGGERS_SQL")" "2"
    expect "đủ 2 ràng buộc tiền tiết kiệm, đã kiểm" "$(q "$SAVING_CHECKS_SQL")" "2"
    expect "app_user không sửa hay xoá được bậc giá" "$(q "$TIERS_DELETE_GRANT_SQL")" "0"
    expect "giá ngôn ngữ thêm có bậc" "$(q "$LANG_TIER_SQL")" "1"
    expect "billing:fill-price-tiers không còn gì để thêm" "$(oneoff_price_tiers preview)" "0"
}

release_rollback() { # data the old code (d44c341a) cannot read
    echo "     Code cũ không đọc bảng billing_item_price_tiers và các cột mới: chúng ở lại. Giá ngôn ngữ thêm mới thêm (199.000 ₫) code cũ đọc như giá một mức."
    echo "     Quyền «ai.translation_first_words» của ngôn ngữ thêm ở lại: code cũ không biết khoá này nên từ chối lưu gói có ngôn ngữ thêm (không ghi gì). Số gói như vậy in ở bước 0."
}
