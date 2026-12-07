# Release file: prod 999a9b57 → 19de7542 (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/999a9b57-19de7542.sh
# Runs after 781105c6-999a9b57.sh (step 0 stops unless prod is at 999a9b57).
# Range:
#   test: clear Livewire's per-request flags before every test (#1283) — tests only
#   chore(deploy): release file 781105c6 → 999a9b57 (#1284) — release file only
#   fix(provisioning): platform:plan reads and writes a plan's features under the plan lock (#1282) — console only
#   fix(ai): tell the translator what each text is, so a navigation page title becomes the usual website label (#1285)
#   feat(ai): lint translations and repair the failing texts once (#1286)
# What changes: AI translation only. #1285 sends what each text is (page title, navigation page, brand) and translates
#   alt / title / aria-label values (written in double quotes, " escaped; rich text still goes through
#   RichTextSanitizer before saving). #1286 checks every translation against TranslationRules and, when a text fails
#   a Block rule and time allows, makes ONE repair call for the failing texts (new config key AI_TRANSLATE_REPAIR,
#   bs-ai.translate.repair, default on: nothing to set on prod). No migration, no job, no schedule or package change.
#   Reviews: #1285 plans/reports/review-1285-translate-context-261207.md; #1286 plans/reports/review-1286-translate-lint-261207.md.
# Measurement (smoke, never stops the release): ai:eval translate --model=claude-haiku-4-5 --repeat=10 calls the AI
#   for real through AiGateway::probe (no website, no quota): about 10 calls of 9 texts each plus any repair call,
#   under a few tens of US cents. It prints score, cost and time; nothing is stored.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=999a9b572a0c8e4397f461a054902ef980c48eb4
TARGET=19de754255359e06232950c860859809b9c0acb8
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=(AI_TRANSLATE_REPAIR)
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=()

release_smoke() {
    local n out
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    # measurement only (#1285 #1286): one paid AI run of the An Vinh samples; its result never stops the release
    note "đo dịch AI (ai:eval translate, haiku, 10 lần; chỉ đo, không dừng bản):"
    out=$(art ai:eval translate --model=claude-haiku-4-5 --repeat=10 2>&1) || true
    printf '%s\n' "${out}" | tail -40 | sed 's/^/     | /'
}

release_rollback() { # data the old code (999a9b57) cannot read
    echo "     Không có: bản này chỉ đổi phần dịch AI và lệnh quản lý gói, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
