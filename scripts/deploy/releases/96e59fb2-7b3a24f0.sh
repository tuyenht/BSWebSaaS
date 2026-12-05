# Release file: prod 96e59fb2 → 7b3a24f0 (main on 05/12). Supersedes 96e59fb2-b561a930.sh, which was never run
# (it stays as the record): same steps, nine more commits (no migration, no package, no new .env key). If prod is
# already on b561a930, do not use this file: write b561a930 → 7b3a24f0 instead. Data and one-off commands only; the
# engine (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/96e59fb2-7b3a24f0.sh
# Range:
#   chore(deploy): release file 9c2e324e → 96e59fb2 (#1236)
#   fix(admin): the topbar logo keeps its look on hover (#1230)
#   fix(theme): soft colour set keeps the exact brand colour on the main button (#1234)
#   fix(builder): block fields read labels, not prop names; stats items by kind (#1219)
#   feat(builder): «Danh sách bài viết» chooses its category by fixed key (#1225)
#   feat(cms): build a language version of a block page from its source (backend core) (#1226)
#   feat(builder): a click on the page marks the field that holds what was clicked (#1227)
#   feat(builder): language as a read-only tag in the full-screen builder (board 27) (#1228)
#   feat(builder): «Mã trang» — text to translate, and stable block ids (#1229)
#   feat(builder): the properties panel groups a block's fields like board 27 (#1231)
#   feat(ai): laravel/ai + «Dịch sang N ngôn ngữ» with a per-site AI word quota (#1232)
#   feat(account): recovery codes as 8 capitals and digits (ABCD-2345), as on the account board (#1237)
#   chore(deploy): release file 96e59fb2 → b561a930 (#1238) — the file this one supersedes
#   test(account): an earlier recovery code works once in the email change (#1239) — test only
#   feat(builder): a section heading's alignment and decoration move to the «Trình bày» panel (#1240) — admin view only
#   chore(deploy): release file 96e59fb2 → 051f5a4f (#1241, this file before its rename) and roadmap note
#   chore(deploy): release 96e59fb2 → b561a930 notes the recovery-code rollback (#1242) — carried over below
#   fix(builder): heading decoration choices in board 27's order (#1243) — admin view only
#   chore(deploy): release file 96e59fb2 → ca24f26d (#1244, this file before its rename)
#   fix(deploy): a migration outside a transaction needs its reason in the release file (#1119) — engine; this file's
#     reason for 2106_01_01_000000 already satisfies it (plan checked with the new engine)
#   fix(editor): the pictures of a written text are judged in the HTML that is stored (#1184) — no migration; a body
#     over the size limit is now refused on save, never emptied
#   (b5f7fc17 docs(oauth) #1235 is already on prod: it is the parent of 96e59fb2's own merge.)
# What changes:
#   - One migration (#1232): the new, empty website table ai_word_usage (RLS ENABLE + FORCE, one fail-closed
#     policy on site_id, app_user SELECT/INSERT/UPDATE). Nothing else in the schema changes.
#   - One new PHP package on prod (#1232): laravel/ai v1.5.0, plus symfony/yaml v8.1.11 moving from the dev
#     packages to the prod ones (laravel/ai requires it). laravel/ai only *publishes* its own migration
#     (agent_conversations): nothing of it runs and migrate:status shows nothing new. Dev-only majors in the
#     same lock (not installed on prod, --no-dev): laravel/boost 2.4 → 2.9, laravel/mcp 0.8 → 1.3,
#     laravel/roster 0.5 → 1.1, composer/semver 3.6 added. laravel/framework is unchanged.
#   - New .env keys, none set on prod: ANTHROPIC_API_KEY and the AI_* keys of config/bs-ai.php, and every
#     provider key config/ai.php (the package's published config) reads. All have safe defaults: without
#     ANTHROPIC_API_KEY the TextTranslator stays UntranslatedTextTranslator and «Dịch sang N ngôn ngữ» is shown
#     disabled with its reason (SharedServiceProvider). Turning AI on later = put the key in prod .env and
#     recreate the containers (a separate step for the owner, not part of this deploy).
#   - One one-off after the reload (#1225): cms:fill-ulids, only if any category, menu item or redirect still
#     has no key (expected 0: it ran in b8ff5246 → 6afbf77c and new rows get their key on save).
#     cms:block-category-keys (every «Danh sách bài viết» grid saved with a slug gets its category's key) is
#     DEFERRED to the next release on purpose (owner, 04/12): this code reads both forms, so nothing needs it
#     now, and converting every grid here would make a code rollback show those grids empty. Run it in the next
#     release once this code has proven itself (oneoff_block_category_keys below is kept ready for that).
#     Step 8 still compares the links of every page that holds such a block with step 0.
#   - Recovery codes (#1237): new codes are 8 characters; codes issued before (10 characters) keep working.
#   - Admin CSS/JS rebuilt (builder, language bar); storefront CSS unchanged in shape.
# Rollback: code only. ai_word_usage stays (an extra empty-ish table the old code never reads: harmless).
#   No grid is converted by this release. A grid an editor saves in the new builder names its category by key
#   only; after a rollback that one grid shows no posts until it is saved again on the old code (re-pick the
#   category) or the code rolls forward: release_rollback counts them.
#   Recovery codes made after this release are in capitals; the old code lowercases what is typed and compares
#   exactly, so after a rollback those codes are refused until the member makes new ones (fails closed; codes
#   from before this release work on both).
# shellcheck shell=bash disable=SC2034
OLD=96e59fb2a1609a35482147481eb63e469c33b04f
TARGET=7b3a24f0380e7690fa109725e70df6ed712e4ea0
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

