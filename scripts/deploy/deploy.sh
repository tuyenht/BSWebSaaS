#!/usr/bin/env bash
# Shared prod deploy engine: one reviewed engine + one small release file per deploy.
#
#   bash scripts/deploy/deploy.sh plan <release file> [commit]   # git only, never touches prod: prints the plan + the owner's line
#   bash scripts/deploy/deploy.sh classify <git dir> <old> <new> # the path → class table (tests, review)
#   run …                                                         # only through launch.sh (the owner's tmux line)
#
# The owner's tmux line runs launch.sh from a pinned commit; launch.sh copies this file out of that commit,
# checks its blob hash and the release file's sha256 (both written in the line), then runs the copy:
#   run <release copy> <engine blob> <release sha256> <commit> [step | dump | rollback]
# Steps (the order of the clean run of 05/11, 58 s): 0 checks · 1 delta · 2 dump · 3 read-only checks ·
# 4 migrate (old code still serves) · 5 code + composer · 6 build · 7 scheduler stopped, caches, pre-reload one-offs, reload,
# rbac:sync + a second reload, one-off commands · 8 smoke. Rollback moves the code only (migrations must be expand-only; a non-additive
# one needs review).
# Every changed path must belong to a known class (scripts/deploy/README.md); an unknown path, a server
# file, a deleted migration, or an edited one whose exact bytes the release does not pin (MIG_EDIT_OK) stops.
# Of the server files only config/octane.php can pass, pinned the same way (SERVER_OK).
# Classes that need a human look (migrations, schedule,
# dependencies, permissions, sanitizer, content packs, backup scripts) must be declared in the release file.
# The first run records OLD, TARGET, the engine blob and the release sha256; a resume or rollback reads only
# that record and refuses a different engine or release. Every step checks its own result and stops on the
# first surprise, also on Ctrl-C, TERM or a closed tmux pane. The output goes to a 0600 log; no secret is
# printed (prod .env is read for key names only).

