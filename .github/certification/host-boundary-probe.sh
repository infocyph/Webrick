#!/usr/bin/env bash
set -euo pipefail
mkdir -p host-boundary-evidence
php .github/certification/host-boundary-probe.php >host-boundary-evidence/server.log 2>&1 &
server=$!
trap 'kill -TERM "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true' EXIT
ready=0
for _ in {1..80}; do
    if curl -fsS --max-time 1 http://127.0.0.1:18111/ready >/dev/null 2>&1; then ready=1; break; fi
    if ! kill -0 "$server" 2>/dev/null; then cat host-boundary-evidence/server.log; exit 1; fi
    sleep 0.25
done
test "$ready" = 1
failures=0
for i in {1..8}; do
    for proof in absent present; do
        args=()
        expected=false
        if [[ "$proof" == present ]]; then
            args=(-H 'X-Lab-Proof: synthetic')
            expected=true
        fi
        for mode in native-control probe; do
            prefix="host-boundary-evidence/$i-$proof-$mode"
            curl -fsS --max-time 5 -X POST -H 'Cookie: lab=synthetic' \
                -H 'Origin: http://127.0.0.1:18111' "${args[@]}" \
                -D "$prefix.headers" -o "$prefix.json" "http://127.0.0.1:18111/$mode"
            if ! jq -e --argjson expected "$expected" --arg mode "$mode" '
                .native == {method:"POST",proof:$expected,cookie:true,origin:true}
                and (if $mode == "native-control" then .writer_cookie_count == 2 else .webrick == .native end)
            ' "$prefix.json" >/dev/null; then
                echo "Ingress failed: $mode $i $proof"
                cat "$prefix.json"
                failures=$((failures + 1))
            fi
            if [[ "$(grep -ic '^set-cookie:' "$prefix.headers" || true)" != 2 ]] \
                || ! grep -iq '^set-cookie: lab_a=one;' "$prefix.headers" \
                || ! grep -iq '^set-cookie: lab_b=two;' "$prefix.headers"; then
                echo "Egress repeated Set-Cookie failed: $mode $i $proof"
                failures=$((failures + 1))
            fi
        done
    done
done
printf 'Failed ingress or egress assertions: %s\n' "$failures"
test "$failures" = 0
