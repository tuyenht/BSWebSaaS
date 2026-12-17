#!/usr/bin/env bash
# Run several Pest shards side by side inside one CI job, one process per lane.
#
#   scripts/ci-pest-lanes.sh <first-shard> <last-shard> <total-shards>
#   e.g. scripts/ci-pest-lanes.sh 5 8 24  → lanes for shards 5/24 6/24 7/24 8/24
#
# Every lane is an ordinary `vendor/bin/pest --exclude-testsuite=Arch --shard=K/N` process. What keeps
# the lanes apart (the suite truncates tables, flushes caches and writes under storage/):
#   - its own PostgreSQL database on the job's one server, cloned from the migrated template database
#     (scripts/ci-lane-databases.sh). Advisory locks are per database, so each lane holds its own suite lock;
#   - its own Valkey: the job's service for the first lane, a container on the next port for each other lane
#     (tests flush it and write fixed keys, so a key prefix would not be enough);
#   - its own copy of the working tree (Storage::fake, compiled views and the bootstrap cache write under
#     storage/ and bootstrap/), and its own TMPDIR (tests count files in the system temp directory).
# Each lane writes one log, $LANES_ROOT/lane-K.log, and its exit code, $LANES_ROOT/lane-K.exit. The script
# waits for every lane (a red lane never stops the others) and exits non-zero when any lane failed.
# scripts/ci-print-lane-logs.sh prints the logs.
#
# Needs, from the job's env: DB_DATABASE (the migrated template), DB_ADMIN_* (see ci-lane-databases.sh),
# REDIS_PORT (the service's port). Optional: LANES_ROOT, VALKEY_IMAGE, PEST_MEMORY_LIMIT.
set -uo pipefail

if [[ $# -ne 3 || ! "$1" =~ ^[0-9]+$ || ! "$2" =~ ^[0-9]+$ || ! "$3" =~ ^[0-9]+$ ]] || (($1 < 1 || $1 > $2 || $2 > $3)); then
    echo "usage: $0 <first-shard> <last-shard> <total-shards>" >&2
    exit 2
fi
first=$1
last=$2
total=$3

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
src=${GITHUB_WORKSPACE:-$(cd "$here/.." && pwd)}
root=${LANES_ROOT:-${RUNNER_TEMP:?RUNNER_TEMP or LANES_ROOT must be set}/lanes}
template=${DB_DATABASE:?}
service_port=${REDIS_PORT:?}
image=${VALKEY_IMAGE:-valkey/valkey:8.1-alpine}
memory=${PEST_MEMORY_LIMIT:-1G}

rm -rf "$root"
mkdir -p "$root/ini"

lanes=()
for ((k = first; k <= last; k++)); do lanes+=("$k"); done

started=()
cleanup() {
    for name in "${started[@]}"; do docker rm -f "$name" > /dev/null 2>&1 || true; done
}
trap cleanup EXIT

# ---- databases -------------------------------------------------------------------------------------
dbs=()
for k in "${lanes[@]}"; do dbs+=("${template}_lane_${k}"); done
if ! "$here/ci-lane-databases.sh" "$template" "${dbs[@]}"; then
    echo "::error::could not clone the lane databases"
    exit 1
fi

# ---- Valkey: one per lane ---------------------------------------------------------------------------
wait_for_valkey() {
    local name=$1
    for _ in $(seq 1 30); do
        if docker exec "$name" valkey-cli ping 2> /dev/null | grep -q PONG; then return 0; fi
        sleep 1
    done
    return 1
}

declare -A port
for idx in "${!lanes[@]}"; do
    k=${lanes[$idx]}
    if ((idx == 0)); then
        port[$k]=$service_port
        continue
    fi
    port[$k]=$((service_port + idx))
    name="valkey-lane-$k"
    started+=("$name")
    if ! docker run -d --name "$name" --memory 512m -p "127.0.0.1:${port[$k]}:6379" "$image" > /dev/null; then
        echo "::error::could not start Valkey for lane $k"
        exit 1
    fi
    if ! wait_for_valkey "$name"; then
        echo "::error::Valkey for lane $k did not answer"
        exit 1
    fi
done

# ---- working-tree copies ---------------------------------------------------------------------------
for k in "${lanes[@]}"; do
    mkdir -p "$root/tree-$k/tmp"
    if ! tar -C "$src" --exclude=./.git -cf - . | tar -xf - -C "$root/tree-$k"; then
        echo "::error::could not copy the working tree for lane $k"
        exit 1
    fi
done

# `--shard` first lists the suite in a child `php` that does not get the command's -d flag: it read
# php.ini's 256M and ran out while loading the test files (about 263M to list 12,600 tests outside Arch).
# An extra ini file, scanned after php.ini, gives the child the same limit as the run itself.
printf 'memory_limit=%s\n' "$memory" > "$root/ini/memory.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')}:$root/ini"
php -r 'echo "memory_limit for the listing: ", ini_get("memory_limit"), PHP_EOL;'

# ---- run -------------------------------------------------------------------------------------------
pids=()
for k in "${lanes[@]}"; do
    (
        cd "$root/tree-$k" || exit 99
        export DB_DATABASE="${template}_lane_${k}" REDIS_PORT="${port[$k]}" TMPDIR="$root/tree-$k/tmp"
        echo "lane for shard $k/$total: database $DB_DATABASE, Valkey port $REDIS_PORT, tree $PWD"
        php -d "memory_limit=$memory" vendor/bin/pest --exclude-testsuite=Arch --shard="$k/$total"
        code=$?
        echo "$code" > "$root/lane-$k.exit"
        exit "$code"
    ) > "$root/lane-$k.log" 2>&1 &
    pids+=($!)
done

# One line every two minutes, so a silent job is told apart from a stuck one; the logs come out at the end.
elapsed=0
while :; do
    alive=0
    for pid in "${pids[@]}"; do
        if kill -0 "$pid" 2> /dev/null; then alive=$((alive + 1)); fi
    done
    if ((alive == 0)); then break; fi
    sleep 5
    elapsed=$((elapsed + 5))
    if ((elapsed % 120 == 0)); then
        sizes=""
        for k in "${lanes[@]}"; do sizes+="lane $k $(wc -l < "$root/lane-$k.log") lines; "; done
        echo "after ${elapsed}s: ${alive} of ${#lanes[@]} lanes still running (${sizes%; })"
    fi
done

failed=0
for idx in "${!lanes[@]}"; do
    k=${lanes[$idx]}
    wait "${pids[$idx]}"
    code=$?
    if [[ ! -f "$root/lane-$k.exit" ]]; then echo "$code" > "$root/lane-$k.exit"; fi
    if ((code != 0)); then
        failed=$((failed + 1))
        echo "::error::Pest lane for shard $k/$total failed (exit $code)"
    else
        echo "Pest lane for shard $k/$total passed"
    fi
done

((failed == 0))