# ---------------------------------------------------------------- profile: one place ties prod path ⇔ prefix
PROD_PATH=/opt/bswebsaas/prod
PROD_PREFIX=bsweb_prod_
# a public page may stay at the Cloudflare edge until its site's next midnight (up to a day): every build that
# served within this many days keeps its CSS/JS beside the new build (README "Kept build files"); a test profile may set it
ASSET_KEEP_DAYS=2
# how long a stop of Horizon waits for the jobs under way: above every job's own limit but that of an AI step (300 s),
# which may be cut (the text is then marked as stopped by a fault). No job under way: it ends within a few seconds.
HORIZON_GRACE=100
# how long the home page may take to answer 200 once the containers run; a test profile may set it
HOME_WAIT=60
load_profile() {
    if [ -z "${DEPLOY_PROFILE:-}" ]; then
        PROD=$PROD_PATH PREFIX=$PROD_PREFIX COMPOSE_PROJECT=bsweb-prod
        BK=/opt/bswebsaas/db-backups SECRETS=/opt/bswebsaas/secrets/db-admin.env
        DEPLOY_RUNS=/opt/bswebsaas/dev/plans/reports/deploy-runs
        REPO=tuyenht/BSWebSaaS IMAGE=bsweb/app:prod MIN_DISK_GB=5 LOCK_RETRY_SLEEP=20 QUIET_FROM=8 QUIET_TO=40
    else
        # a test profile: its own prefix, its own checkout, stub commands only
        # shellcheck disable=SC1090
        . "$DEPLOY_PROFILE"
        [ "$PREFIX" != "$PROD_PREFIX" ] || die "hồ sơ thử dùng tiền tố container của prod"
        case "$(readlink -m "$PROD")/" in "$PROD_PATH"/*) die "hồ sơ thử trỏ vào thư mục prod" ;; esac
        case "$COMPOSE_PROJECT" in bsweb-prod*) die "hồ sơ thử dùng tên compose của prod" ;; esac
        [ -n "${STUB_BIN:-}" ] && [ "$(command -v docker)" = "$STUB_BIN/docker" ] \
            || die "hồ sơ thử chỉ chạy với lệnh docker giả ($STUB_BIN/docker)"
    fi
    [ "$PROD" != "$PROD_PATH" ] || [ "$PREFIX" = "$PROD_PREFIX" ] || die "thư mục prod đi với tiền tố khác $PROD_PREFIX"
}

# ---------------------------------------------------------------- output, stops, traps
MODE= CUR=- MIXED= LATE= RESUME= SCHEMA= MIGRATING= TICK= LOG= SELF= STATE= TS= SCHED_DOWN= HORIZON_DOWN= PGB_BUSY= APP_BUSY=
die() { # to stderr, so a stop inside "$(…)" shows; the main shell prints the full stop once
    if [ "${BASH_SUBSHELL:-0}" -gt 0 ]; then printf '!!!!! %s\n' "$*" >&2; exit 1; fi
    trap '' INT TERM HUP; trap - ERR
    tick_stop
    printf '\n!!!!! DỪNG (bước %s): %s\n' "$CUR" "$*" >&2
    [ -z "$APP_BUSY" ] || printf '!!!!! Bị ngắt trong lúc container %sapp khởi động lại, website có thể đang ngắt: xem docker ps, không thấy nó chạy thì chạy ngay docker start %sapp.\n' "$PREFIX" "$PREFIX" >&2
    # a step stopped them: start them again, so a resume finds every container running (Horizon only after the restart
    # of PgBouncer that schema_stop still has to do)
    [ -n "$SCHEMA" ] || horizon_up
    sched_up
    if [ "$MODE" = run ]; then
        printf '!!!!! Chưa làm các bước sau. Nhắn AI: "xem log %s"\n' "$LOG" >&2
        [ -z "$LATE" ] || printf '!!!!! Bản mới đã nằm trên đĩa từ bước 5 và lịch chạy nền đã dùng nó: chạy "rollback" NGAY (dòng tmux, thêm "rollback" ở cuối), rồi nhắn AI.\n' >&2
        [ -z "$MIXED" ] || printf '!!!!! Code trên đĩa đã đổi: website có thể đang lỗi trang hoặc lệch giao diện. Nhắn AI ngay; AI sẽ bảo chạy lại từ một bước hoặc "rollback".\n' >&2
        [ "$CUR" = - ] || printf '!!!!! Khi AI bảo chạy tiếp: chạy lại dòng tmux, thêm "%s" ở cuối (các bước trước đã xong).\n' "${RESUME:-$CUR}" >&2
        [ -z "$MIGRATING" ] || printf '!!!!! Dừng trong lúc migrate: đừng chạy lại ngay, lệnh migrate có thể vẫn chạy trong container. Nhắn AI trước.\n' >&2
        if [ -n "$SCHEMA" ]; then set +e; schema_stop; horizon_up; fi
    fi
    exit 1
}
start_again() { # start_again <container> [docker stop option…]: start a container that a step stopped. The stop comes first
    # again: one cut off by Ctrl-C goes on inside Docker, and a start meanwhile would find the container still running and
    # do nothing. This stop can be cut off too, so the start waits until Docker says that the container is down, for as
    # long as the longest stop may take, unless Docker itself gives no answer or has started the container again by itself
    # meanwhile (a restart that was cut off goes on too). A start can be cut off as well: three tries
    local c=$1 r='' at='' was i mute=0 n=$((HORIZON_GRACE + 10)); shift
    was=$(docker inspect -f '{{.State.StartedAt}}' "$c" 2>/dev/null) || was=
    printf '!!!!! Bật lại %s: chờ nó dừng hẳn trước (thường khoảng 10 giây)...\n' "$c" >&2
    docker stop "$@" "$c" >/dev/null 2>&1 || true
    while [ "$n" -gt 0 ] && [ "$mute" -lt 5 ]; do
        if r=$(docker inspect -f '{{.State.Running}} {{.State.StartedAt}}' "$c" 2>/dev/null); then mute=0; else r='' mute=$((mute + 1)); fi
        at=${r#* } r=${r%% *}
        [ "$r" != false ] || break
        if [ "$r" = true ] && [ -n "$was" ] && [ "$at" != "$was" ]; then return 0; fi
        n=$((n - 1)); sleep 1 || true
    done
    case "$r" in
        false) ;;
        '') printf '!!!!! Docker không trả lời về %s, không rõ nó đang chạy hay dừng: xem docker ps, không thấy nó thì chạy docker start %s\n' "$c" "$c" >&2 ;;
        *) printf '!!!!! %s chưa dừng hẳn sau %s giây chờ, có thể dừng sau lệnh bật dưới đây: xem docker ps, không thấy nó thì chạy docker start %s\n' "$c" "$((HORIZON_GRACE + 10))" "$c" >&2 ;;
    esac
    for i in 1 2 3; do
        if docker start "$c" >/dev/null 2>&1; then return 0; fi
        [ "$i" = 3 ] || sleep 1 || true
    done
    return 1
}
sched_up() { # start the scheduler the reload stopped, once (die, or an exit that skips die); a failed start is
    # said, never silent: nothing else would notice that scheduled work stopped until the next deploy
    [ -n "$SCHED_DOWN" ] || return 0
    SCHED_DOWN=
    start_again "${PREFIX}scheduler" \
        || printf '!!!!! Lịch chạy nền (%sscheduler) đang dừng và chưa bật lại được: việc hẹn giờ không chạy. Nhắn AI ngay.\n' "$PREFIX" >&2 \
        || true   # never a failure of its own: inside the EXIT trap it would cut the log's last lines
}
horizon_up() { # the same for Horizon, after a restart of PgBouncer that was cut off is done over: that one goes on inside
    # Docker too
    [ -n "$HORIZON_DOWN" ] || return 0
    HORIZON_DOWN=
    if [ -n "$PGB_BUSY" ]; then
        PGB_BUSY=
        docker restart -t 2 "${PREFIX}pgbouncer" >/dev/null 2>&1 \
            || printf '!!!!! KHÔNG khởi động lại được PgBouncer: chạy ngay docker restart %spgbouncer, rồi nhắn AI.\n' "$PREFIX" >&2 \
            || true
    fi
    start_again "${PREFIX}horizon" -t 10 \
        || printf '!!!!! Việc nền (%shorizon) đang dừng và chưa bật lại được: thư và việc xếp hàng không chạy. Nhắn AI ngay.\n' "$PREFIX" >&2 \
        || true
}
schema_stop() { # a stop while a flagged migration may have committed part of its change: drop the stale plans first
    local i c=
    PGB_BUSY=   # restarted below
    if [ -n "$MIGRATING" ]; then
        printf '!!!!! Chờ container migrate dừng hẳn (tối đa 60 giây)...\n' >&2
        for i in $(seq 1 30); do [ -z "$(docker ps -q --filter "name=$COMPOSE_PROJECT-migrate-run")" ] && break; sleep 2; done
        [ -z "$(docker ps -q --filter "name=$COMPOSE_PROJECT-migrate-run")" ] || printf '!!!!! Container migrate vẫn chạy sau 60 giây: nhắn AI ngay, đừng chạy lại lệnh.\n' >&2
    fi
    printf '!!!!! Khởi động lại PgBouncer (khoảng 3 giây) để code cũ chạy được trên cấu trúc bảng có thể đã đổi...\n' >&2
    if docker restart -t 2 "${PREFIX}pgbouncer" >&2; then
        for i in $(seq 1 15); do c=$(code / '%{http_code}' || true); [ "$c" = 200 ] && break; sleep 2; done
        printf '!!!!! Code cũ vẫn phục vụ website (trang chủ trả %s). Migration chạy lại an toàn từ đầu tệp đang dở.\n' "${c:-?}" >&2
    else
        printf '!!!!! KHÔNG khởi động lại được PgBouncer: chạy ngay docker restart %spgbouncer, rồi nhắn AI.\n' "$PREFIX" >&2
    fi
}
joinw() { sed '/^$/d' | paste -sd' ' -; }   # non-empty lines -> one space-separated line
expect() { if [ "$2" = "$3" ]; then printf 'OK   %s = %s\n' "$1" "$2"; else die "$1: được '$2', cần '$3'"; fi; }
note() { printf '     %s\n' "$*"; }

# ---------------------------------------------------------------- prod access (all names come from PREFIX)
plan_guard() { # plan mode is read-only by construction: these die before anything reaches a container or GitHub
    docker() { die "chế độ kế hoạch không được gọi docker ($*)"; }
    gh() { die "chế độ kế hoạch không được gọi gh"; }
    ssh() { die "chế độ kế hoạch không được gọi ssh"; }
    psql() { die "chế độ kế hoạch không được gọi psql"; }
    pnpm() { die "chế độ kế hoạch không được gọi pnpm"; }
}
art() { docker exec "${PREFIX}app" php artisan "$@"; }
code() { docker exec "${PREFIX}app" curl -s -m 10 -o /dev/null -w "$2" -H "Host: $HOST" "http://localhost:80$1"; }
page() { docker exec "${PREFIX}app" curl -s -m 10 -H "Host: $HOST" "http://localhost:80$1"; }
has() { local h; h=$(page "$1") || die "không gọi được trang $1"; printf '%s\n' "$h" | grep -cF -- "$2" || true; }
first_open() { # first_open <sql>: the first path the query returns that answers 200 now (none: nothing printed)
    local cands p x
    cands=$(q "$1")
    while read -r p; do
        [ -n "$p" ] || continue
        [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || { note "bỏ qua một đường dẫn có ký tự lạ" >&2; continue; }
        x=$(code "$p" '%{http_code}')
        if [ "$x" = 200 ]; then printf '%s\n' "$p"; return 0; fi
        note "$p trả $x, thử đường dẫn khác" >&2
    done <<< "$cands"
}
q() { # read-only SQL as the DB owner over the container's local socket; one value per line
    docker exec -e Q="$1" "${PREFIX}pg" sh -c 'psql -U "$POSTGRES_USER" -d bswebsaas -X -q -tA -v ON_ERROR_STOP=1 -c "SET default_transaction_read_only = on" -c "$Q"'
}
ops_mig() { # the superuser one-off container, with exactly the staged migration file(s) mounted read-only
    ( cd "$PROD" && docker compose --profile ops run --rm --no-deps -v "$MIGDIR:/deploy-migrations:ro" migrate "$@" )
}
ops() { ( cd "$PROD" && docker compose --profile ops run --rm --no-deps migrate "$@" ); }
pgb_drop() { # PgBouncer closes its server connections and the plans prepared on them (runbook Deploy 6).
    # -t 2: PgBouncer waits for its clients on SIGTERM and Octane workers never leave (10.3 s on prod, 04/11)
    echo "Khởi động lại PgBouncer: bỏ truy vấn đã chuẩn bị theo cấu trúc bảng cũ (khoảng 3 giây)"
    PGB_BUSY=1
    docker restart -t 2 "${PREFIX}pgbouncer"
    PGB_BUSY= SCHEMA=
}
horizon_down() { # stop Horizon, its workers ending the jobs they are in first
    local s=$SECONDS
    echo "Dừng việc nền (Horizon): chờ việc đang chạy xong, tối đa $HORIZON_GRACE giây"
    HORIZON_DOWN=1
    docker stop -t "$HORIZON_GRACE" "${PREFIX}horizon"
    [ $((SECONDS - s)) -lt "$HORIZON_GRACE" ] || note "Có việc nền chạy quá $HORIZON_GRACE giây nên bị cắt giữa chừng: 10 phút nữa nhắn AI xem bảng failed_jobs"
}
horizon_start() { docker start "${PREFIX}horizon"; HORIZON_DOWN=; }
horizon_again() { # horizon_again [pgb]: new Horizon workers. "pgb" restarts PgBouncer while Horizon is down: a job running
    # then would lose its database half-way
    horizon_down
    if [ "${1:-}" = pgb ]; then pgb_drop; fi
    horizon_start
}
quiet_second() { # The scheduler starts its commands in the first second of a minute, and most end within a few: a PgBouncer
    # restart just then makes them fail, and one that runs once an hour or once a day has no next minute to make up for it.
    # Asked BEFORE a flagged migration, never between it and its restart: the old code must not meet stale plans for longer.
    # From second 40 the container's start, a 5 s lock wait and the restart of a short migration still end before the next
    # minute; a longer one may meet it, and step 8 then shows what failed.
    local s w=0
    s=$((10#$(date +%S)))
    if [ "$s" -lt "$QUIET_FROM" ]; then w=$((QUIET_FROM - s)); elif [ "$s" -gt "$QUIET_TO" ]; then w=$((60 + QUIET_FROM - s)); fi
    [ "$w" = 0 ] || { echo "Chờ $w giây để lịch chạy nền của phút này xong rồi mới đổi bảng"; sleep "$w"; }
}
tick_start() { # a line a minute while migrate runs: a long CREATE INDEX CONCURRENTLY wait must not look like a hang
    ( exec 9>&-; trap - ERR INT TERM HUP; set +e; n=0   # 9 is the deploy lock: a sleeping child must not hold it
      while sleep 60 >/dev/null 2>&1; do
          n=$((n + 1))
          w=$(q "SELECT count(*) FILTER (WHERE wait_event_type = 'Lock')||' phiên chờ khóa, '||count(*) FILTER (WHERE state LIKE 'idle in transaction%')||' phiên idle in transaction' FROM pg_stat_activity" 2>&1 | tail -n 1)
          printf '...  migrate vẫn đang chạy (%s phút; %s). Chỉ mục CONCURRENTLY đợi các giao dịch đang mở xong rồi tự đi tiếp: cứ để chạy. Quá 15 phút thì nhắn AI.%s\n' "$n" "$w" "${HORIZON_DOWN:+ Việc nền, kể cả thư có mã đăng nhập, chờ tới khi tệp này chạy xong.}"
      done ) &
    TICK=$!
}
tick_stop() { if [ -n "${TICK:-}" ]; then kill "$TICK" 2>/dev/null || true; TICK=; fi; }
workers_restart() { # every worker starts anew on the code on disk, with nothing compiled before, and requests that arrive
    # meanwhile are held, not refused. No other answer than 200 counts: then the whole container starts again, which needs
    # nothing from the server in it. A 200 does not say that the new code starts: wait_up follows every call.
    # No wait for a quiet moment first: the old workers would serve beside the new files for longer
    local c
    c=$(docker exec "${PREFIX}app" curl -s -m 45 -o /dev/null -w '%{http_code}' -X POST http://localhost:2019/frankenphp/workers/restart) || true
    if [ "$c" = 200 ]; then echo "OK   nạp lại worker"; return 0; fi
    echo "CẢNH BÁO: lệnh nạp lại worker trả '${c:-không có câu trả lời}' (cần 200): khởi động lại container ${PREFIX}app, website ngắt vài giây"
    APP_BUSY=1
    docker restart -t 10 "${PREFIX}app" || { APP_BUSY=; die "KHÔNG khởi động lại được container app, website có thể đang ngắt: chạy ngay docker restart -t 10 ${PREFIX}app, rồi nhắn AI"; }
    APP_BUSY=
}
wait_up() { # postgres answers, the app runs PHP, the home page serves through PgBouncer
    local ok='' end
    for _ in $(seq 1 60); do
        if docker exec "${PREFIX}pg" pg_isready -q && docker exec "${PREFIX}app" php -r 'echo 1;' >/dev/null 2>&1; then ok=1; break; fi
        sleep 2
    done
    [ -n "$ok" ] || die "container chưa lên sau 120 giây"
    end=$((SECONDS + HOME_WAIT))   # by the clock: a page that never answers takes 10 s a try
    while [ "$SECONDS" -lt "$end" ]; do
        if [ "$(code / '%{http_code}' || true)" = 200 ]; then echo "OK   container và trang chủ sẵn sàng"; return 0; fi
        sleep 2
    done
    die "trang chủ chưa trả 200 sau $HOME_WAIT giây"
}

# ---------------------------------------------------------------- classification (pure git: plan and run share it)
# class_of <status> <path> → one class. Kinds: auto (no declaration), declare (must be in DECLARED), stop.
class_of() {
    local s=$1 p=$2
    case "$p" in
        *[[:cntrl:]]*) echo unknown ;;   # a tab or newline in a name would break the class table
        database/migrations/*.php) if [ "$s" = A ]; then echo migration; else echo migration-edit; fi ;;
        database/content-packs/*) echo content-pack ;;
        database/seeders/*|database/factories/*) echo code ;;
        database/data/*) echo data ;;
        database/page-templates/*.json|database/page-templates/*.md|database/page-templates/*.jpg|database/page-templates/*.png|database/page-templates/*.webp) echo data ;;
        composer.lock) echo composer-lock ;;
        composer.json) echo composer ;;
        package.json|pnpm-lock.yaml|pnpm-workspace.yaml|.npmrc) echo npm ;;
        vite.config.js|resources/*) echo assets ;;
        routes/console.php) echo schedule ;;
        routes/*.php) echo routes ;;
        config/octane.php) echo server ;;
        config/horizon.php) echo queue ;;
        config/*.php|bootstrap/app.php|bootstrap/providers.php) echo config ;;
        .env.example) echo env-doc ;;
        deploy/media-worker/*) echo worker ;;   # the Cloudflare Worker: deployed apart by its own line, never by this engine
        docker/*|deploy/*|docker-compose*.yml|Dockerfile*|*/Dockerfile*|Caddyfile*|artisan|.dockerignore) echo server ;;
        public/*.php|public/*.phtml|public/*.phar|public/.htaccess|public/*/.htaccess) echo server ;;   # served or run by the web server
        app/*/PermissionRegistry.php) echo permission ;;
        app/*/RichTextSanitizer.php) echo sanitizer ;;
        app/*/resources/views/*|themes/*) echo view ;;
        app/*.php) echo code ;;
        lang/*.json|lang/*.php|lang/*/*.php) echo text ;;
        public/*) echo public ;;
        scripts/backup-prod-db.sh|scripts/restore-drill-prod-db.sh|scripts/r2_prune_backups.py) echo ops-script ;;
        scripts/*|tests/*|docs/*|plans/*|.github/*|.claude/*|*.md|LICENSE|phpstan.neon|phpunit.xml|pint.json|rector.php|boost.json|.mcp.json|.lighthouserc.cjs|.gitignore|.gitattributes|.editorconfig|storage/*.gitignore|*/.gitkeep|*/.gitignore) echo tooling ;;
        *) echo unknown ;;
    esac
}
kind_of() {
    case "$1" in
        migration|schedule|content-pack|data|composer-lock|npm|permission|sanitizer|ops-script|worker) echo declare ;;
        migration-edit|server|unknown) echo stop ;;
        *) echo auto ;;
    esac
}
classify() { # classify <git dir> <old> <new>: "class<TAB>status<TAB>path" per changed path (renames = delete + add)
    local s p   # -z + quotePath=false: a non-ASCII name arrives as itself, not as "Bi\341\273\203u"
    git -C "$1" -c core.quotePath=false diff -z --no-renames --name-status "$2" "$3" | while IFS= read -r -d '' s && IFS= read -r -d '' p; do
        printf '%s\t%s\t%s\n' "$(class_of "$s" "$p")" "$s" "$p"
    done
}
mig_scan() { # mig_scan <git dir> <commit> <name>: the file without its down() body, for the flag patterns
    git -C "$1" show "$2:database/migrations/$3.php" | awk '
        /function down\(/ { skip = 1; next }
        skip && /^    (public|protected|private) function / { skip = 0 }
        /^[[:space:]]*(\*|\/\*|\/\/|#)/ { next }
        !skip { print }'
}
# nonadd = drops, renames, type or NOT NULL changes, and every data write: raw SQL (UPDATE with or without an
# alias, DELETE, INSERT), the query builder (DB::table(…)->update(…), insert, upsert…), Eloquent statics and
# instance writes (the …Quietly / …OrFail forms too, restore, touch), PDO, and commands or seeders run from a
# migration (Artisan::call, $this->call)
MIG_NONADD='->change\(|->drop[A-Za-z]*\(|Schema::drop|rename|nullable\(false\)|SET NOT NULL|DROP (TABLE|COLUMN|INDEX|CONSTRAINT|VIEW|TYPE)|ALTER COLUMN|TRUNCATE|DELETE FROM|INSERT INTO|UPDATE[[:space:]]+[^[:space:](]+([[:space:]]+(AS[[:space:]]+)?[A-Za-z_][A-Za-z0-9_]*)?[[:space:]]+SET[[:space:]]|DB::(table|select|insert|update|delete|statement|unprepared|connection)\b|->(insert|insertGetId|insertOrIgnore|insertUsing|upsert|updateOrInsert|increment|decrement|incrementEach|decrementEach|exec|create|createMany|saveMany|attach|detach|sync|syncWithoutDetaching|push)\(|->(update|delete|forceDelete|save|restore|touch)(Quietly|OrFail)?\(|getPdo|Artisan::(call|callSilent|queue)\(|\$this->call(Silent|With|Once)?\('
# the part of MIG_NONADD that drops or changes what the step 4 snapshot holds (a column, its type or NOT NULL, an
# index, a constraint): a file with any of these in up() needs SCHEMA_REMOVED_OK lines, or its reason in
# SCHEMA_REMOVED_NONE when it changes no snapshot line (a drop of what the same file adds, a rename back)
# (any SQL DROP; ALTER with or without COLUMN, then TYPE; NOT NULL set; a constraint validated; a partition attached;
# any whitespace between the words)
MIG_SHRINK='->change\(|->drop[A-Za-z]*\(|Schema::drop|rename|nullable\(false\)|\bDROP\b|SET[[:space:]]+NOT[[:space:]]+NULL|ALTER[[:space:]]+COLUMN\b|ALTER[[:space:]]+[A-Za-z0-9_"]+[[:space:]]+(SET[[:space:]]+DATA[[:space:]]+)?TYPE\b|VALIDATE[[:space:]]+CONSTRAINT|ATTACH[[:space:]]+PARTITION'
MIG_ELOQUENT='::(create|insert|upsert|firstOrCreate|updateOrCreate|forceCreate|query|where|destroy|forceDestroy|truncate|all|find|findOrFail|first)\('   # Model::create(…) & co.; Schema::create is removed first
mig_flags() { # mig_flags <git dir> <commit> <name> → space list of: raw nonadd table concurrent
    local t f= e w
    t=$(mig_scan "$@")
    # every match reads a here-string, never a pipe: under pipefail, grep -q stopping at its first match can kill
    # the writer with SIGPIPE and turn a hit into a miss (a flag lost now and then)
    grep -qE 'DB::(statement|unprepared|raw)|->(statement|unprepared)\(' <<< "$t" && f="$f raw"
    e=$(sed -E 's/Schema::(create|table|hasTable|hasColumn|hasColumns|hasIndex|getColumnType|getColumns|getIndexes|getForeignKeys|getTables|withoutForeignKeyConstraints|disableForeignKeyConstraints|enableForeignKeyConstraints)\(//g' <<< "$t")
    { grep -qiE -e "$MIG_NONADD" <<< "$t" || grep -qE "$MIG_ELOQUENT" <<< "$e"; } && f="$f nonadd"
    grep -qE 'Schema::(table|create|rename|drop)|ALTER TABLE' <<< "$t" && f="$f table"
    case "$f" in *raw*) case "$f" in *table*) ;; *) f="$f table" ;; esac ;; esac   # raw SQL: assume it touches a table
    # read on the whole file, any case, any place (a constructor, after down(), behind a comment): a miss here means no
    # MIG_NOTX_OK check at all, a false hit only asks for one line of reason
    w=$(git -C "$1" show "$2:database/migrations/$3.php")
    # Laravel runs up() bare when withinTransaction is falsy, so any mention of it other than "= true;" counts (= 0,
    # = null, a value on the next line), and so do forms whose value cannot be read here: a class that is not the
    # plain "extends Migration", a trait used inside it, or a transaction ended by hand in raw SQL
    e=$(grep -iE 'withinTransaction' <<< "$w" || true)
    [ -n "$e" ] && [ -n "$(grep -viE 'withinTransaction[[:space:]]*=[[:space:]]*true[[:space:]]*;' <<< "$e" || true)" ] && f="$f concurrent"
    case " $f " in *" concurrent "*) ;; *)
        { ! grep -qE 'extends[[:space:]]+Migration([[:space:]]|\{|$)' <<< "$w" || grep -qE '^[[:space:]]+use[[:space:]]+[A-Za-z_\\]' <<< "$w" \
            || grep -qiE "(statement|unprepared)\\([[:space:]]*['\"][[:space:]]*(COMMIT|END|ROLLBACK|BEGIN)\\b" <<< "$w"; } && f="$f concurrent" ;;
    esac
    echo "${f# }"
}
# an edited migration prod already ran: MIG_EDIT_OK[name]="<sha256 of the file at TARGET> · <reason>"
MIG_EDIT_RE='^([0-9a-f]{64})[[:space:]]+·[[:space:]]*(.*)$'
mig_edit_check() { # mig_edit_check <git dir> <status> <name>: 0 when MIG_EDIT_OK pins the file's exact bytes at
    # TARGET with a reason; else prints why not and returns 1. Called as an if condition (set -e is off in here):
    # every failure is checked by hand
    local v=${MIG_EDIT_OK[$3]:-} want have
    [ "$2" = M ] || { echo "trạng thái $2 (bị xóa hoặc đổi kiểu): MIG_EDIT_OK chỉ nhận một tệp được sửa"; return 1; }
    [ -n "$v" ] || { echo "không có trong MIG_EDIT_OK"; return 1; }
    [[ "$v" =~ $MIG_EDIT_RE ]] || { echo "MIG_EDIT_OK[$3] không theo dạng \"<sha256: 64 ký tự 0-9a-f> · <lý do>\""; return 1; }
    want=${BASH_REMATCH[1]}
    [[ "${BASH_REMATCH[2]}" =~ [^[:space:]] ]] || { echo "MIG_EDIT_OK[$3] thiếu lý do sau dấu ·"; return 1; }
    have=$(git -C "$1" cat-file blob "$TARGET:database/migrations/$3.php" | sha256sum) || { echo "không đọc được tệp ở ${TARGET:0:8}"; return 1; }
    have=${have%% *}
    [ "$have" = "$want" ] || { echo "MIG_EDIT_OK ghi sha256 $want, tệp ở ${TARGET:0:8} có sha256 $have"; return 1; }
}
# config/octane.php, read by every worker at its start: SERVER_OK[config/octane.php]="<sha256 of the file at TARGET> · <reason
# a reload is enough>". No other file of the server class can pass: those need the container built or made again.
server_ok() { # server_ok <git dir> <status> <path>: prints the reason and returns 0 when SERVER_OK pins the file's exact
    # bytes at TARGET; else prints why not and returns 1. Called as an if condition, like mig_edit_check
    local v=${SERVER_OK[$3]:-} want why have
    [ "$3" = config/octane.php ] || { echo "SERVER_OK không nhận tệp này"; return 1; }
    [ "$2" = M ] || { echo "trạng thái $2 (thêm, xóa hoặc đổi kiểu): SERVER_OK chỉ nhận một tệp được sửa"; return 1; }
    [ -n "$v" ] || { echo "không có trong SERVER_OK"; return 1; }
    [[ "$v" =~ $MIG_EDIT_RE ]] || { echo "SERVER_OK[$3] không theo dạng \"<sha256: 64 ký tự 0-9a-f> · <lý do>\""; return 1; }
    want=${BASH_REMATCH[1]} why=${BASH_REMATCH[2]}
    [[ "$why" =~ [^[:space:]] ]] || { echo "SERVER_OK[$3] thiếu lý do sau dấu ·"; return 1; }
    have=$(git -C "$1" cat-file blob "$TARGET:$3" | sha256sum) || { echo "không đọc được tệp ở ${TARGET:0:8}"; return 1; }
    have=${have%% *}
    [ "$have" = "$want" ] || { echo "SERVER_OK ghi sha256 $want, tệp ở ${TARGET:0:8} có sha256 $have"; return 1; }
    echo "$why"
}
env_names() { # env_names <git dir> <commit>: env('X') names in config/bootstrap + keys of .env.example
    { git -C "$1" grep -ohE "env\(['\"][A-Z][A-Z0-9_]*" "$2" -- config bootstrap 2>/dev/null | sed -E "s/^env\(['\"]//"
      git -C "$1" show "$2:.env.example" 2>/dev/null | sed -nE 's/^#?[[:space:]]*([A-Z][A-Z0-9_]*)=.*/\1/p'; } | LC_ALL=C sort -u
}
vite_inputs() { # vite_inputs <git dir> <commit>: the input files of vite.config.js
    git -C "$1" show "$2:vite.config.js" | grep -E 'input' | grep -oE "resources/[^'\"]+" | sort -u
}
sched_names() { # the jobs a schedule:list output names (artisan commands and job classes), sorted
    { grep -oE 'artisan [a-z][a-z0-9:_-]*|App\\[A-Za-z0-9\\]+' || true; } | sed -E 's/^artisan //' | LC_ALL=C sort -u
}