DECLARED=(composer-lock migration)
MIGRATIONS=(2106_01_01_000000_create_ai_word_usage_table)
declare -gA MIG_OK=(
    [2106_01_01_000000_create_ai_word_usage_table]="a new, empty table written as raw SQL (CREATE TABLE IF NOT EXISTS ai_word_usage: bigint identity PK, site_id FK to sites ON DELETE CASCADE, period date with a first-of-month CHECK, words_used CHECK >= 0, UNIQUE (site_id, period)); RLS ENABLE + FORCE, DROP POLICY IF EXISTS of its own policy then CREATE POLICY (fail closed on app.current_site_id), REVOKE ALL then GRANT SELECT, INSERT, UPDATE to app_user. No existing table is rewritten and no row is written; the FK takes a brief SHARE ROW EXCLUSIVE lock on sites under SET LOCAL lock_timeout 5s. Re-runnable. The code that reads and writes it ships in the same release, after the migration."
)
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
# #1232: none of these is set on prod; each default is right there. ANTHROPIC_API_KEY empty = AI translation
# off (the button is disabled with its reason); AI_TRANSLATE_* / AI_WORDS_MONTHLY have the defaults of
# config/bs-ai.php (anthropic, claude-haiku-4-5, 20 s, 25 s, 4000 words, 20000 words a month); the rest are
# the other providers of config/ai.php, which nothing here uses (AI_DEFAULT_PROVIDER defaults to anthropic).
ENV_DEFAULT_OK=(
    ANTHROPIC_API_KEY ANTHROPIC_URL AI_DEFAULT_PROVIDER
    AI_TRANSLATE_PROVIDER AI_TRANSLATE_MODEL AI_TRANSLATE_TIMEOUT AI_TRANSLATE_BUDGET AI_TRANSLATE_MAX_WORDS AI_WORDS_MONTHLY
    AWS_BEARER_TOKEN_BEDROCK AWS_BEDROCK_REGION AWS_SESSION_TOKEN AWS_USE_DEFAULT_CREDENTIALS
    AWS_BEDROCK_ASSUME_ROLE_ARN AWS_BEDROCK_ASSUME_ROLE_DURATION_SECONDS AWS_BEDROCK_ASSUME_ROLE_EXTERNAL_ID AWS_BEDROCK_ASSUME_ROLE_SESSION_NAME
    AZURE_OPENAI_API_KEY AZURE_OPENAI_API_VERSION AZURE_OPENAI_DEPLOYMENT AZURE_OPENAI_EMBEDDING_DEPLOYMENT AZURE_OPENAI_IMAGE_DEPLOYMENT AZURE_OPENAI_STORE AZURE_OPENAI_URL
    COHERE_API_KEY DEEPSEEK_API_KEY ELEVENLABS_API_KEY GEMINI_API_KEY GEMINI_URL GROQ_API_KEY JINA_API_KEY
    LARAVEL_CLOUD_MODEL_GATEWAY_API_KEY LARAVEL_CLOUD_MODEL_GATEWAY_URL MISTRAL_API_KEY OLLAMA_API_KEY OLLAMA_URL
    OPENAI_API_KEY OPENAI_COMPATIBLE_API_KEY OPENAI_COMPATIBLE_URL OPENAI_STORE OPENAI_URL OPENROUTER_API_KEY
    OPEN_RESPONSES_API_KEY OPEN_RESPONSES_URL TYPESAFE_API_KEY VOYAGEAI_API_KEY XAI_API_KEY
)
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()

