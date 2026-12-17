#!/usr/bin/env bash
# Runtime wave on prod, 17/12/2026: Valkey 8.1.12 -> 8.1.13, the app image on FrankenPHP 1.13.6 -> 1.14.1 (PHP stays
# 8.5.13), and the scheduler under an init (`init: true`, so the orphaned runInBackground processes are reaped).
# One squash commit on main carries all three: the two compose files, docker/frankenphp/Dockerfile and this script.
# The deploy engine stops on compose and docker/* paths (class `server`), so this one-off script carries the wave and
# moves the prod checkout to the wave's merge commit; the next engine release then starts from that commit as OLD.
# Built from the two December precedents that ran clean: plans/tools/runtime-valkey-prod-261130.sh (08/12, data copy,
# session and key-count checks) and plans/tools/runtime-php8513-prod-261130.sh (01/12, image switch by tested id).
#  - OLD    = the commit prod runs now (argument; must equal prod's HEAD).
#  - TARGET = the wave's merge commit on main (argument). GitHub must report the wave PR MERGED with exactly that commit,
#             TARGET^1..TARGET must change exactly the four files below (to the tested blobs, this script's own blob
#             included), and OLD..TARGET^1 may touch only scripts/deploy/, tests/, docs/, .github/, .claude/ and
#             top-level *.md (nothing the app, the web server or a prod cron reads). A full CI run (schedule /
#             workflow_dispatch) on TARGET must be green.
#  - The app image prod gets is CANDIDATE, built and tested BEFORE the merge, by id. Never rebuilt here: the Dockerfile
#    pulls PECL extensions and composer:2 unpinned, so a rebuild would not be the image that was tested.
# Usage (owner, or the AI with the owner's permission; run detached at a quiet hour, about 4-7 minutes; `tmux attach -t wave`):
#     bash <this script> check <OLD sha> [<TARGET sha>]   # read-only; without TARGET only prod and the images are checked
#     tmux new-session -d -s wave 'bash <this script> run <OLD sha> <TARGET sha>; exec bash'
#     bash <this script> 3                                # resume at a step after a stop (1-4)
#     bash <this script> rollback
# Steps: 0 checks + the "before" picture · 1 prepare while the old stack serves (candidate proven against the running
# image, Valkey 8.1.13 pulled by digest, a copy of Valkey's data, the running app image kept as bsweb/app:prod-prev-261217)
# · 2 Valkey: ff-merge TARGET, recreate ONLY valkey, check data, sessions, Horizon · 3 app: tag the candidate
# bsweb/app:prod, recreate ONLY app, horizon, scheduler (this recreate applies `init: true`) and time the 502 window
# · 4 smoke: versions, init as PID 1 and no zombies, pages, Horizon, session, untouched backends, error log.
# Downtime: Valkey about 1.4 s (08/12: requests needing the session or cache fail meanwhile); the app recreate gives 502 at
# the edge until Octane answers (estimated 5-20 s, timed by step 3). PostgreSQL, PgBouncer and Caddy never restart.
# Rollback = the checkout back to OLD first (so the app trio is recreated from OLD's compose file; a git that cannot write
# does not hold the image back), then the app image, then Valkey back to 8.1.12. After a later engine release moved prod
# past TARGET it puts back the app image only, and leaves the checkout and Valkey.
# A stop after step 2 moved the checkout does not block the deploy engine, so a release may move prod past TARGET while the
# wave is half done. If Valkey was already switched, a resume at 2 or 3 then still finishes it, as long as that release left
# the compose file and the app image's build folder alone (4 alone is refused: step 3 takes the new measurements). With
# Valkey not yet switched the script stops: it could no longer put Valkey back.
# No secret is printed; no .env value is read (one check counts a line in .env, it never prints it).
set -Eeuo pipefail

PR=1632   # this wave PR
CF=docker-compose.prod.yml
DF=docker/frankenphp/Dockerfile
CTX=docker/frankenphp
ME=scripts/deploy/runtime-wave-prod-261217.sh
WAVE_FILES="$CF docker-compose.yml $DF $ME "   # TARGET^1..TARGET, LC_ALL=C sorted
DF_OLD=238b4f5e11a3d10d4190912df3fab5756f6ad7f0   # Dockerfile blob of the running image (FrankenPHP 1.13.6)
DF_NEW=0088d24517380c9f2d0c6c475e953a9a2758e735   # Dockerfile blob the candidate was built from (FROM 1.14.1-php8.5-trixie)
FP_OLD=02f2bdeb4b3caa78d100bebedf898129d4a50904   # tree of docker/frankenphp = build context of the running image
FP_NEW=86c43f1b0071b590d94f10dca549872e67fde721   # the same tree with the new Dockerfile = the candidate's build context
# Built 17/12 from FP_NEW (git archive | docker build), compared with the running image: same PHP 8.5.13, same Caddy, same
# `php -m`, extension versions, ini (301 settings, no difference) and start config; Debian security updates only.
CANDIDATE=sha256:148c8801371ab34580db9b90e616e96ce86e15341ca3eeebdc75e38e04962acd
CANDIDATE_TAG=bsweb/app:wave261217-candidate
OLD_IMAGE=sha256:5f291d7e7708fa8e3f2b8b7e253a4d7d8af1c6f121a17fd390b05054825518c9   # bsweb/app:prod since 01/12
IMAGE=bsweb/app:prod
KEEP=bsweb/app:prod-prev-261217   # the rollback tag: the running app image, kept by step 1
CADDY_V='Caddy v2.11.9 h1:bhZtcRKQOq0fuLvEgCdPYvUxXyGn9kzjG4lh2332DTE='
PHP_V=8.5.13
FP_LINE_OLD="FrankenPHP v1.13.6 PHP $PHP_V $CADDY_V"   # first line of `frankenphp version`
FP_LINE_NEW="FrankenPHP v1.14.1 PHP $PHP_V $CADDY_V"
QPDF_LINE='qpdf version 12.2.0'
VK_OLD=sha256:9971099af41c36e887aabdfe22b80c0fe45df949163dfc9cb434febc57cfc3fc   # image id = the pinned digest (containerd store)
VK_NEW=sha256:bed06242130285d540e3ab29a3a4128b72a05aeef0753d89320d5c1bd9a3998f
VK_OLD_VER=8.1.12
VK_NEW_VER=8.1.13
VK_REF_OLD=valkey/valkey:$VK_OLD_VER-alpine@$VK_OLD
VK_REF_NEW=valkey/valkey:$VK_NEW_VER-alpine@$VK_NEW
PROD=/opt/bswebsaas/prod
DEV=/opt/bswebsaas/dev
BACKUPS=/opt/bswebsaas/db-backups
LOCKFILE=$DEV/plans/reports/deploy-runs/.lock   # the deploy engine's lock (scripts/deploy/deploy.sh: flock -n 9)
APP_LOG=$PROD/storage/logs/laravel.log   # the app's own log, times in UTC; `docker logs` shows none of its errors
REPO=tuyenht/BSWebSaaS
HOST=ckanvinh.vn   # An Vinh's own domain; av1.baoson.net answers 301 to it
EDGE=("https://$HOST/admin/login" https://website.baoson.net/login)   # never cached; through the edge Caddy
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /admin/login /sitemap.xml)
APPS=(bsweb_prod_app bsweb_prod_horizon bsweb_prod_scheduler)
SERVICES=(app horizon scheduler)
VK=bsweb_prod_valkey
FIXED=(bsweb_prod_pg bsweb_prod_pgbouncer)   # never recreated or restarted here (nor the edge Caddy)
SELF=$(readlink -f "$0")
NAME=$(basename "$SELF" .sh)
STATE=$DEV/plans/reports/$NAME-state
STEPS=(0 1 2 3 4)
MAX_AGE=7200   # step 0's picture is trusted for 2 hours
# shellcheck disable=SC2016 # PHP code
INI_PHP='foreach (ini_get_all(null, false) as $k => $v) { echo $k, "=", $v, "\n"; }'
# shellcheck disable=SC2016
EXT_PHP='foreach (get_loaded_extensions() as $e) { echo $e, " ", phpversion($e), "\n"; }'
OLD=
TARGET=
DONE=
MIXED=
FIN=
IMGONLY=
HINT=
NORESUME=
RESUME=   # the step to resume at, when it is not the one that stopped
CUR=-
LOCKED=
UNCHANGED=
MODE=${1:-}
case "$MODE" in
    check) START=check; WANT_OLD=${2:-}; WANT_TARGET=${3:-} ;;
    run) START=0; WANT_OLD=${2:-}; WANT_TARGET=${3:-} ;;
    rollback|1|2|3|4) START=$MODE; WANT_OLD=; WANT_TARGET= ;;
    *) printf 'Cách dùng: bash %s check <OLD> [<TARGET>] | run <OLD> <TARGET> | 1-4 | rollback\n' "$0" >&2; exit 2 ;;
