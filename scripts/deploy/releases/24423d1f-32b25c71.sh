# Release file: prod 24423d1f → 32b25c71 (main on 09/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/24423d1f-32b25c71.sh
# Runs after f3c8c328-24423d1f.sh (step 0 stops unless prod is at 24423d1f).
# Range (release 30; the rest is docs, pricing notes and handoff files with no code):
#   feat(billing): sales catalog tables, items for existing plans, canvas catalog seeder (#1395) — migrations 2110_*,
#     seeder, PHP, tests (Opus 5.5 ×5, Fable 5.2 ×2)
#   feat(tracking): tracking tools per site, tokens encrypted (#1400) — migration 2111 (Opus, Fable 5.2)
#   feat(admin): integrations page (#1402) · fix(admin): integrations keep stored ids (#1411)
#   feat(storefront): GA/Ads tags with consent denied + matching CSP (#1409) — new env key, default off
#   feat(tracking): consent records (#1412) — migration 2112, schedule consent:prune (Opus, Fable 5.2)
#   feat(tracking): server-side lead conversions (#1413) — queue «tracking» read by Horizon supervisor-1
#   feat(forms): new-lead email through the queue, with a button to the lead (#1408) — Opus ×2, Fable 5.2
#   fix(theme): brand text 4.5:1 on the tinted band (#1323) · fix(storefront): product hreflang (#1399)
#   feat(admin): image picker waiting frame (#1315) · fix(admin): small fixes #1326–#1329, #1331, #1332, #1336, #1354, #1382
#   test(shared) #1378
# What changes: new empty tables (billing catalog, site_integrations, consent_notices/records) under the rules
#   each PR's reviews checked; plans gets is_free; Horizon (restarted by the engine) reads the new «tracking»
#   queue and now sends the new-lead email; no tracking tool is on for any site, so pages print as before.
# PgBouncer restarts after each migration (the engine does it for a table migration; no PGB_SKIP).
# One-off billing_catalog_261209 (BillingCatalogSeeder, privileged role in the migrate service) only adds what is
#   missing; the 5 canvas plans are created NOT on sale, next to the 4 prod plans (none of their keys exists).
#   It runs only with the owner's OK for this release.
# Rollback: code only. The new tables and rows stay; the old code reads none of them. The old Horizon config reads
#   «default» only: jobs left in «tracking» stay in Valkey unread (hashes only, no raw personal data). New-lead
#   mails queued by the new code (#1408) may fail on the old class: the lead itself is saved and shown in admin.
#   Before a rollback, let «default» drain (horizon) when time allows. consent_records rows are legal proof of
#   consent: never drop that table once it holds real rows.
# shellcheck shell=bash disable=SC2034
OLD=24423d1fab5bb7e9993dae950a5feb16fda2124c
TARGET=32b25c710abcd2b443f12d4bff33e13f306d79e9
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule)

