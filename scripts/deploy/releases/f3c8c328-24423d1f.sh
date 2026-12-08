# Release file: prod f3c8c328 → 24423d1f (main after #1207 and #1313). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/f3c8c328-24423d1f.sh
# Runs after the Valkey runtime step (prod at f3c8c328, 08/12 11:49); step 0 stops unless prod is at f3c8c328.
# Range (release 29 = #1207 + #1313, under the owner's standing permission of 08/12; the rest is a release file):
#   chore(deploy): release file 1d31638c → 481b8433 (#1316) — release file only
#   chore(deps): bump valkey/valkey 8.1.11 → 8.1.12 (#906) — compose image; already live through the runtime step
#   fix(builder): the preview frame's loads no longer become steps of the tab's history (#1207) — admin JS, tests
#   feat(ai): list prices for Claude Haiku 5.5 and Sonnet 5.5 in bs-ai.prices (#1313) — config, tests
#   docs (#1318, #1319) — product direction notes and roadmap; no code
# What changes: the page builder's Back button leaves the builder instead of stepping through preview reloads;
#   ai:eval can price Haiku 5.5 and Sonnet 5.5. No migration, no job, no schedule.
# Measurement (smoke, never stops the release): ai:eval translate --model=claude-haiku-4-5 --model=claude-haiku-5-5
#   --repeat=10 calls the AI for real through AiGateway::probe (no website, no quota). It prints score, cost and time
#   per model for the owner's model choice (release-27 checklist, step 6); nothing is stored and no model changes.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=f3c8c328801fa84f99de56c011cf62b1f62657b4
TARGET=24423d1fab5bb7e9993dae950a5feb16fda2124c
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()   # the plan lists no class that needs declaring (assets, config, tooling only)

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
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
    # measurement only: one paid AI run of the An Vinh samples per model; its result never stops the release
    note "đo dịch AI (ai:eval translate, Haiku 4.5 và Haiku 5.5, 10 lần; chỉ đo, không dừng bản):"
    out=$(art ai:eval translate --model=claude-haiku-4-5 --model=claude-haiku-5-5 --repeat=10 2>&1) || true
    printf '%s\n' "${out}" | tail -80 | sed 's/^/     | /'
}

release_rollback() { # data the old code (f3c8c328) cannot read
    echo "     Không có: bản này đổi JS của trình dựng và bảng giá trong config, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
