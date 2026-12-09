# Release file: prod 32b25c71 → 6fe0e652 (main on 09/12, 21:3x). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/32b25c71-6fe0e652.sh
# Runs after 24423d1f-32b25c71.sh (step 0 stops unless prod is at 32b25c71).
# Range (release 31; the rest is docs, CI and the release 30 file):
#   feat(forms): visitors get the website's confirmation mail after sending a form (#1416) — migration 2113
#     (mail_logs kind CHECK gains lead_ack), queued notification (Opus 5.5, Fable 5.2)
#   feat(billing): catalog writers, price floor and the «Giá & bán hàng» screen (#1417) — migration 2114
#     (trigger function only), schedule billing:reconcile-counters (Opus 5.5, Fable 5.2)
#   feat(tenancy): every website carries its customer's plan, sites.plan_id, expand step (#1422) — migrations
#     2115_*, one-off backfill (Opus 5.5 ×3, Fable 5.2 ×2)
#   feat(platform): «Tính năng» tab on a website's detail (#1274) · feat(admin): share image on the Google card (#1423)
#   feat(storefront): lead form asks a question, keeps the text offline (#1366) · feat(admin): drag plans (#1349)
#   perf(admin): posts and pages list sends about half the HTML (#1324) · ci(pest): seven shards (#1380)
#   fix(admin/storefront): #1330, #1335, #1351, #1356, #1357, #1360, #1361, #1362, #1363, #1367
# What changes: mail_logs accepts the new kind lead_ack (CHECK only, the old kinds all kept); the sales item
#   identity trigger also keeps an item's discount group once it has a price in force (function body only, no
#   table rewrite); sites gains plan_id (nullable, foreign key to plans ON DELETE RESTRICT, added NOT VALID, then a
#   partial index CONCURRENTLY and VALIDATE in 000100). Nothing reads sites.plan_id yet: pages print as before.
#   New nightly job billing:reconcile-counters (20:25 UTC).
# PgBouncer: 2113 and 2114 change no column (PGB_SKIP, the engine checks the columns did not move); 2115_000000
#   adds a column, so PgBouncer restarts after it; 2115_000100 is index and VALIDATE only (PGB_SKIP).
# One-off site_plans_261209 (after the reload, in ONEOFFS): tenancy:backfill-site-plans copies each customer's plan
#   onto its websites (empty values only); the dry run ends with the count, a real run exits non-zero on drift
#   (remedy: --resync). It runs only with the owner's OK for this release.
# Rollback: code only. Old code (32b25c71) never names sites.plan_id: it inserts websites with it empty (nullable)
#   and changes a customer's plan without writing it, so the websites drift; after a redeploy run
#   tenancy:backfill-site-plans --resync. Its only plan delete (PlatformPlans::discardCopy) refuses a plan any
#   customer is on or the plan history names, so the RESTRICT key never fires under it. The old code writes only the
#   old mail kinds; it shows a lead_ack row on «Thư gần đây» under its raw text key (no error). Ack mails queued by
#   the new code may fail on the old code (class missing): the lead is saved and shown in admin. The old code has no
#   catalog writer and its seeder only inserts, so the stricter trigger never stops it. Let «default» drain before a
#   rollback when time allows.
# shellcheck shell=bash disable=SC2034
OLD=32b25c710abcd2b443f12d4bff33e13f306d79e9
TARGET=6fe0e652e9f594579c7c513ad21f476970faa79f
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule)

