# Release file: prod 7b3a24f0 → c3f9519d (main on 05/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/7b3a24f0-c3f9519d.sh
# Replaces 7b3a24f0-e6c366d3.sh, which never ran: its target is part of this range.
# Range:
#   chore(deploy): release file 96e59fb2 → 7b3a24f0 (#1245)
#   test(forms): the storage check's link lifetime allows the second that can tick while signing (#1246) — test only
#   fix(ai): reserve AI words before the call, count unspaced scripts, cap calls at once (#1248, closes #1247)
#   chore(deploy): release file 7b3a24f0 → e6c366d3 (#1249) — release file only
#   docs(claude): steps that need the server go to a GitHub issue labelled server-task (#1250) — docs only
#   fix(ai): words counted by length too, a failed write gives the words back, short fields fit their columns (#1251)
# What changes: the AI translation safety #1247 asks for BEFORE ANTHROPIC_API_KEY is set on prod (#1248), with
#   the fixes four Opus + Fable 5.2 review rounds asked for (#1251): word count with a length floor, a
#   character cap per call, the reservation rolled back on any error, a pause after repeated failures, short
#   fields cut to their columns, and AI refused unless the cache store's locks are shared (redis on prod).
#   With the key empty (as now) AI translation stays off and none of it runs. PHP, language lines and tests:
#   no migration, no package, no job. One new .env key with a safe default: AI_TRANSLATE_CONCURRENT (1 call at
#   once across the platform; prod runs 4 Octane workers).
# Still deferred: cms:block-category-keys (roadmap §4) waits until 7b3a24f0's code has run for some days;
#   oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is the ready body.
# Rollback: code only. Words already counted stay counted; nothing in the schema changes.
# shellcheck shell=bash disable=SC2034
OLD=7b3a24f0380e7690fa109725e70df6ed712e4ea0
TARGET=c3f9519d1d31267148c5dee823544e668cc113dd
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
# #1248: not set on prod; its default (1) is right there
ENV_DEFAULT_OK=(AI_TRANSLATE_CONCURRENT)
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()

ONEOFFS_PRE=()
ONEOFFS=()
release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
}
release_rollback() { # data the old code (7b3a24f0) cannot read
    echo "     Không có: bản này không đổi bảng. Từ AI đã tính vẫn giữ. Không mất dữ liệu."
}
