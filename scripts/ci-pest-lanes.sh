#!/usr/bin/env bash
# Run several Pest shards side by side inside one CI job, one process per lane.
#
#   scripts/ci-pest-lanes.sh <first-shard> <last-shard> <total-shards>
#   e.g. scripts/ci-pest-lanes.sh 5 8 24  → lanes for shards 5/24 6/24 7/24 8/24
#
# Every lane is an ordinary `vendor/bin/pest --exclude-testsuite=Arch --shard=K/N` process. What keeps
# the lanes apart (the suite truncates tables, flushes caches and writes under storage/):
#   - its own PostgreSQL server, migrated by the lane itself. Separate databases on one server are not
#     enough: roles belong to the whole server, and a test drops and recreates one (audit_owner) that the
#     other databases' objects would still depend on;
#   - its own Valkey (tests flush it and write fixed keys, so a key prefix would not be enough);
#   - its own copy of the working tree (Storage::fake, compiled views and the bootstrap cache write under
#     storage/ and bootstrap/), and its own TMPDIR (tests count files in the system temp directory).
# Each lane writes one log, $LANES_ROOT/lane-K.log, and its exit code, $LANES_ROOT/lane-K.exit. The script
# waits for every lane (a red lane never stops the others) and exits non-zero when any lane failed. A lane
# passes only when Pest exits 0 and its log shows that shard K of N ran and passed tests.
# scripts/ci-print-lane-logs.sh prints the logs.
#
# Needs, from the job's env: DB_DATABASE, DB_ADMIN_USERNAME, DB_ADMIN_PASSWORD, and DB_PORT and REDIS_PORT
# (the job's own services; the lanes take the ports after them).
# And the images: POSTGRES_SERVICE and VALKEY_SERVICE, the ids of the job's own service containers (the lanes run
# the same images, so a version is written once, in ci.yml), or POSTGRES_IMAGE and VALKEY_IMAGE.
# Optional: LANES_ROOT, PEST_MEMORY_LIMIT.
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
db_base=${DB_PORT:?}
kv_base=${REDIS_PORT:?}
: "${DB_DATABASE:?}" "${DB_ADMIN_USERNAME:?}" "${DB_ADMIN_PASSWORD:?}"
pg_image=${POSTGRES_IMAGE:-$(docker inspect -f '{{.Config.Image}}' "${POSTGRES_SERVICE:-}")}
kv_image=${VALKEY_IMAGE:-$(docker inspect -f '{{.Config.Image}}' "${VALKEY_SERVICE:-}")}
if [[ -z "$pg_image" || -z "$kv_image" ]]; then
    echo "::error::no image for the lanes' servers: set POSTGRES_SERVICE and VALKEY_SERVICE, or the images" >&2
    exit 2
fi
memory=${PEST_MEMORY_LIMIT:-2G}

rm -rf "$root"
mkdir -p "$root/ini"

lanes=()
for ((k = first; k <= last; k++)); do lanes+=("$k"); done

started=()
cleanup() {
    for name in "${started[@]}"; do docker rm -f "$name" > /dev/null 2>&1 || true; done
}
trap cleanup EXIT

# ---- one PostgreSQL and one Valkey per lane ----------------------------------------------------------
# The data is thrown away with the job, so the server does not wait for the disk (fsync and the like off).
declare -A db_port kv_port
for idx in "${!lanes[@]}"; do
    k=${lanes[$idx]}
    db_port[$k]=$((db_base + idx + 1))
    kv_port[$k]=$((kv_base + idx + 1))
    started+=("postgres-lane-$k" "valkey-lane-$k")
    if ! docker run -d --name "postgres-lane-$k" -p "127.0.0.1:${db_port[$k]}:5432" \
        -e POSTGRES_DB="$DB_DATABASE" -e POSTGRES_USER="$DB_ADMIN_USERNAME" -e POSTGRES_PASSWORD="$DB_ADMIN_PASSWORD" \
        "$pg_image" -c fsync=off -c synchronous_commit=off -c full_page_writes=off > /dev/null ||
        ! docker run -d --name "valkey-lane-$k" --memory 512m -p "127.0.0.1:${kv_port[$k]}:6379" "$kv_image" > /dev/null; then
        echo "::error::could not start the servers of lane $k"
        exit 1
    fi