esac
TS=$(date +%Y%m%d-%H%M%S)
LOG=$DEV/plans/reports/$NAME-run-$TS.log
( umask 077 && : > "$LOG" && mkdir -p "$STATE" && chmod 700 "$STATE" ) || [ "$START" = rollback ]   # a full disk stops no rollback
exec > >(trap '' INT TERM HUP; exec tee -a "$LOG") 2>&1
TEE=$!
trap 'exec >&- 2>&-; wait "$TEE" || true' EXIT
export GIT_TERMINAL_PROMPT=0 CI=true
export GIT_OPTIONAL_LOCKS=0
export GIT_CONFIG_COUNT=2 GIT_CONFIG_KEY_0=gc.auto GIT_CONFIG_VALUE_0=0 GIT_CONFIG_KEY_1=maintenance.auto GIT_CONFIG_VALUE_1=false

rollback_lines() { # the exact lines, for a stop where the script itself cannot run
    printf '!!!!! Lùi bằng script: bash %s rollback\n' "$SELF"
    printf '!!!!! Lùi tay nếu script không chạy được (theo thứ tự; dòng 2 chỉ khi prod còn ở %s):\n' "${TARGET:-<TARGET>}"
    printf '!!!!!   docker tag %s %s && cd %s && docker compose up -d --no-deps --pull never app horizon scheduler\n' "$OLD_IMAGE" "$IMAGE" "$PROD"
    printf '!!!!!   cd %s && git reset -q --hard %s && docker compose up -d --no-deps --pull never valkey\n' "$PROD" "${OLD:-<OLD>}"
}
die() {
    if [ "$BASH_SUBSHELL" -gt 0 ]; then printf '!!!!! %s\n' "$*" >&2; exit 1; fi
    trap '' INT TERM HUP; trap - ERR
    printf '\n!!!!! DỪNG (bước %s): %s\n!!!!! Chưa làm các bước sau. Nhắn AI: "xem log %s"\n' "$CUR" "$*" "$LOG" >&2
    if [ -n "$MIXED" ]; then
        printf '!!!!! Prod đã đổi một phần (code, Valkey hoặc hộp app): website có thể đang lỗi.\n' >&2
        rollback_lines >&2
    fi
    [ -z "$HINT" ] || printf '!!!!! %s\n' "$HINT" >&2
    [ -n "$FIN" ] || case "$CUR" in 2|3|4|rollback) printf '!!!!! ĐỪNG phát hành bản khác bằng bộ khung cho tới khi script này báo XONG (chạy tiếp hoặc lùi).\n' >&2 ;; esac
    [ -n "$NORESUME" ] || case "$CUR" in
        -|check|rollback) ;;
        0) printf '!!!!! Khi AI bảo chạy lại: bash %s run %s %s\n' "$SELF" "${WANT_OLD:-<OLD>}" "${WANT_TARGET:-<TARGET>}" >&2 ;;
        *) printf '!!!!! Khi AI bảo chạy tiếp: bash %s %s   (hoặc: rollback)\n' "$SELF" "${RESUME:-$CUR}" >&2 ;;
    esac
    exit 1
}
refuse() { NORESUME=1; die "$@"; }   # the message itself names the way on: no "resume at this step" line
trap 'die "lệnh ở dòng $LINENO lỗi (mã $?)"' ERR
trap 'die "bị ngắt bằng Ctrl-C (INT)"' INT
trap 'die "bị dừng từ bên ngoài (TERM)"' TERM
trap 'die "cửa sổ hoặc phiên tmux bị đóng (HUP)"' HUP
expect() { if [ "$2" = "$3" ]; then printf 'OK   %s = %s\n' "$1" "$2"; else die "$1: được '$2', cần '$3'"; fi; }
need_state() { [ -s "$STATE/$1" ] || refuse "thiếu $STATE/$1 (bước $2 chưa chạy xong lần nào); chạy lại từ bước $2"; }
fresh() {
    local age m
    m=$(stat -c %Y "$1" 2>/dev/null) || refuse "thiếu $1. Chạy lại từ đầu: bash $SELF run $OLD $TARGET"
    age=$(( $(date +%s) - m ))
    [ "$age" -le "$MAX_AGE" ] || refuse "$2 đã cũ ($(( age / 60 )) phút). Chạy lại từ đầu: bash $SELF run $OLD $TARGET"
}
take_lock() {
    [ -z "$LOCKED" ] || return 0
    [ -d "$(dirname "$LOCKFILE")" ] || die "không thấy thư mục khóa deploy $(dirname "$LOCKFILE")"
    exec 9> "$LOCKFILE"
    flock -n 9 || die "một lần deploy khác đang chạy (khóa $LOCKFILE); chưa đổi gì"
    LOCKED=1
    echo "OK   giữ khóa deploy $LOCKFILE (bộ khung không chạy được cho tới khi script này dừng)"
}
img_id() { docker image inspect -f '{{.Id}}' "$1"; }
tag_id() { img_id "$1" 2>/dev/null || true; }
ctr_img() { docker inspect -f '{{.Image}}' "$1"; }
compose() { ( cd "$PROD" && docker compose "$@" ); }   # project bsweb-prod (COMPOSE_FILE comes from prod's .env)
rt() { docker run --rm --pull never --network none --memory 1g "$@"; }   # throwaway container: no network, no mount
vk() { docker exec "$VK" valkey-cli "$@" | tr -d '\r'; }
field() { awk -F: -v k="$1" '$1 == k {print $2}'; }
vk_ver() { vk INFO server | field valkey_version; }
persist() { local x; x=$(vk INFO persistence); printf '%s %s %s\n' "$(field aof_enabled <<<"$x")" "$(field aof_last_write_status <<<"$x")" "$(field loading <<<"$x")"; }
dbsize() { vk INFO keyspace | sed -n 's/^db[0-9]*:keys=\([0-9]*\),.*/\1/p' | awk '{n += $1} END {print n + 0}'; }
busy() { local x; x=$(vk INFO persistence); printf '%s %s\n' "$(field aof_rewrite_in_progress <<<"$x")" "$(field rdb_bgsave_in_progress <<<"$x")"; }
manifest() { docker exec "$VK" sh -c 'ls /data/appendonlydir; cat /data/appendonlydir/*.manifest'; }
caddy_id() { local c; c=$(compose ps -q caddy); [ -n "$c" ] || die "không thấy container caddy của prod"; printf '%s\n' "$c"; }
ids_of() { # ids_of <container…>: id and start time, one line each
    local c x
    for c in "$@"; do
        x=$(docker inspect -f '{{.Id}} {{.State.StartedAt}}' "$c") || die "docker inspect $c lỗi"
        printf '%s %s\n' "$c" "$x"
    done
}
backends() { ids_of "${FIXED[@]}" "$(caddy_id)"; }
page() { curl -s -o /dev/null -m 15 -w '%{http_code}' "https://$HOST$1?v=$(date +%s%N)" || true; }   # the query skips the edge cache
pages_ok() {
    local p n u
    for p in "${PAGES[@]}"; do
        for _ in 1 2 3 4 5 6; do n=$(page "$p"); [ "$n" = 200 ] && break; sleep 5; done
        expect "trang https://$HOST$p" "$n" "200"
    done
    for u in "${EDGE[@]}"; do
        for _ in 1 2 3 4 5 6; do n=$(curl -s -o /dev/null -m 15 -w '%{http_code}' "$u?edge=$(date +%s%N)" || true); [ "$n" = 200 ] && break; sleep 5; done
        expect "qua Caddy ngoài cùng ($u)" "$n" "200"
    done
}
EMPTY_CSRF=$(printf '' | sha256sum | cut -c1-16)
csrf() { # csrf [cookie jar]: a hash of the login page's session token (the session lives in Valkey)
    local jar=${1:-$STATE/jar} x=$EMPTY_CSRF
    for _ in 1 2 3 4 5 6; do
        x=$(curl -s -m 15 -c "$jar" -b "$jar" "https://$HOST/admin/login?v=$(date +%s%N)" | grep -oE 'data-csrf="[A-Za-z0-9]{30,}"' | head -n 1 | tr -d '\n' | sha256sum | cut -c1-16 || true)
        [ "$x" = "$EMPTY_CSRF" ] || break
        sleep 3
    done
    printf '%s\n' "$x"
}
session_kept() {
    local x
    x=$(csrf)
    [ "$x" != "$EMPTY_CSRF" ] || die "trang đăng nhập không trả mã phiên sau 6 lần thử: xem log app"
    if [ "$x" = "$(cat "$STATE/csrf")" ]; then echo "OK   phiên thử còn nguyên"
    elif [ "$(( $(date +%s) - $(stat -c %Y "$STATE/csrf") ))" -gt 6600 ]; then echo "LƯU Ý phiên thử đã quá 110 phút, không kết luận được"
    else die "phiên thử bị mất"; fi
}
horizon_ok() {
    local x=
    for _ in $(seq 1 30); do
        x=$(docker exec bsweb_prod_horizon php artisan horizon:status 2>&1 || true)
        if printf '%s' "$x" | grep -qi 'is running'; then echo "OK   Horizon đang chạy"; return 0; fi
        sleep 2
    done
    HINT="Horizon chưa chạy sau 60 giây. AI xem log, rồi: docker restart bsweb_prod_horizon"
    die "Horizon chưa chạy: $(printf '%s' "$x" | tail -n 1)"
}
wait_valkey() {
    for _ in $(seq 1 60); do
        if [ "$(vk PING 2>/dev/null || true)" = PONG ]; then echo "OK   Valkey trả lời PONG"; return 0; fi
        sleep 0.5
    done
    die "Valkey không trả lời sau 30 giây (trạng thái aof/ghi/nạp: $(persist 2>&1 || true))"
}
vk_ok() { # vk_ok <version> <image id>
    expect "Valkey chạy ảnh" "$(ctr_img "$VK")" "$2"
    expect "phiên bản Valkey" "$(vk_ver)" "$1"
    expect "AOF bật, lần ghi cuối tốt, không đang nạp" "$(persist)" "1 ok 0"
}
keys_ok() {
    local n b
    n=$(dbsize); b=$(cat "$STATE/keys")
    [ "$n" -gt 0 ] || die "số khóa Valkey từ $b còn $n: có thể mất dữ liệu. Nhắn AI"
    if [ "$n" -lt $(( b - b / 10 - 20 )) ]; then
        [ "$(( $(date +%s) - $(stat -c %Y "$STATE/keys") ))" -gt 1800 ] || die "số khóa Valkey từ $b còn $n: có thể mất dữ liệu. Nhắn AI"
        echo "LƯU Ý số khóa từ $b còn $n, nhưng số đo trước đã hơn 30 phút: có thể do khóa hết hạn"
    fi
    echo "OK   số khóa Valkey: trước $b, sau $n"
}
dry_up() { # dry_up <service…>: compose may touch those containers only
    local x n bad want=" "
    local s
    for s in "$@"; do want+="bsweb_prod_$s "; done
    x=$(compose --dry-run up -d --no-deps --pull never "$@" 2>&1) || { printf '%s\n' "$x"; die "lệnh thử (không chạy thật) 'docker compose up' báo lỗi"; }
    printf '%s\n' "$x" | sed 's/^/     /'
    # compose's dry run names a replacement "<12 hex>_<name>"
    n=$(printf '%s\n' "$x" | grep -oE 'Container [^ ]+' | awk '{print $2}' | sed -E 's/^[0-9a-f]{12}_//' | sort -u || true)
    bad=$(printf '%s\n' "$n" | grep . | while read -r c; do [[ "$want" == *" $c "* ]] || printf '%s ' "$c"; done || true)
    [ -z "$bad" ] || die "lệnh thử cho thấy compose sẽ đụng: $bad"
}
on_image() { local c; for c in "${APPS[@]}"; do [ "$(ctr_img "$c")" = "$1" ] || echo "${c#bsweb_prod_} chạy $(ctr_img "$c")"; done; }
recreate_apps() { # recreate_apps <image id>
    local x
    local -a svcs
    compose up -d --no-deps --pull never "${SERVICES[@]}"
    x=$(on_image "$1")
    if [ -n "$x" ]; then
        printf '%s\n' "$x"
        mapfile -t svcs < <(printf '%s\n' "$x" | awk '{print $1}')
        echo "Compose chưa tạo lại đủ: tạo lại bắt buộc ${svcs[*]}"
        compose up -d --no-deps --pull never --force-recreate "${svcs[@]}"
        x=$(on_image "$1")
        [ -z "$x" ] || { printf '%s\n' "$x"; die "app/horizon/scheduler chưa chạy đúng hộp sau khi tạo lại"; }
    fi
    echo "OK   app, horizon, scheduler chạy hộp ${1:7:12}"
}
wait_edge() { # until the home page answers 200 through the edge; prints the milliseconds since $1 (date +%s%N)
    local n
    for _ in $(seq 1 240); do
        n=$(curl -s -o /dev/null -m 5 -w '%{http_code}' "https://$HOST/?v=$(date +%s%N)" || true)
        if [ "$n" = 200 ]; then echo "OK   trang chủ trả 200 qua Caddy sau $(( ($(date +%s%N) - $1) / 1000000 )) ms (tính từ lệnh compose)"; return 0; fi
        sleep 0.5
    done
    die "trang chủ chưa trả 200 sau 2 phút (lần cuối: $n)"
}
healthy() { # app and horizon healthchecks report healthy
    local c s
    for c in bsweb_prod_app bsweb_prod_horizon; do
        for _ in $(seq 1 60); do
            s=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$c")
            [ "$s" = starting ] || break
            sleep 2
        done
        expect "trạng thái healthcheck của $c" "$s" "healthy"
    done
}
restarts() { local c n; for c in "${APPS[@]}"; do n=$(docker inspect -f '{{.RestartCount}}' "$c"); [ "$n" = 0 ] || printf '%s: %s lần ' "$c" "$n"; done; }
versions() { printf '%s|%s\n' "$(docker exec bsweb_prod_app php -r 'echo PHP_VERSION;')" "$(docker exec bsweb_prod_app frankenphp version | sed -n 1p)"; }
live() { # live old|new: the three containers run that image; the app that FrankenPHP
    local c i v
    if [ "$1" = old ]; then i=$OLD_IMAGE; v="$PHP_V|$FP_LINE_OLD"; else i=$CANDIDATE; v="$PHP_V|$FP_LINE_NEW"; fi
    for c in "${APPS[@]}"; do expect "$c chạy hộp (id)" "$(ctr_img "$c")" "$i"; done
    expect "PHP|FrankenPHP của app" "$(versions)" "$v"
}
init_of() { # true or false: docker prints <nil> for a container created without `init`
    local x
    x=$(docker inspect -f '{{.HostConfig.Init}}' bsweb_prod_scheduler) || return 1
    if [ "$x" = true ]; then echo true; else echo false; fi
}
no_admin_password() { # a recreate re-reads .env: still no app process holds the superuser password (prints SET/empty and a count only)
    local c x
    for c in "${APPS[@]}"; do
        x=$(docker exec "$c" sh -c 'echo "env=${DB_ADMIN_PASSWORD:+SET} dotenv-lines=$(grep -c "^DB_ADMIN_PASSWORD=." /app/.env)"' || true)
        expect "$c: mật khẩu superuser trong env/.env" "$x" "env= dotenv-lines=0"
    done
}
errors_since() { # errors_since 'Y-m-d H:M:S' (UTC): time and level only (a message can hold personal data)
    LC_ALL=C awk -v t="[$1" '/^\[20[0-9][0-9]-/ && substr($0, 1, 20) >= t && $3 ~ /\.(ERROR|CRITICAL|ALERT|EMERGENCY):/ {print substr($0, 2, 19) " " $3}' "$APP_LOG"
}
utc() { date -u -d "$1" '+%Y-%m-%d %H:%M:%S'; }
after_target() { [ "$1" != "$TARGET" ] && git -C "$PROD" merge-base --is-ancestor "$TARGET" "$1" 2>/dev/null; }
tree_clean() {
    local x d
    d=$(git -C "$PROD" rev-parse --absolute-git-dir)
    for x in index HEAD ORIG_HEAD; do [ ! -e "$d/$x.lock" ] || die "khóa git $d/$x.lock còn đó (một lệnh git đang chạy hoặc bị ngắt). Nhắn AI; chưa đổi gì"; done
    x=$(git -C "$PROD" status --porcelain --no-renames --untracked-files=no) || die "git status trong $PROD lỗi"
    [ -z "$x" ] || die "cây prod có tệp sửa tay: $(printf '%s' "$x" | cut -c4- | tr '\n' ' '). Nhắn AI"
}
added_left() { # files OLD..TARGET adds that sit in the tree while HEAD is OLD: an interrupted merge wrote them, untracked
    local p
    while IFS= read -r -d '' p; do [ "$p" != '?git-diff-failed' ] && [ ! -e "$PROD/$p" ] && [ ! -L "$PROD/$p" ] || printf '%s\n' "$p"; done \
        < <(git -C "$PROD" diff -z --no-renames --diff-filter=A --name-only "$OLD" "$TARGET" || printf '%s\0' '?git-diff-failed')
}
GITWHY=
git_back() { # the prod checkout back to OLD; returns 1 with GITWHY when git cannot (rollback then still puts the app image back)
    local p x g
    g=$(git -C "$PROD" rev-parse --absolute-git-dir) || { GITWHY="git trong $PROD báo lỗi. Nhắn AI"; return 1; }
    for _ in 1 2 3; do
        x=
        for p in index HEAD ORIG_HEAD; do [ ! -e "$g/$p.lock" ] || x+="$g/$p.lock "; done
        [ -n "$x" ] || break
        sleep 2
    done
    [ -z "$x" ] || { GITWHY="khóa git ${x% } còn đó (một lệnh git đang chạy hoặc bị ngắt): ĐỪNG tự xóa khóa; nhắn AI"; return 1; }
    # OLD..TARGET = compose, docker/, scripts/deploy, tests, docs: nothing the app reads
    git -C "$PROD" reset -q --hard "$OLD" || { GITWHY="lệnh 'git reset' trong $PROD báo lỗi (dòng của git ở trên; ổ đĩa đầy?). Chạy lại: bash $SELF rollback ; dừng lần nữa thì nhắn AI"; return 1; }
    # files an interrupted merge wrote before the index knew them: untracked now, and the next merge would refuse them
    while IFS= read -r p; do
        if [ -f "$PROD/$p" ] && [ ! -L "$PROD/$p" ] && [ "$(git -C "$PROD" hash-object --no-filters "$p")" = "$(git -C "$PROD" rev-parse "$TARGET:$p")" ]; then rm -f "$PROD/$p"
        else echo "LƯU Ý tệp $p trong cây prod không thuộc ${OLD:0:8} và khác bản của #$PR: để nguyên, AI xem"; fi
    done < <(added_left)
    x=$(git -C "$PROD" status --porcelain --no-renames --untracked-files=no) || x="(git status lỗi)"
    if [ "$(git -C "$PROD" rev-parse HEAD)" != "$OLD" ] || [ -n "$x" ]; then
        GITWHY="cây prod chưa về đúng ${OLD:0:8} sau 'git reset'. Nhắn AI"
        return 1
    fi
    echo "OK   commit prod = $OLD"
}
target_ok() { # TARGET is the wave PR's merge commit on GitHub
    local j
    [[ "$PR" =~ ^[0-9]+$ ]] || die "số PR trong script còn là chỗ trống"
    j=$(timeout 60 gh pr view "$PR" -R "$REPO" --json state,mergeCommit --jq '.state + " " + (.mergeCommit.oid // "")') || die "không đọc được PR #$PR trên GitHub (gh)"
    expect "PR #$PR (trạng thái, commit gộp)" "$j" "MERGED $TARGET"
}
delta_ok() { # delta_ok <git dir>
    local g=$1 x bad parent
    git -C "$g" cat-file -e "$TARGET^{commit}" || die "repo $g chưa có commit đích ${TARGET:0:8}"
    git -C "$g" cat-file -e "$OLD^{commit}" || die "repo $g chưa có commit prod ${OLD:0:8}"
    parent=$(git -C "$g" rev-parse "$TARGET^1")
    expect "tệp của đợt (${parent:0:8}..${TARGET:0:8})" "$(git -C "$g" diff --no-renames --name-only "$parent" "$TARGET" | LC_ALL=C sort | tr '\n' ' ')" "$WAVE_FILES"
    bad=$(git -C "$g" diff -U0 "$parent" "$TARGET" -- "$CF" docker-compose.yml | grep -E '^[+-]' | grep -vE '^(\+\+\+|---)' \
        | grep -vE '^[+-] +(image: valkey/valkey:8\.1\.1[23]-alpine@sha256:[0-9a-f]{64}|# Valkey 8\.1\.1[23], pinned like PostgreSQL: a moving tag is rebuilt in place\.|init: true|# schedule:work is PID 1 here; .*|# exits, and php never reaps it .*)$' || true)
    [ -z "$bad" ] || die "hai tệp compose đổi ngoài dòng Valkey và init: $bad"
    expect "ảnh Valkey của đích" "$(git -C "$g" show "$TARGET:$CF" | grep -oE 'valkey/valkey:[^ ]+')" "$VK_REF_NEW"
    expect "ảnh Valkey của prod ${OLD:0:8}" "$(git -C "$g" show "$OLD:$CF" | grep -oE 'valkey/valkey:[^ ]+')" "$VK_REF_OLD"
    expect "scheduler của đích có init" "$(git -C "$g" show "$TARGET:$CF" | awk '/^  [a-z]/ {s = $1} s == "scheduler:" && $1 == "init:" {print $2}')" "true"
    expect "Dockerfile của đích (blob đã dựng hộp thử)" "$(git -C "$g" rev-parse "$TARGET:$DF")" "$DF_NEW"
    expect "thư mục dựng $CTX của đích" "$(git -C "$g" rev-parse "$TARGET:$CTX")" "$FP_NEW"
    expect "Dockerfile của prod ${OLD:0:8} (dựng hộp đang chạy)" "$(git -C "$g" rev-parse "$OLD:$DF")" "$DF_OLD"
    expect "thư mục dựng $CTX của prod ${OLD:0:8}" "$(git -C "$g" rev-parse "$OLD:$CTX")" "$FP_OLD"
    expect "script đang chạy là bản trong đích" "$(git -C "$g" hash-object --no-filters "$SELF")" "$(git -C "$g" rev-parse "$TARGET:$ME")"
    if [ "$parent" != "$OLD" ]; then
        git -C "$g" merge-base --is-ancestor "$OLD" "$parent" || die "commit prod ${OLD:0:8} không nằm trên đường tới cha ${parent:0:8} của đợt"
        x=$(git -C "$g" -c core.quotePath=false diff --no-renames --name-status "$OLD" "$parent")
        # nothing the app, the web server or a prod cron reads (other scripts/* stay out: the backup scripts run on prod)
        bad=$(printf '%s\n' "$x" | grep -vE '^[AMD][[:space:]]+((scripts/deploy|tests|docs|\.github|\.claude)/[^[:space:]]+|[^/[:space:]]+\.md)$' | grep . || true)
        [ -z "$bad" ] || { printf '%s\n' "$bad" | sed -n '1,30s/^/     thêm: /p'; die "từ prod ${OLD:0:8} tới cha ${parent:0:8} có thay đổi ngoài nhóm công cụ (dòng 'thêm'). Deploy phần đó bằng bộ khung trước"; }
        echo "OK   từ prod ${OLD:0:8} tới cha ${parent:0:8}: chỉ scripts/deploy, tests, docs, .github, .claude, *.md ở gốc ($(printf '%s\n' "$x" | grep -c .) tệp)"
    else echo "OK   prod ${OLD:0:8} chính là cha của đợt"; fi
}
ci_green() {
    local runs x
    runs=$(timeout 60 gh run list -R "$REPO" --workflow ci.yml --commit "$TARGET" --json event,status,conclusion) || die "không đọc được CI trên GitHub (gh)"
    x=$(printf '%s' "$runs" | jq -r 'if length > 0 and all(.status == "completed" and .conclusion == "success")
        and any(.event == "schedule" or .event == "workflow_dispatch") then "xanh" else "chưa" end')
    [ "$x" = xanh ] || printf '%s\n' "$runs" | jq -c '.[:5][]'
    expect "CI đầy đủ (schedule / workflow_dispatch) trên ${TARGET:0:8}" "$x" "xanh"
}
same() { # same <label> <old> <new>
    [ -n "$2" ] && [ -n "$3" ] || die "$1: không đọc được ở một trong hai hộp"
    [ "$2" = "$3" ] || { diff <(printf '%s\n' "$2") <(printf '%s\n' "$3") | sed 's/^/     /' || true; die "hộp mới khác hộp cũ ngoài dự kiến ở: $1"; }
    echo "OK   $1: như hộp cũ ($(grep -c . <<<"$3") dòng)"
}
same_runtime() { # the candidate is the running runtime with FrankenPHP 1.14.1 in place of 1.13.6
    local a b
    expect "FrankenPHP của hộp cũ" "$(rt "$OLD_IMAGE" frankenphp version | sed -n 1p)" "$FP_LINE_OLD"
    expect "FrankenPHP của hộp mới" "$(rt "$CANDIDATE" frankenphp version | sed -n 1p)" "$FP_LINE_NEW"
    a=$(rt "$OLD_IMAGE" php -v | sed -E 's/ \(built: [^)]*\)//'); b=$(rt "$CANDIDATE" php -v | sed -E 's/ \(built: [^)]*\)//'); same "'php -v' (trừ ngày dựng)" "$a" "$b"
    a=$(rt "$OLD_IMAGE" php -m); b=$(rt "$CANDIDATE" php -m); same "'php -m'" "$a" "$b"
    a=$(rt "$OLD_IMAGE" php -r "$EXT_PHP"); b=$(rt "$CANDIDATE" php -r "$EXT_PHP"); same "bản của từng phần mở rộng PHP" "$a" "$b"
    a=$(rt "$OLD_IMAGE" php -r "$INI_PHP" | LC_ALL=C sort); b=$(rt "$CANDIDATE" php -r "$INI_PHP" | LC_ALL=C sort)
    [ "$(grep -c = <<<"$b" || true)" -ge 200 ] || die "không đọc được thiết lập PHP (ini) của hộp mới"
    same "thiết lập PHP (ini)" "$a" "$b"
    a=$(docker image inspect "$OLD_IMAGE" | jq -S '.[0].Config | del(.Labels)'); b=$(docker image inspect "$CANDIDATE" | jq -S '.[0].Config | del(.Labels)')
    same "cấu hình khởi động của hộp (lệnh, người dùng, cổng, healthcheck, biến)" "$a" "$b"
    expect "qpdf --version của hộp mới" "$(rt "$CANDIDATE" qpdf --version | sed -n 1p)" "$QPDF_LINE"
    expect "opcache.jit của hộp mới (JIT tắt)" "$(rt "$CANDIDATE" php -r 'echo ini_get("opcache.jit");')" "disable"
}
load() {
    need_state old 0; need_state target 0
    OLD=$(cat "$STATE/old"); TARGET=$(cat "$STATE/target")
}
moved() { # MIXED=1 when part of the wave is on prod; FIN=1 when all of it is and step 4 passed
    local h n=0
    MIXED=; FIN=
    [ -s "$STATE/target" ] || return 0
    load
    h=$(git -C "$PROD" rev-parse HEAD 2>&1 || true)
    [ "$h" != "$TARGET" ] || MIXED=1
    [ "$(ctr_img "$VK" 2>/dev/null || true)" != "$VK_NEW" ] || MIXED=1
    [ "$(tag_id "$IMAGE")" != "$CANDIDATE" ] || { MIXED=1; n=1; }
    for c in "${APPS[@]}"; do [ "$(ctr_img "$c" 2>/dev/null || true)" != "$CANDIDATE" ] || { MIXED=1; n=$(( n + 1 )); }; done
    if [ -s "$STATE/done" ] && [ "$n" = 4 ] && { [ "$h" = "$TARGET" ] || after_target "$h"; }; then MIXED=; FIN=1; fi
    return 0
}
same_server_files() { git -C "$PROD" diff --quiet "$TARGET" "$1" -- "$CF" "$CTX"; }   # a later release left them as the wave set them
next_step() { if [ -s "$STATE/s2-ok" ]; then echo 3; else echo 2; fi; }   # where a half-done wave goes on
no_later() { # steps 2 and 3: not after the wave finished; past TARGET only when a later release left the server files alone
    local h
    h=$(git -C "$PROD" rev-parse HEAD)
    if after_target "$h" && [ -z "$FIN" ]; then
        [ "$CUR" != 1 ] || refuse "prod đã ở ${h:0:8}, sau đích ${TARGET:0:8}: bước 1 đã xong từ trước. Chạy tiếp: bash $SELF $(next_step)"
        same_server_files "$h" || refuse "prod đã ở ${h:0:8}, sau đích ${TARGET:0:8}, và bản đó đổi $CF hoặc $CTX: không chạy tiếp bước $CUR. Nhắn AI"
        # that release's own restarts and errors are not the wave's: measure from the first resume after it, once per
        # release (a second resume keeps the start, or it would hide the errors of the first)
        if [ "$CUR" = "$START" ] && [ "$(cat "$STATE/measured" 2>/dev/null || true)" != "$h" ]; then
            backends > "$STATE/backends-before"
            date -u +%FT%TZ > "$STATE/t2"
            rm -f "$STATE/t3-up"
            printf '%s\n' "$h" > "$STATE/measured"
        fi
        echo "LƯU Ý prod đã ở ${h:0:8}, sau đích ${TARGET:0:8} (bộ khung đã deploy tiếp khi đợt này còn dở): chạy tiếp phần còn lại trên commit đó"
    fi
    [ -z "$FIN" ] || refuse "script này đã XONG lúc $(cat "$STATE/done"): không làm lại bước $CUR.$(after_target "$h" || printf " Kiểm tra lại: bash %s 4 ;" "$SELF") Lùi: bash $SELF rollback"
}

s0() {
    local head x c ro=
    [ "$CUR" != check ] || ro=1
    for x in docker git gh jq curl timeout flock diff sha256sum; do command -v "$x" >/dev/null || die "máy chưa có lệnh $x"; done
    if [ -z "$ro" ]; then
        take_lock
        moved
        [ -z "$MIXED" ] || refuse "prod đã đổi một phần: không làm lại bước 0. Dùng: bash $SELF 2, 3, 4 hoặc rollback"
        [ -z "$FIN" ] || refuse "script này đã XONG lúc $(cat "$STATE/done"); không làm lại"
        if [ -n "$TARGET" ] && [ -s "$STATE/s1-ok" ] && after_target "$(git -C "$PROD" rev-parse HEAD)"; then refuse "đợt này còn dở và bộ khung đã deploy tiếp: không làm lại bước 0. Chạy tiếp: bash $SELF $(next_step)"; fi
        rm -f "$STATE"/s*-ok "$STATE/done" "$STATE/t2" "$STATE/t3" "$STATE/keys" "$STATE/vk-after" "$STATE/measured"
        [ -n "$WANT_TARGET" ] || die "thiếu commit đích (TARGET): bash $SELF run <OLD> <TARGET>"
    fi
    [ -n "$WANT_OLD" ] || die "thiếu commit prod (OLD)"
    head=$(git -C "$PROD" log -1 --format=%H)
    echo "Prod đang ở $head ($(git -C "$PROD" log -1 --format=%s))"
    expect "commit prod (dòng lệnh)" "$head" "$(git -C "$DEV" rev-parse --verify "$WANT_OLD^{commit}")"
    OLD=$head
    # containers and images
    x=$(docker ps --filter label=com.docker.compose.project=bsweb-prod --format '{{.Names}}|{{.Image}}|{{.State}}' | LC_ALL=C sort)
    printf '%s\n' "$x" | sed 's/^/     /'
    for c in "${APPS[@]}"; do expect "container $c (hộp | trạng thái)" "$(awk -F'|' -v n="$c" '$1 == n {print $2 "|" $3}' <<<"$x")" "$IMAGE|running"; done
    for c in "${APPS[@]}"; do expect "$c chạy hộp (id)" "$(ctr_img "$c")" "$OLD_IMAGE"; done
    for c in "${FIXED[@]}" "$VK"; do expect "container $c đang chạy" "$(awk -F'|' -v n="$c" '$1 == n {print $3}' <<<"$x")" "running"; done
    expect "container caddy của prod đang chạy" "$(docker ps --filter label=com.docker.compose.project=bsweb-prod --filter label=com.docker.compose.service=caddy --format '{{.State}}')" "running"
    expect "scheduler chưa có init (trước khi đổi)" "$(init_of)" "false"
    expect "tag $IMAGE là hộp đang chạy" "$(tag_id "$IMAGE")" "$OLD_IMAGE"
    x=$(tag_id "$KEEP"); case "$x" in ''|"$OLD_IMAGE") echo "OK   tag lùi $KEEP: ${x:-chưa có} (bước 1 gắn vào hộp đang chạy)" ;; *) die "tag $KEEP đã trỏ vào hộp lạ ${x:7:12}; không ghi đè" ;; esac
    expect "hộp đã thử $CANDIDATE_TAG có trên máy" "$(tag_id "$CANDIDATE_TAG")" "$CANDIDATE"
    expect "Valkey prod chạy ảnh cũ" "$(ctr_img "$VK")" "$VK_OLD"
    expect "Valkey được tạo từ đúng một tệp compose" "$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$VK")" "$PROD/$CF"
    vk_ok "$VK_OLD_VER" "$VK_OLD"
    x=$(df -Pk "$(docker info -f '{{.DockerRootDir}}')" | awk 'NR==2 {print int($4/1048576)}')
    [ "$x" -ge 3 ] || die "ổ của Docker còn ${x} GB (cần ít nhất 3 GB)"
    echo "OK   ổ của Docker còn ${x} GB"
    live old
    pages_ok
    horizon_ok
    timeout 120 git -C "$DEV" fetch -q origin main || die "git fetch trong repo dev lỗi hoặc quá 2 phút"
    if [ -z "$WANT_TARGET" ]; then
        echo "LƯU Ý chưa có TARGET: chưa kiểm commit đích, các tệp của đợt và CI (chạy lại 'check <OLD> <TARGET>' sau khi gộp)"
        return 0
    fi
    TARGET=$(git -C "$DEV" rev-parse --verify "$WANT_TARGET^{commit}") || die "repo dev không có commit $WANT_TARGET"
    git -C "$DEV" merge-base --is-ancestor "$TARGET" origin/main || die "${TARGET:0:8} không nằm trên origin/main"
    echo "Đích: $TARGET ($(git -C "$DEV" log -1 --format=%s "$TARGET"))"
    target_ok
    delta_ok "$DEV"
    ci_green
    [ -z "$ro" ] || return 0
    # a run: the prod checkout itself, then the "before" picture
    tree_clean
    expect "compose ở $PROD điều khiển đúng bsweb_prod_app" "$(compose ps -q app)" "$(docker inspect -f '{{.Id}}' bsweb_prod_app)"
    expect "compose ở $PROD điều khiển đúng $VK" "$(compose ps -q valkey)" "$(docker inspect -f '{{.Id}}' "$VK")"
    dry_up "${SERVICES[@]}"
    dry_up valkey
    timeout 120 git -C "$PROD" fetch -q origin || die "không tải được origin trong prod; chưa đổi gì"
    delta_ok "$PROD"
    backends > "$STATE/backends-before"
    rm -f "$STATE/jar" "$STATE/jar2"
    csrf > "$STATE/csrf"
    [ "$(cat "$STATE/csrf")" != "$EMPTY_CSRF" ] || die "không đọc được mã phiên ở trang đăng nhập"
    expect "phiên thử: mã giữ nguyên giữa hai lần mở" "$(csrf)" "$(cat "$STATE/csrf")"
    x=$(csrf "$STATE/jar2"); rm -f "$STATE/jar2"
    [ "$x" != "$EMPTY_CSRF" ] && [ "$x" != "$(cat "$STATE/csrf")" ] || die "hai phiên khác nhau không cho hai mã khác nhau: phép thử phiên không có nghĩa"
    [ -r "$APP_LOG" ] || die "không đọc được log lỗi của ứng dụng $APP_LOG"
    x=$(errors_since "$(utc '10 minutes ago')" | grep -c . || true)
    echo "     lỗi trong log app 10 phút qua (mức thường): $x"
    printf '%s\n' "$OLD" > "$STATE/old"
    printf '%s\n' "$TARGET" > "$STATE/target"
    git -C "$PROD" diff --no-renames --name-only "$OLD" "$TARGET" > "$STATE/files"
    date '+%F %T' > "$STATE/s0-ok"
}
s1() { # prepare while the old stack serves: nothing running, the checkout or bsweb/app:prod moves
    local d a f t x m
    take_lock
    moved; load; no_later
    [ -z "$MIXED" ] || refuse "prod đã đổi một phần: bước 1 chỉ chạy trước khi đổi. Dùng: bash $SELF 2, 3, 4 hoặc rollback"
    need_state s0-ok 0
    fresh "$STATE/s0-ok" "Lần kiểm tra bước 0"
    expect "prod vẫn ở OLD" "$(git -C "$PROD" rev-parse HEAD)" "$OLD"
    expect "tag $IMAGE vẫn là hộp cũ" "$(tag_id "$IMAGE")" "$OLD_IMAGE"
    expect "hộp đã thử $CANDIDATE_TAG" "$(tag_id "$CANDIDATE_TAG")" "$CANDIDATE"
    same_runtime   # compare first, tag after: a surprise leaves every tag as it was
    # Valkey 8.1.13 by digest: no tag moves, the running container is untouched
    [ -n "$(tag_id "$VK_NEW")" ] || timeout 600 docker pull -q "$VK_REF_NEW"
    expect "ảnh Valkey mới có trên máy (id)" "$(tag_id "$VK_NEW")" "$VK_NEW"
    expect "ảnh Valkey cũ còn trên máy (để lùi)" "$(tag_id "$VK_OLD")" "$VK_OLD"
    # a copy of Valkey's data while the old version serves
    d=$BACKUPS/prod-valkey-$TS
    ( umask 077 && mkdir -p "$d" ) && chmod 700 "$d"
    for _ in $(seq 1 60); do [ "$(busy)" = "0 0" ] && break; sleep 1; done
    expect "Valkey không đang ghi lại AOF hay chụp RDB" "$(busy)" "0 0"
    a=$(manifest)
    docker cp "$VK:/data/." "$d/" >/dev/null
    chmod -R go= "$d"
    expect "Valkey vẫn không đang ghi lại AOF hay chụp RDB" "$(busy)" "0 0"
    expect "danh sách tệp AOF không đổi trong lúc sao" "$(manifest)" "$a"
    x=$(awk '$1 == "file" {print $2, $6}' <<<"$a")
    [ -n "$x" ] || die "không đọc được danh sách tệp AOF đang chạy"
    m=$(awk '/\.manifest$/ {print; exit}' <<<"$a")
    [ -n "$m" ] && [ -s "$d/appendonlydir/$m" ] || die "bản sao không có tệp danh sách AOF (manifest)"
    while read -r f t; do
        [ -f "$d/appendonlydir/$f" ] || die "bản sao thiếu tệp AOF $f"
        [ "$t" != b ] || [ -s "$d/appendonlydir/$f" ] || die "tệp gốc AOF $f trong bản sao rỗng"
    done <<<"$x"
    printf '%s\n' "$d" > "$STATE/copy"
    echo "OK   bản sao dữ liệu Valkey: $d ($(du -sh "$d" | cut -f1)); xóa sau khi bản mới chạy ổn một ngày"
    docker tag "$OLD_IMAGE" "$KEEP"
    expect "tag lùi $KEEP (hộp app đang chạy)" "$(tag_id "$KEEP")" "$OLD_IMAGE"
    live old   # nothing running has moved
    date '+%F %T' > "$STATE/s1-ok"
}
on_wave() { [ "$1" = "$TARGET" ] || { after_target "$1" && same_server_files "$1"; }; }   # the checkout holds the wave
s2() { # Valkey: commit and Valkey together; app, horizon, scheduler are not touched
    local head t
    take_lock
    moved; load; no_later
    need_state s1-ok 1
    head=$(git -C "$PROD" rev-parse HEAD)
    [ "$head" = "$OLD" ] || on_wave "$head" || die "prod ở commit lạ $head"
    [ "$head" != "$OLD" ] || fresh "$STATE/s0-ok" "Số đo 'trước' của bước 0"
    # past TARGET a rollback leaves the checkout and Valkey, so a switch made here could not be undone
    if after_target "$head" && [ "$(ctr_img "$VK")" != "$VK_NEW" ]; then
        refuse "Valkey chưa đổi mà bộ khung đã deploy tiếp (prod ở ${head:0:8}): đổi Valkey lúc này thì script không lùi lại được, nên không đổi gì. Nhắn AI"
    fi
    tree_clean
    expect "tag $IMAGE vẫn là hộp cũ" "$(tag_id "$IMAGE")" "$OLD_IMAGE"
    ids_of "${APPS[@]}" > "$STATE/apps-before-vk"
    [ -s "$STATE/t2" ] || date -u +%FT%TZ > "$STATE/t2"
    # before the merge: a compose error stops here with prod untouched (at OLD it shows Valkey as it runs; the real
    # `up` below is --no-deps on valkey alone)
    [ "$(ctr_img "$VK")" = "$VK_NEW" ] || dry_up valkey
    # files left by an interrupted earlier merge would make `merge --ff-only` refuse: stop while nothing has changed
    [ "$head" != "$OLD" ] || [ -z "$(added_left)" ] || die "cây prod còn tệp của lần chạy trước bị ngắt: $(added_left | tr '\n' ' '). Chưa đổi container nào; dọn bằng: bash $SELF rollback ; rồi nhắn AI"
    MIXED=1
    HINT="Mới đổi cây code, container chưa đổi: website vẫn chạy bản cũ. Chạy: bash $SELF rollback ; rồi nhắn AI"
    [ "$head" != "$OLD" ] || { git -C "$PROD" merge -q --ff-only "$TARGET"; head=$TARGET; }
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$head"
    # the compose file Valkey is about to be recreated from is TARGET's: preview it too (code-only state, nothing restarted)
    [ "$(ctr_img "$VK")" = "$VK_NEW" ] || dry_up valkey
    HINT="Website có thể đang lỗi. Lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"
    if [ "$(ctr_img "$VK")" != "$VK_NEW" ]; then
        [ -s "$STATE/keys" ] || { dbsize > "$STATE/keys"; [ "$(cat "$STATE/keys")" -gt 0 ] || die "không đọc được số khóa của Valkey"; }
        echo "     số khóa ngay trước khi đổi: $(cat "$STATE/keys")"
        t=$(date +%s%N)
        compose up -d --no-deps --pull never -t 60 valkey
        wait_valkey
        echo "     Valkey trả lời lại sau $(( ($(date +%s%N) - t) / 1000000 )) ms (gồm cả lệnh compose)"
    fi
    need_state keys 2
    vk_ok "$VK_NEW_VER" "$VK_NEW"
    keys_ok
    sleep 20   # horizon:status would read the pre-switch records restored from the AOF for about 15 s
    pages_ok
    session_kept
    horizon_ok
    if [ "$(ids_of "${APPS[@]}")" = "$(cat "$STATE/apps-before-vk")" ]; then echo "OK   app, horizon, scheduler không bị tạo lại hay khởi động lại khi đổi Valkey"
    else ids_of "${APPS[@]}"; die "app, horizon hoặc scheduler đã khởi động lại khi đổi Valkey. Nhắn AI"; fi
    docker inspect -f '{{.Id}} {{.State.StartedAt}}' "$VK" > "$STATE/vk-after"
    HINT=
    date '+%F %T' > "$STATE/s2-ok"
}
s3() { # the app: the tested candidate, app + horizon + scheduler recreated (this applies init: true)
    local t
    take_lock
    moved; load; no_later
    need_state s2-ok 2
    t=$(git -C "$PROD" rev-parse HEAD)
    on_wave "$t" || die "prod ở commit $t, không phải đích $TARGET (hay bản sau nó giữ nguyên $CF và $CTX)"
    echo "OK   commit prod = $t"
    tree_clean
    expect "Valkey chạy ảnh mới" "$(ctr_img "$VK")" "$VK_NEW"
    expect "tag lùi $KEEP" "$(tag_id "$KEEP")" "$OLD_IMAGE"
    expect "hộp đã thử $CANDIDATE_TAG" "$(tag_id "$CANDIDATE_TAG")" "$CANDIDATE"
    [ -s "$STATE/t3" ] || date -u +%FT%TZ > "$STATE/t3"
    MIXED=1
    HINT="Website có thể đang lỗi (container chưa tạo lại xong). Lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"
    docker tag "$CANDIDATE" "$IMAGE"
    expect "tag $IMAGE là hộp mới" "$(tag_id "$IMAGE")" "$CANDIDATE"
    dry_up "${SERVICES[@]}"   # after the tag, so the dry run shows what the real `up` is about to do
    t=$(date +%s%N)
    recreate_apps "$CANDIDATE"
    wait_edge "$t"
    HINT=
    # kept on a second run of this step: a new time would move the errors logged since the first one out of step 4's sight
    [ -s "$STATE/t3-up" ] || date -u +%FT%TZ > "$STATE/t3-up"
    date '+%F %T' > "$STATE/s3-ok"
}
s4() {
    local x n since again
    take_lock
    moved; load
    x=$(git -C "$PROD" rev-parse HEAD)
    if after_target "$x" && [ -n "$FIN" ]; then refuse "đợt này đã XONG lúc $(cat "$STATE/done") và prod đã ở ${x:0:8}, sau đích: không còn gì để kiểm ở đây"; fi
    # a release after the wave restarts containers and logs errors of its own: only a resume at 2 or 3 measures again
    if after_target "$x" && [ "$START" = 4 ]; then refuse "bộ khung đã deploy tiếp (prod ở ${x:0:8}) khi đợt này còn dở: phải đo lại từ đầu bước 3. Chạy: bash $SELF 3"; fi
    if after_target "$x"; then RESUME=3; fi
    need_state s3-ok 3; need_state t2 2; need_state t3-up 3
    on_wave "$x" || die "prod ở commit $x, không phải đích $TARGET (hay bản sau nó giữ nguyên $CF và $CTX)"
    echo "OK   commit prod = $x"
    expect "tag $IMAGE" "$(tag_id "$IMAGE")" "$CANDIDATE"
    expect "tag lùi $KEEP" "$(tag_id "$KEEP")" "$OLD_IMAGE"
    MIXED=1
    HINT="Nếu website đang lỗi trang (mở thử https://$HOST/): lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"
    rm -f "$STATE/done"
    again=$FIN   # a later look at a finished wave: the app's everyday log errors do not undo it
    FIN=   # a failed check of a finished wave is a wave not finished
    live new
    healthy
    expect "scheduler chạy dưới init (HostConfig.Init)" "$(init_of)" "true"
    expect "tiến trình số 1 của scheduler" "$(docker exec bsweb_prod_scheduler cat /proc/1/comm)" "docker-init"
    vk_ok "$VK_NEW_VER" "$VK_NEW"
    sleep 20
    pages_ok
    session_kept
    horizon_ok
    no_admin_password
    if [ "$(backends)" = "$(cat "$STATE/backends-before")" ]; then echo "OK   PostgreSQL, PgBouncer, Caddy: cùng container, không khởi động lại"
    else backends; die "PostgreSQL, PgBouncer hoặc Caddy đã bị tạo lại hoặc khởi động lại. Nhắn AI"; fi
    expect "Valkey không khởi động lại sau bước 2" "$(docker inspect -f '{{.Id}} {{.State.StartedAt}}' "$VK")" "$(cat "$STATE/vk-after")"
    # zombies: one a minute before the init; wait until the scheduler has run 150 s, then none may be left
    x=$(docker inspect -f '{{.State.StartedAt}}' bsweb_prod_scheduler)
    n=$(( 150 - ($(date +%s) - $(date -d "$x" +%s)) ))
    if [ "$n" -gt 0 ]; then echo "     chờ ${n}s cho scheduler chạy đủ 150 giây rồi đếm tiến trình zombie"; sleep "$n"; fi
    # docker top needs a pid column (`-eo stat` alone is refused); a failed read stops here, it never counts as 0
    x=$(docker top bsweb_prod_scheduler -eo pid,stat) || die "không đọc được danh sách tiến trình của scheduler (docker top): chưa đếm được zombie"
    [ "$(awk 'NR == 1 {print $1, $2}' <<<"$x")" = "PID STAT" ] && [ "$(awk 'NR > 1' <<<"$x" | grep -c . || true)" -gt 0 ] \
        || die "docker top của scheduler trả về dạng lạ: $(head -c 200 <<<"$x" | tr '\n' ' ')"
    expect "tiến trình zombie trong scheduler" "$(awk 'NR > 1 && $2 ~ /^Z/' <<<"$x" | grep -c . || true)" "0"
    x=$(restarts)
    [ -z "$x" ] || die "container đã tự khởi động lại sau khi đổi ($x): có thể đang sập rồi lên lại liên tục"
    echo "OK   app, horizon, scheduler: chưa lần nào tự khởi động lại từ khi tạo"
    HINT=
    [ -r "$APP_LOG" ] || { MIXED=; die "không đọc được log lỗi $APP_LOG; các kiểm tra trên đều đạt. Nhắn AI, đừng tự lùi"; }
    x=$(errors_since "$(utc "$(cat "$STATE/t2")")" | awk -v t="$(utc "$(cat "$STATE/t3-up")")" 'substr($0, 1, 19) < t')
    n=$(grep -c . <<<"$x" || true)
    [ "$n" = 0 ] || sed -n '1,8s/^/     /p' <<<"$x"
    echo "     lỗi trong log app trong lúc đổi (Valkey khởi động lại, app tạo lại): $n"
    [ "$n" -le 10 ] || [ -n "$again" ] || { MIXED=; die "log app có $n lỗi trong lúc đổi (quá 10); các kiểm tra trên đều đạt. Nhắn AI, đừng tự lùi"; }
    since=$(utc "$(cat "$STATE/t3-up")")
    x=$(errors_since "$since")
    n=$(grep -c . <<<"$x" || true)
    [ "$n" = 0 ] || sed -n '1,8s/^/     /p' <<<"$x"
    [ "$n" = 0 ] || [ -n "$again" ] || { MIXED=; die "log app có $n lỗi mới từ khi app chạy lại ($since UTC); các kiểm tra trên đều đạt. Nhắn AI, đừng tự lùi"; }
    if [ "$n" = 0 ]; then echo "OK   log app: 0 lỗi mới từ khi app chạy lại ($since UTC)"
    else echo "LƯU Ý log app có $n lỗi từ khi app chạy lại ($since UTC); đợt này đã XONG từ trước nên không dừng. Nhắn AI xem giúp"; fi
    MIXED=
    date '+%F %T' > "$STATE/done"
    DONE=1
}
rollback() { # the checkout first, then the app image, then Valkey; after a later engine release: the app image only
    local head d x u gitbad=
    take_lock
    load
    img_id "$OLD_IMAGE" >/dev/null || die "không còn hộp cũ $OLD_IMAGE trên máy: không lùi được. Nhắn AI"
    head=$(git -C "$PROD" rev-parse HEAD)
    if after_target "$head"; then IMGONLY=1
    else [ "$head" = "$OLD" ] || [ "$head" = "$TARGET" ] || die "prod ở commit lạ $head (không phải ${OLD:0:8} hay đích ${TARGET:0:8}). Nhắn AI"; fi
    d=$(git -C "$PROD" status --porcelain --no-renames --untracked-files=no | cut -c4- || true)
    if [ -n "$d" ]; then
        need_state files 0   # without the wave's file list every changed file would pass as the wave's own and be wiped
        x=$(grep -vxF -f "$STATE/files" <<<"$d" || true)
        [ -z "$x" ] && [ -z "$IMGONLY" ] || die "cây prod có tệp sửa tay: $(tr '\n' ' ' <<<"${x:-$d}"). Chưa lùi gì; nhắn AI ngay"
    fi
    u=
    if [ -z "$IMGONLY" ] && [ "$head" = "$OLD" ]; then u=$(added_left); fi
    if [ "$head" = "$OLD" ] && [ "$(tag_id "$IMAGE")" = "$OLD_IMAGE" ] && [ -z "$(on_image "$OLD_IMAGE")" ] && [ "$(ctr_img "$VK")" = "$VK_OLD" ] && [ "$(init_of)" != true ] && [ -z "$d" ] && [ -z "$u" ]; then
        UNCHANGED=1; echo "Prod chưa đổi gì (commit ${OLD:0:8}, hộp app cũ, Valkey $VK_OLD_VER): chỉ kiểm tra lại."
    else
        # a strange app tag stops the rollback before anything changes (and before MIXED prints a manual retag line)
        x=$(tag_id "$IMAGE")
        [ -z "$x" ] || [ "$x" = "$OLD_IMAGE" ] || [ "$x" = "$CANDIDATE" ] || die "tag $IMAGE là hộp lạ $x (không phải hộp cũ hay hộp của đợt này): chưa lùi gì. Nhắn AI"
        MIXED=1
        HINT="Lùi chưa xong; website có thể đang lỗi. Chạy lại ngay: bash $SELF rollback ; dừng lần nữa thì nhắn AI ngay"
        rm -f "$STATE/done" "$STATE/s3-ok" "$STATE/s4-ok" || true
        # the checkout first, so compose recreates app, horizon and scheduler from OLD's compose file (the scheduler without
        # init) and no later `up` recreates them again. Safe while the new image still serves: OLD..TARGET holds nothing
        # the app reads. A git that cannot write does not hold the app image back: it goes back below, then the stop.
        if [ -z "$IMGONLY" ] && { [ "$head" != "$OLD" ] || [ -n "$d" ] || [ -n "$u" ]; }; then
            git_back || { gitbad=1; echo "LƯU Ý chưa đưa được cây code về ${OLD:0:8}: $GITWHY. Vẫn lùi hộp app"; }
        fi
        if [ "$(tag_id "$IMAGE")" != "$OLD_IMAGE" ] || [ -n "$(on_image "$OLD_IMAGE")" ]; then
            docker tag "$OLD_IMAGE" "$IMAGE"
            expect "tag $IMAGE là hộp cũ" "$(tag_id "$IMAGE")" "$OLD_IMAGE"
            x=$(date +%s%N)
            recreate_apps "$OLD_IMAGE"
            wait_edge "$x"
        fi
        if [ -n "$IMGONLY" ]; then
            echo "LƯU Ý prod đã ở $head, sau đích (bộ khung đã deploy tiếp): chỉ lùi hộp app; code và Valkey $(vk_ver) giữ nguyên"
        elif [ -n "$gitbad" ]; then
            die "app, horizon, scheduler đã chạy hộp cũ; cây code trong prod chưa về ${OLD:0:8} nên Valkey chưa lùi. Lý do: $GITWHY"
        else
            expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$OLD"
            # an earlier rollback whose git could not write recreated the scheduler from TARGET's compose file
            if [ "$(init_of)" = true ]; then compose up -d --no-deps --pull never --force-recreate scheduler; fi
            expect "scheduler không còn init" "$(init_of)" "false"
            if [ "$(ctr_img "$VK")" != "$VK_OLD" ]; then
                x=$(date +%s%N)
                compose up -d --no-deps --pull never -t 60 valkey
                wait_valkey
                echo "     Valkey trả lời lại sau $(( ($(date +%s%N) - x) / 1000000 )) ms"
            fi
            vk_ok "$VK_OLD_VER" "$VK_OLD"
            [ ! -s "$STATE/keys" ] || keys_ok
        fi
        HINT=
        sleep 20   # horizon:status would read the stopped master's records in Valkey for about 15 s
    fi
    live old
    pages_ok
    horizon_ok
    no_admin_password
    x=$(restarts)
    [ -z "$x" ] || echo "LƯU Ý container từng tự khởi động lại: $x"
    MIXED=
    rm -f "$STATE/t2" "$STATE/t3" "$STATE/t3-up" "$STATE/measured" "$STATE/s3-ok" "$STATE/s4-ok" "$STATE/done"
    # past TARGET the checkout and Valkey stay, so steps 1 and 2 stay done and the wave can be finished later
    [ -n "$IMGONLY" ] || rm -f "$STATE"/s*-ok "$STATE/keys" "$STATE/vk-after"
    DONE=1
}

