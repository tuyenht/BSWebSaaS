# Release file: prod 19de7542 → 63809b2b (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/19de7542-63809b2b.sh
# Runs after 999a9b57-19de7542.sh (step 0 stops unless prod is at 19de7542).
# Range:
#   chore(deploy): release file 999a9b57 → 19de7542 (#1287) — release file only
#   feat(ai): ai:eval lists the navigation titles that differ from the sample label (#1289) — console only
# What changes: the ai:eval command's printout only (under its table, the navigation titles the AI gave instead of the
#   sample label, with counts). No migration, no job, no schedule, no config key, no page or admin screen change.
# Measurement (smoke, never stops the release): ai:eval translate --model=claude-haiku-4-5 --repeat=10 calls the AI
#   for real through AiGateway::probe (no website, no quota): about 30 calls plus any repair call; the previous run
#   cost 0.0845 USD. It prints score, cost, time and the differing titles; nothing is stored.
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=19de754255359e06232950c860859809b9c0acb8
TARGET=63809b2b9352e815c979c0094d8eddcecddb9843
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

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
    # measurement only (#1285 #1286 #1289): one paid AI run of the An Vinh samples; its result never stops the release
    note "đo dịch AI (ai:eval translate, haiku, 10 lần; chỉ đo, không dừng bản):"
    out=$(art ai:eval translate --model=claude-haiku-4-5 --repeat=10 2>&1) || true
    printf '%s\n' "${out}" | tail -60 | sed 's/^/     | /'
}

release_rollback() { # data the old code (999a9b57) cannot read
    echo "     Không có: bản này chỉ đổi phần in của lệnh đo dịch AI, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