# analyse <git dir>: everything the plan and step 1 decide from git alone. Sets CLASSES, ADDED_MIGS, FLAGS[],
# NEW_ENV; dies on a stop class, an undeclared or stale declaration, a migration list mismatch or an unreviewed
# raw/non-additive migration.
declare -A FLAGS=() EDITS=()
analyse() {
    local g=$1 rows c k m n x s p why detected want
    git -C "$g" cat-file -e "$TARGET^{commit}" 2>/dev/null || die "chưa thấy commit đích $TARGET"
    git -C "$g" merge-base --is-ancestor "$OLD" "$TARGET" || die "đích không nối tiếp thẳng từ $OLD"
    rows=$(classify "$g" "$OLD" "$TARGET")
    [ -n "$rows" ] || die "không có thay đổi nào giữa $OLD và $TARGET"
    echo "Thay đổi theo nhóm ($(printf '%s\n' "$rows" | wc -l) tệp):"
    printf '%s\n' "$rows" | cut -f1 | sort | uniq -c | while read -r n c; do
        k=$(kind_of "$c"); [ "$c" != migration-edit ] || k="$k, trừ tệp sửa khớp MIG_EDIT_OK"
        [ "$c" != server ] || k="$k, trừ config/octane.php khớp SERVER_OK"
        printf '     %-14s %5s tệp  (%s)\n' "$c" "$n" "$k"
    done
    x=
    while IFS=$'\t' read -r c s p; do
        [ -n "$p" ] || continue
        if [ "$c" = unknown ]; then x="$x${x:+$'\n'}$c"$'\t'"$s"$'\t'"$p"
        elif why=$(server_ok "$g" "$s" "$p"); then
            echo "OK   $p sửa đúng tệp đã duyệt (SERVER_OK): $why"
            git -C "$g" -c core.quotePath=false diff --no-ext-diff --no-color --text --no-textconv "$OLD" "$TARGET" -- "$p" | sed 's/^/       | /'
        else x="$x${x:+$'\n'}$c"$'\t'"$s"$'\t'"$p  ← $why"; fi
    done <<< "$(printf '%s\n' "$rows" | awk -F'\t' '$1=="unknown"||$1=="server"')"
    for p in "${!SERVER_OK[@]}"; do   # one that did not match stops below as server; a key for a file this release leaves alone is stale
        awk -F'\t' -v p="$p" '$1=="server"&&$3==p{f=1} END{exit !f}' <<< "$rows" || die "SERVER_OK nêu tệp không được sửa trong bản này: $p"
    done
    # an edited migration (prod already ran it) passes only when MIG_EDIT_OK pins its bytes at TARGET; it stays out of
    # MIGRATIONS: never staged, never run again
    EDITS=()
    while IFS=$'\t' read -r c s p; do
        [ -n "$p" ] || continue
        m=${p#database/migrations/}; m=${m%.php}
        if why=$(mig_edit_check "$g" "$s" "$m"); then EDITS[$m]=1; else x="$x${x:+$'\n'}$c"$'\t'"$s"$'\t'"$p  ← $why"; fi
    done <<< "$(printf '%s\n' "$rows" | awk -F'\t' '$1=="migration-edit"')"
    if [ -n "$x" ]; then printf '%s\n' "$x" | sed 's/^/     DỪNG  /'; die "có tệp thuộc nhóm phải dừng (lạ, cấu hình máy chủ, hoặc migration bị sửa/xóa; một migration đã chạy trên prod mà bị sửa, hoặc config/octane.php, chỉ qua được khi MIG_EDIT_OK, SERVER_OK ghi đúng sha256 của tệp ở đích và lý do)"; fi
    CLASSES=$(printf '%s\n' "$rows" | cut -f1 | sort -u | tr '\n' ' ')
    detected=$(for c in $CLASSES; do [ "$(kind_of "$c")" != declare ] || echo "$c"; done | sort -u | joinw)
    want=$(printf '%s\n' "${DECLARED[@]}" | sort -u | joinw)
    [ "$detected" = "$want" ] || die "nhóm cần khai báo: thấy '$detected', tệp khai báo ghi '$want' (DECLARED phải khớp đúng)"
    echo "OK   nhóm cần khai báo khớp tệp khai báo: ${want:-không có}"
    ADDED_MIGS=$(printf '%s\n' "$rows" | awk -F'\t' '$1=="migration" {print $3}' | sed -E 's#^database/migrations/##; s#\.php$##' | sort)
    expect "migration mới (theo thứ tự tên)" "$(printf '%s\n' "$ADDED_MIGS" | joinw)" "$(printf '%s\n' "${MIGRATIONS[@]}" | joinw)"
    local shrink=
    for m in "${MIGRATIONS[@]}"; do
        FLAGS[$m]=$(mig_flags "$g" "$TARGET" "$m")
        # read as one line: a SQL statement may break between its words
        grep -qiE -e "$MIG_SHRINK" <<< "$(mig_scan "$g" "$TARGET" "$m" | tr '\n' ' ')" && shrink="$shrink $m"
        # outside a transaction each statement commits alone: a column change followed by a long step (an index,
        # CONCURRENTLY or not, a key, a foreign key, VALIDATE) leaves PgBouncer's plans for that table stale for as long
        # as the step runs, and every select * on it fails with «cached plan». No pattern reads that (nor even whether a
        # file touches a table) reliably from PHP, so a person states it: every such file needs its reason in MIG_NOTX_OK
        if [[ " ${FLAGS[$m]} " == *" concurrent "* ]]; then
            [ -n "${MIG_NOTX_OK[$m]:-}" ] || die "migration $m chạy ngoài giao dịch (\$withinTransaction = false): tệp khai báo phải ghi trong MIG_NOTX_OK vì sao tệp không vừa đổi cột vừa có bước dài sau đó (chỉ mục CONCURRENTLY hay thường, khóa, khóa ngoại, VALIDATE). Nếu có cả hai: tách làm hai tệp, tệp đầu chỉ có lệnh đổi cột ngắn; để chung thì suốt bước dài, truy vấn qua PgBouncer vào bảng đó báo lỗi «cached plan» (.claude/rules/migrations.md)"
        fi
        case " ${FLAGS[$m]} " in *" raw "*|*" nonadd "*)
            [ -n "${MIG_OK[$m]:-}" ] || die "migration $m có SQL viết tay hoặc thay đổi không chỉ thêm (${FLAGS[$m]}): tệp khai báo phải ghi lý do trong MIG_OK"
        esac
        x=restart; case " ${FLAGS[$m]} " in *" table "*) ;; *) x=no-restart ;; esac
        [ -z "${PGB_SKIP[$m]:-}" ] || x="no-restart (PGB_SKIP: ${PGB_SKIP[$m]})"
        note "migration $m: [${FLAGS[$m]:-không cờ}] PgBouncer: $x${MIG_OK[$m]:+; duyệt: ${MIG_OK[$m]}}${MIG_NOTX_OK[$m]:+; ngoài giao dịch: ${MIG_NOTX_OK[$m]}}"
    done
    for m in "${!MIG_OK[@]}" "${!MIG_NOTX_OK[@]}" "${!PGB_SKIP[@]}"; do
        grep -qxF "$m" <<< "$(printf '%s\n' "${MIGRATIONS[@]}")" || die "tệp khai báo nêu migration không có trong bản này: $m"
    done
    for m in "${!MIG_EDIT_OK[@]}"; do   # every edit left in the range already passed above: a key beyond them is stale
        [ -n "${EDITS[$m]:-}" ] || die "MIG_EDIT_OK nêu migration không bị sửa trong bản này: $m"
    done
    while IFS= read -r m; do   # each accepted edit: its reason and the whole change, in the plan and in the run log
        [ -n "$m" ] || continue
        [[ "${MIG_EDIT_OK[$m]}" =~ $MIG_EDIT_RE ]]
        note "migration sửa $m (đã chạy trên prod, không chạy lại): sha256 ở ${TARGET:0:8} khớp MIG_EDIT_OK; lý do: ${BASH_REMATCH[2]}"
        git -C "$g" -c core.quotePath=false diff --no-ext-diff --no-color --text --no-textconv "$OLD" "$TARGET" -- "database/migrations/$m.php" | sed 's/^/       | /'
    done <<< "$(printf '%s\n' "${!EDITS[@]}" | LC_ALL=C sort)"
    NEW_ENV=$(LC_ALL=C comm -13 <(env_names "$g" "$OLD") <(env_names "$g" "$TARGET") | joinw)
    note "khóa .env mới mà code đọc: ${NEW_ENV:-không có}"
    x=$(git -C "$g" diff --name-only "$OLD" "$TARGET" -- routes/console.php)
    if [ -n "$x" ]; then note "lịch chạy: thêm '${SCHEDULE_ADDED[*]:-}', bớt '${SCHEDULE_REMOVED[*]:-}' (bước 8 so với schedule:list thật)"; fi
    if [ "${#SCHEDULE_ADDED[@]}" -gt 0 ] || [ "${#SCHEDULE_REMOVED[@]}" -gt 0 ]; then
        [ -n "$x" ] || die "tệp khai báo ghi đổi lịch chạy nhưng routes/console.php không đổi"
    fi
    case " $CLASSES " in *" sanitizer "*) note "bộ lọc nội dung đổi: chạy thử (không ghi)${RESANITIZE:+, chế độ: $RESANITIZE}" ;; esac
    [ "${RESANITIZE:-dry-run}" = dry-run ] || [ "${RESANITIZE:-}" = apply ] || die "RESANITIZE chỉ nhận dry-run hoặc apply"
    if [ "${RESANITIZE:-dry-run}" = apply ]; then case " $CLASSES " in *" sanitizer "*) ;; *) die "RESANITIZE=apply nhưng bộ lọc nội dung không đổi" ;; esac; fi
    case " $CLASSES " in *" content-pack "*) note "gói nội dung đổi: chỉ báo, bản này không nạp gói" ;; esac
    for k in "${ONEOFFS[@]}" "${ONEOFFS_PRE[@]}"; do declare -F "oneoff_$k" >/dev/null || die "thiếu hàm oneoff_$k trong tệp khai báo"; done
    for k in "${ONEOFFS_PRE[@]}"; do
        if grep -qxF -- "$k" <<< "$(printf '%s\n' "${ONEOFFS[@]}")"; then die "một lần $k có trong cả ONEOFFS và ONEOFFS_PRE: chỉ được chạy một lần"; fi
    done
    [ "${#ONEOFFS_PRE[@]}" = 0 ] || note "một lần trước khi nạp lại (sau optimize, code mới, worker cũ còn phục vụ; ghi phải vô hại với code cũ): ${ONEOFFS_PRE[*]}"
    for x in "${SCHEMA_REMOVED_OK[@]}"; do   # the CATALOG_SQL line shapes; a column type may hold spaces ("timestamp(0) with time zone")
        [[ "$x" =~ $SNAP_COL ]] || [[ "$x" =~ $SNAP_IDX ]] || [[ "$x" =~ $SNAP_CON ]] \
            || die "SCHEMA_REMOVED_OK: dòng '$x' không theo dạng col|bảng|cột|kiểu|null, idx|bảng|tên|valid hoặc con|bảng|tên|loại|validated của bản chụp cấu trúc bảng"
    done
    note "cấu trúc bảng được phép bớt/đổi (SCHEMA_REMOVED_OK, so đúng từng dòng ở bước 4): ${SCHEMA_REMOVED_OK[*]:-không dòng nào}"
    # step 4 runs the migrations before it compares the snapshot: an undeclared drop stops it with prod migrated and the
    # old code serving, and the fixed release file cannot resume that run (its hash is pinned), so read it here first
    if [ -n "$shrink" ]; then
        note "migration bớt/đổi cấu trúc bảng (xoá, đổi tên, đổi kiểu hay NOT NULL):$shrink"
        if [ "${#SCHEMA_REMOVED_OK[@]}" = 0 ]; then
            [ -n "$SCHEMA_REMOVED_NONE" ] || die "migration$shrink xoá hay đổi cấu trúc bảng nhưng SCHEMA_REMOVED_OK trống: ghi đủ mọi dòng col|…, idx|…, con|… sẽ mất hay đổi ở bước 4 (một khoá unique mất cả dòng con| lẫn idx| của nó; một cột mất kéo theo chỉ mục và ràng buộc trên nó; chắc nhất là comm -23 bản chụp trước và sau một lần chạy thử), hoặc ghi lý do trong SCHEMA_REMOVED_NONE nếu không dòng nào của bản chụp đổi"
            note "không dòng nào của bản chụp đổi (SCHEMA_REMOVED_NONE): $SCHEMA_REMOVED_NONE"
        fi
    fi
    [ -z "$SCHEMA_REMOVED_NONE" ] || [ -n "$shrink" ] || die "SCHEMA_REMOVED_NONE có lý do nhưng không migration nào của bản này xoá hay đổi cấu trúc bảng"
    [ -z "$SCHEMA_REMOVED_NONE" ] || [ "${#SCHEMA_REMOVED_OK[@]}" = 0 ] || die "SCHEMA_REMOVED_NONE và SCHEMA_REMOVED_OK không đi cùng nhau: có dòng bớt/đổi thì bỏ SCHEMA_REMOVED_NONE"
    VITE=$(vite_inputs "$g" "$TARGET" | joinw)
    for x in "${BUILD_DYNAMIC[@]}"; do
        git -C "$g" cat-file -e "$TARGET:$x" 2>/dev/null || die "BUILD_DYNAMIC: không có tệp $x ở ${TARGET:0:8}"
    done
    for x in "${BUILD_MARKERS[@]}"; do   # "<vite input> <string>": a string this range adds to resources/
        n=${x%% *} m=${x#* }
        [ -n "$m" ] && [ "$m" != "$x" ] || die "BUILD_MARKERS: '$x' cần dạng '<input của vite> <chuỗi>'"
        case " $VITE " in *" $n "*) ;; *) die "BUILD_MARKERS: $n không phải input của vite.config.js" ;; esac
        git -C "$g" grep -qF -- "$m" "$TARGET" -- resources || die "BUILD_MARKERS: '$m' không có trong resources/ ở ${TARGET:0:8}"
        if git -C "$g" grep -qF -- "$m" "$OLD" -- resources; then die "BUILD_MARKERS: '$m' đã có ở ${OLD:0:7}: không chứng minh được bản build mới"; fi
    done
    [ "${#BUILD_DYNAMIC[@]}" = 0 ] && [ "${#BUILD_MARKERS[@]}" = 0 ] || note "bản build: phần tải sau ${BUILD_DYNAMIC[*]:-không}; chuỗi mới: ${#BUILD_MARKERS[@]}"
    if declare -F release_git >/dev/null; then release_git "$g"; fi   # the release's own git checks (plan and step 1)
}