SITE_SQL="(SELECT site_id FROM domains WHERE lower(hostname) = '$HOST' LIMIT 1)"
# The jsonpath of an article grid still named by slug (as cms:block-category-keys reads it)
GRID_SLUG_PATH='$.blocks[*] ? (@.type == "entry_grid" && exists(@.props.taxonomy_slug))'
DRAFT_SLUG_PATH='$.locales.*.body.blocks[*] ? (@.type == "entry_grid" && exists(@.props.taxonomy_slug))'
# Rows (every website) that still hold an article grid named by slug: page/post bodies, pending changes, library blocks
LEGACY_GRID_SQL="SELECT (SELECT count(*) FROM entry_translations WHERE jsonb_path_exists(body::jsonb, '$GRID_SLUG_PATH'))
    || ' ' || (SELECT count(*) FROM entry_drafts WHERE jsonb_path_exists(content::jsonb, '$DRAFT_SLUG_PATH'))
    || ' ' || (SELECT count(*) FROM content_block_translations WHERE jsonb_path_exists(body::jsonb, '$GRID_SLUG_PATH'))"
# Up to 10 published pages/posts of $HOST in its default language whose body holds an article grid (any form)
GRID_PAGES_SQL="SELECT DISTINCT r.path FROM routes r JOIN entries e ON e.id = r.entry_id
    JOIN entry_translations t ON t.entry_id = r.entry_id AND t.locale = r.locale
    JOIN site_locales l ON l.site_id = r.site_id AND l.locale = r.locale AND l.is_default
    WHERE r.site_id = $SITE_SQL AND e.status = 'published' AND e.deleted_at IS NULL
      AND jsonb_path_exists(t.body::jsonb, '\$.blocks[*] ? (@.type == \"entry_grid\")')
    ORDER BY r.path LIMIT 10"

grid_links() { # grid_links <path>: the page's <a href> targets, sorted and unique (no asset URLs, no tokens)
    local h
    h=$(page "$1") || die "không gọi được trang $1"
    printf '%s\n' "$h" | grep -oE '<a [^>]*href="[^"]*"' | sed -E 's/.*href="([^"]*)"$/\1/' | LC_ALL=C sort -u || true
}

release_before() {
    local p x rows n=0
    note "dòng còn khối Danh sách bài viết gọi danh mục bằng slug (nội dung · bản chờ duyệt · khối thư viện, mọi website): $(q "$LEGACY_GRID_SQL")"
    # step 8 compares the links of each page of $HOST that holds an article grid: cms:block-category-keys must
    # leave every grid showing the same posts
    rows=$(q "$GRID_PAGES_SQL")
    : > "$STATE/grid-pages"
    while read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || { note "bỏ qua một đường dẫn có ký tự lạ"; continue; }
        x=$(code "$p" '%{http_code}')
        [ "$x" = 200 ] || { note "$p trả $x: không so ở bước 8"; continue; }
        n=$((n + 1))
        printf '%s\n' "$p" >> "$STATE/grid-pages"
        grid_links "$p" > "$STATE/grid-links-$n"
        echo "OK   trang có khối Danh sách bài viết $p: $(grep -c . "$STATE/grid-links-$n" || true) liên kết (so lại ở bước 8)"
    done <<< "$rows"
    note "trang có khối Danh sách bài viết sẽ so ở bước 8: $n"
}

ONEOFFS_PRE=()
# After the reload: the old workers would keep saving grids by slug until they run the new code. fill_ulids first,
# so every category has the key the conversion writes.
ONEOFFS=(fill_ulids)  # block_category_keys deferred to the next release (see the header)

# Rows still without their key (the three tables cms:fill-ulids fills, trashed rows included, every website)
ULID_NULL_SQL="SELECT (SELECT count(*) FROM taxonomies WHERE ulid IS NULL) + (SELECT count(*) FROM menu_items WHERE ulid IS NULL) + (SELECT count(*) FROM redirects WHERE ulid IS NULL)"
oneoff_fill_ulids() { # expected 0 (filled in b8ff5246 → 6afbf77c; new rows get their key on save): then apply is skipped
    local out
    case "$1" in
        preview) q "$ULID_NULL_SQL" ;;
        apply) out=$(art cms:fill-ulids 2>&1) || die "cms:fill-ulids thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -1 <<< "$out")" ;;
        verify) expect "mọi danh mục đã có mã (khối Danh sách bài viết gọi danh mục bằng mã, #1225)" "$(q "SELECT count(*) FROM taxonomies WHERE ulid IS NULL")" "0" ;;
    esac
}

