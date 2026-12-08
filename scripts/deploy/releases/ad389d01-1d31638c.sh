# Release file: prod ad389d01 → 1d31638c (main on 08/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/ad389d01-1d31638c.sh
# Runs after 4bd485da-ad389d01.sh (step 0 stops unless prod is at ad389d01).
# Range (release 27 = #1272 + #1266, owner 08/12; the rest is docs or release files):
#   chore(deploy): release file 4bd485da → ad389d01 (#1307) — release file only
#   docs(claude): merge tiers (#1300) · docs(roadmap) (#1299, #1308) — docs only
#   feat(ai): AiCatalogSeeder — dated vendor list prices (integer micro-USD) (#1272) — seeder, tests
#   feat(ai): translate gateway on the pooled ledger — per-row expiring holds (#1266) — migration 2108_01_01_000200,
#     PHP, config, lang, tests; new commands platform:ai-words and ai:unpause (the latter not used here)
# What changes: AI words are held before each call and settled after it, per customer (migration 2108: the
#   ai_usage_holds table under RLS and the ledger functions owned by ai_owner); the AI catalog gets the
#   vendors' list prices so each call records its real cost; the plans' monthly AI words are set once.
#   PgBouncer restarts after the migration (the engine does it for a table migration).
# After the deploy (TT, not this file): `ai:eval` of the current model against Haiku 5.5 on real data — quality
#   and cost to the owner; no model change until the owner decides. Next: real cost from ai_model_prices.
# Owner: «cho chạy bản 27» (08/12 ~09:3x, relayed by TT); decision text: comment 7502005428 on #1266.
# Per-website ai.words_monthly values are now ignored by the entitlement (the plan decides); they are listed, never removed.
# Rollback: code only after the migration has run; the holds table and functions stay (the old code does not
#   read them). Prices and plan values stay (the old code reads the same tables).
# shellcheck shell=bash disable=SC2034
OLD=ad389d011187ad19fb1da7f4b99b8287017a1a18
TARGET=1d31638c3f7c0c360fa5b88a97c10456b2baf291
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration)

MIGRATIONS=(2108_01_01_000200_create_ai_usage_holds)
declare -gA MIG_OK=(
    [2108_01_01_000200_create_ai_usage_holds]="RLS + policies + ledger functions owned by ai_owner, replaces ai_usage_settle; reviewed in #1266 (Opus, Fable 5.2)"
)
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(ai_catalog_261208 ai_words_261208)

AI_MODELS="('claude-haiku-4-5'), ('claude-haiku-5-5'), ('claude-sonnet-5-5'), ('gemini-3.6-flash'), ('gemini-3.1-flash-image'), ('gpt-image-2')"
# read-only checks (q); CI runs every *_SQL of a release file on a migrated PostgreSQL (DeployEngineSqlTest)
AI_MODELS_MISSING_SQL="select count(*) from (values ${AI_MODELS}) v(k) where not exists (select 1 from ai_models m where m.model_key = v.k)"
AI_PRICES_LISTED_SQL="select count(*) from ai_model_prices where effective_from = '2026-12-07 00:00:00+00'"
AIW_KEYS="('mien-phi', '5000'), ('co-ban', '60000'), ('chuyen-nghiep', '200000'), ('doanh-nghiep', '450000')"
AIW_MISSING_SQL="select count(*) from (values ${AIW_KEYS}) v(k, w) where not exists (select 1 from plans p where p.key = v.k)"
AIW_OFF_SQL="select count(*) from (values ${AIW_KEYS}) v(k, w) where not exists (select 1 from plans p join plan_features f on f.plan_id = p.id and f.feature_key = 'ai.words_monthly' where p.key = v.k and f.value::text = v.w)"
AIW_PLANS_SQL="select coalesce(string_agg(p.key || ' («' || p.name || '»)=' || coalesce(f.value::text, '-'), ' · ' order by p.id), 'chưa có') from plans p left join plan_features f on f.plan_id = p.id and f.feature_key = 'ai.words_monthly'"
AIW_OVERRIDES_SQL="select coalesce(string_agg(coalesce(d.hostname, 'site ' || sf.site_id::text) || '=' || sf.value::text, ' · ' order by sf.site_id), 'không có') from site_features sf left join lateral (select hostname from domains where site_id = sf.site_id order by id limit 1) d on true where sf.feature_key = 'ai.words_monthly'"

release_before() { # read-only, before the code switch: what the plans and the per-website overrides hold now
    expect "4 gói mà platform:ai-words nhận theo khoá đều có (mien-phi, co-ban, chuyen-nghiep, doanh-nghiep)" "$(q "$AIW_MISSING_SQL")" "0"
    note "ai.words_monthly theo gói hiện tại: $(q "$AIW_PLANS_SQL")"
    note "ghi đè ai.words_monthly theo website (chỉ báo, KHÔNG xoá): $(q "$AIW_OVERRIDES_SQL")"
}

oneoff_ai_catalog_261208() { # #1272: idempotent, never overwrites what the console entered
    local out
    case "$1" in
        preview) q "$AI_MODELS_MISSING_SQL" ;;
        apply) out=$(art db:seed --class=AiCatalogSeeder --force 2>&1) || die "db:seed AiCatalogSeeder thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "6 mô hình của bảng giá AI đều có" "$(q "$AI_MODELS_MISSING_SQL")" "0"
            note "dòng giá ngày 07/12 đã có: $(q "$AI_PRICES_LISTED_SQL") (kênh đã có giá do console nhập thì seeder bỏ qua)" ;;
    esac
}

oneoff_ai_words_261208() { # #1266: owner 08/12 — Miễn phí 5.000 · Cơ bản 60.000 · Chuyên nghiệp 200.000 · Doanh nghiệp 450.000
    # Prod should already hold these (one-off plans_pricing_261207): the preview is expected to be 0, and the
    # apply then never runs. Plans are matched by key, as the command does; «Khởi đầu» is not touched.
    local out
    case "$1" in
        preview) q "$AIW_OFF_SQL" ;;
        apply)
            out=$(art platform:ai-words --dry-run 2>&1) || die "platform:ai-words --dry-run thất bại: $(tail -2 <<< "$out")"
            sed 's/^/     /' <<< "$out"
            out=$(art platform:ai-words 2>&1) || die "platform:ai-words thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify)
            expect "4 gói có đúng hạn mức từ AI mỗi tháng" "$(q "$AIW_OFF_SQL")" "0"
            note "ghi đè theo website sau deploy (không đụng): $(q "$AIW_OVERRIDES_SQL")" ;;
    esac
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "bảng giữ chỗ hạn mức AI có và bật RLS" "$(q "select count(*) from pg_class where relname = 'ai_usage_holds' and relrowsecurity and relforcerowsecurity")" "1"
}

release_rollback() { # data the old code (ad389d01) cannot read
    echo "     Không có dữ liệu code cũ không đọc được: bảng ai_usage_holds và các hàm sổ cái ở lại nhưng code cũ không dùng; giá và hạn mức nằm trong bảng có sẵn. Không mất dữ liệu."
}
