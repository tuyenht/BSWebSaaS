#!/usr/bin/env bash
# Print every lane log of scripts/ci-pest-lanes.sh in full, one ::group:: per lane, whatever the outcome.
#
#   scripts/ci-print-lane-logs.sh <total-shards>
#
# A lane that left no exit code was still running when its job was stopped (timeout or cancel): the group
# says so, and the log printed is what the lane had written by then.
set -uo pipefail

total=${1:?usage: $0 <total-shards>}
root=${LANES_ROOT:-${RUNNER_TEMP:?RUNNER_TEMP or LANES_ROOT must be set}/lanes}

shopt -s nullglob
# Version order, so lane 9 comes before lane 10.
mapfile -t logs < <(printf '%s\n' "$root"/lane-*.log | sort -V)
if ((${#logs[@]} == 0)) || [[ ! -f "${logs[0]}" ]]; then
    echo "no lane logs under $root"
    exit 0
fi

for log in "${logs[@]}"; do
    k=${log##*/lane-}
    k=${k%.log}
    if [[ -f "$root/lane-$k.exit" ]]; then
        state="exit $(< "$root/lane-$k.exit")"
    else
        state="did not finish"
    fi
    echo "::group::Pest shard $k/$total ($state)"
    cat "$log"
    echo "::endgroup::"
done