MIGRATIONS=(2110_01_01_000000_create_billing_catalog_tables 2110_01_01_000100_add_billing_items_for_existing_plans 2111_01_01_000000_create_site_integrations 2112_01_01_000000_create_consent_records)
declare -gA MIG_OK=(
    [2110_01_01_000000_create_billing_catalog_tables]="9 new platform-wide (D6) tables + plans.is_free, one transaction, lock_timeout 5 s; reviewed in #1395 (Opus 5.5 ×5, Fable 5.2 ×2)"
    [2110_01_01_000100_add_billing_items_for_existing_plans]="inserts one bare plan item per existing plan (the pre-check keeps plan keys unique by letter case); reviewed in #1395 (Opus, Fable 5.2)"
    [2111_01_01_000000_create_site_integrations]="new tenant table, RLS ENABLE + FORCE fail-closed; reviewed in #1400 (Opus 5.5, Fable 5.2)"
    [2112_01_01_000000_create_consent_records]="consent_notices + consent_records, RLS ENABLE + FORCE, append-only for app_user, delete only after 36 months (restrictive policy); reviewed in #1412 (Opus 5.5, Fable 5.2)"
)
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=(consent:prune)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(STOREFRONT_TRACKING_CSP_ENFORCE_EXACT)   # default false: the exact CSP is switched on later (owner list row 148)
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(billing_catalog_261209)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
PLAN_CASE_DUP_SQL="select count(*) from (select lower(key) from plans group by 1 having count(*) > 1) d"
CANVAS_PLAN_KEYS_SQL="select count(*) from plans where lower(key) in ('free', 'lpk', 'biz', 'ind', 'shop')"
CATALOG_CODES="('feature.lp'), ('feature.intro'), ('feature.float'), ('feature.form'), ('feature.track'), ('feature.seo'), ('feature.search'), ('feature.mail'), ('feature.secure'), ('feature.export'), ('feature.news'), ('feature.svc'), ('feature.proj'), ('feature.prod'), ('feature.jobs'), ('feature.docs'), ('feature.vb'), ('feature.rfq'), ('feature.chat'), ('feature.cart'), ('feature.promo'), ('feature.flow'), ('feature.roles'), ('feature.lang'), ('feature.pg10'), ('feature.dom'), ('feature.gb'), ('feature.usr'), ('feature.aistart'), ('plan.free'), ('plan.lpk'), ('plan.biz'), ('plan.ind'), ('plan.shop'), ('ai.words.ws'), ('ai.words.wm'), ('ai.words.wl'), ('ai.words.w1'), ('ai.words.w2'), ('ai.words.w3'), ('ai.images.is'), ('ai.images.im'), ('ai.images.il'), ('ai.images.i1'), ('ai.images.i2'), ('ai.images.i3'), ('service.build'), ('service.build.1'), ('service.build.2'), ('service.build.3'), ('service.move'), ('service.move.1'), ('service.move.2'), ('service.write'), ('service.design'), ('service.review'), ('service.review.1'), ('service.review.2'), ('service.review.3'), ('service.adsetup'), ('service.banner'), ('service.content'), ('service.content.1'), ('service.content.2'), ('service.content.3'), ('service.content.4'), ('service.content.5'), ('service.domain'), ('service.email'), ('service.eject')"
CATALOG_MISSING_SQL="select count(*) from (values ${CATALOG_CODES}) v(c) where not exists (select 1 from billing_items b where b.code = v.c)"
PLANS_SQL="select coalesce(string_agg(key, ' · ' order by id), 'chưa có') from plans"

release_before() { # read-only, before any migration
    expect "không có hai khoá gói chỉ khác chữ hoa/thường (catalog dùng chung một mã)" "$(q "$PLAN_CASE_DUP_SQL")" "0"
    expect "chưa có gói mang khoá của canvas (free, lpk, biz, ind, shop): seeder sẽ thêm đủ 5" "$(q "$CANVAS_PLAN_KEYS_SQL")" "0"
    note "gói hiện có: $(q "$PLANS_SQL")"
}

oneoff_billing_catalog_261209() { # #1395: only fills what is missing; never changes what staff edited
    local out
    case "$1" in
        preview) q "$CATALOG_MISSING_SQL" ;;
        apply) out=$(ops php artisan db:seed --class=BillingCatalogSeeder --force 2>&1) || die "db:seed BillingCatalogSeeder thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "70 mục của bảng giá canvas đều có" "$(q "$CATALOG_MISSING_SQL")" "0"
            note "gói sau seeder: $(q "$PLANS_SQL")" ;;
    esac
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "3 bảng mới (tích hợp, thông báo đồng ý, bản ghi đồng ý) bật và ép RLS" "$(q "select count(*) from pg_class where relname in ('site_integrations', 'consent_notices', 'consent_records') and relrowsecurity and relforcerowsecurity")" "3"
    expect "chưa website nào bật công cụ theo dõi (trang in như trước)" "$(q "select count(*) from site_integrations where enabled")" "0"
}

release_rollback() { # data the old code (24423d1f) cannot read
    echo "     Code cũ không đọc các bảng mới (billing_*, site_integrations, consent_*): chúng ở lại, không mất dữ liệu. Job còn trong hàng «tracking» nằm lại trong Valkey, không ai đọc (chỉ có mã băm). Thư báo khách mới đang chờ trong hàng có thể lỗi với code cũ: khách vẫn được lưu và hiện trong quản trị. Không xoá bảng consent_records khi đã có bản ghi thật."
}
