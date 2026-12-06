#!/usr/bin/env bash

source "$(dirname "${BASH_SOURCE[0]}")/load-metrics.sh"

# Linux runner monotonic clock, centisecond resolution; SECONDS rounds down
# and can truncate a nominal two-second sampling window by almost a second.
soak_clock_cs() {
    local uptime idle
    read -r uptime idle < /proc/uptime
    printf '%s' "${uptime/./}"
}

# Runwire refreshes queued-byte diagnostics after request completion, at most
# once per 250 ms. Prime both workers, allow a refresh, then verify both again.
# All observations remain evidence; a persistent queue still fails in two seconds.
fetch_drained_soak_workers() {
    local port="$1" events="$2" evidence="$3"
    local expected metrics samples round remaining timeout update status
    local deadline=$(( $(soak_clock_cs) + 200 ))
    if ! expected="$(flock --shared "$events" jq -ce -s '
        reduce .[] as $event ({};
            if $event.type == "worker_ready" then .[$event.pid | tostring] = true
            elif $event.type == "worker_exited" then del(.[$event.pid | tostring])
            else . end
        ) | keys | map(tonumber) | sort
        | select(length == 2 and all(.[]; . > 0 and . == floor))
    ' "$events")"; then
        echo "Cannot establish the two active soak workers from lifecycle evidence." >&2
        return 1
    fi
    : > "$evidence"
    for round in 1 2 3; do
        samples='{}'
        while true; do
            remaining=$((deadline - $(soak_clock_cs)))
            if (( remaining <= 0 )); then
                echo "Both soak workers did not report drained queues within two seconds." >&2
                return 1
            fi
            printf -v timeout '%d.%02d' "$((remaining / 100))" "$((remaining % 100))"
            metrics="$(fetch_metrics "$port" "$timeout")" || return 1
            printf '%s\n' "$metrics" >> "$evidence"
            # Validate, update and evaluate in one jq process. Keep every
            # observation, including duplicates from a biased accept queue.
            if ! update="$(jq -cer --argjson expected "$expected" --argjson metrics "$metrics" --argjson round "$round" '
                if ($metrics | (
                    .pid as $pid | ($expected | index($pid)) != null
                    and (.queued_bytes_current | type == "number" and . >= 0)
                    and (.deferred_backlog | type == "number" and . >= 0)
                    and (.requests_active | type == "number" and . >= 0)
                    and .rejected_requests_total == 0
                )) then
                    .[$metrics.pid | tostring] = $metrics
                    | if length == 2 and ($round < 3 or all(.[];
                        .queued_bytes_current == 0 and .deferred_backlog == 0 and .requests_active <= 1
                    )) then ["ready", tojson] else ["pending", tojson] end
                    | join(" ")
                else error("Invalid soak worker telemetry or rejected requests.") end
            ' <<<"$samples")"; then
                return 1
            fi
            status="${update%% *}"
            samples="${update#* }"
            if (( $(soak_clock_cs) >= deadline )); then
                echo "Both soak workers did not report drained queues within two seconds." >&2
                return 1
            fi
            if [[ "$status" == ready ]]; then
                break
            fi
        done
        if (( round < 3 )); then
            sleep 0.3
        fi
    done
    jq -c '[.[]]' <<<"$samples"
}