done

# Ready = answers over TCP: while the image initialises its data folder it runs a temporary server that
# listens on the socket only.
wait_until() {
    for _ in $(seq 1 60); do
        if "$@" > /dev/null 2>&1; then return 0; fi
        sleep 1
    done
    return 1
}
for k in "${lanes[@]}"; do
    if ! wait_until docker exec "postgres-lane-$k" pg_isready -h 127.0.0.1 -U "$DB_ADMIN_USERNAME" -d "$DB_DATABASE" ||
        ! wait_until docker exec "valkey-lane-$k" valkey-cli ping; then
        echo "::error::the servers of lane $k did not answer"
        docker logs --tail 20 "postgres-lane-$k"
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
# A lane that reaches its limit ends as «Premature end of PHP process» with no word about memory, so each
# lane says how much it used. Given with -d, so a `php` that a test starts does not print it.
echo '<?php register_shutdown_function(static fn () => fwrite(STDERR, "\nPeak memory of this lane: ".intdiv(memory_get_peak_usage(true), 1048576)."M of ".ini_get("memory_limit")."\n"));' > "$root/peak.php"

# ---- run -------------------------------------------------------------------------------------------
pids=()
for k in "${lanes[@]}"; do
    (
        cd "$root/tree-$k" || exit 99
        export DB_PORT="${db_port[$k]}" DB_ADMIN_PORT="${db_port[$k]}" REDIS_PORT="${kv_port[$k]}" TMPDIR="$root/tree-$k/tmp"
        echo "lane for shard $k/$total: PostgreSQL port $DB_PORT, Valkey port $REDIS_PORT, tree $PWD"
        php artisan migrate --database=pgsql_admin --force > "$root/migrate-$k.log" 2>&1 || { cat "$root/migrate-$k.log"; exit 98; }
        php -d "memory_limit=$memory" -d "auto_prepend_file=$root/peak.php" vendor/bin/pest --exclude-testsuite=Arch --shard="$k/$total"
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

# An exit code of 0 alone would also let a lane pass that ended early or ran nothing.
ran_its_shard() {
    local text
    text=$(sed 's/\x1b\[[0-9;]*m//g' "$root/lane-$1.log")
    grep -qE "^ *Shard: +$1 of $total " <<< "$text" && grep -qE '^ *Tests: .*[1-9][0-9]* passed' <<< "$text"
}

# The lane's server is removed with the script: keep the end of its log with the lane's, for a red database test.
server_log() {
    {
        echo "---- the last 150 lines of this lane's PostgreSQL log ----"
        docker logs --tail 150 "postgres-lane-$1" 2>&1 || true
    } >> "$root/lane-$1.log"
}

failed=0
for idx in "${!lanes[@]}"; do
    k=${lanes[$idx]}
    wait "${pids[$idx]}"
    code=$?
    if [[ ! -f "$root/lane-$k.exit" ]]; then echo "$code" > "$root/lane-$k.exit"; fi
    if ((code != 0)); then
        failed=$((failed + 1))
        server_log "$k"
        echo "::error::Pest lane for shard $k/$total failed (exit $code)"
    elif ! ran_its_shard "$k"; then
        failed=$((failed + 1))
        server_log "$k"
        echo "0, but the log does not show that the shard ran" > "$root/lane-$k.exit"
        echo "::error::Pest lane for shard $k/$total ended without an error but its log does not show that the shard ran"
    else
        echo "Pest lane for shard $k/$total passed"
    fi
done

for k in "${lanes[@]}"; do
    peak=$(grep -ao 'Peak memory of this lane: .*' "$root/lane-$k.log" | tail -1)
    echo "shard $k/$total: ${peak:-no memory figure in its log}"
done

((failed == 0))