# #1225: every article grid saved with its category's slug gets the category's key (blocks counted; each row in
# its own transaction under a row lock, re-read first, so an editor's save in between is never overwritten).
# A slug that names no category in its language is left as it is and listed (that grid is empty before and after).
GRID_SUMMARY='^Checked [0-9]+ site\(s\); '
oneoff_block_category_keys() {
    local out n
    case "$1" in
        preview) out=$(art cms:block-category-keys --dry-run 2>&1) || die "cms:block-category-keys --dry-run thất bại: $(tail -2 <<< "$out")"
            grep -E '^Site [0-9]+ ' <<< "$out" | sed 's/^/     /' >&2 || true
            n=$(sed -nE "s/${GRID_SUMMARY}would have converted ([0-9]+) block\(s\) in [0-9]+ row\(s\); [0-9]+ block\(s\) left as they are\.\$/\1/p" <<< "$out")
            [[ "$n" =~ ^[0-9]+$ ]] || die "cms:block-category-keys --dry-run không in dòng tổng kết như mong đợi: $(tail -1 <<< "$out")"
            echo "$n" ;;
        apply) if ! out=$(art cms:block-category-keys 2>&1); then
                grep -E '^Site [0-9]+: ' <<< "$out" | sed 's/^/     /' || true
                die "cms:block-category-keys thất bại (các dòng không đổi được ở trên, các dòng khác đã đổi): $(tail -1 <<< "$out")"
            fi
            n=$(sed -nE "s/${GRID_SUMMARY}converted ([0-9]+) block\(s\) in [0-9]+ row\(s\); .*/\1/p" <<< "$out")
            echo "     $(grep -E "$GRID_SUMMARY" <<< "$out")"
            [[ "$n" =~ ^[0-9]+$ ]] || die "cms:block-category-keys không in dòng tổng kết như mong đợi"
            # an editor may save a grid between the preview and the apply: the re-preview (must be 0) decides
            [ "$n" = "$2" ] || note "đã đổi $n khối, bản xem trước báo $2 (có người lưu trang giữa hai lần; lần xem lại sau đây phải ra 0)" ;;
        verify) out=$(art cms:block-category-keys --dry-run 2>&1) || die "cms:block-category-keys --dry-run thất bại: $(tail -2 <<< "$out")"
            expect "không còn khối Danh sách bài viết nào chờ đổi sang mã danh mục (#1225)" \
                "$(sed -nE "s/${GRID_SUMMARY}would have converted ([0-9]+) block.*/\1/p" <<< "$out")" "0"
            expect "không khối nào bị bỏ lại vì danh mục chưa có mã (#1225)" "$(grep -c 'no key yet' <<< "$out" || true)" "0"
            note "khối giữ nguyên slug vì slug không khớp danh mục nào trong ngôn ngữ đó (trước và sau đều trống): $(sed -nE 's/.*; ([0-9]+) block\(s\) left as they are\.$/\1/p' <<< "$out")"
            note "dòng còn khối gọi danh mục bằng slug (nội dung · bản chờ duyệt · khối thư viện): $(q "$LEGACY_GRID_SQL")" ;;
    esac
}