echo "Log: $LOG   Chế độ: $MODE"
printf '\n===== BẮT ĐẦU: đợt runtime 17/12 trên prod (Valkey %s -> %s, FrankenPHP 1.13.6 -> 1.14.1, scheduler có init) =====\n' "$VK_OLD_VER" "$VK_NEW_VER"
case "$START" in
    check)
        CUR=check
        printf '\n===== Chỉ kiểm tra (chỉ đọc, không giữ khóa, không đổi gì) =====\n'
        s0
        trap - ERR INT TERM HUP
        printf '\n===== XONG kiểm tra: CHƯA đổi gì trên prod. Gốc %s, đích %s. Log %s =====\n' "${OLD:0:8}" "${TARGET:0:8}" "$LOG"
        exit 0 ;;
    rollback)
        CUR=rollback
        printf '\n===== Lùi về bản cũ =====\n'
        rollback
        [ -n "$DONE" ] || die "lệnh lùi chưa chạy tới cuối; không tin kết quả ở trên"
        trap - ERR INT TERM HUP
        if [ -n "$UNCHANGED" ]; then printf '\n===== XONG: prod chưa từng đổi; đã kiểm tra lại đều đạt. Log %s =====\n' "$LOG"
        elif [ -n "$IMGONLY" ]; then printf '\n===== XONG: đã lùi RIÊNG hộp app (FrankenPHP 1.13.6); code ở %s và Valkey giữ nguyên. Nhắn AI: "đã lùi riêng hộp, xem log %s". %s =====\n' "$(git -C "$PROD" log -1 --format=%h)" "$LOG" \
            "$(if [ "$(ctr_img "$VK")" = "$VK_NEW" ]; then echo "Làm nốt đợt này khi AI bảo: bash $SELF $(next_step)"; else echo "Valkey chưa đổi: script này không làm nốt đợt được nữa, chờ AI"; fi)"
        else printf '\n===== XONG: prod đã lùi về %s, hộp app cũ, Valkey %s. Main vẫn có đợt này: lần deploy tới bằng bộ khung sẽ DỪNG ở tệp compose/docker. Nhắn AI: "đã lùi, xem log %s" =====\n' "${OLD:0:8}" "$VK_OLD_VER" "$LOG"; fi
        exit 0 ;;