MIGRATIONS=(2113_01_01_000000_add_lead_ack_mail_kind 2114_01_01_000000_lock_billing_item_discount_group_once_priced 2115_01_01_000000_add_plan_id_to_sites 2115_01_01_000100_index_and_validate_sites_plan_id)
declare -gA MIG_OK=(
    [2113_01_01_000000_add_lead_ack_mail_kind]="drops and re-adds mail_logs_kind_check as mail_log_owner with every old kind plus lead_ack, one transaction, lock_timeout 5 s; reviewed in #1416 (Opus 5.5, Fable 5.2)"
    [2114_01_01_000000_lock_billing_item_discount_group_once_priced]="CREATE OR REPLACE of the trigger function billing_item_identity_guard only (no table rewrite, no column), lock_timeout 5 s; reviewed in #1417 (Opus 5.5, Fable 5.2)"
    [2115_01_01_000000_add_plan_id_to_sites]="a nullable column plus a NOT VALID foreign key to plans (RESTRICT); down() drops them; reviewed in #1422 (Opus 5.5, Fable 5.2)"
    [2115_01_01_000100_index_and_validate_sites_plan_id]="a partial index CONCURRENTLY plus VALIDATE CONSTRAINT; it first drops only its own INVALID leftover; reviewed in #1422 (Opus 5.5, Fable 5.2)"
)
declare -gA MIG_NOTX_OK=(
    [2115_01_01_000000_add_plan_id_to_sites]="only a short column add: lock_timeout 3s, up to 5 tries; the index and VALIDATE are in 000100"
    [2115_01_01_000100_index_and_validate_sites_plan_id]="index and VALIDATE only, no column change"
)
declare -gA PGB_SKIP=(
    [2113_01_01_000000_add_lead_ack_mail_kind]="only a CHECK constraint changes, no column: no prepared plan changes its result type"
    [2114_01_01_000000_lock_billing_item_discount_group_once_priced]="only a trigger function body changes, no column"
    [2115_01_01_000100_index_and_validate_sites_plan_id]="index and validate only, no column changes"
)
SCHEDULE_ADDED=(billing:reconcile-counters)
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(site_plans_261209)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
SITES_TO_FILL_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where t.plan_id is not null"
SITE_PLAN_DRIFT_SQL="select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is distinct from t.plan_id"
SITE_PLAN_KEY_SQL="select count(*) from pg_constraint where conrelid = 'public.sites'::regclass and conname = 'sites_plan_id_foreign' and convalidated"
SITE_PLAN_INDEX_SQL="select count(*) from pg_index where indexrelid = to_regclass('public.sites_plan_id_index') and indisvalid"
LEAD_ACK_KIND_SQL="select count(*) from pg_constraint where conrelid = 'public.mail_logs'::regclass and conname = 'mail_logs_kind_check' and pg_get_constraintdef(oid) like '%''lead_ack''%'"
ITEM_GUARD_SQL="select count(*) from pg_proc where proname = 'billing_item_identity_guard' and prosrc like '%keeps its discount group%'"

release_before() { # read-only, before any migration
    note "website có khách đang ở một gói (một lần site_plans_261209 sẽ chép gói cho chúng): $(q "$SITES_TO_FILL_SQL")"
}

oneoff_site_plans_261209() { # #1422: fills only empty sites.plan_id from the customer's plan; safe to re-run
    local out
    case "$1" in
        preview) out=$(art tenancy:backfill-site-plans --dry-run 2>&1) || die "tenancy:backfill-site-plans --dry-run thất bại: $(tail -2 <<< "$out")"
            tail -2 <<< "$out" | head -1 | sed 's/^/     /' >&2
            tail -1 <<< "$out" ;;
        apply) out=$(art tenancy:backfill-site-plans 2>&1) || die "tenancy:backfill-site-plans thất bại (lệch gói: chạy tenancy:backfill-site-plans --resync rồi chạy lại bước 7): $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "mọi website mang đúng gói của khách" "$(q "$SITE_PLAN_DRIFT_SQL")" "0" ;;
    esac
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "khoá ngoại sites.plan_id → plans đã VALIDATE" "$(q "$SITE_PLAN_KEY_SQL")" "1"
    expect "chỉ mục sites_plan_id_index hợp lệ" "$(q "$SITE_PLAN_INDEX_SQL")" "1"
    expect "mail_logs nhận loại thư lead_ack" "$(q "$LEAD_ACK_KIND_SQL")" "1"
    expect "trigger mục bán giữ nhóm giảm giá khi đã có giá" "$(q "$ITEM_GUARD_SQL")" "1"
}

release_rollback() { # data the old code (32b25c71) cannot read
    echo "     Code cũ không đọc sites.plan_id: cột ở lại; đổi gói khách trên code cũ không ghi cột này, nên sau khi deploy lại phải chạy tenancy:backfill-site-plans --resync. Dòng thư lead_ack hiện ở «Thư gần đây» bằng mã chữ thô (không lỗi). Thư xác nhận đang chờ trong hàng có thể lỗi với code cũ: khách vẫn được lưu và hiện trong quản trị. Trigger mục bán chặt hơn không chặn code cũ (code cũ không sửa mục bán)."
}
