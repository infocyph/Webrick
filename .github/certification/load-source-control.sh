#!/usr/bin/env bash
# Explicitly isolate source-identical measurement controls from release comparisons.
# Only the historical release and reviewed post-migration reference are selectable.
load_reference_admission() {
    case "${1:?reference required}" in
        6.0.4) printf '%s\n' native ;;
        8c6cf8cd669623e9fe127c3752f247a6db7e2809) printf '%s\n' middleware ;;
        *) echo 'Unreviewed performance reference.' >&2; return 1 ;;
    esac
}
# Only the reviewed shard filename sanitizer's source-bound evidence may differ.
# Dependency constraints, plugins, autoload and all other policy fields must match.
load_same_runtime_manifests() {
    jq -e -s '
        def comparable:
            (.extra.phpforge.skipper_policy.rules[] |
                select(.directive == "@psalm-taint-escape" and .taint == "include"
                    and .paths == ["src/Router/Matching/matcher_functions.php"]
                    and .security.sanitizer == "src/Router/Matching/matcher_functions.php"))
                |= del(.reason, .security.sha256);
        length == 2 and (.[0] | comparable) == (.[1] | comparable)
    ' "$1/composer.json" "$2/composer.json" >/dev/null
}
load_select_admission_modes() {
    local baseline_root="${1:?baseline checkout required}"
    local candidate_root="${2:?candidate checkout required}"
    BASELINE_ADMISSION=native
    CANDIDATE_ADMISSION=middleware

    case "${CERT_AA_CONTROL:-0}" in
        0)
            local reference="${CERT_BASELINE_REF:-6.0.4}"
            BASELINE_ADMISSION="$(load_reference_admission "$reference")" || return 1
            if [[ "$BASELINE_ADMISSION" == middleware ]]; then
                if [[ "$(git -C "$baseline_root" rev-parse --verify HEAD)" != "$reference" ]] ||
                   [[ "$(git -C "$candidate_root" rev-parse --verify HEAD)" == "$reference" ]] ||
                   ! load_same_runtime_manifests "$baseline_root" "$candidate_root"; then
                    echo 'Same-runtime A/B requires the reviewed reference SHA, distinct candidate and comparable Composer manifests.' >&2
                    return 1
                fi
            fi
            return 0 ;;
        1) ;;
        *) echo 'CERT_AA_CONTROL must be 0 or 1.' >&2; return 1 ;;
    esac

    local baseline_sha candidate_sha
    baseline_sha="$(git -C "$baseline_root" rev-parse --verify HEAD)" || return 1
    candidate_sha="$(git -C "$candidate_root" rev-parse --verify HEAD)" || return 1
    if [[ "$baseline_sha" != "$candidate_sha" ]] ||
       [[ "$(realpath "$baseline_root")" == "$(realpath "$candidate_root")" ]] ||
       ! cmp -s "$baseline_root/composer.lock" "$candidate_root/composer.lock"; then
        echo 'A/A requires distinct checkouts of the same commit and identical Composer locks.' >&2
        return 1
    fi
    if ! git -C "$baseline_root" diff --quiet HEAD -- ||
       ! git -C "$candidate_root" diff --quiet HEAD --; then
        echo 'A/A refuses tracked source changes after checkout.' >&2
        return 1
    fi

    BASELINE_ADMISSION=middleware
    CANDIDATE_ADMISSION=middleware
}