# ---------------------------------------------------------------- state
need_state() { [ -s "$STATE/$1" ] || die "thiếu $STATE/$1 (bước $2 chưa chạy xong lần nào); chạy lại từ bước $2"; }
fresh() { local age; age=$(( $(date +%s) - $(stat -c %Y "$1") )); [ "$age" -le "$MAX_AGE" ] || die "$2 đã cũ ($(( age / 60 )) phút, quá $(( MAX_AGE / 3600 )) giờ). $3"; }
dump_fresh() {
    if [ "$(git -C "$PROD" rev-parse HEAD)" != "$OLD" ]; then echo "Bỏ qua kiểm tra bản sao lưu: code đã rời ${OLD:0:7}."; return 0; fi
    need_state dump 2
    local f; f=$(cat "$STATE/dump")
    [ -s "$f" ] || die "không thấy bản sao lưu $f. Chạy lại dòng tmux với \"dump\", rồi với \"$CUR\""
    fresh "$f" "Bản sao lưu $f" "Chạy lại dòng tmux với \"dump\", rồi với \"$CUR\""
    echo "OK   bản sao lưu còn mới: $f"
}
record_run() { # the first run fixes what every later run of this deploy must match
    local want
    want=$(printf 'OLD=%s\nTARGET=%s\nENGINE_BLOB=%s\nRELEASE_SHA=%s\n' "$OLD" "$TARGET" "$ENGINE_BLOB" "$RELEASE_SHA")
    if [ -s "$STATE/run.env" ]; then
        [ "$(cat "$STATE/run.env")" = "$want" ] || { diff <(cat "$STATE/run.env") <(printf '%s\n' "$want") || true; die "lần chạy này khác bản ghi lần đầu (bộ khung hoặc tệp khai báo đã đổi): từ chối"; }
        echo "OK   cùng bộ khung và tệp khai báo với lần chạy đầu"
    else
        printf '%s\n' "$want" > "$STATE/run.env"; echo "Ghi lần chạy đầu: $STATE/run.env"
    fi
}
has_class() { case " $(cat "$STATE/classes" 2>/dev/null) " in *" $1 "*) return 0 ;; esac; return 1; }
restart_needed() { local m; for m in "${MIGRATIONS[@]}"; do [ "$(pgb_needed "$m")" = 1 ] && return 0; done; return 1; }
pgb_needed() { [ -z "${PGB_SKIP[$1]:-}" ] && case " $(cat "$STATE/flags-$1" 2>/dev/null) " in *" table "*) true ;; *) false ;; esac && echo 1 || echo 0; }

# ---------------------------------------------------------------- migrations
pending() { # pending [runner [args]]: sets PENDING; a failing migrate:status stops with its output
    local run=${1:-ops} st; shift || true
    if ! st=$("$run" php artisan migrate:status --database=pgsql_admin "$@" 2>&1); then printf '%s\n' "$st"; die "migrate:status lỗi (thông báo ở trên)"; fi
    PENDING=$(printf '%s\n' "$st" | grep Pending | grep -oE '[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+' | sort || true)
}
stage() { # stage <name>…: exactly those files of TARGET, byte for byte, into MIGDIR
    local m
    rm -rf "$MIGDIR"; ( umask 077 && mkdir -p "$MIGDIR" )
    for m in "$@"; do
        git -C "$PROD" show "$TARGET:database/migrations/$m.php" > "$MIGDIR/$m.php"
        expect "tệp $m.php giống bản ở ${TARGET:0:8}" "$(git hash-object --no-filters "$MIGDIR/$m.php")" "$(git -C "$PROD" rev-parse "$TARGET:database/migrations/$m.php")"
    done
    expect "số tệp migration đem chạy" "$(find "$MIGDIR" -maxdepth 1 -type f -name '*.php' | wc -l)" "$#"
}
run_migrate() { # run_migrate <name> <restart 0|1>: one file; lock timeout or deadlock (40P01) → retry (3 tries, 20 s apart);
    # a flagged file restarts PgBouncer after EVERY attempt, failed ones included (it may have committed a step); Horizon
    # is down from before the first attempt until after the last restart, so its jobs meet neither
    local try rc out=$STATE/migrate-out
    [ "$2" = 0 ] || horizon_down
    for try in 1 2 3; do
        if [ "$2" != 0 ]; then quiet_second; SCHEMA=plans; fi
        MIGRATING=1; tick_start   # after the wait: in it nothing runs yet
        rc=0
        ops_mig php artisan migrate --database=pgsql_admin --force --path=/deploy-migrations --realpath 2>&1 | tee "$out" || rc=$?
        MIGRATING=; tick_stop
        [ "$2" = 0 ] || pgb_drop
        [ "$rc" != 0 ] || break
        grep -qiE 'lock timeout|55P03|deadlock detected|40P01' "$out" || { rm -f "$out"; die "migrate $1 lỗi (không phải hết giờ chờ khóa hay kẹt khóa); xem log"; }
        [ "$try" -lt 3 ] || { rm -f "$out"; die "migrate $1 chưa lấy được khóa bảng (hết giờ chờ hoặc kẹt khóa) sau 3 lần"; }
        echo "Chưa lấy được khóa bảng hoặc bị kẹt khóa (lần $try); thử lại sau $LOCK_RETRY_SLEEP giây"; sleep "$LOCK_RETRY_SLEEP"
    done
    [ "$2" = 0 ] || horizon_start
    rm -f "$out"
}
CATALOG_SQL="SELECT 'col|'||c.relname||'|'||a.attname||'|'||format_type(a.atttypid, a.atttypmod)||'|'||CASE WHEN a.attnotnull THEN 'notnull' ELSE 'null' END
    FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname = 'public' AND c.relkind IN ('r','p') AND NOT c.relispartition AND a.attnum > 0 AND NOT a.attisdropped
  UNION ALL SELECT 'idx|'||t.relname||'|'||i.relname||'|'||CASE WHEN x.indisvalid AND x.indisready THEN 'valid' ELSE 'INVALID' END
    FROM pg_index x JOIN pg_class i ON i.oid = x.indexrelid JOIN pg_class t ON t.oid = x.indrelid JOIN pg_namespace n ON n.oid = t.relnamespace
    WHERE n.nspname = 'public' AND NOT t.relispartition
  UNION ALL SELECT 'con|'||t.relname||'|'||k.conname||'|'||k.contype::text||'|'||CASE WHEN k.convalidated THEN 'validated' ELSE 'NOT-VALID' END
    FROM pg_constraint k JOIN pg_class t ON t.oid = k.conrelid JOIN pg_namespace n ON n.oid = t.relnamespace
    WHERE n.nspname = 'public' AND NOT t.relispartition
  ORDER BY 1"
