#!/usr/bin/env bash
# Runtime wave on prod, 28/12/2026: the app image on FrankenPHP 1.13.6 -> 1.14.3 (PHP 8.5.13 -> 8.5.14), Valkey 8.1.12 ->
# 8.1.13, PgBouncer 1.26.1 -> 1.26.2, and `init: true` of the scheduler written in compose. The deploy engine stops on compose
# and docker/* paths (class `server`), so this one-off script carries the wave and moves the prod checkout to its merge
# commit; the next engine release starts from that commit as OLD.
#  - OLD    = the commit prod runs now (argument; must equal prod's HEAD).
#  - TARGET = the wave's merge commit on main (argument): GitHub reports the PR merged with exactly that commit, it changes
#             exactly WAVE_FILES, its compose file and build context are the ones tested, a full CI run on it is green, and
#             OLD..TARGET^1 holds only paths the engine calls `tooling` (everything else is released by the engine first).
#  - The app image is CANDIDATE, built and tested BEFORE the merge and taken by id. It is never rebuilt here: the Dockerfile
#    takes PECL extensions and composer:2 unpinned, so a rebuild would not be the image that was tested.
# Usage (the owner, or the AI with the owner's permission; a quiet hour; steps 0-2 refuse to begin in the hours of CLOSED below):
#     bash <this script> check <OLD sha> [<TARGET sha>]   # read-only; without TARGET only prod and the images are checked
#     tmux new-session -d -s wave 'bash <this script> run <OLD sha> <TARGET sha>; exec bash'      # then: tmux attach -t wave
#     bash <this script> 2                                # resume at a step after a stop (1-3)
#     bash <this script> rollback
# Steps: 0 checks + the "before" picture · 1 prepare while the old stack serves (new images start on this machine, a copy of
# Valkey's data, the rollback tag) · 2 the switch · 3 smoke.
# ONE window for everything (step 2): checkout to TARGET; scheduler stopped, then Horizon with time for its jobs, while the
# website still serves; PgBouncer, Valkey, then app + horizon + scheduler, one compose call each, each proven before the next.
#  - Why: the website fails from PgBouncer's stop until the new app answers: about 5 s for the two backends and 5-20 s for the
#    app (estimates; step 2 prints the measured time). Separate steps would fail for the same time, but in more bursts, with
#    Horizon stopped again before the app. The app comes last because its workers would lose their connections anyway.
#  - Why Horizon is down: a job running while PgBouncer or Valkey restarts loses its database or its queue half-way, and most
#    are tried once. Horizon starts after both, the scheduler too, so a command it starts at once finds its database.
#  - Rollback is still piece by piece: it reads which image each container runs and puts back only what differs, website first.
# A stop between two pieces starts Horizon and the scheduler again when both backends answer, and says so when they do not.
# After a later engine release moved prod past TARGET, rollback puts back the app image only.
# From just before the checkout moves until XONG or a finished rollback a hold file stops the deploy engine.
# PostgreSQL and Caddy never restart. No secret is printed; no .env value is read (one check counts a line in it).
set -Eeuo pipefail

PR=1632
# Known only once the image is built: `docker image inspect -f '{{.Id}}'`, and the first line of `frankenphp version` in it.
# While one is empty this script does nothing at all.
CANDIDATE=sha256:926f2ea239bbedea2536ebc9c9de2589d49b8e6f71e6e7b9b1e9b243a7a40242
FP_LINE_NEW='FrankenPHP v1.14.3 PHP 8.5.14 Caddy v2.11.9 h1:bhZtcRKQOq0fuLvEgCdPYvUxXyGn9kzjG4lh2332DTE='
CANDIDATE_TAG=bsweb/app:wave261228-candidate
OLD_IMAGE=sha256:5f291d7e7708fa8e3f2b8b7e253a4d7d8af1c6f121a17fd390b05054825518c9   # bsweb/app:prod since 01/12
FP_LINE_OLD='FrankenPHP v1.13.6 PHP 8.5.13 Caddy v2.11.9 h1:bhZtcRKQOq0fuLvEgCdPYvUxXyGn9kzjG4lh2332DTE='
IMAGE=bsweb/app:prod
KEEP=bsweb/app:prod-prev-261228   # the rollback tag: the running app image, kept by step 1
# image id = pinned digest (containerd image store)
VK_OLD=sha256:9971099af41c36e887aabdfe22b80c0fe45df949163dfc9cb434febc57cfc3fc
VK_NEW=sha256:082126f460d612af52b7266ca1b20e870a2f03487c680fabd1d6c053f6d2d6b1
VK_OLD_VER=8.1.12
VK_NEW_VER=8.1.13
PGB_OLD=sha256:488422e38cff912895d0d65d8963fcd306e6ac589a724398b6eb8e294e94d624
PGB_NEW=sha256:001ba8507c02529935f25116d7ca678b95a1112c7b1d8b682f6d986b8c76f28c
PGB_OLD_VER=1.26.1
PGB_NEW_VER=1.26.2
CF=docker-compose.prod.yml
CTX=docker/frankenphp
ME=scripts/deploy/runtime-wave-prod-261228.sh
WAVE_FILES="$CF docker-compose.yml $CTX/Dockerfile docs/runbooks/prod-deploy.md scripts/deploy/README.md scripts/deploy/deploy.sh $ME scripts/deploy/tests/run.sh scripts/deploy/tests/stub/docker tests/Unit/Deploy/DeployEngineQuietSecondTest.php "   # TARGET^1..TARGET, LC_ALL=C sorted
CF_OLD=1c74f18ea35af5e9d67c7f1d5a19705c58c9e675   # blob of the compose file prod runs on
CF_NEW=679b44d70ed7658480b39eeb84bbef50f62b96c7   # blob of the wave's compose file: the pins above and the scheduler's init
FP_OLD=02f2bdeb4b3caa78d100bebedf898129d4a50904   # tree of docker/frankenphp = build context of the running image
FP_NEW=0e9709114d6b6c560f07aa3c0e45d77f0f91c870   # the same tree the candidate is built from
PROD=/opt/bswebsaas/prod
DEV=/opt/bswebsaas/dev
BACKUPS=/opt/bswebsaas/db-backups
RUNS=$DEV/plans/reports/deploy-runs
LOCKFILE=$RUNS/.lock   # the deploy engine's lock
HOLD=$RUNS/.hold       # while this file is there the deploy engine runs nothing, its rollback included
HOLD_MARK='Đợt nâng máy chủ 28/12'
APP_LOG=$PROD/storage/logs/laravel.log   # times in UTC
REPO=tuyenht/BSWebSaaS
HOST=ckanvinh.vn
EDGE=("https://$HOST/admin/login" https://website.baoson.net/login)   # never cached: through Caddy to the app
# as in the latest release file; each answers after the wave as it did before, whatever the answer is
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')
P=bsweb_prod_
HORIZON_GRACE=100   # as the engine: above every job's own limit but that of an AI step
MAX_AGE=7200        # step 0's picture is trusted for 2 hours
EDGE_WAIT=120       # seconds the website may take to answer after the switch
BACK_WAIT=30        # the same for PgBouncer and for Valkey
CLOSED=(0125-0155 0300-0715 0750-0845 0925-1105)   # VN time: backups and daily jobs, each from about 10 minutes before
SELF=$(readlink -f "$0")
NAME=$(basename "$SELF" .sh)
STATE=$DEV/plans/reports/$NAME-state
OLD='' TARGET='' CUR=- NEXT='' HINT='' HALF='' DOWN='' SINCE='' IMGONLY='' LOCKED=''

MODE=${1:-}
case "$MODE" in check|run) OLD=${2:-} TARGET=${3:-} ;; rollback|1|2|3) ;; *) MODE= ;; esac
if [ -z "$MODE" ] || { [ "$MODE" = check ] && [ -z "$OLD" ]; } || { [ "$MODE" = run ] && [ -z "$TARGET" ]; }; then
    printf 'Cách dùng: bash %s check <OLD> [<TARGET>] | run <OLD> <TARGET> | 1-3 | rollback\n' "$0" >&2; exit 2
