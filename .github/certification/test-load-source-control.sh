#!/usr/bin/env bash
set -euo pipefail

source "$(dirname "${BASH_SOURCE[0]}")/load-source-control.sh"
scratch="$(mktemp -d)"
trap 'rm -rf -- "$scratch"' EXIT
git init -q "$scratch/baseline"
printf '{"lock":"identical"}\n' > "$scratch/baseline/composer.lock"
printf 'a\n' > "$scratch/baseline/source.txt"
git -C "$scratch/baseline" add composer.lock source.txt
git -C "$scratch/baseline" -c user.name=Webrick -c user.email=cert@example.invalid commit -q -m control
git clone -q "$scratch/baseline" "$scratch/candidate"

CERT_BASELINE_REF=6.0.4 CERT_AA_CONTROL=0 load_select_admission_modes "$scratch/baseline" "$scratch/candidate"
[[ "$BASELINE_ADMISSION" == native && "$CANDIDATE_ADMISSION" == middleware ]]
[[ "$(load_reference_admission '8c6cf8cd669623e9fe127c3752f247a6db7e2809')" == middleware ]]
if load_reference_admission unreviewed; then
    echo 'Accepted an unreviewed reference.' >&2; exit 1
fi
if CERT_BASELINE_REF=8c6cf8cd669623e9fe127c3752f247a6db7e2809 CERT_AA_CONTROL=0 load_select_admission_modes "$scratch/baseline" "$scratch/candidate"; then
    echo 'Accepted incorrect SHA for same-runtime A/B.' >&2; exit 1
fi

CERT_AA_CONTROL=1 load_select_admission_modes "$scratch/baseline" "$scratch/candidate"
[[ "$BASELINE_ADMISSION" == middleware && "$CANDIDATE_ADMISSION" == middleware ]]

if CERT_AA_CONTROL=invalid load_select_admission_modes "$scratch/baseline" "$scratch/candidate"; then
    echo 'Accepted invalid A/A mode.' >&2; exit 1
fi

printf 'modified\n' >> "$scratch/candidate/source.txt"
if CERT_AA_CONTROL=1 load_select_admission_modes "$scratch/baseline" "$scratch/candidate"; then
    echo 'Accepted modified A/A source.' >&2; exit 1
fi
git -C "$scratch/candidate" checkout -q -- source.txt

printf '{"lock":"different"}\n' > "$scratch/candidate/composer.lock"
if CERT_AA_CONTROL=1 load_select_admission_modes "$scratch/baseline" "$scratch/candidate"; then
    echo 'Accepted mismatched Composer lock.' >&2; exit 1
fi
git -C "$scratch/candidate" checkout -q -- composer.lock

if CERT_AA_CONTROL=1 load_select_admission_modes "$scratch/baseline" "$scratch/baseline"; then
    echo 'Accepted identical A/A checkout paths.' >&2; exit 1
fi

printf 'second commit\n' >> "$scratch/candidate/source.txt"
git -C "$scratch/candidate" add source.txt
git -C "$scratch/candidate" -c user.name=Webrick -c user.email=cert@example.invalid commit -q -m changed
if CERT_AA_CONTROL=1 load_select_admission_modes "$scratch/baseline" "$scratch/candidate"; then
    echo 'Accepted mismatched A/A source revisions.' >&2; exit 1
fi
echo 'A/A control identity and fail-closed contract verified.'

# The historical same-runtime reference has different sanitizer source evidence,
# not different dependencies. No other manifest difference is admitted.
cat > "$scratch/baseline/composer.json" <<'JSON'
{"require":{"php":"^8.4"},"extra":{"phpforge":{"skipper_policy":{"default":"deny","rules":[{"directive":"@psalm-taint-escape","taint":"include","paths":["src/Router/Matching/matcher_functions.php"],"reason":"old","security":{"sanitizer":"src/Router/Matching/matcher_functions.php","sha256":"old","tests":["test.php"]}}]}}}}
JSON
jq '.extra.phpforge.skipper_policy.rules[0].reason = "new" |
    .extra.phpforge.skipper_policy.rules[0].security.sha256 = "new"' \
    "$scratch/baseline/composer.json" > "$scratch/candidate/composer.json"
load_same_runtime_manifests "$scratch/baseline" "$scratch/candidate"
for mutation in '.require.php = "^8.5"' '.extra.phpforge.skipper_policy.default = "allow"' \
    '.extra.phpforge.skipper_policy.rules[0].security.tests = []' \
    '.extra.phpforge.skipper_policy.rules[0].taint = "file"'; do
    jq "$mutation" "$scratch/baseline/composer.json" > "$scratch/candidate/composer.json"
    if load_same_runtime_manifests "$scratch/baseline" "$scratch/candidate"; then
        echo "Accepted incompatible Composer manifest: $mutation" >&2; exit 1
    fi
done
printf 'invalid json\n' > "$scratch/candidate/composer.json"
if load_same_runtime_manifests "$scratch/baseline" "$scratch/candidate"; then
    echo 'Accepted malformed Composer manifest.' >&2; exit 1
fi

