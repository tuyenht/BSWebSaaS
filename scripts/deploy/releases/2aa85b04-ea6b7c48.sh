# Release file: prod 2aa85b04 → ea6b7c48 (main on 11/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/2aa85b04-ea6b7c48.sh
# Runs after 777ecc4f-2aa85b04.sh (step 0 stops unless prod is at 2aa85b04).
# Range (release 38; the rest is the release 37 file):
#   feat(billing): open and cancel checkouts under one lock order, with plain refusals (#1479) — no migration
#   feat(billing): hold a custom plan as dated sets of features, kept by the database (#1480) — migrations 2127–2129
#   Both: Opus 5.5 + Fable 5.2 PASS on the last round (release note from the TT room, 11/12).
#   Order: this must reach prod before any release that writes custom-plan subscriptions.
# What changes:
#   - Checkouts can be opened and cancelled by code. No route or screen calls them yet. For customers they also
#     stay behind the platform switch billing.checkout_enabled, which release_check proves absent (off).
#   - billing_items gains is_composition; subscriptions.price_id becomes nullable; new table subscription_item_sets;
#     new columns on the empty subscription_items; guard functions replaced or added; 4 deferred constraint
#     triggers. 2128 builds three indexes on subscription_items CONCURRENTLY; 2129 swaps its UNIQUE.
#   - One-off billing:fill-catalog-defaults (after the reload) adds the custom plan: item plan.custom and plans row
#     «custom», not sold, not active, with no price. Release 37 already filled the roles and ai_costing, so the
#     preview should say 1.
#   - Seen by platform staff only: «Gói tùy chỉnh» in «Gói & tính năng» as a plan not on sale and in the plan filter
#     of the customer and website lists (the new Pricing board leaves it out). New staff refusals on the Pricing
#     board: a plan composition refused as one_base, and a scheduled price that a subscription or a checkout
#     holds cannot be cancelled.
#     Customers see nothing new. No schedule, job, mail, .env key or Horizon change.
# Precondition (release_check, step 3, read-only): subscription_items has 0 rows (2127 adds NOT NULL columns with
#   no default), no plan or item already holds the key the one-off adds, and the checkout switch is absent. A stop
#   changes nothing. A plan's key cannot be renamed, so a taken key goes to the TT room (discard that staff plan,
#   or change the catalog's composition_plan in a new release); then run the deploy line again.
# Locks:
#   - 2127: one transaction, lock_timeout 5 s, LOCK TABLE in this order: billing_items ACCESS EXCLUSIVE,
#     billing_item_prices SHARE ROW EXCLUSIVE, subscriptions ACCESS EXCLUSIVE, billing_checkouts SHARE ROW
#     EXCLUSIVE, subscription_items ACCESS EXCLUSIVE, held to commit. Catalog-only changes on small or empty
#     tables. Readers and writers of those tables queue behind it; each of the five waits can last up to 5 s.
#   - 2128: outside a transaction (CREATE INDEX CONCURRENTLY), SHARE UPDATE EXCLUSIVE on the empty
#     subscription_items; drops an INVALID leftover first.
#   - 2129: one transaction, lock_timeout 5 s, ACCESS EXCLUSIVE on subscription_items, catalog-only.
#   On a lock timeout the engine tries a file 3 times in all, 20 s apart; a deadlock stops the run, 2127 and 2129
#   keep nothing (one transaction), 2128 may leave an INVALID index that its rerun drops and builds again; the
#   deploy line runs it again.
# PgBouncer: new columns, so no PGB_SKIP; PgBouncer restarts after each file.
# Rollback: code only.
#   - The old code (2aa85b04) never reads is_composition or subscription_item_sets. It shows «Gói tùy chỉnh» on
#     the Pricing board as an unsold plan with no price; pricing it is refused by the database. Nothing deployed
#     writes subscription_items. While on the old code, leave «Gói tùy chỉnh» alone in «Gói & tính năng» (do not
#     put it on sale or discard it).
#   - A schema rollback runs migrate:rollback over 2129, 2128, 2127, newest first, only while no custom-plan
#     subscription exists. 2127's down() removes the custom plan and puts back the earlier guard bodies and grants.
# shellcheck shell=bash disable=SC2034
OLD=2aa85b044828460eb65ca4f5fc80cb88de7b3c77
TARGET=ea6b7c48de5b9b9dd691fb586e7285e7d04827a0
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2127_01_01_000000_create_subscription_item_sets 2128_01_01_000000_index_subscription_items_by_set 2129_01_01_000000_make_subscription_items_unique_per_set)
declare -gA MIG_OK=(
    [2127_01_01_000000_create_subscription_item_sets]="LOCK TABLE on five billing tables in a fixed order, catalog-only changes on small or empty tables, a new empty table, guard functions and deferred triggers; one transaction, lock_timeout 5 s; reviewed in #1480 (Opus 5.5, Fable 5.2)"
    [2128_01_01_000000_index_subscription_items_by_set]="three CREATE INDEX CONCURRENTLY on the empty subscription_items; reviewed in #1480 (Opus 5.5, Fable 5.2)"
    [2129_01_01_000000_make_subscription_items_unique_per_set]="UNIQUE USING the 2128 index on the empty subscription_items; one transaction, lock_timeout 5 s; reviewed in #1480 (Opus 5.5, Fable 5.2)"
)
declare -gA MIG_NOTX_OK=(
    [2128_01_01_000000_index_subscription_items_by_set]="index builds only, no column change; the table is empty (release_check)"
)
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
# 2127 lets subscriptions.price_id be empty (a custom-plan subscription has no single price); 2129 drops the old
# per-subscription UNIQUE for the per-set one (the index of the same name goes with it)
SCHEMA_REMOVED_OK=(
    'col|subscriptions|price_id|bigint|notnull'
    'con|subscription_items|subscription_items_unique|u|validated'
    'idx|subscription_items|subscription_items_unique|valid'
)
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(catalog_defaults)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
SUBSCRIPTION_ITEMS_SQL="select count(*) from subscription_items"
CUSTOM_KEY_TAKEN_SQL="select (select count(*) from plans where key = 'custom') + (select count(*) from billing_items where code = 'plan.custom')"
COMPOSITION_COLUMN_SQL="select count(*) from pg_attribute where attrelid = 'public.billing_items'::regclass and attname = 'is_composition' and not attisdropped"
SETS_TABLE_SQL="select count(*) from pg_class where oid = to_regclass('public.subscription_item_sets')"
RETIRED_XACT_SQL="select count(*) from pg_attribute where attrelid = 'public.subscription_item_sets'::regclass and attname = 'retired_xact' and not attisdropped"
PRICE_ID_NULLABLE_SQL="select count(*) from pg_attribute where attrelid = 'public.subscriptions'::regclass and attname = 'price_id' and not attnotnull"
DEFERRED_TRIGGERS_SQL="select count(*) from pg_trigger where tgdeferrable and tginitdeferred and tgname in ('billing_checkouts_sets_complete', 'subscription_item_sets_complete', 'subscription_items_complete', 'subscriptions_sets_complete')"
SET_GUARDS_SQL="select count(*) from pg_trigger where tgname in ('subscription_item_sets_guard', 'billing_item_prices_composition_guard')"
SET_UNIQUE_SQL="select count(*) from pg_constraint where conname = 'subscription_items_set_unique' and contype = 'u'"
OLD_UNIQUE_SQL="select count(*) from pg_constraint where conname = 'subscription_items_unique'"
SET_INDEXES_SQL="select count(*) from pg_index i join pg_class c on c.oid = i.indexrelid where c.relname in ('subscription_items_set_unique', 'subscription_items_subscription_index', 'subscription_items_price_index') and i.indisvalid"
INVALID_INDEXES_SQL="select count(*) from pg_index i join pg_class c on c.oid = i.indexrelid where c.relname like 'subscription_item%' and not i.indisvalid"
ITEMS_DELETE_GRANT_SQL="select count(*) from (values ('public.subscription_items'), ('public.subscription_item_sets')) t(n) where has_table_privilege('app_user', t.n, 'DELETE')"
ITEMS_QTY_UPDATE_SQL="select count(*) where has_column_privilege('app_user', 'public.subscription_items', 'qty', 'UPDATE')"
CHECKOUT_SWITCH_SQL="select count(*) from platform_settings where group_name = 'billing' and key = 'checkout_enabled'"
CUSTOM_PLAN_SQL="select count(*) from billing_items i join plans p on p.id = i.plan_id where i.is_composition and i.code = 'plan.custom' and p.key = 'custom' and not i.is_sold and not p.is_active"
CUSTOM_PLAN_PRICES_SQL="select count(*) from billing_item_prices where item_id in (select id from billing_items where is_composition)"
CUSTOM_PLAN_NAMES_SQL="select count(*) from billing_item_translations where item_id in (select id from billing_items where is_composition)"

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
            expect "gói tuỳ chỉnh có mặt, không bán, không bật" "$(q "$CUSTOM_PLAN_SQL")" "1" ;;
    esac
}

