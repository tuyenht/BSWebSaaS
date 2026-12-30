#!/usr/bin/env bash
# The server's limits on prod, 30/12/2026: a memory ceiling for Valkey (docker-compose.prod.yml) and a size limit per request at
# the gateway (docker/caddy/Caddyfile). The deploy engine stops on both paths (class `server`), so this one-off script carries
# them and moves the prod checkout to TARGET; the next engine release starts from that commit as OLD.
#  - OLD    = the commit prod runs now (argument; must equal prod's HEAD).
#  - TARGET = a commit on main with a green full CI run (argument). OLD..TARGET changes the two files, whose contents are the
#             ones tested, and otherwise only paths the engine calls `tooling`.
# Usage (the owner, or the AI with the owner's permission; a quiet hour; steps 0-1 refuse to begin in the hours of CLOSED below):
#     bash <this script> check <OLD sha> <TARGET sha>     # changes nothing on prod
#     tmux new-session -d -s limits 'bash <this script> run <OLD sha> <TARGET sha>; exec bash'      # then: tmux attach -t limits
#     bash <this script> 2                                # resume at a step after a stop (1-3)
#     bash <this script> rollback
# Steps: 0 checks + the "before" picture · 1 the checkout, then Valkey · 2 Caddy · 3 smoke.
#  - Valkey is recreated, not only told the new values while it runs: values given to a running server are gone at its next
#    restart, without a word, and compose would still recreate it at some later, unchosen moment. The price is a few seconds in
#    which the app answers errors; the script prints them. Horizon and the scheduler are down around it: a job that loses its
#    queue half-way is mostly tried once. The image and the volume stay the same, so the data is read back from its log.
#  - Caddy is recreated, not reloaded: the file is mounted by itself, so the running container still sees the old one.
#  - A recreate that was cut off leaves a container that was made and never started; compose, finding it at the next try, may start
#    nothing and report no error. So what such a cut left is removed before each recreate: it never ran and holds no data.
# A stop in between starts Horizon and the scheduler again when Valkey answers, and says so when it does not.
# From just before the checkout moves until XONG or a finished rollback a hold file stops the deploy engine.
# No other container restarts. No secret is printed and no dotenv file is read by this script (compose reads its own).
set -Eeuo pipefail

CF=docker-compose.prod.yml
GF=docker/caddy/Caddyfile
ME=scripts/deploy/server-limits-prod-261230.sh
CF_NEW=bbee7d18057cdab12ae877c2517fad12beb239e0   # blob of the tested compose file
GF_NEW=f2bb178b163e8012ddeb01d11f93ab8d26df8fe6   # blob of the tested Caddyfile
# running | memory | memory with swap | command, as Docker keeps them
VK_CTR_OLD='true 0 0 ["valkey-server","--save","60","1","--appendonly","yes"]'
VK_CTR_NEW='true 1610612736 1610612736 ["valkey-server","--save","60","1","--appendonly","yes","--maxmemory","512mb","--maxmemory-policy","noeviction"]'
VK_MAX_NEW=536870912
VK_USED_MAX=134217728   # a quarter of the ceiling: with more than this in use the ceiling needs another look first
PROD=/opt/bswebsaas/prod
DEV=/opt/bswebsaas/dev
RUNS=$DEV/plans/reports/deploy-runs
LOCKFILE=$RUNS/.lock   # the deploy engine's lock
HOLD=$RUNS/.hold       # while this file is there the deploy engine runs nothing, its rollback included
HOLD_MARK='Đợt giới hạn máy chủ 30/12'
APP_LOG=$PROD/storage/logs/laravel.log   # times in UTC
REPO=tuyenht/BSWebSaaS
HOST=ckanvinh.vn
EDGE=("https://$HOST/admin/login" https://website.baoson.net/login)   # never cached: one page per app host block, both need Valkey
# as in the latest release file; each answers after the change as it did before, whatever the answer is
PAGES=(/ /gioi-thieu /nha-xuong-may-moc /chung-chi-thanh-tuu /san-pham /jig-kiem-tap-lo-vf7 /du-an /tin-tuc /khanh-thanh-nha-may-so-3 /doi-tac /lien-he /cam-on /chinh-sach-bao-mat /nang-luc /ho-so-nang-luc /thiet-ke-lap-trinh /tuyen-dung /vi/lien-he /en /sitemap.xml /robots.txt '/tim-kiem?q=jig' '/tim-kiem/goi-y?q=jig' /khong-co-trang-nay /admin /admin/login /admin/forgot-password /admin/session/state '/admin/locale?set=vi')
P=bsweb_prod_
CADDY=bsweb-prod-caddy-1
PROJECT=bsweb-prod   # compose's name for the prod stack, a label on each of its containers
HORIZON_GRACE=100   # as the engine: above every job's own limit but that of an AI step
MAX_AGE=7200        # step 0's picture is trusted for 2 hours
EDGE_WAIT=90        # seconds the website may take to answer after a switch
BACK_WAIT=30        # the same for Valkey itself
CLOSED=(0125-0155 0300-0715 0750-0845 0925-1105)   # VN time: backups and daily jobs, each from about 10 minutes before
SELF=$(readlink -f "$0")
NAME=$(basename "$SELF" .sh)
STATE=$DEV/plans/reports/$NAME-state
OLD='' TARGET='' CUR=- NEXT='' HINT='' HALF='' DOWN='' LOCKED=''

MODE=${1:-}
case "$MODE" in check|run) OLD=${2:-} TARGET=${3:-}; [ -n "$TARGET" ] || MODE= ;; rollback|1|2|3) ;; *) MODE= ;; esac
if [ -z "$MODE" ]; then printf 'Cách dùng: bash %s check <OLD> <TARGET> | run <OLD> <TARGET> | 1-3 | rollback\n' "$0" >&2; exit 2; fi

