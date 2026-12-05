# Webrick production remediation

Status: Implementation started; refreshed baseline recorded; CI verification pending.

## Scope and references

- [Production feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/webrick.md)
- [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md)
- [Baseline scheduled CI](https://github.com/infocyph/Webrick/actions/runs/46223054033)
- [Dependency compatibility CI](https://github.com/infocyph/Webrick/actions/runs/46848886028)

Initial reviewed baseline: `0477ffdf748cde711b59a4e8fd54514dc6461ab7`. Security-patched main baseline: `6fa12c087c717e6573fce8615d1d653aae3e2cf4`; synchronized merge: `674cf108f7858fda22a34b397f55d41b65785e03`. Refresh evidence after every batch. No release version selected. This plan is not a release certification.

## Execution tracker

| Batch | Scope | Status |
| --- | --- | --- |
| B01 | Refresh baseline, inspect incoming changes, review repository and CI evidence | Baseline reviewed; full source audit remains B13 |
| B02 | Latest compatible dependencies and Runwire integration migration | Verified supported integration, clean install and QA at 2a3d951 |
| B03 | Extension declarations and dependency contracts | Verified analysis, clean install and archive at 2a3d951 |
| B04 | PHPStan and reference integrity | Verified on PHP 8.4/8.5/8.6 at 4824259 |
| B05 | Psalm first logical group | Verified: PHP 8.4/8.5/8.6 Psalm PASS at e34637d |
| B06 | Psalm next logical group | Verified: PHP 8.4/8.5/8.6 Psalm PASS at e34637d |
| B07 | Remaining Psalm findings and zero-error verification | Verified: both analyzers and QA PASS at 777dda7 |
| B08 | Attribute registration and route metadata parity | Verified five matcher-mode attribute regressions at 0705a3f (run 47539753453); broader policy qualification B10 |
| B09 | Signed URL and request contract qualification | Verified B09 analyzers on all PHP versions and signed policy regression at d338481 (47540670786; superseded final QA job); downstream qualification pending |
| B10 | Compiled routing and policy parity | Verified all four policy modes and full hosted QA at 2a3d951 |
| B11 | Browser/session/host integration and ownership classification | Webrick request/token boundaries verified at 2a3d951; downstream session persistence and full host retest pending |
| B12 | Files, streams, response policies and admission regression qualification | B12c/d range and representation QA verified at 8c6cf8c; downstream workload qualification B17/B18 |
| B13 | Full 13-section engineering review and structural improvements | B13a/b verified; B13c cache token normalization and review reconciliation; broader inventory audit remains open |
| B14 | Matcher, request and dispatcher hot-path optimization | B14a/b verified at f333a26; measured qualification B18 |
| B15 | Memory, caching, concurrency and lifecycle | B15a verified at f333a26; B15b bounded stream length submitted; soak/cache qualification open |
| B16 | Workflow modernization and certification maintenance | B16a verified at f333a26; B16b reviewed same-runtime reference profile submitted; full certification B18 |
| B17 | Playground routing tuples and HTTP integration | Pending |
| B18 | Runtime and performance release certification | Pending |
| B19 | README, documentation and distribution verification | Pending |
| B20 | Cleanup and release readiness review | Pending |

Batch boundaries are provisional: adjust to measured root causes, maintain dependency order, and record exact revision, CI jobs and outcomes. Implementation authorized on this branch; release and merge remain separate maintainer decisions. Prioritize platform declarations before the broader dependency migration to keep changes isolated.

## Engineering rule coverage

Track rule ID and ruling, affected contract, required evidence and verification status in this plan as implementation proceeds.

| Family | Review boundary | Status |
| --- | --- | --- |
| CORE | Scope, contracts and decision discipline | Pending |
| FLOW | Quality gates and reproducible evidence | Cumulative analysis/QA verified at f333a26; all nine historical analyzer review threads reconciled; performance gates pending |
| PERF | Sustained throughput, p99 and memory | Pending |
| COMPAT | Supported PHP, protocol and public API compatibility | Pending |
| TYPE | Validation, types and exception contracts | Pending |
| STRUCT | Cohesion, complexity and abstraction | STRUCT-01/02 dynamic terminal consolidation verified; B13b removes redundant token mapping; full inventory review open |
| REQUEST | Request processing, loading and serialization | B13b header canonicalization and B14a no-string binding fast path submitted; full review open |
| MEM | Allocation, streaming and resource lifetimes | B15a redundant file read seeks removed; bounded cursor regression submitted; soak open |
| SEC | Trust boundaries and security contracts | Pending |
| DATA | Cache, external services and concurrency | Pending |
| OBS | Request-local telemetry and diagnostics | Pending |
| CONFIG | Dependencies, artifacts and configuration | B16a exact reference selection and shard pinning submitted; comparable baseline review B18 |
| OPS | Runtime lifecycle and deployment | Runwire lifecycle verified at ad5efb1; B16a broadened PR integration triggers; soak remains B18 |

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

- Initial planning: repository inventory and representative CI reviewed.
- B01: synced patched main with both original parents retained; compared against main, only tracker differed. Reviewed the incoming source and regression test. Full runtime memory and lifecycle qualification remains B15/B18; preserve the incoming patch and tests.
- [Patched main CI](https://github.com/infocyph/Webrick/actions/runs/47533501548): PHP 8.5 analysis reports 4 PHPStan and 230 Psalm errors (40 printed extension diagnostics); all three prefer-lowest QA and benchmark jobs passed, all three prefer-stable QA and analysis jobs failed. These are historical counts for that revision, not a final branch result.
- Rules: EXEC-01/03, CORE-01, FLOW-01/02, CONFIG-02, MEM/SEC/OPS lifecycle boundaries; baseline evidence recorded, broader verification pending. Current PHPForge rules blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`.
- Dependency release candidates verified: InterMix 11.3, CacheLayer 4.2, Pathwise 4.3, Runwire 4.0.1. Runwire protocol migration requires coordinated source, test, workflow and docs changes.

- B03: CONFIG-02/FLOW-02/COMPAT: declare required ext-filter; declare development ext-curl/ext-redis; document optional compression, XML, OpenSSL and OPcache extensions without requiring them for routing-only consumers. Explicitly reject missing OpenSSL when cookie encryption is selected. Targets 40 reported extension findings; actual analyzer reduction and clean install pending CI. No detector changes.

- B02: CORE-01/COMPAT-01/CONFIG-02/FLOW-02: updated direct Composer floors to InterMix 11.3, CacheLayer 4.2, Pathwise 4.3, Runwire 4.0.1. PHPForge stays on dev-main; Opis Closure 4.5.0 and PSR Cache 3.0.0, Log 3.0.2, HTTP Factory 1.1.0, HTTP Message 2.0 already satisfy current stable floors. The maintainer explicitly approved limiting supported protocols to HTTP/1.1 and HTTP/2. Retain two-stream success and cancellation isolation in HTTP/2, real H1/H2 certification, and all supported runtime gates. Remove obsolete transport tooling, jobs, API references and deployment guidance. Preserve historic upgrade notes. Existing 6.0.4 comparison requires identical runtime package versions; B18 must establish a valid comparable performance control without relaxing budgets. Hosted clean install, PHP matrix, reference scan and remaining documentation audit pending. No release version chosen.

- B02 follow-up: removed remaining unsupported protocol guidance from the README and runtime docs; explicitly included both supported multiplexing scenarios in the focused integration gate. No change to performance limits or security gates. Full-tree reference scan and hosted verification remain pending.

- B04: FLOW-02/TYPE-01/STRUCT/SEC: five PHPStan diagnostics targeted (redundant quality and response type checks, cookie key selection nesting, scoped response assertion replaced by status assertion, unused test callback conversion). Apply Rector's two equivalent class-name constants. Reviewed cert-server against the previously hashed source byte-for-byte: only retired transport argument, import and option removed, sanitizer and path authority unchanged; refresh existing whole-file sanitizer hashes without expanding taint policy. CertificationPathBoundaryTest remains unchanged. Prior run 47534849057 had 5 PHPStan / 191 Psalm, clean install and archive/Sphinx passed; run 47534848705 passed all PHP versions. B03 extension diagnostics absent in post-upgrade logs. All new results pending hosted CI.

- B05: TYPE-01/FLOW-02/COMPAT-02: reconcile exception contracts for compiled routing control, InterMix host bootstrap/provider, tagged middleware fixture and dispatch benchmark with current dependency contracts; 51 baseline MissingThrowsDocblock diagnostics targeted across four files. Propagate exact checked exceptions through named fixture/constructor callers; keep all assertions and runtime behavior. Pest callback analysis and any additional propagated findings to be checked in hosted CI. No suppression or vendor patch.

- B06: FLOW-02/TYPE-01/COMPAT-02: 22 CLI-only mock diagnostics addressed by real CLI execution guards in seven tests, three always-throwing return contracts made explicit (`never`, including covariant read-only stream write), default XML class argument expressed as null, and 24 exception diagnostics targeted in release compilation/loading, artifact serialization, runtime scope integration, host setup, cache fixture and cookie rotation. The actual security and runtime paths, assertions and detector scope remain intact. Propagation and final counts require hosted analysis; no claim of zero findings yet.

- B02 residual protocol audit: removed explicit unsupported transport references from ResponseWriterSupport and PatchSecurityRegressionTest; generic header filtering remains defensive for later numeric major versions reported by a host, without adding a transport or advertising support. Regression scenarios cover supported HTTP/2 and unexpected higher version values. Reviewed 15 transport/response/test files; full-tree scan and hosted verification remain pending.

- B07a: hosted run 47535818343 at 4824259: PHPStan PASS on all three PHP versions; all six QA jobs, clean install and strict Sphinx/no-dev archive PASS. Psalm 101 errors on each PHP (60 ordinary, 41 security-taint traces). Correct 27 ordinary exception contracts and redundant annotations in production/certification/benchmarks; graph identity is guaranteed by current InterMix compile return. Existing certification sanitizer unchanged, checksum refreshed for reviewed edits. No new suppression, gate relaxation or vendor changes. Verify propagation in subsequent hosted CI.

- B07b: reconcile remaining 33 reported test fixture and integration exception diagnostics with updated dependency and release API contracts. No assertions, behavior, analyzer configuration or coverage removed. Ordinary queue addressed at the reported source locations; verify propagation and taint remediation separately.

- B07c: run 47536669642 at 0664613: all PHPStan and six QA jobs PASS; Psalm down to 43 (41 security traces and two propagated RequirementException diagnostics). Add exact serialization exception contracts; isolate configured route-host normalization from request Uri object state using the identical stateless validation function, with per-call taint specialization rather than a taint escape. This addresses the shared Uri::$host dataflow origin in route compiler traces without changing normalization grammar or removing any sink. Hosted verification pending; upload ownership remains open.

- B07d: SEC/FLOW-02/TYPE-01: separate already-normalized host upload objects from raw native upload specs using the existing collection type; native SAPI path source now must be registered by PHP via is_uploaded_file before it can reach any file operation. Preserve manually supplied caller-owned path API and failed-upload error reporting. Add regression coverage for unregistered paths and nested normalized host file names; only the registry-verified source function has file/SSRF taint escape with exact reviewed file checksum and named test. No global taint suppression. Native upload normalization occurs for nonempty upload bags before construction; ordinary requests retain the empty-array path. Hosted verification pending.

- B07e: B07c hosted PHP 8.5 analysis verified PHPStan PASS and Psalm 15 (all 27 matcher taint traces eliminated by stateless host normalization; 14 upload traces plus one propagated exception). Align URI method ordering and document the remaining matcher export exception. B07d upload ownership verification is separate.

- B07f: B07d PHP 8.5 hosted analysis reduced upload sinks to four, but class-level taint specialization incorrectly implied immutability for the mutable upload value object. Remove that annotation; retain actual PHP registry ownership check and scoped source validator. Apply same native normalization to NativeServerRequest::createFromGlobals and fix verified Pint ordering diagnostics. Re-evaluate residual taint traces on the next run.

- B07g/h: hosted [run 47537922108](https://github.com/infocyph/Webrick/actions/runs/47537922108) at e34637d verified PHPStan PASS and Psalm PASS on PHP 8.4, 8.5 and 8.6; zero blocking findings in both analyzers. Clean install, strict Sphinx/no-dev archive and Runwire lifecycle matrix (47537921829) also passed. The remaining QA diagnostic is Pint ordered_class_elements for UploadedFile::fromSapiSpec/fromSpec. Reorder these two methods only; refresh the existing full-file sanitizer checksum with no alteration to its implementation, test or scope. Final CI remains required; no performance or release claim.

- B08: baseline 777dda7 green (47538236847, 47538236654). WEB-002: AttributeRouteLoader now appends each Route attribute's own middleware to method middleware without contaminating sibling repeatable declarations. Existing group/class scope composition remains unchanged. Add registration and execution coverage across dynamic fused/sharded/generated and compiled fused/sharded. Hosted tests pending; further policy and authorization qualification remains B10.

- B08 follow-up: first hosted regression run 47538856400 revealed fixture response default status 400 and production registry freeze leaking from Pest dataset into other tests. Give success fixture explicit 200 and use existing PHPUnit static-backup pattern for each mode; preserve actual header/status assertions. No production change in this follow-up.

- B09: historical WEB-001 workload uses a configured InterMix factory for VerifySignedUrlMiddleware; InterMix 11.3 RuntimeContainerInterface::make explicitly constructs fresh instances rather than resolving declared service lifetimes. Class-method dispatch now honors declared services via has/get before make, without hiding registered-service failures. Middleware receives its current request/next as positional contract arguments, independent of parameter names. Add synthetic signed/domain/negotiation fixture with independent HMAC, rotation, expiry, rejection and recovery across dynamic and compiled fused/sharded modes. Historic workload result was generic; no full upstream closure until regression and playground qualification.

- B08 fixture clarification: Response::json defaults to 200; the dynamic 400 was due to a hostless synthetic Request. Use an explicit valid URI host in all five parity cases, matching production HTTP authority. The earlier explicit 200 remains harmless; no production host validation relaxed.

- B09 follow-up: hosted run 47539292415 found one Dispatcher class-complexity diagnostic and two missing PSR container exception contracts. Consolidate shared instance-resolution and the existing unbound middleware-only fallback in RuntimeDescriptorInvoker, preserving declared service failure propagation. Enable detailed test-only error rendering for the four 500 signed-policy responses; no production error disclosure. B08 host fix already pushed; remaining signed regression root cause awaits exact exception evidence.

- B09 typed route boundary: run 47539753453 PHP 8.4 lowest QA passed 862 tests, including all five B08 cases; all four signed regression cases exposed the same strict InterMix invocation TypeError (integer controller receives a raw string capture). Preserve raw request route metadata, convert explicit integer handler arguments only, reject overflow/non-integer input without truncation, and compile integer parameter names into optional plan metadata so compiled requests need no new reflection. Dynamic invocation inspects handler signature. Correct propagated exception contracts; PHPStan already passed on PHP 8.5, Psalm reported eight missing throws annotations. No vendor patches or lowered assertions.

- B09 verification: 47540362300 PHP 8.4 lowest QA Pest PASS (including the four signed-policy regressions and padded integer cases); only Pint method ordering failed QA. PHP 8.6 PHPStan PASS, Psalm flagged two propagated InvalidArgumentException contracts. Correct ordering and annotations without weakening checks. Fresh full matrix required.

- B10: upstream compiled-policy workload mirrored with synthetic domains and explicit OPTIONS route; cover CORS allow/deny and preflight, exact Vary token set, rejected media and charset, middleware ordering and isolation, raw capture aliases, HEAD, 404/405 and direct integer argument binding. Align compiled nonempty route metadata aliases with dynamic dispatch; do not hydrate metadata for bare static routes. Full four-mode matrix and upstream playground remain required.

- B10 follow-up: run 47540928685 failed four new policy tests at registration; 866 existing tests passed. Unnamed routes inside a named group incorrectly inherited the prefix as a complete name, colliding with siblings. Prefix only declared names, leave aliases scoped as before; add regression for unnamed siblings. Refactor policy fixture registration and validate middleware response types and header inputs to address six PHPStan diagnostics. No removal of policy assertions. Runwire 4 integration passed all three PHP versions (47540928266).

- B10: run 47541469652 PHP 8.4 prefer-stable QA PASS; PHP 8.5 Psalm PASS. One PHPStan fixture complexity diagnostic remains; split fixture closures into purpose-specific helpers without modifying assertions or production code. Recheck all PHP versions.

- B11 ownership evidence: historical 45661843498/139376788588 used Webrick 6.1, Foundation 4.0.1, InterMix 11.2.1 and Runwire 3.1. The browser client passed initialization and negative controls, then concurrent POST /lab/session/add returned 419. Foundation 4.0.1 Session/Middleware/CsrfMiddleware.php owns origin and BrowserSession token comparison; playground bootstrap.php explicitly configures csrf.origin=https://experiment.test. No proof yet whether the persisted session, cookie transport or request scope caused rejection. Historical browser-file job 139376719489 fails GET /lab/items/42; Browser::item(int $id) matches the independently reproduced B09 strict route-binding defect, but published downstream rerun is still necessary. Add Webrick CSRF proof-versus-cookie/query, cross-store isolation and exact Origin/CSRF header and cookie normalization checks to Swoole, Workerman and Runwire adapter fixtures. No Foundation edits or claim of CSRF closure. B17 must repeat real browser workloads across hosts and stores; no gate relaxation.

- B12: CacheValidatorsMiddleware post-handler evaluation could replace an existing redirect/error status, and its generated 304 discarded Vary and cache policy headers. RFC 9110 §§13.2.1, 15.4.5 require error precedence and selected-representation metadata on 304. Preserve existing non-success responses; retain validator and cache metadata plus existing CORS/session response headers in post-handler 304; do not carry payload encoding/length or body. Preserve early authoritative metadata-provider contract. Add six non-success status cases and metadata regression. This is source-confirmed behavior; hosted QA pending. Historical Browser::compress() omits the explicit success status required by Webrick's plaintext factory (default 400); classify as a downstream fixture candidate rather than silently alter the public factory default. Remaining range/upload/stream/admission qualification is open.

- B12b: hosted 47542105591 at 2a3d951 passed all three analysis jobs and six QA jobs, clean install, strict Sphinx/no-dev archive; 47542105423 Runwire 4 lifecycle passed on all three PHP versions. Security-report publication and release/benchmark steps were skipped by normal PR policy, not evaluated here. Add exact file bytes, HEAD length, stale If-Range, and compression/validator selected-representation regressions. Share the existing FileBody local-path grammar with range metadata lookup so unsupported paths fail before probing; do not change successful local-file handling. Existing upload, streaming lifecycle, risk admission and cookie rotation tests were included in the passed QA matrix. External full host and workload certification remains B17/B18.

- B12c: hosted run 47542525450 at d18b85c passed all three analyzers, clean install and strict Sphinx/no-dev archive, but all six QA jobs failed the same assertion at ResponseTest.php:171 (884 passed, one failed each). Runwire 4 lifecycle 47542524894 passed all three versions. HeaderBag canonicalizes ETag as Etag; RangeResponder used a different array key for default generation and If-Range lookup, overwriting a caller-supplied validator. Use the existing canonical key at both points rather than change public HeaderBag output. Preserve existing assertions and exercise three input casings, matching and stale strong If-Range, exact bytes and HEAD. CORE-01, FLOW-02, COMPAT, SEC, REQUEST: source correction and regression submitted; hosted verification pending. No quality gates changed.

- B12c verification: hosted 47543234009 at 4d9d2f9 passed all six QA jobs, all three analysis jobs, clean installation and strict Sphinx/no-dev archive. Runwire 47543233619 passed all three PHP versions. Benchmark, release and security report publication were skipped by ordinary PR policy. B12d: COMPAT/REQUEST/FLOW-02 — RFC 9110 §13.1.5 requires exact If-Range HTTP-date equality, unlike If-Unmodified-Since (https://www.rfc-editor.org/rfc/rfc9110.html#section-13.1.5). ConditionalValidator previously treated future dates as matches; require exact equality without altering other conditional header semantics. Add older, equal, newer, malformed, missing and epoch metadata checks and direct ranged-file status regressions. No gate changes; hosted B12d verification pending. External host qualification remains B17/B18.

- B12d verification: 47543564324 and 47543563927 at 8c6cf8c passed all three analysis, six QA, three Runwire lifecycle, clean install, matrix preparation and strict archive/Sphinx jobs. Three release/benchmark/report jobs skipped by normal policy. B12 library-level regressions qualified; real downstream host qualification remains open.

- B13a: EXEC-01/03, CORE-01, STRUCT-01/02, REQUEST, TYPE, COMPAT: remove duplicate dynamic terminal invocation and payload normalization between direct dispatch and middleware terminal. Capture only the original handler in the cached middleware closure; preserve current request metadata, existing DI resolution, public signature and response behavior. Do not merge dynamic and compiled payload normalization: unsupported values currently have different behavior, so parity requires independent contract evidence before any public change. Existing DispatcherResponsePayloadTest exercises direct and middleware result paths; signed-policy and routing tests cover invocation boundaries. No new types, gates or suppressions. Hosted verification pending; no throughput gain claimed. Broader B13 audit and all other pending rules remain open. Latest PHPForge rules blob c1f68be02b22a4d3377b7be91f563b12e7f68955.

- B13a verification: Security & Standards 47544665848 and Runwire 4 integration 47544665537 succeeded at ad5efb1. B13b STRUCT-01/02, REQUEST-01, MEM: HeaderPolicy and VaryContext used array splitting/mapping/joining solely for ASCII hyphen-delimited capitalization. Use native ucwords/strtolower, preserving token validation in HeaderPolicy, trim/deduplication and request-local ownership. Add shared behavior regression including repeated separators and wildcard. Retain public helpers and types until evidence establishes safe removals. Hosted verification pending.

- B14a REQUEST-01/02, STRUCT-02, TYPE, PERF: the dynamic dispatcher reflected every callable even when all arguments were already typed or only the Request object was present. Since RouteArgumentBinder converts strings only, skip reflection and binding when no string arguments exist. Keep conversion for string captures, DI invocation and middleware behavior; no shared reflection cache or retained request objects. Add alternating static/integer/static regression. B13b hosted verification may be superseded by this batch; final cumulative CI must pass. No throughput gain claimed until B18.

- B15a MEM, REQUEST, OPS: FileBody owns its Stream exclusively until detach; opening establishes the native offset, explicit seek synchronizes it, and successful reads advance both cursors. Remove repeated seek from sequential reads and update logical cursor only after successful explicit seek. Preserve lazy opening, range bounds, close/reopen and detach behavior. Regression covers chunks, string conversion, cursor restore, end bounds, rewind and close/reopen. No claims of reduced RSS or improved RPM until B18. Broader cache and lifecycle review remains open. Cumulative hosted verification pending.

- B16a FLOW, CONFIG, OPS, PERF: replace obsolete release-branch triggers with explicit release/benchmark dispatch; ordinary PR analysis and QA remain mandatory, Runwire functional integration now covers all src/tests/certification changes, stable workflow filename retained for integrations. Allow a reviewed full reference SHA or legacy 6.0.4 tag, reject candidate-identical A/B, resolve reference once and pin all load shards to its SHA. Keep dependency-version mismatch checks, source-hash guard, A/A isolation, budgets and paired trials unchanged. Adapt source-control self-test to verify these invariants, retain old 6.0.4 default for historical comparison. PHP 8.5 and ubuntu-24.04 remain controlled certification environment; ordinary CI covers PHP 8.4/8.5/8.6 on ubuntu-latest. B18 must review/pin comparable reference and source hashes before certification; selecting a SHA does not bypass prepare-baseline.sh. Cumulative hosted QA/analysis/integration and strict documentation/harness verification pending. B13–B16 have implementation sub-batches, not blanket rule-family closure.

- B14b cumulative source review: array_any supplies both value and key; direct first-class is_string callable accepts one argument. Use explicit one-parameter user-defined predicate, retaining the no-reflection path and typed capture regression. B13b/B14a individual runs were superseded (47545162866/47545208598); B15a Runwire 47545254802 passed. Cumulative final revision must pass all normal gates; no standalone green claim for superseded runs.

- Cumulative verification: 47545471732 and 47545471487 succeeded at f333a26: all six QA, three PHPStan/Psalm analysis, three Runwire lifecycle, clean installation, strict Sphinx/archive and matrix preparation. Benchmark/release/report publication skipped under ordinary PR policy. B13b, B14a/b, B15a and B16a changes covered by this exact head. All nine historical inline analyzer threads reviewed against current source and uncached Psalm/PHPStan exit-zero logs on PHP 8.4/8.5/8.6, individually replied and resolved; no code-scanning alert dismissal or suppression. B13c STRUCT-01/02, MEM-01/02: simplify matching Cache middleware header capitalization using native ucwords/strtolower as in B13b, and remove redundant local alias. Existing response cache Vary/credential/privacy tests retained. The middleware pipeline process memo is bounded to 128 function/static-method string descriptors; object callables bypass it and no bound request instance is retained by that memo. Preserve it pending measurement rather than remove a justified bounded cache. ShardedMatcher negative cache is bounded to 1024; request-local Vary remains nonstatic. Broader rule review not closed. Hosted B13c verification pending.

- B15b MEM-01/02, REQUEST, OPS: StreamUtil::byteLength formerly materialized all unknown-size seekable content via getContents solely to compute strlen. Count bounded 64 KiB chunks, exit on no progress and retain metadata fast path, nonseekable fallback and finally cursor restore. Add tests for exact chunk totals, exceptions/restoration, known zero/positive length, fallback and empty reads. This bounds temporary payload memory rather than claiming measured RSS improvement. Hosted cumulative verification pending.

- B16b/B18 reference decision: use 8c6cf8cd669623e9fe127c3752f247a6db7e2809 (B12d all green, pre-B13 optimization) for same-runtime candidate comparison, distinct from legacy 6.0.4 release A/B. Verified identical Git blobs for composer.json (7f5e36b7267868566b8b57ec882ce7a18aec572b), RunwireRuntimeApplication.php (31e5f1fef24d2cb5a967589e0f735817daff225b), RiskAdmissionMiddleware.php (720ecbdb722bfeb4e555930563fec9aae32459e4), cert-server.php (a2065f9bec030789c48cc1c24dfc14e195e0c8c9). Legacy baseline native admission and legacy normalization guard retained; reviewed same-runtime reference uses middleware on both sides, checks exact SHA, distinct candidate and identical Composer constraints. Unreviewed references rejected until an explicit new profile is reviewed. Preserve dependency version, source hash, CPU and all budget gates; evidence records actual admission profile. This is a post-migration regression control, not proof of performance versus published 6.1 or 6.0.4. B17: playground preparation action uses published infbyte create-project and module install only; package version evidence is captured, so existing routing/HTTP workers cannot certify an unpublished branch without a separate candidate-install workflow. No playground changes or published-package closure claimed. Run full 99 routing tuples plus HTTP host/store workloads after candidate/release availability. Cumulative hosted verification pending.

- B15c: hosted analysis 47546419563/145756035661 identified fourteen Psalm CliOnlyCall diagnostics in StreamUtilTest's four PHPUnit mock cases; PHPStan passed. Apply the same explicit CLI runtime guard used by existing response-cache mock tests; no suppressions or skipped tests. Re-run cumulative matrix. B15b Runwire integration 47546419009 passed on all supported PHP versions. B16b has been submitted but its cumulative verification is pending.