# one field of a snapshot line: anything but the separator and control characters (spaces, brackets, quotes ok)
SNAP_F='[^|[:cntrl:]]+'
SNAP_COL="^col\\|$SNAP_F\\|$SNAP_F\\|$SNAP_F\\|(null|notnull)\$"
SNAP_IDX="^idx\\|$SNAP_F\\|$SNAP_F\\|(valid|INVALID)\$"
SNAP_CON="^con\\|$SNAP_F\\|$SNAP_F\\|[a-z]\\|(validated|NOT-VALID)\$"
catalog() { # sorted here, in byte order: comm and the exact SCHEMA_REMOVED_OK compare must not follow the DB collation
    q "$CATALOG_SQL" | LC_ALL=C sort > "$STATE/$1"; [ -s "$STATE/$1" ] || die "không đọc được cấu trúc bảng"
}
catalog_delta() { # print what step 4 changed; every NEW index must be valid and every NEW foreign key validated
    local added removed bad want
    added=$(LC_ALL=C comm -13 "$STATE/catalog-before" "$STATE/catalog-after")
    removed=$(LC_ALL=C comm -23 "$STATE/catalog-before" "$STATE/catalog-after")
    echo "Cấu trúc bảng thêm ($(printf '%s' "$added" | grep -c . || true) dòng):"; printf '%s\n' "$added" | sed '/^$/d; s/^/     + /'
    if [ -n "$removed" ]; then echo "Cấu trúc bảng bớt/đổi:"; printf '%s\n' "$removed" | sed 's/^/     - /'; fi
    bad=$(printf '%s\n' "$added" | grep -E '^idx\|.*\|INVALID$|^con\|[^|]*\|[^|]*\|f\|NOT-VALID$' || true)
    [ -z "$bad" ] || { printf '%s\n' "$bad" | sed 's/^/     LỖI /'; die "chỉ mục mới chưa hợp lệ hoặc khóa ngoại mới chưa VALIDATE"; }
    # a dropped or changed column, index or constraint passes only when the release lists exactly those lines
    want=$(printf '%s\n' "${SCHEMA_REMOVED_OK[@]}" | sed '/^$/d' | LC_ALL=C sort)
    if [ "$removed" != "$want" ]; then
        { LC_ALL=C comm -23 <(printf '%s\n' "$want" | sed '/^$/d') <(printf '%s\n' "$removed" | sed '/^$/d') | sed 's/^/     khai báo mà không bớt\/đổi: /'
          LC_ALL=C comm -13 <(printf '%s\n' "$want" | sed '/^$/d') <(printf '%s\n' "$removed" | sed '/^$/d') | sed 's/^/     bớt\/đổi mà không khai báo: /'; } || true
        die "cấu trúc bảng bớt/đổi khác đúng danh sách SCHEMA_REMOVED_OK của tệp khai báo"
    fi
    echo "OK   chỉ mục mới hợp lệ, khóa ngoại mới đã VALIDATE, bớt/đổi đúng SCHEMA_REMOVED_OK (${#SCHEMA_REMOVED_OK[@]} dòng)"
}