fi
missing=
for k in CANDIDATE FP_LINE_NEW; do [ -n "${!k}" ] || missing+=" $k"; done
if [ -n "$missing" ]; then
    printf '!!!!! DỪNG: script chưa dùng được, còn hằng số để trống:%s. Chỉ có sau khi dựng và thử hộp mới. Chưa đụng gì tới prod.\n' "$missing" >&2; exit 2
fi

TS=$(date +%Y%m%d-%H%M%S)
LOG=$DEV/plans/reports/$NAME-run-$TS.log
( umask 077 && : > "$LOG" && mkdir -p "$STATE" && chmod 700 "$STATE" ) || [ "$MODE" = rollback ]   # a full disk stops no rollback
exec > >(trap '' INT TERM HUP; exec tee -a "$LOG") 2>&1
TEE=$!
export GIT_TERMINAL_PROMPT=0 GIT_OPTIONAL_LOCKS=0 CI=true

# ---------------------------------------------------------------- stops
rollback_lines() { # the commits are the ones step 0 wrote down: what was typed for this run may be another
    local up='docker compose up -d --no-deps --pull never' OLD TARGET
    OLD=$(cat "$STATE/old" 2>/dev/null || true) TARGET=$(cat "$STATE/target" 2>/dev/null || true)
    printf 'Lùi bằng script: bash %s rollback\n' "$SELF"
    if [ -z "$OLD" ] || [ -z "$TARGET" ]; then printf 'Không đọc được commit cũ trong %s nên không có dòng lùi tay: nhắn AI ngay.\n' "$STATE"; return 0; fi
    printf 'Lùi tay chỉ khi script không chạy được. Xem prod đang ở commit nào trước: git -C %s rev-parse --short=8 HEAD\n' "$PROD"
    printf 'Nếu KHÁC %s và %s (prod đã lên bản mới hơn), chỉ gõ một dòng này: cd %s && docker tag %s %s && %s app horizon scheduler\n' "${OLD:0:8}" "${TARGET:0:8}" "$PROD" "$OLD_IMAGE" "$IMAGE" "$up"
    printf 'Nếu là %s hoặc %s, gõ lần lượt:\n' "${OLD:0:8}" "${TARGET:0:8}"
    printf '  cd %s && git reset -q --hard %s && docker tag %s %s && %s app\n' "$PROD" "$OLD" "$OLD_IMAGE" "$IMAGE" "$up"
    printf '  docker stop %sscheduler; docker stop -t %s %shorizon\n' "$P" "$HORIZON_GRACE" "$P"
    printf '  %s -t 2 pgbouncer && %s -t 60 valkey && %s horizon scheduler\n' "$up" "$up" "$up"
    printf '  rm -f %s\n' "$HOLD"
}
die() { # to stderr, so a stop inside "$(…)" shows; the main shell prints the full stop once
    if [ "$BASH_SUBSHELL" -gt 0 ]; then printf '!!!!! %s\n' "$*" >&2; exit 1; fi
    trap '' INT TERM HUP; trap - ERR
    printf '\n!!!!! DỪNG (bước %s): %s\n' "$CUR" "$*" >&2
    background_up
    printf '!!!!! Chưa làm các bước sau. Nhắn AI: "xem log %s"\n' "$LOG" >&2
    if [ -n "$HALF" ] || hold_ours; then
        printf '!!!!! Prod đang đổi dở, bộ khung deploy bị chặn (%s) cho tới khi chạy xong hoặc lùi xong.\n' "$HOLD" >&2
        if [ -n "$LOCKED" ] || nobody_works; then
            background_told
            [ ! -e "$STATE/back" ] || { NEXT=rollback; printf '!!!!! Prod đang LÙI dở: các bước 1-3 và run không dùng được nữa, chỉ còn chạy lại lệnh lùi.\n' >&2; }
            rollback_lines | sed 's/^/!!!!! /' >&2
        else printf '!!!!! Có thể một lần chạy khác đang làm việc này (tmux ls): ĐỪNG gõ lệnh lùi nào, chờ nó xong hoặc nhắn AI.\n' >&2; fi
    fi
    [ -z "$HINT" ] || printf '!!!!! %s\n' "$HINT" >&2
    case "${NEXT:-$CUR}" in
        -|check) ;;
        0) printf '!!!!! Khi AI bảo chạy lại: bash %s run %s %s\n' "$SELF" "${OLD:-<OLD>}" "${TARGET:-<TARGET>}" >&2 ;;
        *) printf '!!!!! Khi AI bảo chạy tiếp: bash %s %s\n' "$SELF" "${NEXT:-$CUR}" >&2 ;;
    esac
    exit 1
}
expect() { if [ "$2" = "$3" ]; then printf 'OK   %s = %s\n' "$1" "$2"; else die "$1: được '$2', cần '$3'"; fi; }
note() { printf '     %s\n' "$*"; }
need() { [ -s "$STATE/$1" ] || { NEXT=$2; die "thiếu $STATE/$1 (bước $2 chưa chạy xong)"; }; }