# Keep optional source-identical diagnostic A/A separate from feature PR
# release certification. Release A/B must use a reviewed reference and pin its resolved SHA.
workflow_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../workflows" && pwd)"
release="$workflow_root/release-acceptance.yml"
runtime="$workflow_root/runtime-release-certification.yml"
aa="$workflow_root/http-aa-control.yml"
if grep -Fq 'aa_control: true' "$release" || grep -Fq 'needs: measurement-calibration' "$release"; then
    echo 'A/A calibration must not gate PR release A/B certification.' >&2
    exit 1
fi
grep -Fq 'aa_control: false' "$release"
grep -Fq 'uses: ./.github/workflows/runtime-release-certification.yml' "$release"
grep -Fq 'aa_control: true' "$aa"
grep -Eq '^[[:space:]]+workflow_dispatch:' "$aa"
# Push is allowed only on the two exact, deliberate qualification refs.
# Check the complete top-level trigger block, not merely the presence of a
# safe branch alongside a broad or privileged trigger.
for kind in aa release; do
    if [[ "$kind" == aa ]]; then
        workflow="$aa"
    else
        workflow="$release"
    fi
    triggers="$(sed -n '/^on:$/,/^[^[:space:]]/p' "$workflow" | sed '1d;$d')"
    expected="$(printf '  push:\n    branches: [qualification/webrick-%s]\n  workflow_dispatch:' "$kind")"
    actual="$(printf '%s\n' "$triggers" | sed -n '1,3p')"
    if [[ "$actual" != "$expected" ]] ||
       grep -Eq '^  (pull_request|pull_request_target|schedule|workflow_run|repository_dispatch|push|workflow_dispatch):' <<<"$(printf '%s\n' "$triggers" | tail -n +4)" ||
       grep -Eq '^    (branches|branches-ignore|tags|tags-ignore|paths|paths-ignore):' <<<"$(printf '%s\n' "$triggers" | tail -n +4)"; then
        echo "Unexpected qualification trigger configuration for $kind." >&2; exit 1
    fi
done
grep -Fq "baseline_ref: \${{ inputs.baseline_ref || '8c6cf8cd669623e9fe127c3752f247a6db7e2809' }}" "$release"
standards="$workflow_root/security-standards.yml"
grep -Eq '^[[:space:]]+run_benchmark: false$' "$standards"
[[ -f "$workflow_root/runwire-integration.yml" && ! -e "$workflow_root/runwire-3.1-integration.yml" ]]
grep -Fxq 'name: Runwire 4.0.1+ Functional Integration' "$workflow_root/runwire-integration.yml"
grep -Fq "'Runwire 4.0.1+ Functional Integration'" "$release"
grep -Fxq '    branches: [ "main", "master" ]' "$standards"
if grep -Fq 'qualification/webrick-runtime' "$standards"; then
    echo 'Runtime qualification must not duplicate ordinary Security & Standards.' >&2
    exit 1
fi
if grep -Eq '^[[:space:]]+pull_request:|^[[:space:]]+workflow_dispatch:|^[[:space:]]+schedule:' "$workflow_root/playground-candidate.yml"; then
    echo 'Playground diagnostics must remain isolated qualification-ref only.' >&2; exit 1
fi
grep -Fq 'needs: preflight' "$release"
grep -Fq 'No successful latest PR qualification' "$release"
# Input values may select a reviewed checkout, but must never supply its ref.
if grep -Eq '^[[:space:]]+ref:.*(inputs\.baseline_ref|needs\.performance-dependencies\.outputs\.baseline_sha)' "$runtime"; then
    echo 'Dynamic baseline checkout ref is forbidden.' >&2; exit 1
fi
[[ "$(grep -Fc 'ref: 981d095251dc3bf9c65c434f0d84aecb38025f88' "$runtime")" == 2 ]]
[[ "$(grep -Fc 'ref: 8c6cf8cd669623e9fe127c3752f247a6db7e2809' "$runtime")" == 2 ]]
[[ "$(grep -Fc 'if: ${{ !inputs.aa_control && inputs.baseline_ref == '\''6.0.4'\'' }}' "$runtime")" == 2 ]]
[[ "$(grep -Fc 'if: ${{ !inputs.aa_control && inputs.baseline_ref == '\''8c6cf8cd669623e9fe127c3752f247a6db7e2809'\'' }}' "$runtime")" == 2 ]]
[[ "$(grep -Fc 'if: ${{ inputs.aa_control }}' "$runtime")" -ge 2 ]]
grep -Fq 'PREPARED_BASELINE_SHA: ${{ needs.performance-dependencies.outputs.baseline_sha }}' "$runtime"
grep -Fq 'if [[ "$(git -C baseline rev-parse HEAD)" != "$PREPARED_BASELINE_SHA" ]]; then' "$runtime"
for workflow in "$runtime" "$release" "$aa"; do
    grep -Fxq 'cache-mode: none' "$workflow"
done
grep -Fq 'A/B certification requires distinct source revisions.' "$runtime"
grep -Fq 'Benchmark runtime version mismatch' "$runtime"
echo 'Release A/B uses a reviewed reference and pins the prepared SHA; A/A is explicit and non-blocking.'