# ---------------------------------------------------------------- steps
s0() {
    local head x p runs pages
    for x in docker git gh jq pnpm gzip flock sha256sum; do command -v "$x" >/dev/null || die "máy chưa có lệnh $x"; done
    [ -z "$(git -C "$PROD" status --porcelain --untracked-files=no)" ] || die "cây prod có tệp sửa tay"
    head=$(git -C "$PROD" rev-parse HEAD); echo "Prod đang ở $head"
    case "$head" in "$OLD") ;; "$TARGET") echo "Code đã ở đích (chạy lại sau một lần dừng)."; MIXED=1 ;; *) die "prod ở commit lạ $head (cần $OLD)" ;; esac
    docker image inspect "$IMAGE" >/dev/null || die "chưa có image $IMAGE"
    [ -s "$SECRETS" ] || die "thiếu tệp mật khẩu superuser cho bước migrate"
    for x in app horizon scheduler pg pgbouncer valkey; do expect "container $PREFIX$x đang chạy" "$(docker inspect -f '{{.State.Running}}' "$PREFIX$x")" "true"; done
    # a run stopped halfway may have left no config cache; step 8 asks again and then insists
    if [ "$head" = "$OLD" ]; then log_channel || note "chưa có cấu hình lưu sẵn của app: bước 8 kiểm nơi ghi nhật ký"; fi
    # kept across a resume: step 8 also counts what went wrong before the reload
    [ -s "$STATE/log-start" ] || stat -c %s "$PROD/storage/logs/laravel.log" > "$STATE/log-start" 2>/dev/null || echo 0 > "$STATE/log-start"
    runs=$(gh run list -R "$REPO" --workflow ci.yml --commit "$TARGET" --json event,status,conclusion) || die "không đọc được CI trên GitHub (gh)"
    x=$(printf '%s' "$runs" | jq -r 'if length > 0 and all(.status == "completed" and .conclusion == "success") and any(.event == "schedule" or .event == "workflow_dispatch") then "xanh" else "chưa" end')
    expect "CI đầy đủ trên ${TARGET:0:8}" "$x" "xanh"
    x=$(df -Pk "$BK" | awk 'NR==2 {print int($4/1048576)}'); [ "$x" -ge "$MIN_DISK_GB" ] || die "ổ sao lưu còn ${x} GB (cần $MIN_DISK_GB GB)"; echo "OK   ổ sao lưu còn ${x} GB"
    if [ "$head" = "$OLD" ]; then
        art --version > "$STATE/laravel-version"; echo "Laravel: $(cat "$STATE/laravel-version")"
        : > "$STATE/pages-before"
        for p in "${PAGES[@]}"; do x=$(code "$p" '%{http_code}'); [ "$x" != 000 ] || die "trang $p không trả lời"; printf '%s %s\n' "$p" "$x" >> "$STATE/pages-before"; done
        if declare -F release_pages >/dev/null; then   # pages found in the DB now (a post, a product): 200 before, re-checked in steps 4 and 8
            pages=$(release_pages)
            for p in $pages; do
                [[ "$p" =~ ^/[A-Za-z0-9/_.~%-]*$ ]] || die "release_pages trả đường dẫn lạ"
                awk -v p="$p" '$1==p {f=1} END {exit !f}' "$STATE/pages-before" && continue
                expect "trang $p (release_pages) trước khi triển khai" "$(code "$p" '%{http_code}')" "200"
                printf '%s 200\n' "$p" >> "$STATE/pages-before"
            done
        fi
        cat "$STATE/pages-before"
        for p in / /admin/login; do expect "trang $p trước khi triển khai" "$(awk -v p="$p" '$1==p {print $2}' "$STATE/pages-before")" "200"; done
        docker exec "${PREFIX}scheduler" php artisan schedule:list | sched_names > "$STATE/schedule-before"
        echo "Lịch chạy hiện có: $(tr '\n' ' ' < "$STATE/schedule-before")"
        if declare -F release_before >/dev/null; then release_before; fi
    else
        for x in laravel-version pages-before schedule-before; do need_state "$x" 0; done
    fi
}
s1() {
    local x k missing=
    git -C "$PROD" fetch -q origin
    analyse "$PROD"
    printf '%s\n' "$CLASSES" > "$STATE/classes"
    for k in "${MIGRATIONS[@]}"; do printf '%s\n' "${FLAGS[$k]}" > "$STATE/flags-$k"; done
    # new env keys: names only, against prod .env (a missing one would silently fall back to its default)
    for k in $NEW_ENV; do
        if ! grep -qxF "$k" <<< "$(sed -nE 's/^([A-Za-z_][A-Za-z0-9_]*)=.*/\1/p' "$PROD/.env")"; then
            grep -qxF "$k" <<< "$(printf '%s\n' "${ENV_DEFAULT_OK[@]}")" && { note "khóa .env $k chưa có trên prod: dùng mặc định (tệp khai báo cho phép)"; continue; }
            missing="$missing $k"
        fi
    done
    [ -z "$missing" ] || die "prod .env thiếu khóa mới:$missing (thêm vào .env rồi tạo lại container, hoặc ghi vào ENV_DEFAULT_OK nếu mặc định là đúng)"
    echo "OK   khóa .env mới: ${NEW_ENV:-không có}"
    local new old
    new=$(git -C "$PROD" show "$TARGET:composer.lock" | jq -c '[.packages[] | {name, version}]' | sha256sum | cut -c1-16)
    old=$(git -C "$PROD" show "$OLD:composer.lock" | jq -c '[.packages[] | {name, version}]' | sha256sum | cut -c1-16)
    if has_class composer-lock; then
        note "gói PHP đổi (khai báo composer-lock):"
        diff <(git -C "$PROD" show "$OLD:composer.lock" | jq -r '.packages[] | .name + " " + .version') \
             <(git -C "$PROD" show "$TARGET:composer.lock" | jq -r '.packages[] | .name + " " + .version') | grep '^[<>]' | sed 's/^/     /' || true
        case "$(diff <(git -C "$PROD" show "$OLD:composer.lock" | jq -r '.packages[] | .name + " " + .version') <(git -C "$PROD" show "$TARGET:composer.lock" | jq -r '.packages[] | .name + " " + .version') || true)" in
            *ezyang/htmlpurifier*) has_class sanitizer || die "ezyang/htmlpurifier đổi: phải khai báo thêm nhóm sanitizer" ;;
        esac
    else
        expect "gói PHP chạy trên prod (không tính gói dev)" "$new" "$old"
    fi
}
s2() {
    local f n parts prev min=20480 made copies
    f=$BK/prod-predeploy-${TARGET:0:8}-$TS.sql.gz
    parts=$(q "SELECT count(*) FROM pg_class WHERE relkind = 'p' AND relnamespace = 'public'::regnamespace")
    ( umask 077; docker exec "${PREFIX}pg" sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" pg_dump --no-password -U "$POSTGRES_USER" bswebsaas' | gzip -9 > "$f" )
    chmod 600 "$f"; gzip -t "$f"
    # at least 90% of the largest earlier pre-deploy dump (a fixed floor misfired on a 65 KB DB)
    prev=$(find "$BK" -maxdepth 1 -name 'prod-predeploy-*.sql.gz' ! -path "$f" -printf '%s %p\n' | sort -n | tail -1 | cut -d' ' -f2- || true)
    [ -z "$prev" ] || min=$(( $(stat -c %s "$prev") * 9 / 10 ))
    n=$(stat -c %s "$f"); [ "$n" -ge "$min" ] || die "bản sao lưu nhỏ bất thường ($n byte; cần ít nhất $min byte)"
    expect "bản sao lưu đủ tới cuối" "$(gzip -dc "$f" | tail -8 | grep -c '^-- PostgreSQL database dump complete$' || true)" "1"
    # every plain table has its data block (a partitioned parent has none: its months carry the rows)
    made=$(gzip -dc "$f" | grep -cE '^CREATE TABLE public\.' || true)
    copies=$(gzip -dc "$f" | grep -cE '^COPY public\.' || true)
    expect "bản sao lưu: số khối dữ liệu = số bảng − bảng cha chia tháng" "$copies" "$(( made - parts ))"
    expect "bản sao lưu có bảng migrations" "$(gzip -dc "$f" | grep -c '^COPY public\.migrations ' || true)" "1"
    printf '%s\n' "$f" > "$STATE/dump"
    echo "OK   sao lưu: $f ($(stat -c %s "$f") byte)"
}
s3() {
    local x
    dump_fresh
    need_state classes 1
    if [ "${#MIGRATIONS[@]}" = 0 ]; then
        q "SELECT max(migration COLLATE \"C\") FROM migrations" > "$STATE/prev-migration"
        echo "Bản này không có migration. Migration mới nhất trên prod: $(cat "$STATE/prev-migration")"
        date '+%F %T' > "$STATE/s3-ok"; return 0
    fi
    if [ -s "$STATE/s3-ok" ]; then echo "Bỏ qua bước 3: đã qua lúc $(cat "$STATE/s3-ok") (bước 4 chạy lại an toàn)."; return 0; fi
    # the newest migration prod ran BEFORE this release's own, for step 7. Written on every attempt of step 3
    # (the database may have changed since a failed one) and never later: once step 3 passed, the line above
    # skips, and step 4 runs no file before that
    q "SELECT max(migration COLLATE \"C\") FROM migrations" > "$STATE/prev-migration"
    pending; expect "migration của bản cũ còn chờ" "${PENDING:-không}" "không"
    stage "${MIGRATIONS[@]}"
    pending ops_mig --path=/deploy-migrations --realpath
    expect "migration chờ trên prod = tệp mới của bản này" "$(printf '%s\n' "$PENDING" | joinw)" "$(printf '%s\n' "${MIGRATIONS[@]}" | sort | joinw)"
    expect "phiên 'idle in transaction' quá 60 giây" "$(q "SELECT count(*) FROM pg_stat_activity WHERE state LIKE 'idle in transaction%' AND xact_start < now() - interval '60 seconds'")" "0"
    catalog catalog-before
    echo "OK   chụp cấu trúc bảng trước migrate: $(wc -l < "$STATE/catalog-before") dòng"
    if declare -F release_check >/dev/null; then release_check; fi
    rm -rf "$MIGDIR"
    date '+%F %T' > "$STATE/s3-ok"
}
s4() {
    local m r head x p want
    rm -f "$STATE/s4-ok"
    need_state s3-ok 3; need_state pages-before 0
    head=$(git -C "$PROD" rev-parse HEAD)
    if [ "${#MIGRATIONS[@]}" = 0 ]; then date +%s > "$STATE/s4-ok"; echo "Không có migration."; return 0; fi
    if [ "$head" = "$TARGET" ]; then
        MIXED=1; echo "Code đã ở đích: migration đã chạy ở lần trước, chỉ kiểm tra lại."
        expect "đã ghi đủ migration của bản này" "$(q "SELECT count(*) FROM migrations WHERE migration IN ($(printf "'%s'," "${MIGRATIONS[@]}" | sed 's/,$//'))")" "${#MIGRATIONS[@]}"
        date +%s > "$STATE/s4-ok"; return 0
    fi
    expect "commit prod (code cũ vẫn chạy trong bước này)" "$head" "$OLD"
    dump_fresh
    for m in "${MIGRATIONS[@]}"; do
        r=$(pgb_needed "$m")
        if [ -s "$STATE/mig-$m" ]; then echo "Bỏ qua $m: đã chạy lúc $(cat "$STATE/mig-$m")"; continue; fi
        [ -s "$STATE/catalog-pre-$m" ] || catalog "catalog-pre-$m"   # kept across a resume: a cut-off attempt may have committed a step
        stage "$m"
        pending ops_mig --path=/deploy-migrations --realpath
        if [ -z "$PENDING" ]; then
            echo "$m đã được ghi (lần trước dừng sau khi chạy xong)"
            if [ "$r" != 0 ]; then SCHEMA=plans; horizon_again pgb; fi   # a stop in the wait restarts PgBouncer itself
        else
            expect "chờ chạy" "$PENDING" "$m"
            case " $(cat "$STATE/flags-$m") " in *" concurrent "*)
                note "phiên idle in transaction lúc này: $(q "SELECT count(*) FROM pg_stat_activity WHERE state LIKE 'idle in transaction%'") (chỉ mục CONCURRENTLY chờ chúng xong)" ;;
            esac
            echo "Chạy $m (PgBouncer khởi động lại sau đó: $([ "$r" = 1 ] && echo có || echo không))"
            run_migrate "$m" "$r"
            pending ops_mig --path=/deploy-migrations --realpath
            expect "$m còn chờ" "${PENDING:-không}" "không"
        fi
        if [ "$r" = 0 ]; then   # no PgBouncer restart after this file: its columns must not have changed
            catalog "catalog-post-$m"
            x=$(diff <(grep '^col|' "$STATE/catalog-pre-$m") <(grep '^col|' "$STATE/catalog-post-$m") || true)
            if [ -n "$x" ]; then
                printf '%s\n' "$x" | sed -n 's/^< /     - /p; s/^> /     + /p'
                SCHEMA=plans   # the stop restarts PgBouncer: the old code must not keep plans of the old columns
                die "$m đổi cột của bảng nhưng không khởi động lại PgBouncer sau nó${PGB_SKIP[$m]:+ (PGB_SKIP: ${PGB_SKIP[$m]})}: tệp khai báo sai, nhắn AI"
            fi
        fi
        date '+%F %T' > "$STATE/mig-$m"
    done
    rm -rf "$MIGDIR"
    catalog catalog-after
    catalog_delta
    if declare -F release_schema >/dev/null; then release_schema; fi
    wait_up   # the OLD code on the new schema: the rollback verdict, live, on every page of step 0 (a post and a product read the translation tables)
    while read -r p want; do expect "trang $p (code cũ trên cấu trúc bảng mới; trước: $want)" "$(code "$p" '%{http_code}')" "$want"; done < "$STATE/pages-before"
    SCHEMA=
    date +%s > "$STATE/s4-ok"
}
# The workers in service keep their classes in memory, but Blade compiles a view again as soon as its file is newer
# than the compiled one: old workers would draw the new views, with calls and data only the new code has (an error
# page to visitors until the reload). So the compiled views are dated ahead of the files about to land and stay in
# use until view:clear, right before the reload. Left out: an admin view that Blaze folded a changed component into
# is compiled again whatever its date.
# $STATE/views-cleared: an earlier run stopped between that view:clear and the reload, while the workers in service had
# other code than the disk, so they have compiled that other code's views since. Those are not held but dropped once
# the files have moved (drop_mixed_views), and the mark goes with them: what is compiled next is of the files there.
# The mark can outlive its reason: a reload by hand after such a stop, or a run killed right after its reload. The next
# move of the files then holds nothing and drops views that were good: they are compiled again from the files there, so
# a page may answer an error until that move's own reload, and nothing wrong is kept after it.
hold_views() {
    local d=$PROD/storage/framework/views
    if [ ! -d "$d" ]; then echo "LƯU Ý: không có $d: không giữ được giao diện đã dịch sẵn cho worker cũ"; return 0; fi
    if [ ! -e "$STATE/views-cleared" ]; then find "$d" -maxdepth 1 -type f -name '*.php' -exec touch -c -d '+1 day' {} +; fi   # -c: one dropped meanwhile never comes back empty
}
drop_mixed_views() { # the mark stays when the views could not be dropped; no folder (hold_views said so) = nothing to drop
    local d=$PROD/storage/framework/views
    [ -e "$STATE/views-cleared" ] || return 0
    [ ! -d "$d" ] || find "$d" -maxdepth 1 -type f -name '*.php' -delete || return 1
    rm -f "$STATE/views-cleared"
}
drop_mixed_warn() { echo "CẢNH BÁO: chưa xoá được giao diện dịch lẫn; tới lúc nạp lại có trang có thể báo lỗi"; }
serving() { if [ -s "$STATE/serving" ]; then cat "$STATE/serving"; else echo "$OLD"; fi; }   # the commit of the last reload of this release; none yet: OLD
s5() { # from the merge to the reload in step 7 the old workers serve beside the new files: no slow call in between
    dump_fresh; need_state s4-ok 4
    if [ "$(git -C "$PROD" rev-parse HEAD)" != "$TARGET" ]; then
        hold_views
        MIXED=1
        git -C "$PROD" merge -q --ff-only "$TARGET"
        drop_mixed_views || drop_mixed_warn   # the files have moved: going on to the reload is the cure
    fi
    MIXED=1
    expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"
    composer_install
}
composer_install() { # always: also refreshes the optimized class map (a moved class must not keep a stale path)
    docker exec "${PREFIX}app" composer install --no-dev --optimize-autoloader --no-interaction
    if has_class composer-lock; then echo "Laravel: trước $(cat "$STATE/laravel-version"), bây giờ $(art --version)"
    else expect "phiên bản Laravel sau composer" "$(art --version)" "$(cat "$STATE/laravel-version")"; fi
}
build() { # the build empties public/build. A page drawn by an earlier build (kept at the edge until its site's
    # next midnight, or open in a tab loading a lazy part) must still find its CSS and JS, so every build that
    # served within ASSET_KEEP_DAYS goes back in beside the new one (never over it). The files live in one archive
    # shared by every deploy (forward, resume and rollback alike), each stamped with the last time it served.
    local mins=$(( ASSET_KEEP_DAYS * 1440 ))
    pushd "$PROD" >/dev/null
    # the per-run copies an older engine kept: one taken within the window may still back a page at the edge or in a
    # tab, so its files join the archive (stamped now) before the folders go
    mkdir -p "$ARCHIVE"
    find "$DEPLOY_RUNS" -mindepth 2 -maxdepth 2 -type d -name prev-build -mmin "-$mins" -print0 | while IFS= read -r -d '' f; do
        cp -r --update=none "$f"/. "$ARCHIVE"/   # no -p: a copied file is stamped now
    done
    find "$DEPLOY_RUNS" -mindepth 2 -maxdepth 2 -type d \( -name prev-build -o -name prev-build.tmp \) -exec rm -rf {} +
    archive_served
    pnpm install --frozen-lockfile
    if ! pnpm run build; then
        # Vite has emptied public/build: put the serving files and their manifest back, so the old code keeps serving with its assets
        restore_archived "$mins"
        if [ -s "$STATE/served-manifest.json" ]; then cp "$STATE/served-manifest.json" public/build/manifest.json; fi
        die "pnpm run build lỗi: đã trả lại tệp CSS/JS và manifest của bản đang phục vụ (code cũ vẫn đủ giao diện)"
    fi
    restore_archived "$mins"
    find "$ARCHIVE" -type f ! -mmin "-$mins" -delete
    find "$ARCHIVE" -mindepth 1 -type d -empty -delete
    echo "OK   giữ tệp CSS/JS của các bản build đã phục vụ trong $ASSET_KEEP_DAYS ngày: $(find "$ARCHIVE" -type f | wc -l) tệp"
    popd >/dev/null
}
archive_served() { # the files the serving manifest names, into the archive, stamped "served now"; the manifest into $STATE
    local f m=public/build/manifest.json
    mkdir -p "$ARCHIVE"
    if [ ! -s "$m" ]; then echo "LƯU Ý chưa có public/build/manifest.json: không có tệp nào đang phục vụ để giữ"; return 0; fi
    cp "$m" "$STATE/served-manifest.json"
    jq -r '[.[] | .file, (.css // [])[], (.assets // [])[]] | unique[]' "$m" | while IFS= read -r f; do
        case "/$f/" in */../*|//*) continue ;; esac   # a path that would leave public/build or the archive
        [ -f "public/build/$f" ] || continue
        mkdir -p "$ARCHIVE/$(dirname "$f")"
        cp "public/build/$f" "$ARCHIVE/$f"; touch "$ARCHIVE/$f"
    done
}
restore_archived() { # restore_archived <minutes>: every archived file stamped within that many minutes, never over a file there
    local f
    find "$ARCHIVE" -type f -mmin "-$1" -printf '%P\n' | while IFS= read -r f; do
        mkdir -p "public/build/$(dirname "$f")"
        cp -p --update=none "$ARCHIVE/$f" "public/build/$f"
    done
}
s6() {
    local m x f
    MIXED=1
    RESUME=5; expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"; RESUME=
    need_state s4-ok 4
    build
    m=$PROD/public/build/manifest.json
    for x in $(vite_inputs "$PROD" HEAD); do expect "bản build có $x" "$(jq -r --arg k "$x" 'has($k)' "$m")" "true"; done
    for x in "${BUILD_DYNAMIC[@]}"; do expect "bản build có phần tải sau $x" "$(jq -r --arg k "$x" '.[$k].isDynamicEntry // false' "$m")" "true"; done
    for x in "${BUILD_MARKERS[@]}"; do   # the strings this range adds land in the built file of their entry
        f=$PROD/public/build/$(jq -er --arg k "${x%% *}" '.[$k].file' "$m")
        grep -qF -- "${x#* }" "$f" || die "bản build: ${x%% *} ($f) chưa có chuỗi mới '${x#* }'"
        echo "OK   bản build: ${x%% *} có '${x#* }'"
    done
}
# The app, Horizon and the scheduler all log to one file on the host; docker logs carries no line of Laravel's
# log. So step 8 reads what the file gained since step 7 noted its size, and first makes sure the app still logs
# there: a check of a log nobody writes to always passes.
log_channel() { # dies unless the cached config logs errors to that file; returns 1 when there is no config cache
    local x lv=
    x=$(docker exec "${PREFIX}app" php -r '$c = @include "/app/bootstrap/cache/config.php"; if (! is_array($c)) { echo "no-cache\n"; exit; } $l = $c["logging"] ?? []; $ch = $l["channels"] ?? []; $d = $l["default"] ?? ""; foreach (($ch[$d]["driver"] ?? "") === "stack" ? $ch[$d]["channels"] : [$d] as $k) { echo $ch[$k]["driver"] ?? "?", "=", $ch[$k]["path"] ?? "?", " ", $ch[$k]["level"] ?? "debug", "\n"; }') \
        || die "không đọc được cấu hình nhật ký của app"
    [ "$x" != no-cache ] || return 1
    lv=$(sed -nE 's#^single=/app/storage/logs/laravel\.log ##p' <<< "$x")
    case "$lv" in debug|info|notice|warning) echo "OK   app ghi nhật ký vào storage/logs/laravel.log, mức $lv" ;;
        *) die "app không ghi cảnh báo và lỗi vào storage/logs/laravel.log (cấu hình: ${x//$'\n'/; }): bước 8 không có nhật ký để kiểm" ;;
    esac
    [ -r "$PROD/storage/logs/laravel.log" ] || die "không đọc được $PROD/storage/logs/laravel.log"
}
log_since() { # the bytes the log gained since step 7
    local f=$PROD/storage/logs/laravel.log from size
    from=$(cat "$STATE/log-from") && size=$(stat -c %s "$f") || return 1
    [ "$size" -ge "$from" ] || from=0   # emptied or rotated since: all of it is new
    tail -c "+$((from + 1))" "$f"
}
log_before() { # the bytes the log gained from the release's first step to the reload of step 7; 2 when they are gone
    local start end size
    start=$(cat "$STATE/log-start") && end=$(cat "$STATE/log-from") && size=$(stat -c %s "$PROD/storage/logs/laravel.log") || return 1
    [ "$size" -ge "$end" ] || return 2   # emptied since the reload: a count of nothing would read as no error
    [ "$end" -ge "$start" ] || start=0
    head -c "$end" "$PROD/storage/logs/laravel.log" | tail -c "+$((start + 1))"
}
log_errors() { # stdin: a part of the app log; prints time and level only, since a message can hold personal data
    LC_ALL=C sed -nE 's/^(\[[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\] (production|laravel)\.(ERROR|CRITICAL|ALERT|EMERGENCY)):.*/\1/p'
}
reload() { # reload [pre]: "pre" (step 7 only, never the rollback) runs ONEOFFS_PRE between optimize and workers_restart
    local k minute
    date -u +%FT%TZ > "$STATE/t7"
    stat -c %s "$PROD/storage/logs/laravel.log" > "$STATE/log-from" 2>/dev/null || echo 0 > "$STATE/log-from"   # never stops a rollback
    # The scheduler starts a fresh artisan process every minute, which boots from the cache files cleared and
    # rewritten below: one started in between found the route cache gone (release 33). It stays stopped until
    # the restart after workers_restart (die starts it on a stop in between). A task it was running is cut off
    # here instead of at that restart. A run due at a minute that begins meanwhile is lost: said below, since no log
    # line shows it. A wait for a quiet minute would keep the old workers beside the new files for longer.
    minute=$(date +%H:%M)
    SCHED_DOWN=1
    docker stop "${PREFIX}scheduler" >/dev/null
    # No compiled view crosses the reload. The admin components compile (Blaze) into calls only the code that
    # compiled them has, and a file compiled after its source counts as fresh to either version: old workers would
    # load files the new code cached, and after a rollback the old code would load files the outgoing workers
    # compiled. So the views are left out of optimize, dropped right before the reload (until then the outgoing
    # workers draw the ones hold_views kept) and again right after it (what they compiled in between), and cached
    # once the new workers serve.
    art optimize --except=views
    # a fresh artisan exec here runs the new code with the new config cache while the old workers still serve (it must
    # draw no view: the compiled ones are still the old code's):
    # data the new code needs from its first request; what it writes must be harmless to the old code
    if [ "${1:-}" = pre ]; then for k in "${ONEOFFS_PRE[@]}"; do oneoff "$k" pre; done; fi
    # workers that already run the code on disk compile its own views again: no mark, and an old one has no reason left
    if [ "$(serving)" != "$(git -C "$PROD" rev-parse HEAD)" ]; then : > "$STATE/views-cleared"; art view:clear
    else art view:clear; rm -f "$STATE/views-cleared"; fi
    workers_restart
    git -C "$PROD" rev-parse HEAD > "$STATE/serving"
    rm -f "$STATE/views-cleared"
    art view:clear
    # the scheduler starts after PgBouncer, so a command it starts at once finds its database; with no such restart it
    # need not wait for the jobs of the old workers
    if restart_needed; then horizon_again pgb; fi
    docker restart "${PREFIX}scheduler"
    SCHED_DOWN=
    [ "$(date +%H:%M)" = "$minute" ] || note "Lịch chạy nền dừng từ $minute tới $(date +%H:%M:%S): việc hẹn vào đầu phút ở giữa không chạy (việc mỗi phút chạy lại ở phút sau; việc mỗi giờ hay mỗi ngày thì nhắn AI xem)"
    restart_needed || horizon_again
    wait_up
    art view:clear
    art view:cache
    edge_purge
}
edge_purge() { # drop every site's pages kept at the Cloudflare edge: they were drawn by the code just replaced. The
    # purge is queued (Horizon runs it, retrying a refusal); a fault here never stops the deploy, the pages then
    # age out within the edge lifetime. Code without the command (a rollback to an older commit) skips it.
    # grep -c reads the whole list: grep -q stops at the match, and the cut-off writer would fail the pipe (pipefail)
    if art list --raw 2>/dev/null | grep -c '^storefront:purge-edge ' >/dev/null; then
        art storefront:purge-edge --all || echo "CẢNH BÁO: chưa xếp được việc xoá trang lưu ở Cloudflare; trang cũ hết hạn theo thời gian lưu"
    else
        echo "Bỏ qua xoá trang lưu ở Cloudflare: bản code này chưa có storefront:purge-edge"
    fi
}
oneoff() { # oneoff <name> [pre]: preview → apply <preview count> → re-preview must be 0 → verify; a mark stops a resume from applying twice
    local k=$1 n mark=$STATE/oneoff-$1
    [ "${2:-}" != pre ] || mark=$STATE/oneoff-pre-$1   # the pre-reload list keeps its own marks
    if [ -s "$mark" ]; then echo "Bỏ qua $k: đã chạy lúc $(cat "$mark")"; return 0; fi
    n=$("oneoff_$k" preview | tail -n 1); [[ "$n" =~ ^[0-9]+$ ]] || die "$k (xem trước) không in số dòng sẽ đổi"
    echo "$k${2:+ (trước khi nạp lại)}: xem trước sẽ đổi $n"
    if [ "$n" != 0 ]; then "oneoff_$k" apply "$n"; fi   # apply may check that it changed exactly n
    expect "$k xem lại sau khi chạy (còn đổi)" "$("oneoff_$k" preview | tail -n 1)" "0"
    "oneoff_$k" verify   # the end state, also when a resume finds nothing left to apply
    date '+%F %T' > "$mark"
}
s7() {
    local x c k
    MIXED=1
    RESUME=5; expect "commit prod" "$(git -C "$PROD" rev-parse HEAD)" "$TARGET"; RESUME=
    need_state s4-ok 4
    rm -f "$STATE/data-ok"
    reload pre
    MIXED=
    pending; expect "migration còn chờ" "${PENDING:-không}" "không"
    if [ "${#MIGRATIONS[@]}" -gt 0 ]; then
        # the newest name is this release's last file OR the one prod already had, whichever sorts later: a
        # migration numbered below one that shipped earlier is still a complete release (step 4 counted its
        # rows). The earlier one must be a file of TARGET: a row without its file is not this code's schema
        need_state prev-migration 3
        x=$(printf '%s\n' "$(cat "$STATE/prev-migration")" "${MIGRATIONS[-1]}" | LC_ALL=C sort | tail -n 1)
        expect "migration mới nhất đã chạy" "$(q "SELECT max(migration COLLATE \"C\") FROM migrations")" "$x"
        git -C "$PROD" cat-file -e "$TARGET:database/migrations/$x.php" 2>/dev/null \
            || die "migration mới nhất trên prod ($x) không có tệp trong bản $TARGET"
    else expect "migration mới nhất đã chạy" "$(q "SELECT max(migration COLLATE \"C\") FROM migrations")" "$(cat "$STATE/prev-migration")"; fi
    if has_class permission; then
        # rbac-back while it runs: a sync that stops half-way has already changed rights, which a rollback syncs back
        if [ -s "$STATE/rbac-ok" ]; then echo "Bỏ qua rbac:sync: đã chạy"
        else date '+%F %T' > "$STATE/rbac-back"; art rbac:sync; mv -f "$STATE/rbac-back" "$STATE/rbac-ok"; fi
        # Each worker keeps the permission list it loaded first in its own memory (the package's Octane
        # reset listener is off), so a worker that started before the sync would keep the old list until it
        # retires: reload once more, now that the new code serves alone. Horizon's workers never retire either.
        workers_restart
        horizon_again
        wait_up
    fi
    if has_class sanitizer; then
        x=$(art cms:resanitize-bodies --dry-run 2>&1) || { printf '%s\n' "$x"; die "cms:resanitize-bodies --dry-run lỗi"; }
        printf '%s\n' "$x" | tail -3
        c=$(printf '%s\n' "$x" | sed -nE 's/^([0-9]+) would change on [0-9]+ site\(s\)\.$/\1/p')
        [ -n "$c" ] || die "cms:resanitize-bodies --dry-run không in dòng tổng kết như mong đợi"
        echo "Nội dung sẽ được làm sạch lại: $c dòng (chế độ ${RESANITIZE:-dry-run})"
        if [ "${RESANITIZE:-dry-run}" = apply ] && [ "$c" != 0 ] && [ ! -s "$STATE/resanitize-ok" ]; then
            art cms:resanitize-bodies; art media:reconcile-content-usage
            x=$(art cms:resanitize-bodies --dry-run 2>&1 | sed -nE 's/^([0-9]+) would change on [0-9]+ site\(s\)\.$/\1/p')
            expect "làm sạch lại lần 2 còn đổi" "$x" "0"; date '+%F %T' > "$STATE/resanitize-ok"
        fi
    fi
    for k in "${ONEOFFS[@]}"; do oneoff "$k"; done
    date +%s > "$STATE/data-ok"
}
s8() {
    local t7 x p want c css added removed log out
    need_state t7 7; need_state data-ok 7; need_state log-from 7
    fresh "$STATE/t7" "Mốc nạp lại của bước 7" "Chạy lại dòng tmux với \"7\""
    t7=$(cat "$STATE/t7")
    while read -r p want; do expect "trang $p (trước: $want)" "$(code "$p" '%{http_code}')" "$want"; done < "$STATE/pages-before"
    for p in / /admin/login; do expect "trang $p" "$(code "$p" '%{http_code}')" "200"; done
    css=$(jq -er '."resources/css/storefront.css".file' "$PROD/public/build/manifest.json")
    [ "$(has / "/build/$css")" -ge 1 ] || die "trang chủ chưa dùng CSS của bản build mới ($css)"
    echo "OK   trang chủ dùng CSS bản build mới ($css)"
    docker exec "${PREFIX}scheduler" php artisan schedule:list | sched_names > "$STATE/schedule-after"
    added=$(LC_ALL=C comm -13 "$STATE/schedule-before" "$STATE/schedule-after" | joinw)
    removed=$(LC_ALL=C comm -23 "$STATE/schedule-before" "$STATE/schedule-after" | joinw)
    expect "lịch chạy thêm" "$added" "$(printf '%s\n' "${SCHEDULE_ADDED[@]}" | LC_ALL=C sort | joinw)"
    expect "lịch chạy bớt" "$removed" "$(printf '%s\n' "${SCHEDULE_REMOVED[@]}" | LC_ALL=C sort | joinw)"
    log_channel || die "app chưa có cấu hình lưu sẵn: không biết app ghi nhật ký vào đâu"
    log=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    x=$(grep -ac 'superuser database password' <<< "$log" || true)
    expect "cảnh báo mật khẩu superuser từ lúc nạp lại" "$x" "0"
    x=$(grep -ac 'cached plan must not change result type' <<< "$log" || true)
    expect "lỗi 'cached plan' trong nhật ký app từ lúc nạp lại" "$x" "0"
    for c in app horizon scheduler; do
        x=$(docker exec "$PREFIX$c" sh -c 'echo "env=${DB_ADMIN_PASSWORD:+SET} dotenv-lines=$(grep -c "^DB_ADMIN_PASSWORD=." /app/.env)"')
        expect "$PREFIX$c: mật khẩu trong env/.env" "$x" "env= dotenv-lines=0"
        x=$(docker exec "$PREFIX$c" php -r '$c = @include "/app/bootstrap/cache/config.php"; echo empty($c["database"]["connections"]["pgsql_admin"]["password"]) ? "unset" : "SET";')
        expect "$PREFIX$c: mật khẩu trong config cache" "$x" "unset"
        # what a process prints before the logger exists (a crash at start) is only here
        out=$(docker logs --since "$t7" "$PREFIX$c" 2>&1) || die "không đọc được docker logs của $PREFIX$c"
        x=$(grep -ac 'cached plan must not change result type' <<< "$out" || true)
        expect "lỗi 'cached plan' $PREFIX$c in ra từ lúc nạp lại" "$x" "0"
        echo "Dòng lỗi $PREFIX$c in ra từ lúc nạp lại: $(grep -aciE 'error|exception|fatal' <<< "$out" || true)"
    done
    if declare -F release_smoke >/dev/null; then release_smoke; fi
    # printed, not a stop: a visitor's bad request can log an error too
    log=$(log_since) || die "không đọc được phần nhật ký app từ lúc nạp lại"
    x=$(log_errors <<< "$log") || die "không lọc được nhật ký app"
    echo "Dòng lỗi trong nhật ký app từ lúc nạp lại: $(grep -c . <<< "$x" || true)"
    tail -n 5 <<< "$x"
    # what a restart of PgBouncer in step 4 made fail lies before the reload: said apart, or the count above hides it
    if [ -s "$STATE/log-start" ]; then
        x=0; log=$(log_before) || x=$?
        case "$x" in
            0) x=$(log_errors <<< "$log") || die "không lọc được nhật ký app"
               echo "Dòng lỗi trong nhật ký app từ bước 0 tới lúc nạp lại: $(grep -c . <<< "$x" || true) (đếm từ lần chạy đầu của bản này, $(TZ=Asia/Ho_Chi_Minh date -r "$STATE/log-start" '+%H:%M %d/%m') giờ Việt Nam)"
               [ "$(cat "$STATE/log-from")" -ge "$(cat "$STATE/log-start")" ] || note "nhật ký bị làm rỗng trước lúc nạp lại: số trên chỉ đếm phần còn lại"
               tail -n 5 <<< "$x" ;;
            2) echo "Nhật ký app đã bị làm rỗng sau lúc nạp lại: không đếm được dòng lỗi của phần trước đó" ;;
            *) die "không đọc được phần nhật ký app trước lúc nạp lại" ;;
        esac
    fi
    echo "     (nội dung: $PROD/storage/logs/laravel.log, giờ UTC)"
}
rollback() { # CODE only: the schema stays (expand-only migrations; step 4 proved the old code runs on it)
    local head p
    [ -z "$(git -C "$PROD" status --porcelain --untracked-files=no)" ] || die "cây prod có tệp sửa tay"
    need_state laravel-version 0; need_state classes 1
    head=$(git -C "$PROD" rev-parse HEAD)
    # step 8 judges the new code, and text the old code saves meanwhile is cleaned again: neither mark outlives a
    # rollback, not even one that stops half-way
    rm -f "$STATE/data-ok" "$STATE/resanitize-ok"
    case "$head" in
        "$TARGET") MIXED=1
            hold_views || echo "CẢNH BÁO: chưa giữ được giao diện đã dịch sẵn; trong lúc lùi có trang có thể báo lỗi"   # never stops a rollback
            git -C "$PROD" reset -q --hard "$OLD"
            drop_mixed_views || drop_mixed_warn ;;
        "$OLD") echo "Code đã ở bản cũ: cài, build và nạp lại."; MIXED=1 ;;
        *) die "prod ở commit lạ $head" ;;
    esac
    docker exec "${PREFIX}app" composer install --no-dev --optimize-autoloader --no-interaction
    build
    reload
    MIXED=
    if has_class permission && { [ -s "$STATE/rbac-ok" ] || [ -s "$STATE/rbac-back" ]; }; then
        # the sync of step 7 may have removed grants the old code still uses: sync back to the old list. The mark
        # goes first: going forward again must sync the new list again, also when this stops half-way; its other
        # name lets a second rollback finish the sync back
        [ ! -s "$STATE/rbac-ok" ] || mv -f "$STATE/rbac-ok" "$STATE/rbac-back"
        art rbac:sync; workers_restart; horizon_again; wait_up
        rm -f "$STATE/rbac-back"
    fi
    for p in / /admin/login; do expect "trang $p" "$(code "$p" '%{http_code}')" "200"; done
    pending; expect "migration còn chờ" "${PENDING:-không}" "không"
    echo "Lưu ý: cơ sở dữ liệu giữ nguyên ${#MIGRATIONS[@]} migration của bản này (không lùi; bản cũ không dùng phần mới)."
    if declare -F release_rollback >/dev/null; then release_rollback; fi
}

