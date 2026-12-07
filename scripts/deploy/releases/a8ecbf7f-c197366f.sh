# Release file: prod a8ecbf7f → c197366f (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/a8ecbf7f-c197366f.sh
# Runs after c3f9519d-a8ecbf7f.sh (step 0 stops unless prod is at a8ecbf7f).
# Range:
#   chore(deploy): release file c3f9519d → a8ecbf7f (#1262) — release file only
#   docs(ai): central AI orchestration from the platform console — spec v2 + design brief (#1255) — docs only
#   feat(ai): P0 — AiGateway, parallel per-language translate parts charged per finished part, ai:eval (#1261)
#   feat(ai): P1 schema — AI catalog, pooled usage ledger, partitioned usage log, key vault (#1263, issue #1260)
#   chore(deploy): release file a8ecbf7f → dd982b4c (#1264) — release file only, replaced by this one
#   fix(ai): count a paid call that writes nothing; keep a part's slot until its charge commits (#1267)
# What changes:
#   - #1261: «Dịch sang N ngôn ngữ» sends one part per language through Shared\Ai\AiGateway, a few at once,
#     each charged when it finishes; the editor's language pills show «Đang dịch…» per language while its
#     part is queued or running (lang-bar view + admin-lang-bar.css + editor view). New console command
#     ai:eval (manual only, not scheduled). ANTHROPIC_API_KEY is set on prod (owner, 06/12 11:31), so the
#     new translate path is live from this release on.
#   - #1267: a paid AI call whose answer writes nothing now counts toward the AI pause and is charged, and a
#     part keeps its slot until its charge commits. Behaviour to know: a success no longer clears the pause
#     counter (5 unwritten calls in an hour pause AI translation for that site until the hour ends), and only
#     one part per entry + language runs at a time (cache lock ai-translate:job:…). No schema, env or one-off.
#   - #1263: four migrations, NEW platform tables only (ai_providers, ai_provider_keys, ai_models,
#     ai_model_channels, ai_model_prices, ai_task_routes, ai_eval_runs, ai_plan_economics, ai_fx_rates,
#     ai_usage_monthly, ai_usage_daily) and the website table ai_usage_events (RLS FORCE, one partition per
#     UTC month, the running month + 3 created by the migration), the NOLOGIN role ai_owner and its SECURITY
#     DEFINER functions. No existing table gains, loses or changes a column; the only touches on existing
#     tables are foreign keys from the new tables to users/plans (brief SHARE ROW EXCLUSIVE, lock_timeout 5 s)
#     and column-level SELECT grants on sites (id, tenant_id) and tenants (id, plan_id) to ai_owner.
#     No code path reads the new tables yet outside the platform console models and tests.
#   - Schedule: ai:usage-months (03:10 UTC) and ai:usage-prune (03:40 UTC), the mail-log pair's twin.
#   - .env: AI_TRANSLATE_PLATFORM (new, default 2) and AI_EVAL_MODELS (new, default empty) are not set on
#     prod and their defaults are right. AI_TRANSLATE_CONCURRENT is not new but changes meaning and default:
#     it was the platform-wide cap (default 1), it is now the per-website cap (default 2); the platform cap
#     is AI_TRANSLATE_PLATFORM (2, below prod's 4 Octane workers). Not set on prod either.
#   - Seeder one-off: AiPlatformDefaultsSeeder writes the platform-default ai_plan_economics row (30% margin
#     floor) once; idempotent (nothing when a plan_id NULL row exists; tested twice in AiPlatformSchemaTest).
#   - CSS (app.css via admin-lang-bar.css): no BUILD_MARKERS, the minifier drops the quotes of the new
#     selectors (`[data-k='busy']` → `[data-k=busy]`), so no new source string reaches the build verbatim.
#   No package, no job class, no permission change.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only. The new tables, months, functions and the ai_owner role stay; the old code never names
#   them. See release_rollback.
# shellcheck shell=bash disable=SC2034
OLD=a8ecbf7f0080ad27c4fba1ba382a22584c9de127
TARGET=c197366f9c0f1b73b2a45d45f06e890c2e2c487d
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration schedule)

