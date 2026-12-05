# Webrick production remediation

Status: Planning only — implementation pending maintainer handoff and refreshed baseline review.

## Scope and references

- [Production feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/webrick.md)
- [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md)
- [Baseline scheduled CI](https://github.com/infocyph/Webrick/actions/runs/46223054033)
- [Dependency compatibility CI](https://github.com/infocyph/Webrick/actions/runs/46848886028)

Initial reviewed baseline: `0477ffdf748cde711b59a4e8fd54514dc6461ab7`. Refresh all evidence against the branch head before implementation. No release version selected. This plan is not a release certification.

## Execution tracker

| Batch | Scope | Status |
| --- | --- | --- |
| B01 | Refresh baseline, inspect incoming changes, review repository and CI evidence | Pending |
| B02 | Latest compatible dependencies and Runwire integration migration | Pending |
| B03 | Extension declarations and dependency contracts | Pending |
| B04 | PHPStan and reference integrity | Pending |
| B05 | Psalm first logical group | Pending |
| B06 | Psalm next logical group | Pending |
| B07 | Remaining Psalm findings and zero-error verification | Pending |
| B08 | Attribute registration and route metadata parity | Pending |
| B09 | Signed URL and request contract qualification | Pending |
| B10 | Compiled routing and policy parity | Pending |
| B11 | Browser/session/host integration and ownership classification | Pending |
| B12 | Files, streams, response policies and admission regression qualification | Pending |
| B13 | Full 13-section engineering review and structural improvements | Pending |
| B14 | Matcher, request and dispatcher hot-path optimization | Pending |
| B15 | Memory, caching, concurrency and lifecycle | Pending |
| B16 | Workflow modernization and certification maintenance | Pending |
| B17 | Playground routing tuples and HTTP integration | Pending |
| B18 | Runtime and performance release certification | Pending |
| B19 | README, documentation and distribution verification | Pending |
| B20 | Cleanup and release readiness review | Pending |

Batch boundaries are provisional: adjust to measured root causes, maintain dependency order, and record exact revision, CI jobs and outcomes. No implementation or release action is authorized by this initial planning commit.

## Engineering rule coverage

Track rule ID and ruling, affected contract, required evidence and verification status in this plan as implementation proceeds.

| Family | Review boundary | Status |
| --- | --- | --- |
| CORE | Scope, contracts and decision discipline | Pending |
| FLOW | Quality gates and reproducible evidence | Pending |
| PERF | Sustained throughput, p99 and memory | Pending |
| COMPAT | Supported PHP, protocol and public API compatibility | Pending |
| TYPE | Validation, types and exception contracts | Pending |
| STRUCT | Cohesion, complexity and abstraction | Pending |
| REQUEST | Request processing, loading and serialization | Pending |
| MEM | Allocation, streaming and resource lifetimes | Pending |
| SEC | Trust boundaries and security contracts | Pending |
| DATA | Cache, external services and concurrency | Pending |
| OBS | Request-local telemetry and diagnostics | Pending |
| CONFIG | Dependencies, artifacts and configuration | Pending |
| OPS | Runtime lifecycle and deployment | Pending |

## Working policy

- One logical batch per commit; target 50 or more analyzer findings per batch when independent and practical.
- Use GitHub-hosted Actions, supported PHP versions and cancel superseded workflow runs.
- Fix valid findings at their root cause; do not weaken detectors, assertions, performance budgets or security policies. No vendor patches or new unjustified suppressions.
- Preserve public contracts unless a breaking release is explicitly approved.
- Verify dynamic, fused, sharded and generated matcher contracts as applicable.
- Separate dependency, fixture and downstream application defects using exact evidence.
- Review all production feedback findings against the refreshed baseline; retain the existing regression matrix.
- Perform full performance qualification after functional and non-performance quality gates pass.
- Do not automatically merge, publish releases or tag versions.
- Keep confidential matters out of public planning and discussion until appropriate disclosure.

## Acceptance

All applicable engineering rules evidenced; production feedback resolved or independently classified; static analysis and QA green on supported PHP versions; integration and runtime certification green; performance budgets met; documentation and clean distribution verified. Remove temporary planning artifacts before final release as appropriate.

## Evidence log

- Initial planning: repository inventory and representative CI reviewed; implementation, comprehensive source audit and validation remain pending.