release_check() { # read-only, step 3 (after the dump, before migrate): 2127 adds NOT NULL columns with no default
    # a stop here changes nothing; the deploy line runs again once it is cleared
    expect "subscription_items đang trống (2127 thêm cột NOT NULL không có mặc định)" "$(q "$SUBSCRIPTION_ITEMS_SQL")" "0"
    expect "chưa có gói hay mục nào giữ mã custom / plan.custom" "$(q "$CUSTOM_KEY_TAKEN_SQL")" "0"
    expect "công tắc mở đơn thanh toán chưa có (đang tắt)" "$(q "$CHECKOUT_SWITCH_SQL")" "0"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "cột is_composition có mặt" "$(q "$COMPOSITION_COLUMN_SQL")" "1"
    expect "bảng subscription_item_sets có mặt" "$(q "$SETS_TABLE_SQL")" "1"
    expect "cột retired_xact có mặt" "$(q "$RETIRED_XACT_SQL")" "1"
    expect "subscriptions.price_id cho phép trống" "$(q "$PRICE_ID_NULLABLE_SQL")" "1"
    expect "đủ 4 trigger kiểm cuối giao dịch" "$(q "$DEFERRED_TRIGGERS_SQL")" "4"
    expect "đủ 2 trigger chặn mới" "$(q "$SET_GUARDS_SQL")" "2"
    expect "ràng buộc duy nhất theo bộ có mặt" "$(q "$SET_UNIQUE_SQL")" "1"
    expect "ràng buộc duy nhất cũ đã bỏ" "$(q "$OLD_UNIQUE_SQL")" "0"
    expect "đủ 3 chỉ mục của 2128, đều hợp lệ" "$(q "$SET_INDEXES_SQL")" "3"
    expect "không còn chỉ mục hỏng trên subscription_item*" "$(q "$INVALID_INDEXES_SQL")" "0"
    expect "app_user không có quyền xoá trên 2 bảng gói" "$(q "$ITEMS_DELETE_GRANT_SQL")" "0"
    expect "app_user không sửa được qty của subscription_items" "$(q "$ITEMS_QTY_UPDATE_SQL")" "0"
    expect "subscription_items vẫn trống" "$(q "$SUBSCRIPTION_ITEMS_SQL")" "0"
    expect "gói tuỳ chỉnh có mặt, không bán, không bật" "$(q "$CUSTOM_PLAN_SQL")" "1"
    expect "gói tuỳ chỉnh chưa có giá" "$(q "$CUSTOM_PLAN_PRICES_SQL")" "0"
    expect "gói tuỳ chỉnh có đủ 4 tên" "$(q "$CUSTOM_PLAN_NAMES_SQL")" "4"
    expect "danh mục thanh toán không còn gì để điền mặc định" "$(oneoff_catalog_defaults preview)" "0"
}

release_rollback() { # data the old code (2aa85b04) cannot read
    echo "     Code cũ không đọc cột is_composition và bảng subscription_item_sets: chúng ở lại. Trên bảng giá, nhân viên nền tảng thấy «Gói tùy chỉnh» chưa bán, chưa có giá; định giá nó bị cơ sở dữ liệu từ chối."
    echo "     Khi còn ở code cũ: để yên «Gói tùy chỉnh» trong «Gói & tính năng» (đừng mở bán, đừng bỏ gói này)."
}