# ---------------------------------------------------------------- modes
load_release() { # data + one-off functions only; arrays default to empty
    DECLARED=() MIGRATIONS=() SCHEDULE_ADDED=() SCHEDULE_REMOVED=() ENV_DEFAULT_OK=() ONEOFFS=() ONEOFFS_PRE=() PAGES=(/ /admin/login)
    SCHEMA_REMOVED_OK=() BUILD_DYNAMIC=() BUILD_MARKERS=()
    declare -gA MIG_OK=() MIG_NOTX_OK=() PGB_SKIP=() MIG_EDIT_OK=() SERVER_OK=()
    RESANITIZE=dry-run HOST= OLD= TARGET= SCHEMA_REMOVED_NONE=
    # shellcheck disable=SC1090
    . "$1"
    [[ "$OLD" =~ ^[0-9a-f]{40}$ ]] && [[ "$TARGET" =~ ^[0-9a-f]{40}$ ]] || die "tệp khai báo cần OLD và TARGET đủ 40 ký tự"
    [ -n "$HOST" ] || die "tệp khai báo thiếu HOST"
}
mode_plan() { # git only, on the dev repo; prod is never touched (docker/gh/ssh/psql/pnpm die here)
    local rel=$1 commit=${2:-} dev blob relsha pin
    MODE=plan; plan_guard
    trap 'die "lệnh ở dòng $LINENO lỗi (mã $?)"' ERR
    dev=$(git -C "$(dirname "$SELF")" rev-parse --show-toplevel)
    commit=$(git -C "$dev" rev-parse "${commit:-HEAD}^{commit}")
    blob=$(git -C "$dev" rev-parse -q --verify "$commit:scripts/deploy/deploy.sh" || echo "chưa-commit")
    [ "$(git hash-object --no-filters "$SELF")" = "$blob" ] || echo "LƯU Ý tệp đang chạy khác bộ khung ở ${commit:0:8} (blob $blob): kế hoạch dưới đây theo tệp đang chạy; chưa chạy thật được."
    load_release "$rel"
    plan_guard   # again: a release file must not lift the guard by redefining a wrapper
    relsha=$(sha256sum "$rel" | cut -d' ' -f1)
    echo "===== Kế hoạch deploy ${OLD:0:8} → ${TARGET:0:8} (chỉ đọc git trên máy dev; không chạm prod) ====="
    echo "Bộ khung: commit $commit, blob $blob"
    echo "Tệp khai báo: $rel, sha256 $relsha"
    pin=$(git -C "$PROD_PATH" log -1 --format=%H 2>/dev/null || true)
    [ -z "$pin" ] || { [ "$pin" = "$OLD" ] && echo "OK   prod đang ở OLD" || echo "LƯU Ý prod đang ở $pin, khác OLD ${OLD:0:8}: bước 0 sẽ dừng"; }
    git -C "$dev" merge-base --is-ancestor "$commit" origin/main 2>/dev/null || echo "LƯU Ý commit bộ khung chưa nằm trên origin/main: chưa dùng cho prod"
    analyse "$dev"
    if declare -F release_guard >/dev/null; then release_guard; fi
    echo "Các bước:"
    note "0 kiểm tra (CI đầy đủ, container, ổ đĩa, ảnh trước: ${#PAGES[@]} trang$(declare -F release_pages >/dev/null && echo ' + release_pages'), lịch chạy$(declare -F release_before >/dev/null && echo ', release_before'))"
    note "1 so thay đổi trên prod (như trên) + khóa .env mới: ${NEW_ENV:-không có}"
    # step 1 stops on such a name, and by then this file is pinned: a corrected one would be refused
    x=$(LC_ALL=C comm -23 <(printf '%s\n' $NEW_ENV | LC_ALL=C sort) <(printf '%s\n' "${ENV_DEFAULT_OK[@]}" | LC_ALL=C sort) | joinw)
    [ -z "$x" ] || echo "LƯU Ý bước 1 sẽ dừng nếu .env trên prod chưa có: $x (mặc định là đúng thì ghi vào ENV_DEFAULT_OK trước khi chạy)"
    note "2 sao lưu DB"
    if [ "${#MIGRATIONS[@]}" -gt 0 ]; then
        note "3 kiểm chỉ đọc: chờ = ${#MIGRATIONS[@]} tệp mới, idle in transaction, chụp cấu trúc bảng"
        note "4 migrate từng tệp (code cũ vẫn phục vụ; horizon dừng trong lúc chạy tệp có khởi động lại PgBouncer; tệp không khởi động lại PgBouncer không được đổi cột), rồi so cấu trúc bảng (bớt/đổi = đúng SCHEMA_REMOVED_OK), mọi trang của bước 0 như trước trên code cũ"
        for m in "${MIGRATIONS[@]}"; do
            [ -z "${PGB_SKIP[$m]:-}" ] || continue
            grep -qi 'CONCURRENTLY' <<< "$(mig_scan "$dev" "$TARGET" "$m")" || continue
            case " ${FLAGS[$m]} " in *" table "*)
                echo "LƯU Ý $m có lệnh chỉ mục CONCURRENTLY và không có PGB_SKIP: việc nền, kể cả thư có mã đăng nhập, chờ tới khi nó chạy xong (tệp chỉ tạo chỉ mục thì ghi PGB_SKIP)" ;;
            esac
        done
    else note "3–4 không có migration (chỉ kiểm không còn chờ)"; fi
    note "5 giữ giao diện đã dịch sẵn cho worker cũ, đổi code + composer install · 6 pnpm install + build ($(wc -w <<< "$VITE") input), rồi đặt lại cạnh bản mới tệp CSS/JS của mọi bản build đã phục vụ trong $ASSET_KEEP_DAYS ngày (trang lưu ở Cloudflare hay tab đang mở vẫn đủ giao diện); build lỗi thì trả lại tệp và manifest đang phục vụ rồi dừng"
    note "7 dừng lịch chạy nền, optimize (trừ view),${ONEOFFS_PRE[*]:+ một lần trước khi nạp lại (code mới, worker cũ còn phục vụ): ${ONEOFFS_PRE[*]},} view:clear, nạp lại worker (không được thì khởi động lại container app), view:clear, $(if restart_needed_plan; then echo "dừng horizon (chờ việc đang chạy xong, tối đa $HORIZON_GRACE giây), khởi động lại PgBouncer, bật horizon, khởi động lại scheduler"; else echo "khởi động lại scheduler, dừng horizon (chờ việc đang chạy xong, tối đa $HORIZON_GRACE giây) rồi bật lại"; fi), view:clear + view:cache, xếp việc xoá trang lưu ở Cloudflare$(case " $CLASSES " in *" permission "*) echo ', rbac:sync rồi nạp lại worker và dừng, bật horizon lần nữa' ;; esac)$(case " $CLASSES " in *" sanitizer "*) echo ", resanitize ${RESANITIZE}" ;; esac)${ONEOFFS[*]:+, một lần: ${ONEOFFS[*]}}"
    note "8 kiểm sau: trang như trước, CSS mới, lịch chạy (+${SCHEDULE_ADDED[*]:-} −${SCHEDULE_REMOVED[*]:-}), mật khẩu superuser, cached plan"
    echo "Dòng anh chạy (giữ nguyên; muốn chạy tiếp từ một bước thì thêm số bước trước dấu ;):"
    local envp=; [ "$dev" = /opt/bswebsaas/dev ] || envp="DEPLOY_DEV_REPO=$dev "
    # an unreadable launcher must stop the line, not run an empty "bash -c" that exits 0
    # a session name of its own per run (target + start time): a fixed name is refused once taken, and every
    # line leaves its session behind (exec bash), so a resume or a rollback would hit the name of the first run
    printf "  ! tmux new-session -d -s deploy-%s-\$(date +%%d%%H%%M%%S) '%sbash -c \"\$(git -C %s show %s:scripts/deploy/launch.sh || echo \"echo DỪNG: không đọc được launch.sh ở commit %s >&2; exit 1\")\" launch %s %s %s %s; exec bash'\n" "${TARGET:0:8}" "$envp" "$dev" "$commit" "${commit:0:8}" "$commit" "$blob" "$(readlink -f "$rel")" "$relsha"
    echo "Lùi code: cùng dòng, thêm \"rollback\". Sao lưu lại: thêm \"dump\". Mỗi lần chạy mở một phiên tmux mới (tên có giờ chạy): xem bằng tmux ls."
}
mode_flags() { # flags <git dir> <commit>: "name<TAB>flags" for every migration of that commit (review, tests)
    local m
    git -C "$1" -c core.quotePath=false ls-tree --name-only "$2" database/migrations/ | sed -nE 's#^database/migrations/(.+)\.php$#\1#p' | while read -r m; do
        printf '%s\t%s\n' "$m" "$(mig_flags "$1" "$2" "$m")"
    done
}
restart_needed_plan() { local m; for m in "${MIGRATIONS[@]}"; do [ -z "${PGB_SKIP[$m]:-}" ] && case " ${FLAGS[$m]} " in *" table "*) return 0 ;; esac; done; return 1; }
mode_run() {
    local rel=$1 start=${5:-0} s on=
    ENGINE_BLOB=$2 RELEASE_SHA=$3 ENGINE_COMMIT=$4
    MAX_AGE=7200
    load_profile
    [ "$(git hash-object --no-filters "$SELF")" = "$ENGINE_BLOB" ] || die "bộ khung đang chạy khác blob đã duyệt"
    [ "$(sha256sum "$rel" | cut -d' ' -f1)" = "$RELEASE_SHA" ] || die "tệp khai báo khác mã kiểm đã duyệt"
    load_release "$rel"
    NAME=${OLD:0:7}-${TARGET:0:8}
    STATE=$DEPLOY_RUNS/$NAME
    MIGDIR=$STATE/migrations
    ARCHIVE=$DEPLOY_RUNS/build-archive   # shared by every deploy: the asset files of the builds that served lately
    TS=$(date +%Y%m%d-%H%M%S)
    LOG=$DEPLOY_RUNS/$NAME-run-$TS.log
    ( umask 077 && mkdir -p "$STATE" && chmod 700 "$DEPLOY_RUNS" "$STATE" && : > "$LOG" )
    MODE=run
    exec > >(trap '' INT TERM HUP; exec tee -a "$LOG") 2>&1
    TEE=$!
    # an exit that skips die (an unset variable, an exit inside a release one-off) must not leave Horizon or the scheduler
    # stopped: a stopped container stays down even across a reboot (restart: unless-stopped)
    # An exit inside "function > file" leaves the copy of the log pipe that bash saved open (file descriptor 10 and up): tee
    # ends only once it is closed too, and until then this run would wait for it with the deploy lock in its hand
    trap 'trap "" INT TERM HUP; horizon_up; sched_up; tick_stop; for fd in {10..19}; do exec {fd}>&-; done; exec >&- 2>&-; wait "$TEE"' EXIT
    trap 'die "lệnh ở dòng $LINENO lỗi (mã $?)"' ERR
    trap 'die "bị ngắt bằng Ctrl-C (INT)"' INT
    trap 'die "bị dừng từ bên ngoài (TERM)"' TERM
    trap 'die "cửa sổ hoặc phiên tmux bị đóng (HUP)"' HUP
    export GIT_TERMINAL_PROMPT=0 CI=true
    exec 9> "$DEPLOY_RUNS/.lock"
    flock -n 9 || die "một lần deploy khác đang chạy (khóa $DEPLOY_RUNS/.lock)"
    # a one-off server script (runtime image, Valkey…) left half done: nothing is deployed or rolled back over it
    [ ! -e "$DEPLOY_RUNS/.hold" ] || die "bộ khung đang bị chặn bởi $DEPLOY_RUNS/.hold: $(head -c 300 "$DEPLOY_RUNS/.hold")"
    echo "Log: $LOG   Bắt đầu từ: $start   Bộ khung ${ENGINE_BLOB:0:12} (commit ${ENGINE_COMMIT:0:8})   Tệp khai báo ${RELEASE_SHA:0:12}"
    case "$start" in
        rollback)
            CUR=rollback; [ -s "$STATE/run.env" ] || die "chưa có lần chạy nào của bản này: không có gì để lùi"
            record_run; printf '\n===== Lùi code về %s =====\n' "${OLD:0:7}"; rollback
            trap - ERR INT TERM HUP; printf '\n===== XONG: code prod đã lùi về %s. Nhắn AI: "đã lùi, xem log %s" =====\n' "$(git -C "$PROD" log -1 --format=%h)" "$LOG"; return 0 ;;
        dump)
            CUR=2; RESUME=dump; record_run; s2
            trap - ERR INT TERM HUP; printf '\n===== XONG sao lưu. Nhắn AI: "đã sao lưu lại, xem log %s" =====\n' "$LOG"; return 0 ;;
    esac
    [ "$start" = 0 ] || [ -s "$STATE/run.env" ] || die "chưa có lần chạy đầu: chạy từ bước 0"
    record_run
    for s in 0 1 2 3 4 5 6 7 8; do
        [ "$s" = "$start" ] && on=1
        [ -n "$on" ] || continue
        CUR=$s; printf '\n===== Bước %s =====\n' "$s"
        # the release's own guards (a date it must not pass…) before EVERY step: a resume from a later step
        # and a run that crosses midnight both meet them; rollback and dump do not (they never ship the new code)
        # a guard that fails once the new code is on disk (a resume after step 5) is past its date while the
        # scheduler already starts jobs from that code: only an immediate rollback stops them
        if declare -F release_guard >/dev/null; then
            local keep=$MIXED   # a guard that passes leaves the step's own MIXED as it was (s7 clears it)
            [ "$(git -C "$PROD" rev-parse HEAD)" != "$TARGET" ] || { MIXED=1; LATE=1; }
            release_guard; LATE= MIXED=$keep
        fi
        "s$s"
    done
    [ -n "$on" ] || die "không có bước '$start' (0–8, dump, rollback)"
    trap - ERR INT TERM HUP
    printf '\n===== XONG: prod ở %s. Nhắn AI: "xong, xem log %s" =====\n' "$(git -C "$PROD" log -1 --format=%h)" "$LOG"
}

main() {
    set -Eeuo pipefail
    SELF=$(readlink -f "$0")
    PROD=$PROD_PATH
    case "${1:-}" in
        plan) [ -n "${2:-}" ] || die "cần tệp khai báo"; mode_plan "$2" "${3:-}" ;;
        classify) classify "$2" "$3" "$4" ;;
        flags) mode_flags "$2" "$3" ;;
        run) shift; mode_run "$@" ;;
        *) echo "dùng: deploy.sh plan <tệp khai báo> [commit] | classify <git dir> <old> <new> | flags <git dir> <commit>  (run chỉ qua launch.sh)" >&2; exit 2 ;;
    esac
}
main "$@"; exit
