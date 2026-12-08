# Release file: prod 1d31638c → 481b8433 (main after #1292). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/1d31638c-481b8433.sh
# Runs after ad389d01-1d31638c.sh (step 0 stops unless prod is at 1d31638c).
# Range (release 28 = #1292 alone, owner 08/12; the rest is a release file):
#   chore(deploy): release file ad389d01 → 1d31638c (#1310) — release file only
#   docs(roadmap): 08/12 state (#1314) — docs only
#   feat(identity): a passkey as one more way through the second step of sign-in (#1292) — migration 2109_01_01_000000, PHP, Livewire views, lang, JS, composer, tests
# What changes: members can add passkeys (several, any kind) on «Tài khoản của tôi», rename and delete them,
#   and use one as the second step of sign-in; right after a sign-in with an app or emailed code the screen
#   offers to add one. Migration 2109 adds the global user_passkeys table (D6: no site_id, no RLS, like
#   social_identities; app_user gets only SELECT/INSERT/UPDATE/DELETE). composer install adds
#   web-auth/webauthn-lib 5.3 and its dependencies (the engine runs it at step 5). PgBouncer restarts after
#   the migration (the engine does it for a table migration).
# Reviews: Opus (3 rounds) and Fable 5.2 (3 passes), the last on the merged head; reports plans/reports/review-261208-passkey-1292-*.md.
# Owner: standing permission to merge and deploy with the gates kept (08/12 ~09:3x); release 28 = #1292 only.
# Rollback: code only after the migration has run; user_passkeys stays (the old code does not read it).
#   Passkeys added after the deploy stop working until the code comes back; codes and passwords still work.
# shellcheck shell=bash disable=SC2034
OLD=1d31638c3f7c0c360fa5b88a97c10456b2baf291
TARGET=481b8433f421efda73f5718b64220ee356db3eaa
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=(migration composer-lock)

MIGRATIONS=(2109_01_01_000000_create_user_passkeys_table)
declare -gA MIG_OK=(
    [2109_01_01_000000_create_user_passkeys_table]="new global table (D6, no RLS, like social_identities), FK users cascade, explicit app_user grants; reviewed in #1292 (Opus, Fable 5.2)"
)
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
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/two-factor/challenge" || true)
    expect "bước 2 đăng nhập trả khách chưa đăng nhập về trang đăng nhập" "${n}" "302"
    expect "bảng khoá truy cập user_passkeys có" "$(q "select count(*) from pg_class where relname = 'user_passkeys' and relkind = 'r'")" "1"
    expect "app_user không có quyền TRUNCATE/REFERENCES trên user_passkeys" "$(q "select count(*) from information_schema.role_table_grants where table_name = 'user_passkeys' and grantee = 'app_user' and privilege_type not in ('SELECT','INSERT','UPDATE','DELETE')")" "0"
}

release_rollback() { # data the old code (1d31638c) cannot read
    echo "     Bảng user_passkeys ở lại nhưng code cũ không đọc: khoá truy cập đã thêm sau deploy tạm không dùng được cho tới khi code mới trở lại; mã ứng dụng, mã email và mật khẩu vẫn dùng bình thường. Không mất dữ liệu."
}
