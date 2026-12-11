# Release file: prod f6dc695e → e6fa2e1c (main on 12/12). Data and one-off commands only; the engine
# (scripts/deploy/deploy.sh) does every generic step. Review this file and the printed plan:
#     bash scripts/deploy/deploy.sh plan scripts/deploy/releases/f6dc695e-e6fa2e1c.sh
# Runs after 7e2b3cf7-f6dc695e.sh (step 0 stops unless prod is at f6dc695e).
# Range (release 42; the rest is the release 41 file):
#   feat(billing): a language staff give and a language bought add up, each on its own key (#1498); Opus 5.5 and
#   Fable 5.2 passed two rounds (release note in the PR body).
# What changes: a website's language limit is locales.max + locales.extra (what the customer pays for) +
#   locales.gift (what staff give). Staff and site:feature now write gifts to locales.gift; every reader adds the
#   keys. No migration, no config, no env, no schedule, no PgBouncer step.
# One-off billing:move-gift-languages, after the reload has finished (ONEOFFS run after it) and in a quiet window
#   (this release runs at night; a staff save of «Ngôn ngữ tặng thêm» on the same website during the move could
#   write back the old figure): a dry run counts the websites whose hand-given locales.extra moves to locales.gift,
#   the real run moves them (one tenant transaction per website, one history row each), and a second dry run must
#   be 0. The count on prod is «chưa kiểm» (no paid-plan path exists yet, so every row there is a gift); any count
#   is fine, it is printed. The limit each website gets is the same before and after the move.
# Not here: the release_check that needs 0 rows left to move belongs to the release that first applies paid plans
#   (the billing room's note; release_check runs at step 3, before this one-off).
# Rollback: the mover has no reverse. On the old code (f6dc695e) readers ignore locales.gift, so a moved website
#   counts max + extra only (a language already on stays on; switching one more on past that is refused) until
#   the roll-forward. No limit is lost for good: a moved value lives on under locales.gift (where a website
#   already held a gift, the extra row is folded into it and its reason, who and when stay in the history row).
#   While the old code is back, staff must not enter «Ngôn ngữ mua thêm» for a gifted website: a re-run after the
#   roll-forward would add that figure to the gift a second time. After a roll-forward the mover must run again:
#   the engine's mark $STATE/oneoff-move_gift_languages survives a rollback (same OLD-TARGET name), so step 7
#   would skip it and step 8's smoke stops on a count above 0; remove that mark (owner step) and resume at 7.
# shellcheck shell=bash disable=SC2034
OLD=f6dc695e0fc6787c50436111560bbdb063854245
TARGET=e6fa2e1c47f5fd04383e3bc13dcb4e80259e5651
HOST=av1.baoson.net
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login)

# Classes that need a human look and are in this range (the engine stops if this differs from what it finds).
DECLARED=()

MIGRATIONS=()
declare -gA MIG_OK=()
declare -gA MIG_NOTX_OK=()
declare -gA PGB_SKIP=()
SCHEDULE_ADDED=()
SCHEDULE_REMOVED=()
ENV_DEFAULT_OK=()
SCHEMA_REMOVED_OK=()
BUILD_DYNAMIC=()
BUILD_MARKERS=()
ONEOFFS_PRE=()
ONEOFFS=(move_gift_languages)

oneoff_move_gift_languages() {
    local out
    case "$1" in
        preview) out=$(art billing:move-gift-languages --dry-run 2>&1) || die "billing:move-gift-languages --dry-run thất bại: $(tail -2 <<< "$out")"
            tail -2 <<< "$out" | head -1 | sed 's/^/     /' >&2
            tail -1 <<< "$out" ;;
        apply) out=$(art billing:move-gift-languages 2>&1) || die "billing:move-gift-languages thất bại: $(tail -2 <<< "$out")"
            echo "     $(tail -2 <<< "$out" | head -1) (xem trước: $2)" ;;
        verify) : ;;   # the engine's second dry run must print 0
    esac
}

release_smoke() {
    local n
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/login" || true)
    expect "trang đăng nhập quản trị av1 trả lời" "${n}" "200"
    n=$(curl -s -o /dev/null -w '%{http_code}' "https://${HOST}/admin/content" || true)
    expect "màn nội dung trả lời khách bằng chuyển sang đăng nhập" "${n}" "302"
    expect "billing:move-gift-languages không còn website nào để chuyển" "$(oneoff_move_gift_languages preview)" "0"
}

release_rollback() { # data the old code (f6dc695e) cannot read
    echo "     Code cũ không đọc khoá locales.gift: website đã được chuyển chỉ tính locales.max + locales.extra (ngôn ngữ đang bật vẫn bật; bật thêm quá mức đó bị từ chối) cho tới khi lên lại bản này. Trong lúc chạy code cũ, đừng nhập «Ngôn ngữ mua thêm» cho website đã được tặng (lên lại sẽ cộng hai lần). Lên lại rồi: xoá dấu oneoff-move_gift_languages trong thư mục chạy của bản này (anh làm) và chạy tiếp từ bước 7 để lệnh chuyển chạy lại."
}