TS=$(date +%Y%m%d-%H%M%S)
LOG=$DEV/plans/reports/$NAME-run-$TS.log
( umask 077 && : > "$LOG" && mkdir -p "$STATE" && chmod 700 "$STATE" ) || [ "$MODE" = rollback ]   # a full disk stops no rollback
exec > >(trap '' INT TERM HUP; exec tee -a "$LOG") 2>&1
TEE=$!
export GIT_TERMINAL_PROMPT=0 GIT_OPTIONAL_LOCKS=0 CI=true

# ---------------------------------------------------------------- stops
rollback_script() { printf 'Lùi bằng script: bash %s rollback\n' "$SELF"; }
rollback_lines() { # the commit is the one step 0 wrote down: what was typed for this run may be another.
    # Each line that changes something looks at prod's commit first: a log is read again long after, when prod has moved on
    local up='docker compose up -d --no-deps --pull never' old target at
    local left="docker ps -aq --filter label=com.docker.compose.project=$PROJECT --filter status=created --filter label=com.docker.compose.service"
    old=$(cat "$STATE/old" 2>/dev/null || true) target=$(cat "$STATE/target" 2>/dev/null || true)
    rollback_script
    if [ -z "$old" ] || [ -z "$target" ]; then printf 'Không đọc được commit cũ trong %s nên không có dòng lùi tay: nhắn AI ngay.\n' "$STATE"; return 0; fi
    at="cd $PROD && git rev-parse HEAD | grep -qxE '$old|$target'"   # target too: the containers must come back even when git cannot write
    printf 'Lùi tay chỉ khi script không chạy được, gõ lần lượt (prod đã lên bản mới hơn thì các dòng này không đổi gì đang chạy). Có dòng nào báo lỗi thì gõ tiếp các dòng sau nhưng KHÔNG gõ dòng cuối (dòng gỡ chặn), rồi nhắn AI:\n'
    printf '  %s=caddy | xargs -r docker rm\n' "$left"   # as leftover() below
    printf '  %s && { git reset -q --hard %s && %s -t 5 --force-recreate caddy || %s caddy; }\n' "$at" "$old" "$up" "$up"
    printf '  %s && { docker stop %sscheduler; docker stop -t %s %shorizon; }\n' "$at" "$P" "$HORIZON_GRACE" "$P"
    printf '  %s=valkey | xargs -r docker rm\n' "$left"
    printf '  %s && { %s -t 60 --force-recreate valkey || docker start %svalkey; } && docker start %shorizon %sscheduler\n' "$at" "$up" "$P" "$P" "$P"
    printf '  cd %s && [ "$(git rev-parse HEAD)" = %s ] && grep -qs "^%s " %s && rm -f %s\n' "$PROD" "$old" "$HOLD_MARK" "$HOLD" "$HOLD"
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
            rollback_lines | sed '/^  /!s/^/!!!!! /' >&2   # the lines to type stay as they are: they get copied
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
site_may_be_down() { HINT="Website có thể đang lỗi. Lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"; }
site_look_first() { HINT="Nếu website đang lỗi trang (mở thử https://$HOST/admin/login): lùi ngay, không cần chờ AI: bash $SELF rollback ; rồi nhắn AI"; }
leftover() { # leftover <service>: true when a cut-off recreate of it left a container that was made and never started, which is removed.
    # Found by compose's own labels; without -f, so Docker refuses one that runs
    local ids
    ids=$(docker ps -aq --filter "label=com.docker.compose.project=$PROJECT" --filter "label=com.docker.compose.service=$1" --filter status=created) \
        || die "docker ps lỗi: không biết lần dựng lại $1 trước đó có bị cắt ngang không"
    [ -n "$ids" ] || return 1
    site_may_be_down
    # shellcheck disable=SC2086  # one id per word
    docker rm $ids || die "không xóa được container chưa chạy lần nào còn lại của $1 (ở trên)"
    echo "OK   lần dựng lại $1 trước đó bị cắt ngang: đã xóa container chưa chạy lần nào của nó (ở trên)"
}
inside() { timeout -k 2 "$1" docker exec "${@:2}"; }   # inside <seconds> <docker exec arguments>: one that hangs must not hold up a stop
running() { [ "$(docker inspect -f '{{.State.Running}}' "$1" 2>/dev/null || true)" = true ]; }
vk() { inside 5 "${P}valkey" valkey-cli "$@" | tr -d '\r'; }
vk_info() { vk INFO "$1" | awk -F: -v k="$2" '$1 == k {print $2}'; }   # vk_info <section> <field>
dbsize() { vk INFO keyspace | sed -n 's/^db[0-9]*:keys=\([0-9]*\),.*/\1/p' | awk '{n += $1} END {print n + 0}'; }
queued() { # jobs waiting, delayed or under way in every queue; EVAL_RO refuses any write
    vk EVAL_RO "local n = 0 for _, k in ipairs(redis.call('KEYS', ARGV[1])) do local t = redis.call('TYPE', k).ok if t == 'list' then n = n + redis.call('LLEN', k) elseif t == 'zset' then n = n + redis.call('ZCARD', k) end end return n" 0 '*queues:*'
}
vk_ctr() { docker inspect -f '{{.State.Running}} {{.HostConfig.Memory}} {{.HostConfig.MemorySwap}} {{json .Config.Cmd}}' "${P}valkey" 2>/dev/null || true; }
vk_max() { printf '%s %s\n' "$(vk CONFIG GET maxmemory | sed -n 2p)" "$(vk CONFIG GET maxmemory-policy | sed -n 2p)"; }   # what is in force
valkey_answers() { # asked twice: one slow answer on a busy server is no dead one
    for _ in 1 2; do [ "$(vk PING 2>&1 || true)" != PONG ] || return 0; done
    return 1
}
gate_file() { # blob of the Caddyfile the running Caddy sees; empty when it does not run. Read whole first: a cut-off read is no file
    local x
    x=$(inside 10 "$CADDY" cat /etc/caddy/Caddyfile 2>/dev/null && printf x) || return 0
    printf '%s' "${x%x}" | git hash-object --no-filters --stdin
}

# ---------------------------------------------------------------- lock and hold file
take_lock() { # held until this script ends
    [ -z "$LOCKED" ] || return 0
    exec 9> "$LOCKFILE"
    flock -n 9 || die "một lần deploy khác đang chạy (khóa $LOCKFILE); lần gõ này chưa đổi gì. Vừa có lần chạy bị cắt ngang thì phần còn lại của nó giữ khóa thêm một lúc: thử lại sau 2 phút"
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
        running "$P$s" || printf '!!!!! %s đang KHÔNG chạy (máy khởi động lại cũng không tự bật): thư, việc xếp hàng hoặc lịch chạy nền dừng cho tới khi lùi hoặc chạy tiếp.\n' "$P$s" >&2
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
background_down() { # the scheduler, then Horizon, its workers ending the jobs they are in first
    local s grace=10   # without Valkey no job can end well: do not wait for one
    if valkey_answers; then quiet_second; grace=$HORIZON_GRACE; fi
    echo "Dừng lịch chạy nền và việc nền (Horizon): chờ việc đang chạy xong, tối đa $grace giây"
    DOWN=scheduler
    docker stop -t 10 "${P}scheduler" >/dev/null
    DOWN='horizon scheduler' s=$SECONDS
    docker stop -t "$grace" "${P}horizon" >/dev/null
    [ $((SECONDS - s)) -lt "$grace" ] || note "Có việc nền chạy quá $grace giây nên bị cắt giữa chừng: 10 phút nữa nhắn AI xem bảng failed_jobs"
}
background_back() { # the way it should go: both start, both run
    local s
    for s in horizon scheduler; do
        docker start "$P$s" >/dev/null
        running "$P$s" || die "$P$s không chạy sau lệnh bật"
        echo "OK   $P$s chạy lại"
    done
    DOWN=
}
background_up() { # after a stop in between: start again what was stopped. Without Valkey every job would fail for good, so then
    # both stay down, which is said
    local s down=$DOWN
    [ -n "$down" ] || return 0
    DOWN=
    if ! valkey_answers; then
        printf '!!!!! Valkey chưa trả lời: việc nền (thư, việc xếp hàng) và lịch chạy nền đang DỪNG, kể cả sau khi máy khởi động lại, cho tới khi lùi hoặc chạy tiếp.\n' >&2
        return 0
    fi
    printf '!!!!! Bật lại %s (chờ việc nền đang chạy xong, tối đa %s giây)...\n' "$down" "$HORIZON_GRACE" >&2
    for s in $down; do start_again "$P$s" || printf '!!!!! %s đang dừng và chưa bật lại được: nhắn AI ngay.\n' "$P$s" >&2; done
}
start_again() { # start_again <container>. The stop comes first once more: one cut off by Ctrl-C goes on inside Docker, and a start
    # meanwhile finds the container running and does nothing
    docker stop -t "$HORIZON_GRACE" "$1" >/dev/null 2>&1 || true
    for _ in $(seq 1 $((HORIZON_GRACE + 10))); do running "$1" || break; sleep 1 || true; done
    ! running "$1" || printf '!!!!! %s chưa dừng hẳn, có thể dừng sau lệnh bật dưới đây: xem docker ps, không thấy nó thì chạy docker start %s\n' "$1" "$1" >&2
    for _ in 1 2 3; do ! docker start "$1" >/dev/null 2>&1 || return 0; sleep 1 || true; done
    return 1
}

# ---------------------------------------------------------------- the two pieces: each is left alone when it is already as wanted
keys_ok() { # what put_valkey counted before the swap, also in a run cut off before it could compare. Looked at once
    local k n age
    [ -s "$STATE/keys" ] || return 0
    k=$(cat "$STATE/keys") age=$(( $(date +%s) - $(stat -c %Y "$STATE/keys") )) n=$(dbsize)
    rm -f "$STATE/keys" || true
    if [ "$n" -gt 0 ] && [ "$n" -ge $(( k - k / 10 - 20 )) ]; then echo "OK   số khóa Valkey: trước $k, sau $n"
    elif [ "$n" -gt 0 ] && [ "$age" -gt 600 ]; then echo "LƯU Ý số khóa Valkey từ $k còn $n sau $((age / 60)) phút: khóa hết hạn trong lúc đó cũng làm giảm. Nhắn AI xem"
    else die "số khóa Valkey từ $k còn $n: có thể mất dữ liệu. Nhắn AI"; fi
}
put_valkey() { # put_valkey <container state wanted> <what must be in force>
    local k='' q='' n t end again=()
    # after a cut the old container may still answer and be on its way out: only a new one is sure to stay
    if leftover valkey; then again=(--force-recreate); fi
    if [ "${#again[@]}" -gt 0 ] || [ "$(vk_ctr)" != "$1" ]; then
        background_down
        if valkey_answers; then k=$(dbsize) q=$(queued); fi
        if [ -n "$k" ] && [ "$k" != 0 ]; then printf '%s\n' "$k" > "$STATE/keys" || true; fi
        [ -s "$STATE/keys" ] || echo "LƯU Ý không đếm được số khóa của Valkey trước khi đổi: lần này không so được dữ liệu trước và sau"
        site_may_be_down
        t=$(date +%s%N)
        up -t 60 "${again[@]}" valkey
        end=$((SECONDS + BACK_WAIT))
        until valkey_answers; do [ "$SECONDS" -lt "$end" ] || die "Valkey không trả lời sau $BACK_WAIT giây"; sleep 0.2; done
        echo "OK   Valkey trả lời lại sau $(( ($(date +%s%N) - t) / 1000000 )) ms kể từ lúc gọi lệnh dựng lại"
        [ "$CUR" = rollback ] || wait_edge "$t" "lúc đổi Valkey"
    fi
    expect "Valkey (đang chạy | bộ nhớ | kể cả swap | lệnh)" "$(vk_ctr)" "$1"
    expect "Valkey: trần bộ nhớ và cách xử lý khi đầy, đang có hiệu lực" "$(vk_max)" "$2"
    keys_ok
    if [ -n "$q" ]; then   # nothing has taken a job meanwhile; a visitor may have added one
        n=$(queued)
        [ "$n" -ge "$q" ] || die "việc đang xếp hàng từ $q còn $n: có thể mất dữ liệu. Nhắn AI"
        echo "OK   việc đang xếp hàng: trước $q, sau $n"
    fi
    if [ -n "$DOWN" ] || ! running "${P}horizon" || ! running "${P}scheduler"; then background_back; fi
}
put_gate() { # put_gate <blob of the Caddyfile>, which the prod checkout holds already
    local t
    if leftover caddy || [ "$(gate_file)" != "$1" ]; then   # after a cut the old one may still answer, as above
        site_may_be_down
        t=$(date +%s%N)
        up -t 5 --force-recreate caddy   # 5 s: until the last open request ends no new visitor gets in
        [ "$CUR" = rollback ] || wait_edge "$t" "lúc đổi Caddy"
    fi
    expect "tệp Caddyfile mà Caddy đang chạy đọc" "$(gate_file)" "$1"
}
wait_edge() { # wait_edge <date +%s%N> <since when, in words>: until a page of each app host block, neither ever cached, answers 200.
    # By the clock: a page that never answers takes 10 s a try
    local n='' p end=$((SECONDS + EDGE_WAIT))
    for p in "${EDGE[@]}"; do
        while n=$(status "$p" 10); [ "$n" != 200 ]; do
            [ "$SECONDS" -lt "$end" ] || die "trang $p chưa trả 200 sau $EDGE_WAIT giây (lần cuối: $n)"
            sleep 0.3
        done
        echo "OK   $p trả 200 sau $(( ($(date +%s%N) - $1) / 1000000 )) ms kể từ $2"
    done
    site_look_first   # it answered just now: no order to go back at once any more
}

# ---------------------------------------------------------------- checks
status() { # status <url> [seconds]: the HTTP code; the added query skips the edge cache
    local q='?'
    [[ "$1" != *\?* ]] || q='&'
    curl -s -o /dev/null -m "${2:-15}" -w '%{http_code}' "$1${q}v=$(date +%s%N)" || true
}
sent() { # sent <url> <bytes> [content type]: the HTTP code of a POST of that many zero bytes
    truncate -s "$2" "$STATE/body"
    curl -s -o /dev/null -m 60 -w '%{http_code}' -X POST -H "Content-Type: ${3:-application/octet-stream}" --data-binary "@$STATE/body" "$1" || true
    rm -f "$STATE/body"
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
session_ok() {
    local x
    x=$(csrf "$STATE/jar")
    if [ "$(( $(date +%s) - $(stat -c %Y "$STATE/csrf") ))" -gt 6600 ]; then echo "LƯU Ý phiên thử đã quá 110 phút: không kết luận được"
    else expect "phiên đăng nhập thử còn nguyên qua lúc đổi Valkey" "$x" "$(cat "$STATE/csrf")"; fi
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
others() { docker inspect -f '{{.Name}} {{.Id}} {{.State.StartedAt}}' "${P}app" "${P}pgbouncer" "${P}pg"; }
others_ok() {
    if [ "$(others)" = "$(cat "$STATE/others")" ]; then echo "OK   app, PgBouncer và PostgreSQL không khởi động lại"
    else echo "LƯU Ý app, PgBouncer hoặc PostgreSQL đã khởi động lại từ bước 0; đợt này không làm việc đó (máy vừa khởi động lại?). Nhắn AI xem"; fi
}
persist_ok() { expect "Valkey: AOF bật | lần ghi cuối | đang nạp" "$(vk_info persistence aof_enabled) $(vk_info persistence aof_last_write_status) $(vk_info persistence loading)" "1 ok 0"; }
errors_since() { # errors_since <UTC time>: time and level only (a message can hold personal data)
    LC_ALL=C awk -v t="[$1" '/^\[20[0-9][0-9]-/ && substr($0, 1, 20) >= t && $3 ~ /\.(ERROR|CRITICAL|ALERT|EMERGENCY):/ {print substr($0, 2, 19) " " $3}' "$APP_LOG"
}
tree_ok() { # no hand edit in the prod checkout; once the change has begun, its own files may be half moved by a cut-off run
    local x own=/
    x=$(git -C "$PROD" status --porcelain --no-renames --untracked-files=no | cut -c4-) || die "git status trong $PROD lỗi"
    if hold_ours; then own=$(git -C "$PROD" diff --no-renames --name-only "$OLD" "$TARGET") || die "git diff trong $PROD lỗi"; fi
    x=$(grep . <<<"$x" | grep -vxF -f <(printf '%s\n' "$own") || true)
    [ -z "$x" ] || die "cây prod có tệp sửa tay: $(tr '\n' ' ' <<<"$x"). Chưa đổi gì; nhắn AI"
}
target_ok() { # everything about OLD..TARGET that git and GitHub can say
    local x
    # 9 is the deploy lock: what a fetch leaves running for a while must not keep it
    timeout 120 git -C "$DEV" fetch -q origin main 9>&- || die "git fetch trong repo dev lỗi hoặc quá 2 phút"
    TARGET=$(git -C "$DEV" rev-parse --verify "$TARGET^{commit}") || die "repo dev không có commit đích"
    git -C "$DEV" merge-base --is-ancestor "$TARGET" origin/main || die "đích ${TARGET:0:8} không nằm trên origin/main"
    git -C "$DEV" merge-base --is-ancestor "$OLD" "$TARGET" || die "commit prod ${OLD:0:8} không nằm trên đường tới đích ${TARGET:0:8}"
    expect "$CF | $GF của đích là bản đã thử" "$(git -C "$DEV" rev-parse "$TARGET:$CF" "$TARGET:$GF" | tr '\n' ' ')" "$CF_NEW $GF_NEW "
    expect "bộ khung dùng để phân loại tệp là bản trong đích (khác thì đưa thư mục dev về đúng bản của đích)" "$(git -C "$DEV" hash-object --no-filters scripts/deploy/deploy.sh)" "$(git -C "$DEV" rev-parse "$TARGET:scripts/deploy/deploy.sh")"
    expect "script đang chạy là bản trong đích" "$(git -C "$DEV" hash-object --no-filters "$SELF")" "$(git -C "$DEV" rev-parse "$TARGET:$ME")"
    x=$(bash "$DEV/scripts/deploy/deploy.sh" classify "$DEV" "$OLD" "$TARGET") || die "bộ khung không phân loại được các tệp từ prod tới đích"
    x=$(awk -F'\t' 'NF && $1 != "tooling"' <<<"$x")
    if [ "$(awk -F'\t' '{print $1, $NF}' <<<"$x" | LC_ALL=C sort)" != "$(printf 'server %s\nserver %s' "$CF" "$GF")" ]; then
        sed -n '1,30s/^/     /p' <<<"$x"
        die "từ prod ${OLD:0:8} tới đích ${TARGET:0:8} phải đổi đúng hai tệp máy chủ, ngoài công cụ, bài thử, tài liệu (danh sách ở trên): phần khác thì phát hành bằng bộ khung trước, hoặc nếu nó vào main sau đợt này thì lấy đích là commit của chính đợt này"
    fi
    echo "OK   từ prod ${OLD:0:8} tới đích ${TARGET:0:8}: chỉ hai tệp máy chủ, ngoài ra là công cụ, bài thử, tài liệu"
    x=$(timeout 60 gh run list -R "$REPO" --workflow ci.yml --commit "$TARGET" --json event,status,conclusion) || die "không đọc được CI trên GitHub (gh)"
    x=$(jq -r 'if length > 0 and all(.status == "completed" and .conclusion == "success") and any(.event == "schedule" or .event == "workflow_dispatch") then "xanh" else "chưa" end' <<<"$x")
    expect "CI đầy đủ (schedule / workflow_dispatch) trên ${TARGET:0:8}" "$x" "xanh"
}
files_ok() { # the two new files, read by the programs that will read them
    local img x
    ( umask 077 && git -C "$DEV" show "$TARGET:$CF" > "$STATE/compose.yml" && git -C "$DEV" show "$TARGET:$GF" > "$STATE/Caddyfile" )
    compose -f "$STATE/compose.yml" --project-directory "$PROD" config -q || die "docker compose không đọc được $CF của đích"
    echo "OK   docker compose đọc được $CF của đích"
    img=$(docker inspect -f '{{.Image}}' "$CADDY")
    x=$(docker run --rm --pull never --network none --memory 256m -v "$STATE/Caddyfile:/etc/caddy/Caddyfile:ro" "$img" caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile 2>&1) \
        || { tail -n 3 <<<"$x"; die "Caddy không nhận $GF của đích"; }
    echo "OK   Caddy (đúng ảnh đang chạy) nhận $GF của đích"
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
    for x in docker git gh jq curl timeout flock sha256sum truncate; do command -v "$x" >/dev/null || die "máy chưa có lệnh $x"; done
    if [ "$CUR" = 0 ]; then
        take_lock
        back_closed
        ! hold_ours || { NEXT=rollback; HINT="Chạy tiếp bằng 1, 2 hoặc 3, hoặc rollback"; die "prod đang đổi dở: không làm lại từ đầu"; }
        [ ! -s "$STATE/done" ] || { NEXT=rollback; die "đợt này đã XONG lúc $(cat "$STATE/done"); không làm lại"; }
        hours_ok
        rm -f "$STATE"/s*-ok "$STATE"/t-* "$STATE/keys"
    else
        nobody_works || die "một lần deploy khác đang chạy (khóa $LOCKFILE)"
        back_closed
        note "Không chạy trong các giờ (Việt Nam, giờ phút viết liền): ${CLOSED[*]}"
    fi
    hold_free
    x=$(git -C "$PROD" rev-parse HEAD)
    OLD=$(git -C "$DEV" rev-parse --verify "$OLD^{commit}") || die "repo dev không có commit prod đã gõ"
    expect "commit prod" "$x" "$OLD"
    tree_ok
    target_ok
    for s in "${P}valkey valkey" "${P}horizon horizon" "${P}scheduler scheduler" "$CADDY caddy"; do
        expect "compose ở $PROD điều khiển đúng ${s% *}" "$(compose ps -q "${s#* }")" "$(docker inspect -f '{{.Id}}' "${s% *}")"
        running "${s% *}" || die "${s% *} không chạy"
        expect "nhãn compose của ${s% *}" "$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}} {{index .Config.Labels "com.docker.compose.service"}}' "${s% *}")" "$PROJECT ${s#* }"
    done
    # a recreate takes what the name in compose means now: it must be the image that runs
    for s in "${P}valkey valkey" "$CADDY caddy"; do
        x=$(docker inspect -f '{{.Config.Image}}' "${s% *}")
        [[ $'\n'"$(compose config --images "${s#* }")"$'\n' == *$'\n'"$x"$'\n'* ]] || die "compose ở $PROD không còn dùng ảnh $x của ${s% *}"
        expect "ảnh $x là ảnh đang chạy" "$(docker image inspect -f '{{.Id}}' "$x" 2>/dev/null || true)" "$(docker inspect -f '{{.Image}}' "${s% *}")"
    done
    # a recreate knows only the networks of compose
    expect "mạng của Caddy" "$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$CADDY")" "bsweb-prod_default "
    expect "Valkey (đang chạy | bộ nhớ | kể cả swap | lệnh)" "$(vk_ctr)" "$VK_CTR_OLD"
    expect "tệp Caddyfile mà Caddy đang chạy đọc" "$(gate_file)" "$(git -C "$DEV" rev-parse "$OLD:$GF")"
    persist_ok
    x=$(vk_info memory used_memory)
    [ "$x" -lt "$VK_USED_MAX" ] || die "Valkey đang dùng $((x / 1048576)) MB, quá một phần tư trần mới $((VK_MAX_NEW / 1048576)) MB: xem lại mức trần trước"
    echo "OK   Valkey đang dùng $((x / 1048576)) MB, trần mới $((VK_MAX_NEW / 1048576)) MB"
    files_ok
    for p in "https://$HOST/" "${EDGE[@]}"; do expect "trang $p" "$(status "$p")" "200"; done
    horizon_ok
    [ "$CUR" = 0 ] || return 0
    # a run: the "before" picture
    timeout 120 git -C "$PROD" fetch -q origin 9>&- || die "không tải được origin vào prod; chưa đổi gì"
    git -C "$PROD" cat-file -e "$TARGET^{commit}" || die "prod chưa có commit đích sau khi tải; chưa đổi gì"
    for p in "${PAGES[@]/#/https://$HOST}" "${EDGE[@]}"; do
        for _ in 1 2 3; do x=$(status "$p"); [[ "$x" == 000 || "$x" == 5?? ]] || break; sleep 2; done
        [[ "$x" != 000 && "$x" != 5?? ]] || die "trang $p đang lỗi sẵn (mã $x); chưa đổi gì"   # else step 3 would want this error back
        printf '%s %s\n' "$p" "$x"
    done > "$STATE/pages-before"
    cat "$STATE/pages-before"
    for p in "${EDGE[@]}"; do printf '%s %s\n' "$p" "$(sent "$p" 1000)"; done > "$STATE/sent-before"
    others > "$STATE/others"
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
s1() { # the checkout, then Valkey
    local head
    begin s0-ok 0
    hold_ours || hours_ok   # half changed is worse than the hour
    head=$(git -C "$PROD" rev-parse HEAD)
    [ "$head" = "$OLD" ] || { hold_ours && [ "$head" = "$TARGET" ]; } || die "prod ở commit lạ $head"
    tree_ok
    hold_on
    HINT="Chưa container nào đổi ở lần chạy này."
    # reset, not merge: it also completes a move that was cut off. Nothing in OLD..TARGET is read by the app
    git -C "$PROD" reset -q --hard "$TARGET"
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"
    [ -s "$STATE/t-down" ] || date -u '+%F %T' > "$STATE/t-down"
    put_valkey "$VK_CTR_NEW" "$VK_MAX_NEW noeviction"
}
s2() { # Caddy
    begin s1-ok 1
    HALF=1
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"
    put_gate "$GF_NEW"
    date -u '+%F %T' > "$STATE/t-up"
}
s3() { # smoke
    local x t p want
    begin s2-ok 2
    HALF=1
    site_look_first
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"
    put_valkey "$VK_CTR_NEW" "$VK_MAX_NEW noeviction"   # both change nothing any more: they look again
    put_gate "$GF_NEW"
    persist_ok
    sleep 20   # horizon:status would read the stopped master's records in Valkey for about 15 s
    horizon_ok
    pages_ok
    session_ok
    while read -r p want; do
        expect "gửi 1 KB tới $p (như trước khi đổi)" "$(sent "$p" 1000)" "$want"
        expect "gửi 13 MB tới $p" "$(sent "$p" 13000000)" "413"
        # an address of no form: over the limit it stops at the gateway and nothing is stored
        expect "gửi 1,1 MB chữ tới địa chỉ form của $p" "$(sent "${p%"${p#https://*/}"}forms/khong-co-form-nay" 1100000 application/x-www-form-urlencoded)" "413"
    done < "$STATE/sent-before"
    others_ok
    for x in "${P}valkey" "$CADDY"; do expect "$x tự khởi động lại từ khi tạo (lần)" "$(docker inspect -f '{{.RestartCount}}' "$x")" "0"; done
    # printed, not a stop, as in the engine: a visitor's bad request can log an error too
    t=$(cat "$STATE/t-up")
    x=$(errors_since "$(cat "$STATE/t-down")") || die "không đọc được log lỗi $APP_LOG"
    note "lỗi trong log app trong lúc đổi: $(awk -v t="$t" 'NF && substr($0, 1, 19) < t' <<<"$x" | grep -c . || true)"
    note "lỗi trong log app từ khi đổi xong (khác 0: AI đọc log trước khi coi là xong): $(awk -v t="$t" 'NF && substr($0, 1, 19) >= t' <<<"$x" | grep -c . || true)"
    [ -z "$x" ] || tail -n 8 <<<"$x" | sed 's/^/       /'
    HINT=
    hold_off
    date '+%F %T' > "$STATE/done"
}
git_back() { # to TARGET first: it takes in files a cut-off move left untracked, and the second reset then removes them
    git -C "$PROD" reset -q --hard "$TARGET" && git -C "$PROD" reset -q --hard "$OLD" && [ "$(git -C "$PROD" rev-parse HEAD)" = "$OLD" ]
}
rollback() { # both files of OLD, then each container that is not as they say; Caddy first, it takes the least time
    local head t
    take_lock
    need target 0
    OLD=$(cat "$STATE/old") TARGET=$(cat "$STATE/target")
    hold_free
    head=$(git -C "$PROD" rev-parse HEAD)
    [ "$head" = "$OLD" ] || [ "$head" = "$TARGET" ] || die "prod ở commit ${head:0:8}, không phải ${OLD:0:8} hay ${TARGET:0:8} (đã lên bản mới hơn?). Chưa lùi gì; nhắn AI"
    tree_ok
    hold_on || echo "LƯU Ý không ghi được tệp chặn bộ khung $HOLD (đĩa đầy?): vẫn lùi; ĐỪNG phát hành bản nào cho tới khi lùi XONG"
    HINT="Lùi chưa xong; website có thể đang lỗi. Chạy lại ngay: bash $SELF rollback ; dừng lần nữa thì nhắn AI ngay"
    if [ ! -e "$STATE/back" ]; then   # a count from the way forward is told, not compared: the way back makes its own
        [ ! -s "$STATE/keys" ] || echo "LƯU Ý trước khi đổi, Valkey có $(cat "$STATE/keys" || true) khóa. Nhắn AI so với số khóa sau khi lùi"
        rm -f "$STATE/keys" || true
    fi
    touch "$STATE/back" || true   # first: from here no step but this one can go on
    rm -f "$STATE/done" "$STATE"/s*-ok "$STATE"/t-* || true
    git_back || die "git trong prod không về được ${OLD:0:8} (lỗi ở trên; đĩa đầy hoặc khóa git còn đó, ĐỪNG tự xóa khóa)"
    t=$(date +%s%N)
    put_gate "$(git -C "$DEV" rev-parse "$OLD:$GF")"
    put_valkey "$VK_CTR_OLD" "0 noeviction"
    # a page needs both, so it is waited for once both are back
    wait_edge "$t" "lúc bắt đầu lùi (tính cả lúc chờ việc nền dừng, website có thể đã chạy lại sớm hơn)"
    HINT="Lùi chưa xong: chạy lại lệnh lùi, hoặc nhắn AI"
    persist_ok
    hold_off   # nothing is left half changed; a page that fails below must not keep the engine held
    HINT=
    sleep 20   # as in step 3
    horizon_ok
    pages_ok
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
echo "Log: $LOG   Chế độ: $MODE   (trần bộ nhớ Valkey, cỡ thân yêu cầu ở Caddy)"
case "$MODE" in
    check)
        CUR=check; s0
        trap - ERR INT TERM HUP
        printf '\n===== XONG kiểm tra: CHƯA đổi gì trên prod. Gốc %s, đích %s. Log %s =====\n' "${OLD:0:8}" "${TARGET:0:8}" "$LOG"; exit 0 ;;
    rollback)
        CUR=rollback; printf '\n===== Lùi về bản cũ =====\n'; rollback
        trap - ERR INT TERM HUP
        printf '\n===== XONG: prod đã lùi về %s. Nhắn AI: "đã lùi, xem log %s". Main vẫn có đợt này: bản phát hành tới sẽ dừng ở tệp compose và Caddyfile =====\n' "${OLD:0:8}" "$LOG"; exit 0 ;;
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
printf '\n===== XONG: prod ở %s, Valkey có trần %s MB, Caddy giới hạn cỡ thân yêu cầu. Nhắn AI: "xong đợt giới hạn máy chủ, xem log %s" =====\n' "${TARGET:0:8}" "$((VK_MAX_NEW / 1048576))" "$LOG"
rollback_script