# ---------------------------------------------------------------- prod access
compose() { ( cd "$PROD" && docker compose "$@" ); }   # project bsweb-prod (COMPOSE_FILE comes from prod's .env)
up() { compose up -d --no-deps --pull never "$@"; }
rt() { docker run --rm --pull never --network none --memory 1g "$@"; }   # throwaway container: no network, no mount
tag_id() { docker image inspect -f '{{.Id}}' "$1" 2>/dev/null || true; }
ctr() { docker inspect -f '{{.Image}} {{.State.Running}}' "$P$1" 2>/dev/null || true; }   # empty: no such container
runs() { [ "$(ctr "$1")" = "$2 true" ]; }   # runs <service> <image id>
started() { docker inspect -f '{{.Name}} {{.Id}} {{.State.StartedAt}}' "${P}pg" "$(compose ps -q caddy)"; }
inside() { timeout -k 2 "$1" docker exec "${@:2}"; }   # inside <seconds> <docker exec arguments>: one that hangs must not hold up a stop
vk() { inside 5 "${P}valkey" valkey-cli "$@" | tr -d '\r'; }
vk_info() { vk INFO "$1" | awk -F: -v k="$2" '$1 == k {print $2}'; }   # vk_info <section> <field>
dbsize() { vk INFO keyspace | sed -n 's/^db[0-9]*:keys=\([0-9]*\),.*/\1/p' | awk '{n += $1} END {print n + 0}'; }
pgb_query() { # a query through the pool, as the app's role. It is a prepared statement that finds itself under the name
    # PgBouncer gives it: "prepared true" only while PgBouncer keeps prepared statements (max_prepared_statements)
    inside 5 -i "${P}pgbouncer" sh -c 'PGPASSWORD=$DB_PASSWORD PGCONNECT_TIMEOUT=2 psql -h 127.0.0.1 -p "$LISTEN_PORT" -U "$DB_USER" -d "$DB_NAME" -XqtA -v ON_ERROR_STOP=1' <<'SQL'
BEGIN;
SELECT 'prepared ' || (count(*) > 0) FROM pg_prepared_statements WHERE name LIKE $1 \parse s
\bind_named s 'PGBOUNCER%' \g
COMMIT;
SQL
}
pgb_ini() { inside 15 "${P}pgbouncer" grep -vE '^[[:space:]]*(#|$)' /etc/pgbouncer/pgbouncer.ini; }   # holds no password
backends_answer() { # asked twice: one slow answer on a busy server is no dead one
    for _ in 1 2; do ! { [ "$(pgb_query 2>&1 || true)" = 'prepared true' ] && [ "$(vk PING 2>&1 || true)" = PONG ]; } || return 0; done
    return 1
}
wait_for() { # wait_for <what> <wanted> <command…>: by the clock, for a try that gets no answer takes seconds itself
    local x='' end=$((SECONDS + BACK_WAIT))
    while [ "$SECONDS" -lt "$end" ]; do x=$("${@:3}" 2>&1 || true); [ "$x" != "$2" ] || { echo "OK   $1: $x"; return 0; }; sleep 0.5; done
    die "$1 không trả lời đúng sau $BACK_WAIT giây (nhận '$(tail -n 1 <<<"$x")', cần '$2')"
}