MIGRATIONS=(2107_01_01_000000_create_ai_catalog_tables 2107_01_01_000100_create_ai_finance_tables 2108_01_01_000000_create_ai_usage_events 2108_01_01_000100_create_ai_usage_ledgers)
declare -gA MIG_OK=(
    [2107_01_01_000000_create_ai_catalog_tables]="new empty platform tables (D6) with their indexes, the NOLOGIN role ai_owner (created only if missing) and the SECURITY DEFINER function ai_key_secret, all raw SQL in the migrator's transaction under lock_timeout 5s; FKs to users/plans lock them briefly; no existing column changes, no data written; does nothing when ai_providers exists"
    [2107_01_01_000100_create_ai_finance_tables]="two new empty platform tables (ai_plan_economics, ai_fx_rates), CREATE TABLE IF NOT EXISTS in the migrator's transaction under lock_timeout 5s; FKs to users/plans lock them briefly; no existing column changes, no data written (the default row comes from the seeder one-off)"
    [2108_01_01_000000_create_ai_usage_events]="new partitioned tenant table ai_usage_events (RLS ENABLE + FORCE, policy on site_id) + 4 month partitions + its functions, raw SQL in one explicit transaction under lock_timeout 5s; the DROP TABLE the scan sees is inside a function body (ai_usage_month_drop), not run here; no existing table touched, no data written; does nothing when the table exists"
    [2108_01_01_000100_create_ai_usage_ledgers]="two new empty platform tables (ai_usage_monthly, ai_usage_daily) + the SECURITY DEFINER write functions; the INSERT/UPDATE the scan sees are inside those function bodies, not run here; column grants on sites/tenants to ai_owner; migrator's transaction, lock_timeout 5s; no existing column changes, no data written"
)
declare -gA MIG_NOTX_OK=(
    [2108_01_01_000000_create_ai_usage_events]="bảng mới, không đổi cột: \$withinTransaction = false chỉ để tự mở một DB::transaction (SET LOCAL lock_timeout 5s, SET LOCAL ROLE ai_owner) bao trọn việc tạo bảng cha, 4 tháng, chỉ mục và hàm; không ALTER bảng có sẵn, không CONCURRENTLY, không bước dài sau một lệnh đổi cột"
)
# no PGB_SKIP: the engine restarts PgBouncer after each file (all flagged «table»), as the runbook's Deploy 6 asks
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=(ai:usage-months ai:usage-prune)
SCHEDULE_REMOVED=()
# #1261: not set on prod; defaults are right there (platform cap 2 < 4 Octane workers; no eval models)
ENV_DEFAULT_OK=(AI_TRANSLATE_PLATFORM AI_EVAL_MODELS)
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()

ONEOFFS_PRE=()
ONEOFFS=(ai_platform_defaults)

# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
ECON_DEFAULT_SQL="SELECT count(*) FROM ai_plan_economics WHERE plan_id IS NULL"
ECON_FLOOR_SQL="SELECT coalesce(max(margin_floor_bp), 0) FROM ai_plan_economics WHERE plan_id IS NULL"
USAGE_MONTHS_SQL="SELECT count(*) FROM ai_usage_months() WHERE month >= date_trunc('month', now() AT TIME ZONE 'UTC')::date"
KEY_COLUMN_SQL="SELECT has_column_privilege('app_user', 'public.ai_provider_keys', 'secret_encrypted', 'SELECT')"

# #1263: the platform-default AI plan economics row (plan_id NULL, 30% margin floor). Nothing reads it at run
# time yet, so it runs after the reload. The seeder checks for the row first: a second run adds nothing.
oneoff_ai_platform_defaults() {
    local out
    case "$1" in
        preview) if [ "$(q "$ECON_DEFAULT_SQL")" = 0 ]; then echo 1; else echo 0; fi ;;
        apply) out=$(art db:seed --class=AiPlatformDefaultsSeeder --force 2>&1) || die "db:seed AiPlatformDefaultsSeeder thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "dòng mặc định nền tảng của ai_plan_economics (#1263)" "$(q "$ECON_DEFAULT_SQL")" "1"
            expect "mức sàn biên lợi nhuận mặc định (#1263)" "$(q "$ECON_FLOOR_SQL")" "3000" ;;
    esac
}

release_smoke() {
    local n out
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    # #1263: the usage log has the running month and the three after it; the daily command agrees (idempotent)
    expect "số tháng của nhật ký dùng AI (tháng này + 3)" "$(q "$USAGE_MONTHS_SQL")" "4"
    out=$(art ai:usage-months 2>&1) || die "ai:usage-months lỗi: $(tail -2 <<< "$out")"
    expect "ai:usage-months báo đủ tháng phía trước" "$(grep -c '3 months are ready' <<< "$out" || true)" "1"
    # #1263: the app role cannot read the encrypted key column (only through ai_key_secret)
    expect "app_user không đọc được cột khóa mã hoá" "$(q "$KEY_COLUMN_SQL")" "f"
}
release_rollback() { # data the old code (a8ecbf7f) cannot read
    echo "     Code cũ không đọc 11 bảng AI mới, bảng ai_usage_events (cùng các tháng), các hàm ai_* và vai trò ai_owner: chúng ở lại, không ảnh hưởng."
    echo "     Dòng mặc định ai_plan_economics ở lại (code cũ không biết bảng này). Lịch ai:usage-months / ai:usage-prune mất theo code cũ: không sao, tháng đã tạo đủ tới 3 tháng sau."
    echo "     Từ AI đã tính (ai_word_usage) vẫn giữ. Không bảng có sẵn nào đổi. Không mất dữ liệu."
}
