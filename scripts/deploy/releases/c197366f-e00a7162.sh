# Release file: prod c197366f → e00a7162 (main on 07/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/c197366f-e00a7162.sh
# Runs after a8ecbf7f-c197366f.sh (step 0 stops unless prod is at c197366f).
# Range:
#   chore(deploy): release file a8ecbf7f → c197366f (#1268) — release file only
#   chore(deps): bump the composer-minor-patch group with 3 updates (#1270)
#   chore(deps-dev): bump vite from 8.4.0 to 8.4.1 in the npm-minor-patch group (#1271)
# What changes: packages only. No migration, no new .env key, no job, no schedule change.
#   - #1270 (composer-lock): laravel/framework 13.44.1 → 13.45.0, livewire/livewire 4.4.10 → 4.4.11 (security
#     fixes upstream, Alpine 3.17.6; upstream asks to refresh already-open pages after the update),
#     spatie/laravel-permission 8.5.1 → 8.5.2 (wildcard lookups only; config/permission.php keeps them off),
#     plus patch bumps of guzzle, psr7, commonmark, carbon and the symfony polyfills. No major version.
#   - #1271 (npm): vite 8.4.0 → 8.4.1, postcss 8.5.34 (build tools; the build is redone at step 6).
# Still deferred: cms:block-category-keys (roadmap §4); oneoff_block_category_keys in 96e59fb2-7b3a24f0.sh is
#   the ready body.
# Rollback: code and packages only; nothing in the schema or data changes.
# shellcheck shell=bash disable=SC2034
OLD=c197366f9c0f1b73b2a45d45f06e890c2e2c487d
TARGET=e00a7162c4a55e268f63d354febb10251f918042
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(composer-lock npm)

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
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
}

release_rollback() { # data the old code (c197366f) cannot read
    echo "     Không có: bản này chỉ đổi gói PHP và công cụ build, không đổi bảng hay dữ liệu. Không mất dữ liệu."
}