esac
on=
for s in "${STEPS[@]}"; do
    [ "$s" = "$START" ] && on=1
    [ -n "$on" ] || continue
    CUR=$s
    printf '\n===== Bước %s =====\n' "$s"
    "s$s"
done
[ -n "$on" ] || die "không có bước '$START'"
[ -n "$DONE" ] || die "các bước chưa chạy tới cuối (lỗi tính toán trong script); không tin kết quả ở trên"
trap - ERR INT TERM HUP
printf '\n===== XONG: prod ở %s, Valkey %s, FrankenPHP 1.14.1, scheduler có init. Nhắn AI: "xong đợt runtime, xem log %s" =====\n' "$(git -C "$PROD" log -1 --format=%h)" "$VK_NEW_VER" "$LOG"
printf 'Giữ %s và ảnh Valkey %s ít nhất một ngày (để lùi); bản sao dữ liệu Valkey: %s\n' "$KEEP" "$VK_OLD_VER" "$(cat "$STATE/copy" 2>/dev/null || true)"
printf 'Lùi: bash %s rollback\n' "$SELF"
printf 'Lùi tay (theo thứ tự):\n  docker tag %s %s && cd %s && docker compose up -d --no-deps --pull never app horizon scheduler\n  cd %s && git reset -q --hard %s && docker compose up -d --no-deps --pull never valkey\n' "$OLD_IMAGE" "$IMAGE" "$PROD" "$PROD" "$OLD"
printf 'Bộ khung deploy lần sau dùng OLD = %s.\n' "$(git -C "$PROD" rev-parse HEAD)"