# ---------------------------------------------------------------- lock and hold file
take_lock() { # held until this script ends
    [ -z "$LOCKED" ] || return 0
    exec 9> "$LOCKFILE"
    flock -n 9 || die "một lần deploy khác đang chạy (khóa $LOCKFILE); lần gõ này chưa đổi gì"
    LOCKED=1
}
nobody_works() { ( exec 8>> "$LOCKFILE" && flock -n 8 ) 2>/dev/null; }   # looks only: the lock is free again at once
hours_ok() { # nothing begins into the backups and the daily jobs
    local r now
    now=$((10#$(TZ=Asia/Ho_Chi_Minh date +%H%M)))
    for r in "${CLOSED[@]}"; do
        [ "$now" -ge $((10#${r%-*})) ] && [ "$now" -lt $((10#${r#*-})) ] || continue
        NEXT=0   # step 0 will be too old by then
        die "bây giờ là giờ sao lưu và việc hằng ngày (${r/-/ tới }, giờ Việt Nam): lần gõ này chưa đổi gì. Chạy lại sau giờ đó"
    done
}
background_told() { # a run that was killed outright, or a reboot, has started nothing again
    local s
    for s in horizon scheduler; do
        [[ "$(ctr "$s")" == *' true' ]] || printf '!!!!! %s đang KHÔNG chạy (máy khởi động lại cũng không tự bật): thư, việc xếp hàng hoặc lịch chạy nền dừng cho tới khi lùi hoặc chạy tiếp.\n' "$P$s" >&2
    done
}
hold_ours() { [ -e "$HOLD" ] && grep -q "^$HOLD_MARK " "$HOLD"; }
hold_free() { [ ! -e "$HOLD" ] || hold_ours || die "bộ khung deploy đang bị một việc khác chặn ($HOLD): $(head -c 300 "$HOLD"). Chưa đổi gì; nhắn AI"; }
hold_on() { # from here a stop leaves prod half changed
    HALF=1
    [ ! -e "$HOLD" ] || return 0
    printf '%s còn dở từ %s. Gỡ bằng cách lùi: bash %s rollback (hoặc chạy tiếp bước đang dở: nhắn AI). Thư và việc nền có thể đang dừng\n' "$HOLD_MARK" "$(date '+%F %T')" "$SELF" > "$HOLD.tmp" \
        && mv -f "$HOLD.tmp" "$HOLD" && sync "$HOLD"
}
hold_off() { HALF=; ! hold_ours || rm -f "$HOLD"; rm -f "$STATE/back"; }

# ---------------------------------------------------------------- background work: Horizon and the scheduler
quiet_second() { # the scheduler starts its commands at second 0 and most end within a few: none is cut off here
    local s w=0
    s=$((10#$(date +%S)))
    if [ "$s" -lt 8 ]; then w=$((8 - s)); elif [ "$s" -gt 40 ]; then w=$((68 - s)); fi
    [ "$w" = 0 ] || { echo "Chờ $w giây để lịch chạy nền của phút này xong"; sleep "$w"; }
}
stop_ctr() { [ -z "$(ctr "$1")" ] || docker stop -t "$2" "$P$1"; }   # stop_ctr <service> <seconds>
background_down() { # the scheduler, then Horizon, its workers ending the jobs they are in first
    local s grace=10   # without its backends no job can end well: do not wait for one
    if backends_answer; then quiet_second; grace=$HORIZON_GRACE; fi
    SINCE=$(date +%H:%M)
    echo "Dừng lịch chạy nền và việc nền (Horizon): chờ việc đang chạy xong, tối đa $grace giây"
    DOWN=scheduler
    stop_ctr scheduler 10
    DOWN='horizon scheduler' s=$SECONDS
    stop_ctr horizon "$grace"
    [ $((SECONDS - s)) -lt "$grace" ] || note "Có việc nền chạy quá $grace giây nên bị cắt giữa chừng: 10 phút nữa nhắn AI xem bảng failed_jobs"
}
background_up() { # after a stop in between: start again what was stopped. Without PgBouncer or Valkey every job would fail for good,
    # so then both stay down, which is said
    local s down=$DOWN
    [ -n "$down" ] || return 0
    DOWN=
    if ! backends_answer; then
        printf '!!!!! PgBouncer hoặc Valkey chưa trả lời: việc nền (thư, việc xếp hàng) và lịch chạy nền đang DỪNG, kể cả sau khi máy khởi động lại, cho tới khi lùi hoặc chạy tiếp.\n' >&2
        return 0
    fi
    printf '!!!!! Bật lại %s (chờ việc nền đang chạy xong, tối đa %s giây)...\n' "$down" "$HORIZON_GRACE" >&2
    for s in $down; do start_again "$P$s" || printf '!!!!! %s đang dừng và chưa bật lại được: nhắn AI ngay.\n' "$P$s" >&2; done
}
start_again() { # start_again <container>. The stop comes first once more: one cut off by Ctrl-C goes on inside Docker, and a start
    # meanwhile finds the container running and does nothing. This stop can be cut off too, so the start waits until the container
    # is down
    local r=
    docker stop -t "$HORIZON_GRACE" "$1" >/dev/null 2>&1 || true
    for _ in $(seq 1 $((HORIZON_GRACE + 10))); do
        r=$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null || true)
        [ "$r" = true ] || break
        sleep 1 || true
    done
    [ "$r" != true ] || printf '!!!!! %s chưa dừng hẳn, có thể dừng sau lệnh bật dưới đây: xem docker ps, không thấy nó thì chạy docker start %s\n' "$1" "$1" >&2
    for _ in 1 2 3; do ! docker start "$1" >/dev/null 2>&1 || return 0; sleep 1 || true; done
    return 1
}

# ---------------------------------------------------------------- the pieces: each is left alone when it already runs that image
keys_ok() { # what put_backends counted before the swap, also in a run cut off before it could compare. Looked at once
    local k n age
    [ -s "$STATE/keys" ] || return 0
    k=$(cat "$STATE/keys") age=$(( $(date +%s) - $(stat -c %Y "$STATE/keys") )) n=$(dbsize)
    rm -f "$STATE/keys" || true
    if [ "$n" -gt 0 ] && [ "$n" -ge $(( k - k / 10 - 20 )) ]; then echo "OK   số khóa Valkey: trước $k, sau $n"
    elif [ "$n" -gt 0 ] && [ "$age" -gt 600 ]; then echo "LƯU Ý số khóa Valkey từ $k còn $n sau $((age / 60)) phút: khóa hết hạn trong lúc đó cũng làm giảm. Nhắn AI xem"
    else die "số khóa Valkey từ $k còn $n: có thể mất dữ liệu. Nhắn AI (bản sao: $(cat "$STATE/copy" || true))"; fi
}
put_backends() { # put_backends <PgBouncer image id> <Valkey image id>; Horizon and the scheduler are down
    local k
    # -t 2: PgBouncer waits for its clients on SIGTERM and Octane workers never leave
    runs pgbouncer "$1" || up -t 2 pgbouncer
    wait_for "PgBouncer, truy vấn thật có chuẩn bị sẵn" 'prepared true' pgb_query
    if ! runs valkey "$2"; then
        k=$(dbsize) || { sleep 1; k=$(dbsize); } || k=0   # 0: an earlier run was cut off here, with nothing left to count but its own note
        [ "$k" = 0 ] || printf '%s\n' "$k" > "$STATE/keys" || true
        [ -s "$STATE/keys" ] || echo "LƯU Ý không đếm được số khóa của Valkey trước khi đổi: lần này không so được dữ liệu trước và sau"
        up -t 60 valkey
    fi
    wait_for Valkey PONG vk PING
    keys_ok
    expect "PgBouncer (hộp | đang chạy)" "$(ctr pgbouncer)" "$1 true"
    expect "Valkey (hộp | đang chạy)" "$(ctr valkey)" "$2 true"
}
put_apps() { # put_apps <image id> <service…>; bsweb/app:prod names that image already
    local s off=
    for s in "${@:2}"; do runs "$s" "$1" || off=1; done
    [ -z "$off" ] || up --force-recreate "${@:2}"
    for s in "${@:2}"; do expect "$s (hộp | đang chạy)" "$(ctr "$s")" "$1 true"; done
}
wait_edge() { # wait_edge <date +%s%N> <since when, in words>: until the home page answers 200 through the edge. By the clock: a page
    # that never answers takes 10 s a try
    local n='' end=$((SECONDS + EDGE_WAIT))
    while [ "$SECONDS" -lt "$end" ]; do
        n=$(status "https://$HOST/" 10)
        if [ "$n" = 200 ]; then echo "OK   trang chủ trả 200 qua Caddy sau $(( ($(date +%s%N) - $1) / 1000000 )) ms kể từ $2"; return 0; fi
        sleep 0.5
    done
    die "trang chủ chưa trả 200 sau $EDGE_WAIT giây (lần cuối: $n)"
}

# ---------------------------------------------------------------- checks
status() { # status <url> [seconds]: the HTTP code; the added query skips the edge cache
    local q='?'
    [[ "$1" != *\?* ]] || q='&'
    curl -s -o /dev/null -m "${2:-15}" -w '%{http_code}' "$1${q}v=$(date +%s%N)" || true
}
pages_ok() { # every page answers as in step 0
    local p want n
    while read -r p want; do
        for _ in 1 2 3 4 5 6; do n=$(status "$p"); [ "$n" != "$want" ] || break; sleep 5; done
        expect "trang $p (như trước khi đổi)" "$n" "$want"
    done < "$STATE/pages-before"
}
NO_CSRF=$(printf '' | sha256sum | cut -c1-16)
csrf() { # csrf <cookie jar>: a hash of the login page's session token (the session lives in Valkey)
    local x=$NO_CSRF
    for _ in 1 2 3 4 5 6; do
        x=$(curl -s -m 15 -c "$1" -b "$1" "https://$HOST/admin/login?v=$(date +%s%N)" | grep -oE 'data-csrf="[A-Za-z0-9]{30,}"' | head -n 1 | tr -d '\n' | sha256sum | cut -c1-16 || true)
        [ "$x" = "$NO_CSRF" ] || break
        sleep 3
    done
    printf '%s\n' "$x"
}
horizon_ok() {
    local x='' end=$((SECONDS + 60))
    while [ "$SECONDS" -lt "$end" ]; do
        x=$(inside 15 "${P}horizon" php artisan horizon:status 2>&1 || true)
        if grep -qi 'is running' <<<"$x"; then echo "OK   Horizon đang chạy"; return 0; fi
        sleep 2
    done
    die "Horizon chưa chạy sau 60 giây: $(tail -n 1 <<<"$x")"
}
backends_ok() { # backends_ok <PgBouncer id> <version> <Valkey id> <version>
    expect "PgBouncer (hộp | đang chạy)" "$(ctr pgbouncer)" "$1 true"
    expect "phiên bản PgBouncer" "$(inside 15 "${P}pgbouncer" pgbouncer --version | sed -n 1p)" "PgBouncer $2"
    if [ -s "$STATE/pgb-ini" ]; then
        diff "$STATE/pgb-ini" <(pgb_ini) | sed 's/^/     /' || die "thiết lập PgBouncer khác trước khi đổi (ở trên)"
        echo "OK   thiết lập PgBouncer như trước khi đổi"
    fi
    expect "PgBouncer giữ truy vấn chuẩn bị sẵn" "$(pgb_ini | grep '^max_prepared_statements')" "max_prepared_statements = 200"
    expect "truy vấn thật qua PgBouncer" "$(pgb_query)" "prepared true"
    expect "Valkey (hộp | đang chạy)" "$(ctr valkey)" "$3 true"
    expect "phiên bản Valkey" "$(vk_info server valkey_version)" "$4"
    expect "Valkey: AOF bật | lần ghi cuối | đang nạp" "$(vk_info persistence aof_enabled) $(vk_info persistence aof_last_write_status) $(vk_info persistence loading)" "1 ok 0"
}
apps_ok() { # apps_ok <image id> <first line of `frankenphp version`>
    local s x
    for s in app horizon scheduler; do expect "$s (hộp | đang chạy)" "$(ctr "$s")" "$1 true"; done
    expect "FrankenPHP và PHP của app" "$(inside 15 "${P}app" frankenphp version | sed -n 1p)" "$2"
    for s in app horizon; do
        for _ in $(seq 1 60); do x=$(docker inspect -f '{{.State.Health.Status}}' "$P$s"); [ "$x" = starting ] || break; sleep 2; done
        expect "healthcheck của $s" "$x" "healthy"
    done
}
errors_since() { # errors_since <UTC time>: time and level only (a message can hold personal data)
    LC_ALL=C awk -v t="[$1" '/^\[20[0-9][0-9]-/ && substr($0, 1, 20) >= t && $3 ~ /\.(ERROR|CRITICAL|ALERT|EMERGENCY):/ {print substr($0, 2, 19) " " $3}' "$APP_LOG"
}
after_target() { [ "$1" != "$TARGET" ] && git -C "$PROD" merge-base --is-ancestor "$TARGET" "$1"; }
tree_ok() { # no hand edit in the prod checkout; once the wave has begun, its own files may be half moved by a cut-off run
    local x own=/
    x=$(git -C "$PROD" status --porcelain --no-renames --untracked-files=no | cut -c4-) || die "git status trong $PROD lỗi"
    if hold_ours; then own=$(git -C "$PROD" diff --no-renames --name-only "$OLD" "$TARGET") || die "git diff trong $PROD lỗi"; fi
    x=$(grep . <<<"$x" | grep -vxF -f <(printf '%s\n' "$own") || true)
    [ -z "$x" ] || die "cây prod có tệp sửa tay: $(tr '\n' ' ' <<<"$x"). Chưa đổi gì; nhắn AI"
}
target_ok() { # everything about OLD..TARGET that git and GitHub can say
    local x parent
    timeout 120 git -C "$DEV" fetch -q origin main || die "git fetch trong repo dev lỗi hoặc quá 2 phút"
    TARGET=$(git -C "$DEV" rev-parse --verify "$TARGET^{commit}") || die "repo dev không có commit đích"
    parent=$(git -C "$DEV" rev-parse "$TARGET^1")
    x=$(timeout 60 gh pr view "$PR" -R "$REPO" --json state,mergeCommit --jq '.state + " " + (.mergeCommit.oid // "")') || die "không đọc được PR #$PR trên GitHub (gh)"
    expect "PR #$PR (trạng thái, commit gộp)" "$x" "MERGED $TARGET"
    git -C "$DEV" merge-base --is-ancestor "$TARGET" origin/main || die "đích ${TARGET:0:8} không nằm trên origin/main"
    # a release plan pins the engine of that tree, and only an engine from this commit on obeys the hold file
    git -C "$DEV" merge-base --is-ancestor "$TARGET" HEAD || die "cây $DEV chưa tới đích ${TARGET:0:8}: đưa cây dev lên main mới rồi chạy lại"
    expect "tệp của đợt" "$(git -C "$DEV" diff --no-renames --name-only "$parent" "$TARGET" | LC_ALL=C sort | tr '\n' ' ')" "$WAVE_FILES"
    expect "$CF của prod | của đích" "$(git -C "$DEV" rev-parse "$OLD:$CF" "$TARGET:$CF" | tr '\n' ' ')" "$CF_OLD $CF_NEW "
    expect "$CTX của prod | của đích" "$(git -C "$DEV" rev-parse "$OLD:$CTX" "$TARGET:$CTX" | tr '\n' ' ')" "$FP_OLD $FP_NEW "
    expect "script đang chạy là bản trong đích" "$(git -C "$DEV" hash-object --no-filters "$SELF")" "$(git -C "$DEV" rev-parse "$TARGET:$ME")"
    git -C "$DEV" merge-base --is-ancestor "$OLD" "$parent" || die "commit prod ${OLD:0:8} không nằm trên đường tới cha ${parent:0:8} của đợt"
    x=$(bash "$DEV/scripts/deploy/deploy.sh" classify "$DEV" "$OLD" "$parent") || die "bộ khung không phân loại được các tệp từ prod tới cha của đợt"
    x=$(awk -F'\t' 'NF && $1 != "tooling"' <<<"$x")
    [ -z "$x" ] || { sed -n '1,30s/^/     /p' <<<"$x"; die "từ prod ${OLD:0:8} tới cha ${parent:0:8} của đợt còn thay đổi mà website đọc (ở trên): phát hành phần đó bằng bộ khung trước"; }
    echo "OK   từ prod ${OLD:0:8} tới cha ${parent:0:8} của đợt: chỉ tệp công cụ, bài thử, tài liệu"
    x=$(timeout 60 gh run list -R "$REPO" --workflow ci.yml --commit "$TARGET" --json event,status,conclusion) || die "không đọc được CI trên GitHub (gh)"
    x=$(jq -r 'if length > 0 and all(.status == "completed" and .conclusion == "success") and any(.event == "schedule" or .event == "workflow_dispatch") then "xanh" else "chưa" end' <<<"$x")
    expect "CI đầy đủ (schedule / workflow_dispatch) trên ${TARGET:0:8}" "$x" "xanh"
}
back_closed() { [ ! -e "$STATE/back" ] || { NEXT=rollback; die "lần lùi trước chưa xong: chỉ còn chạy lại lệnh lùi"; }; }
begin() { # begin <the mark the step before leaves> <that step>: what every step after 0 needs
    take_lock
    need target 0
    OLD=$(cat "$STATE/old") TARGET=$(cat "$STATE/target")
    hold_free
    back_closed
    [ ! -s "$STATE/done" ] || { NEXT=rollback; die "đợt này đã XONG lúc $(cat "$STATE/done"): không còn bước nào phải chạy, chỉ còn lệnh lùi"; }
    need "$1" "$2"
    hold_ours || [ "$(( $(date +%s) - $(stat -c %Y "$STATE/s0-ok") ))" -le "$MAX_AGE" ] || { NEXT=0; die "lần kiểm tra ở bước 0 đã quá 2 giờ"; }
}

# ---------------------------------------------------------------- steps
s0() {
    local x s p
    for x in docker git gh jq curl timeout flock diff sha256sum; do command -v "$x" >/dev/null || die "máy chưa có lệnh $x"; done
    if [ "$CUR" = 0 ]; then
        take_lock
        back_closed
        ! hold_ours || { NEXT=rollback; HINT="Chạy tiếp bằng 2 hoặc 3, hoặc rollback"; die "prod đang đổi dở: không làm lại từ đầu"; }
        [ ! -s "$STATE/done" ] || { NEXT=rollback; die "đợt này đã XONG lúc $(cat "$STATE/done"); không làm lại"; }
        hours_ok
        rm -f "$STATE"/s*-ok "$STATE"/t-* "$STATE/pgb-ini" "$STATE/keys"
    else
        ! nobody_works || back_closed
        note "Không chạy trong các giờ (Việt Nam, giờ phút viết liền): ${CLOSED[*]}"
    fi
    hold_free
    x=$(git -C "$PROD" rev-parse HEAD)
    OLD=$(git -C "$DEV" rev-parse --verify "$OLD^{commit}") || die "repo dev không có commit prod đã gõ"
    expect "commit prod" "$x" "$OLD"
    tree_ok
    for s in app horizon scheduler pgbouncer valkey; do
        expect "compose ở $PROD điều khiển đúng $P$s" "$(compose ps -q "$s")" "$(docker inspect -f '{{.Id}}' "$P$s")"
    done
    apps_ok "$OLD_IMAGE" "$FP_LINE_OLD"
    backends_ok "$PGB_OLD" "$PGB_OLD_VER" "$VK_OLD" "$VK_OLD_VER"
    expect "tag $IMAGE là hộp đang chạy" "$(tag_id "$IMAGE")" "$OLD_IMAGE"
    x=$(tag_id "$KEEP"); [ -z "$x" ] || expect "tag lùi $KEEP" "$x" "$OLD_IMAGE"
    expect "hộp mới đã thử $CANDIDATE_TAG" "$(tag_id "$CANDIDATE_TAG")" "$CANDIDATE"
    for x in "$PGB_NEW" "$VK_NEW"; do expect "ảnh mới có sẵn trên máy (script không tự tải)" "$(tag_id "$x")" "$x"; done
    x=$(df -Pk "$BACKUPS" | awk 'NR==2 {print int($4/1048576)}')
    [ "$x" -ge 3 ] || die "ổ đĩa còn ${x} GB (cần ít nhất 3 GB)"
    for p in / /admin/login; do expect "trang $p" "$(status "https://$HOST$p")" "200"; done
    horizon_ok
    if [ -n "$TARGET" ]; then target_ok; else echo "LƯU Ý chưa có TARGET: chưa kiểm commit đích, các tệp của đợt và CI"; fi
    [ "$CUR" = 0 ] || return 0
    # a run: the "before" picture
    timeout 120 git -C "$PROD" fetch -q origin || die "không tải được origin vào prod; chưa đổi gì"
    git -C "$PROD" cat-file -e "$TARGET^{commit}" || die "prod chưa có commit đích sau khi tải; chưa đổi gì"
    for p in "${PAGES[@]/#/https://$HOST}" "${EDGE[@]}"; do
        for _ in 1 2 3; do x=$(status "$p"); [[ "$x" == 000 || "$x" == 5?? ]] || break; sleep 2; done
        [[ "$x" != 000 && "$x" != 5?? ]] || die "trang $p đang lỗi sẵn (mã $x); chưa đổi gì"   # else step 3 would want this error back
        printf '%s %s\n' "$p" "$x"
    done > "$STATE/pages-before"
    cat "$STATE/pages-before"
    pgb_ini > "$STATE/pgb-ini"
    started > "$STATE/started"
    rm -f "$STATE/jar" "$STATE/jar2"
    x=$(csrf "$STATE/jar"); printf '%s\n' "$x" > "$STATE/csrf"
    [ "$x" != "$NO_CSRF" ] || die "không đọc được mã phiên ở trang đăng nhập"
    expect "phiên thử: mã giữ nguyên giữa hai lần mở" "$(csrf "$STATE/jar")" "$x"
    [ "$(csrf "$STATE/jar2")" != "$x" ] || die "hai phiên khác nhau cho cùng một mã: phép thử phiên không có nghĩa"
    x=$(errors_since "$(date -u -d '10 minutes ago' '+%F %T')") || die "không đọc được log lỗi $APP_LOG"
    note "lỗi trong log app 10 phút qua (mức thường): $(grep -c . <<<"$x" || true)"
    printf '%s\n' "$OLD" > "$STATE/old"
    printf '%s\n' "$TARGET" > "$STATE/target"
}
s1() { # prepare while the old stack serves: nothing running, the checkout or bsweb/app:prod moves
    local d a f x
    begin s0-ok 0
    ! hold_ours || { NEXT=2; die "prod đang đổi dở: bước 1 chỉ chạy trước khi đổi"; }
    hours_ok
    expect "hộp mới chạy được trên máy này" "$(rt "$CANDIDATE" frankenphp version | sed -n 1p)" "$FP_LINE_NEW"
    expect "PgBouncer mới chạy được trên máy này" "$(rt --entrypoint pgbouncer "$PGB_NEW" --version | sed -n 1p)" "PgBouncer $PGB_NEW_VER"
    x=$(rt --entrypoint valkey-server "$VK_NEW" --version)
    [[ "$x" == *" v=$VK_NEW_VER "* ]] || die "Valkey mới không chạy được hoặc sai phiên bản: $x"
    echo "OK   Valkey mới chạy được trên máy này: $VK_NEW_VER"
    # a copy of Valkey's data while the old version serves, with no rewrite of its files meanwhile
    d=$BACKUPS/prod-valkey-$TS
    ( umask 077 && mkdir -p "$d" )
    x=$((SECONDS + 60)); while [ "$SECONDS" -lt "$x" ]; do [ "$(vk_info persistence aof_rewrite_in_progress)" != 0 ] || break; sleep 1; done
    a=$(inside 15 "${P}valkey" sh -c 'cat /data/appendonlydir/*.manifest')
    docker cp "${P}valkey:/data/." "$d/" >/dev/null
    chmod -R go= "$d"
    expect "danh sách tệp AOF của Valkey không đổi trong lúc sao" "$(inside 15 "${P}valkey" sh -c 'cat /data/appendonlydir/*.manifest')" "$a"
    x=$(awk '$1 == "file" {print $2}' <<<"$a")
    [ -n "$x" ] || die "không đọc được danh sách tệp AOF của Valkey"
    while read -r f; do [ -f "$d/appendonlydir/$f" ] || die "bản sao thiếu tệp AOF $f"; done <<<"$x"
    printf '%s\n' "$d" > "$STATE/copy"
    echo "OK   bản sao dữ liệu Valkey: $d ($(du -sh "$d" | cut -f1)); xóa sau khi bản mới chạy ổn một ngày"
    docker tag "$OLD_IMAGE" "$KEEP"
    expect "tag lùi $KEEP" "$(tag_id "$KEEP")" "$OLD_IMAGE"
}
s2() { # the switch
    local head x s t off=
    begin s1-ok 1
    hold_ours || hours_ok   # half changed is worse than the hour
    head=$(git -C "$PROD" rev-parse HEAD)
    [ "$head" = "$OLD" ] || { hold_ours && [ "$head" = "$TARGET" ]; } || die "prod ở commit lạ $head"
    tree_ok
    expect "hộp mới đã thử $CANDIDATE_TAG" "$(tag_id "$CANDIDATE_TAG")" "$CANDIDATE"
    hold_on
    HINT="Chưa container nào đổi ở lần chạy này."
    # reset, not merge: it also completes a move that was cut off. Nothing in OLD..TARGET is read by the app
    git -C "$PROD" reset -q --hard "$TARGET"
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"
    x=$(compose config --images pgbouncer valkey)
    [[ "$x" == *"@$PGB_NEW"* && "$x" == *"@$VK_NEW"* ]] || die "compose ở prod không đọc ra ảnh mới: $x"
    [ -s "$STATE/t-down" ] || date -u '+%F %T' > "$STATE/t-down"
    t=$(date +%s%N)
    runs pgbouncer "$PGB_NEW" && runs valkey "$VK_NEW" || off=1
    for s in app horizon scheduler; do runs "$s" "$CANDIDATE" || off=1; done
    if [ -n "$off" ]; then   # empty: an earlier run switched everything and stopped after it
        background_down
        HINT="Website có thể đang lỗi. Lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"
        t=$(date +%s%N)
        put_backends "$PGB_NEW" "$VK_NEW"
        docker tag "$CANDIDATE" "$IMAGE"
        put_apps "$CANDIDATE" app horizon scheduler
        note "Việc nền và lịch chạy nền dừng từ $SINCE tới $(date +%H:%M:%S): việc hẹn vào đầu phút ở giữa không chạy (việc mỗi giờ hay mỗi ngày thì nhắn AI xem)"
        DOWN=
    fi
    HINT="Website có thể đang lỗi. Lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"
    wait_edge "$t" "lúc bắt đầu đổi"
    date -u '+%F %T' > "$STATE/t-up"
}
s3() { # smoke
    local x t s
    begin s2-ok 2
    HALF=1
    HINT="Nếu website đang lỗi trang (mở thử https://$HOST/): lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"
    expect "tag $IMAGE" "$(tag_id "$IMAGE")" "$CANDIDATE"
    apps_ok "$CANDIDATE" "$FP_LINE_NEW"
    backends_ok "$PGB_NEW" "$PGB_NEW_VER" "$VK_NEW" "$VK_NEW_VER"
    # the machine's Docker gives every container an init already: this only proves that compose asks for it now
    expect "scheduler được tạo với init của compose" "$(docker inspect -f '{{.HostConfig.Init}}' "${P}scheduler")" "true"
    sleep 20   # horizon:status would read the stopped master's records in Valkey for about 15 s
    horizon_ok
    pages_ok
    x=$(csrf "$STATE/jar")
    if [ "$(( $(date +%s) - $(stat -c %Y "$STATE/csrf") ))" -gt 6600 ]; then echo "LƯU Ý phiên thử đã quá 110 phút: không kết luận được"
    else expect "phiên đăng nhập thử còn nguyên qua lúc đổi Valkey" "$x" "$(cat "$STATE/csrf")"; fi
    for x in app horizon scheduler; do   # a recreate re-reads .env: still no app process holds the superuser password
        expect "$x: mật khẩu superuser trong env/.env" "$(inside 15 "$P$x" sh -c 'echo "env=${DB_ADMIN_PASSWORD:+SET} dotenv-lines=$(grep -c "^DB_ADMIN_PASSWORD=." /app/.env)"' || true)" "env= dotenv-lines=0"
    done
    x=$(started)
    expect "PostgreSQL và Caddy: cùng container như trước" "$(cut -d' ' -f1,2 <<<"$x")" "$(cut -d' ' -f1,2 "$STATE/started")"
    if [ "$x" = "$(cat "$STATE/started")" ]; then echo "OK   PostgreSQL và Caddy không khởi động lại"
    else echo "LƯU Ý PostgreSQL hoặc Caddy đã khởi động lại từ bước 0; đợt này không làm việc đó (máy vừa khởi động lại?). Nhắn AI xem"; fi
    for s in app horizon scheduler pgbouncer valkey; do
        t=$(docker inspect -f '{{.RestartCount}}' "$P$s")
        if [ "$t" != 0 ] && [ "$x" != "$(cat "$STATE/started")" ]; then echo "LƯU Ý $s tự khởi động lại $t lần từ khi tạo, có thể vì máy vừa khởi động lại. Nhắn AI xem"
        else expect "$s tự khởi động lại từ khi tạo (lần)" "$t" "0"; fi
    done
    # printed, not a stop, as in the engine: a visitor's bad request can log an error too
    t=$(cat "$STATE/t-up")
    x=$(errors_since "$(cat "$STATE/t-down")") || die "không đọc được log lỗi $APP_LOG"
    note "lỗi trong log app trong lúc đổi: $(awk -v t="$t" 'NF && substr($0, 1, 19) < t' <<<"$x" | grep -c . || true)"
    note "lỗi trong log app từ khi app mới chạy (khác 0: AI đọc log trước khi coi là xong): $(awk -v t="$t" 'NF && substr($0, 1, 19) >= t' <<<"$x" | grep -c . || true)"
    tail -n 8 <<<"$x" | sed 's/^/       /'
    HINT=
    hold_off
    date '+%F %T' > "$STATE/done"
}
git_back() { # to TARGET first: it takes in files a cut-off move left untracked, and the second reset then removes them
    git -C "$PROD" reset -q --hard "$TARGET" && git -C "$PROD" reset -q --hard "$OLD" && [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ]
}
rollback() { # each piece that is not on its old image, the website first
    local head x t gitbad='' data=''
    take_lock
    need target 0
    OLD=$(cat "$STATE/old") TARGET=$(cat "$STATE/target")
    hold_free
    head=$(git -C "$PROD" rev-parse HEAD)
    if after_target "$head"; then IMGONLY=1
    else [ "$head" = "$OLD" ] || [ "$head" = "$TARGET" ] || die "prod ở commit lạ $head. Chưa lùi gì; nhắn AI"; tree_ok; fi
    for x in "$OLD_IMAGE" "$PGB_OLD" "$VK_OLD"; do expect "ảnh cũ còn trên máy" "$(tag_id "$x")" "$x"; done
    x=$(tag_id "$IMAGE")
    [ -z "$x" ] || [ "$x" = "$OLD_IMAGE" ] || [ "$x" = "$CANDIDATE" ] || die "tag $IMAGE là hộp lạ $x. Chưa lùi gì; nhắn AI"
    hold_on || echo "LƯU Ý không ghi được tệp chặn bộ khung $HOLD (đĩa đầy?): vẫn lùi; ĐỪNG phát hành bản nào cho tới khi lùi XONG"
    HINT="Lùi chưa xong; website có thể đang lỗi. Chạy lại ngay: bash $SELF rollback ; dừng lần nữa thì nhắn AI ngay"
    if [ ! -e "$STATE/back" ]; then   # a count from the way forward is told, not compared: the way back makes its own
        [ ! -s "$STATE/keys" ] || echo "LƯU Ý trước khi đổi, Valkey có $(cat "$STATE/keys" || true) khóa; lần lùi này so với số khóa lúc bắt đầu lùi. Nhắn AI so lại hai số"
        rm -f "$STATE/keys" || true
    fi
    touch "$STATE/back" || true   # first: from here no step but this one can go on
    rm -f "$STATE/done" "$STATE"/s*-ok "$STATE"/t-* || true
    # the checkout before any compose call, so every container is made from OLD's compose file. A git that cannot write does
    # not hold the website back: the app image goes back all the same, then the stop
    [ -n "$IMGONLY" ] || git_back || gitbad=1
    docker tag "$OLD_IMAGE" "$IMAGE"
    t=$(date +%s%N)
    put_apps "$OLD_IMAGE" app
    [ -n "$IMGONLY$gitbad" ] || { runs pgbouncer "$PGB_OLD" && runs valkey "$VK_OLD"; } || data=1
    if [ -n "$data" ] || ! runs horizon "$OLD_IMAGE" || ! runs scheduler "$OLD_IMAGE"; then
        background_down
        [ -z "$data" ] || put_backends "$PGB_OLD" "$VK_OLD"
        put_apps "$OLD_IMAGE" horizon scheduler
        DOWN=
    fi
    wait_edge "$t" "lúc bắt đầu lùi (tính cả lúc chờ việc nền dừng, website có thể đã chạy lại sớm hơn)"
    [ -z "$gitbad" ] || die "app, horizon, scheduler đã chạy hộp cũ; cây code trong prod chưa về ${OLD:0:8} (lỗi của git ở trên; đĩa đầy hoặc khóa git còn đó, ĐỪNG tự xóa khóa) nên PgBouncer và Valkey chưa lùi"
    apps_ok "$OLD_IMAGE" "$FP_LINE_OLD"
    if [ -n "$IMGONLY" ]; then echo "LƯU Ý prod đã ở ${head:0:8}, sau đích: chỉ lùi hộp app; code, PgBouncer và Valkey giữ nguyên"
    else keys_ok; backends_ok "$PGB_OLD" "$PGB_OLD_VER" "$VK_OLD" "$VK_OLD_VER"; fi
    hold_off   # nothing is left half changed; a page that fails below must not keep the engine held
    HINT=
    sleep 20   # as in step 3
    horizon_ok
    [ -n "$IMGONLY" ] || pages_ok   # a later release may answer otherwise than step 0 saw
}

end() { # let tee write the last lines, then go. A stop inside `… > file` leaves bash's saved copy of the log pipe open (fd 10 and
    # up): while it is open tee never ends, and this script would hang with the deploy lock in its hand
    local fd
    trap '' INT TERM HUP
    background_up
    for fd in {10..19}; do exec {fd}>&-; done
    exec >&- 2>&-
    wait "$TEE" || true
}
trap end EXIT   # also an exit that skips die
trap 'die "lệnh ở dòng $LINENO lỗi (mã $?)"' ERR
trap 'die "bị ngắt bằng Ctrl-C (INT)"' INT
trap 'die "bị dừng từ bên ngoài (TERM)"' TERM
trap 'die "cửa sổ hoặc phiên tmux bị đóng (HUP)"' HUP
echo "Log: $LOG   Chế độ: $MODE   (PgBouncer $PGB_OLD_VER -> $PGB_NEW_VER, Valkey $VK_OLD_VER -> $VK_NEW_VER, FrankenPHP 1.13.6 -> 1.14.3)"
case "$MODE" in
    check)
        CUR=check; s0
        trap - ERR INT TERM HUP
        printf '\n===== XONG kiểm tra: CHƯA đổi gì trên prod. Gốc %s, đích %s. Log %s =====\n' "${OLD:0:8}" "${TARGET:0:8}" "$LOG"; exit 0 ;;
    rollback)
        CUR=rollback; printf '\n===== Lùi về bản cũ =====\n'; rollback
        trap - ERR INT TERM HUP
        printf '\n===== XONG: prod đã lùi%s. Nhắn AI: "đã lùi, xem log %s" =====\n' "$([ -n "$IMGONLY" ] && echo ' RIÊNG hộp app' || echo '. Main vẫn có đợt này: bản phát hành tới sẽ dừng ở tệp compose và docker')" "$LOG"; exit 0 ;;
    run) CUR=0 ;;
    *) CUR=$MODE ;;
esac
for s in 0 1 2 3; do
    [ "$s" -ge "$CUR" ] || continue
    CUR=$s; printf '\n===== Bước %s =====\n' "$s"
    "s$s"
    date '+%F %T' > "$STATE/s$s-ok"
done
trap - ERR INT TERM HUP
printf '\n===== XONG: prod ở %s, PgBouncer %s, Valkey %s, %s. Nhắn AI: "xong đợt nâng máy chủ, xem log %s" =====\n' "${TARGET:0:8}" "$PGB_NEW_VER" "$VK_NEW_VER" "${FP_LINE_NEW%% Caddy*}" "$LOG"
printf 'Giữ tag %s và ảnh cũ của PgBouncer, Valkey ít nhất một ngày để lùi; bản sao dữ liệu Valkey: %s\n' "$KEEP" "$(cat "$STATE/copy")"
rollback_lines