release_smoke() {
    local n p i
    # the app log since the reload is read by the engine itself in step 8 (#1139)
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/login' || true)
    expect "trang đăng nhập website.baoson.net trả lời" "${n}" "200"
    # a guest is sent to the login page: this shows the route and the worker answer, it does not render the screen
    for p in /admin /admin/content /admin/menus /admin/media /admin/taxonomies /admin/settings/general /admin/settings/advanced /admin/settings/permalinks /admin/settings/redirects /admin/notifications /admin/account /admin/settings/workflows /admin/catalog /admin/settings/integrations /admin/settings/floating-contact; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}${p}" || true)
        expect "màn ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    done
    # the approval-workflow switchboard now lives on the platform console: its pages answer a guest with the login page
    for p in /sites /sites/01AAAAAAAAAAAAAAAAAAAAAAAA/workflows /account; do
        n=$(curl -s -o /dev/null -w '%{http_code}' "https://website.baoson.net${p}" || true)
        expect "màn nền tảng ${p} trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    done
    # #1237: the two-step challenge (its recovery-code form changed) sends a guest with no pending sign-in to the login page
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/two-factor/challenge" || true)
    expect "màn nhập mã hai bước av1 trả lời khách bằng chuyển sang đăng nhập (#1237)" "${n}" "302"
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/two-factor/challenge' || true)
    expect "màn nhập mã hai bước nền tảng trả lời khách bằng chuyển sang đăng nhập (#1237)" "${n}" "302"
    # #1206: the console starts a Google/Facebook link only by POST (a GET is not a route there); the website's start is unchanged
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/account?tab=linked' || true)
    expect "tab tài khoản liên kết trên mặt nền tảng trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    n=$(curl -s -o /dev/null -w '%{http_code}' 'https://website.baoson.net/oauth/google/start' || true)
    expect "mặt nền tảng không mở liên kết Google bằng GET" "${n}" "404"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/oauth/google/start" || true)
    expect "nút Google trên trang đăng nhập website vẫn dẫn đi như trước" "${n}" "302"
    # an old .html address answers 404 (not 500) with the storefront's own page
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/khong-co-trang-nay.html" || true)
    expect "địa chỉ cũ .html không có trả lời 404" "${n}" "404"
    # the capability profile's download button still links its PDF
    n=$(curl -s "https://${HOST}/ho-so-nang-luc" | grep -c 'href="https://files.baoson.net/[^"]*\.pdf"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "nút tải hồ sơ năng lực còn link PDF" "${n}" "có"
    n=$(curl -s "https://${HOST}/" | grep -c 'property="og:image"' || true)
    [ "${n:-0}" -ge 1 ] && n=có || n=không
    expect "trang chủ còn thẻ og:image" "${n}" "có"
    # #1225: every page that holds an article grid links the same pages as in step 0 (same posts in each grid).
    # A post published or taken down during the deploy also changes this: look before rolling back.
    i=0
    while read -r p; do
        [ -n "$p" ] || continue
        i=$((i + 1))
        n=$(diff "$STATE/grid-links-$i" <(grid_links "$p") | grep -c '^[<>]' || true)
        expect "liên kết của trang có khối Danh sách bài viết $p như ở bước 0 (#1225)" "${n:-0}" "0"
    done < "$STATE/grid-pages"
    # #1232: the new website table is under RLS FORCE with its policy; app_user may write but never delete a month's count
    expect "ai_word_usage có RLS FORCE và chính sách (#1232)" \
        "$(q "SELECT count(*) FROM pg_class c JOIN pg_policies p ON p.tablename = c.relname WHERE c.relname = 'ai_word_usage' AND c.relrowsecurity AND c.relforcerowsecurity")" "1"
    expect "app_user được SELECT/INSERT/UPDATE, không được DELETE trên ai_word_usage (#1232)" \
        "$(q "SELECT has_table_privilege('app_user', 'ai_word_usage', 'SELECT') AND has_table_privilege('app_user', 'ai_word_usage', 'INSERT') AND has_table_privilege('app_user', 'ai_word_usage', 'UPDATE') AND NOT has_table_privilege('app_user', 'ai_word_usage', 'DELETE')")" "t"
    # #1232: whether AI translation is on (key name only, the value is never read)
    if sed -nE 's/^ANTHROPIC_API_KEY=(.+)$/x/p' "$PROD/.env" | grep -q x; then n=có; else n="không (nút «Dịch sang N ngôn ngữ» hiện tắt kèm lý do)"; fi
    note "khóa ANTHROPIC_API_KEY có giá trị trong .env prod: $n"
}

release_rollback() { # grids saved in the new builder name their category by key only: the old code shows those grids empty
    note "LƯU Ý: khối Danh sách bài viết đã được lưu bằng trình dựng mới (gọi danh mục bằng mã) sẽ trống trên code cũ cho tới khi chọn lại danh mục. Dòng có khối gọi bằng mã: $(q "SELECT count(*) FROM entry_translations WHERE jsonb_path_exists(body::jsonb, '\$.blocks[*] ? (@.type == \"entry_grid\" && exists(@.props.taxonomy_key))')"). Cách xử lý: chọn lại danh mục ở các khối đó, hoặc deploy lại bản mới."
    note "LƯU Ý: mã khôi phục tạo sau bản này (chữ in hoa) bị code cũ từ chối: thành viên đã tạo lại mã phải tạo lại lần nữa sau khi lùi bản. Mã tạo trước bản này dùng được cả hai."
}
