# Release file: prod ea5d75f3 → 8d0c2b1d (main on 10/12, release 33). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/ea5d75f3-8d0c2b1d.sh
# Runs after 6fe0e652-ea5d75f3.sh (release 32): step 0 stops unless prod is at ea5d75f3.
# Range (the rest is the release 32 file):
#   fix(tracking): a Tawk.to id must be a 24-hex property id and a short widget id (#1445) — no migration; a stored
#     id of the old, looser shape is counted below (note only). The admin then loads that field empty: the tool shows
#     as not connected and, while it is switched on, saving «Tích hợp & Theo dõi» stops on that field's own message
#     until the id is entered again or the tool is switched off. No storefront code prints a Tawk id (before or after)
#   fix(admin): a table's hidden column name stays inside the table's scroll frame (#1446) — CSS/Blade only
#   feat(catalog): «Dịch bằng AI» for products, saved as a per-language draft until «Đăng» (#1441) — migration 2118
#     (new table product_translation_drafts); also: no AI words are charged for an empty or invisible-only answer,
#     posts included
#   fix(admin): the lead list download is Excel's Unicode text (tab-separated UTF-16LE with a BOM) (#1444)
# What changes:
#   - a new, empty tenant table product_translation_drafts (RLS + FORCE, fail closed; FKs to sites and products,
#     both CASCADE); only the admin product editor and «Dịch bằng AI» write and read it.
#   - no stored row changes; no one-off, no schedule, no env key.
# PgBouncer: 2118 creates a table, so PgBouncer restarts after it (not in PGB_SKIP).
# Rollback: code only. The old code (ea5d75f3):
#   - never names product_translation_drafts: the table stays; a draft not yet published is not shown and its
#     words are not lost (they come back with a redeploy); nothing on the website ever read it.
#   - a picture placed only in a draft: the old code's "in use" rebuild (on a save of that product) does not read
#     drafts, so the media library may show it as unused and let it be deleted before the redeploy.
#   - the lead download goes back to comma CSV; a Tawk.to id saved under the new rule also fits the old one.
# shellcheck shell=bash disable=SC2034
OLD=ea5d75f3331ad8d004951494d66fcd6baae4f2dd
TARGET=8d0c2b1d37c4bb6708bbacd0cbd61fae590d577e
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2118_01_01_000000_create_product_translation_drafts)
# 2118 takes a brief SHARE ROW EXCLUSIVE lock on sites and products for its two FKs; lock_timeout 5s ends the wait
# behind a long transaction, and the migration is one transaction, so the deploy step can simply be run again.
declare -gA MIG_OK=(
    [2118_01_01_000000_create_product_translation_drafts]="raw statements: SET LOCAL lock_timeout 5s; CREATE TABLE with its unique key, one (site_id, product_id) index on the new empty table, RLS ENABLE + FORCE + DROP POLICY IF EXISTS / CREATE POLICY (site isolation), GRANT to app_user; no data change"
)
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
declare -gA MIG_EDIT_OK=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
RESANITIZE=dry-run   # the sanitizer does not change in this range
ONEOFFS_PRE=()
ONEOFFS=()

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
# Tawk.to ids saved before #1445 that the stricter rule refuses (any website, any state)
TAWK_OLD_SHAPE_SQL="select count(*) from site_integrations where provider = 'tawk' and public_id is not null and public_id !~* '^[a-f0-9]{24}/[a-z0-9]{1,32}\$'"
TAWK_OLD_SHAPE_ON_SQL="select count(*) from site_integrations where provider = 'tawk' and enabled and public_id is not null and public_id !~* '^[a-f0-9]{24}/[a-z0-9]{1,32}\$'"
DRAFT_TABLE_RLS_SQL="select count(*) from pg_class where relname = 'product_translation_drafts' and relrowsecurity and relforcerowsecurity"

release_before() { # read-only, before any migration (old code serving)
    note "Tawk.to id lưu theo dạng cũ (quản trị hiện ô trống, báo chưa kết nối): $(q "$TAWK_OLD_SHAPE_SQL"); trong đó đang bật (lưu trang Tích hợp sẽ dừng ở ô này tới khi nhập lại): $(q "$TAWK_OLD_SHAPE_ON_SQL")"
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "product_translation_drafts có RLS và FORCE" "$(q "$DRAFT_TABLE_RLS_SQL")" "1"
}

release_rollback() { # data the old code (ea5d75f3) cannot read
    echo "     Code cũ không đọc product_translation_drafts: bảng ở lại, bản nháp chưa đăng không hiện (không mất, deploy lại là thấy)."
}
