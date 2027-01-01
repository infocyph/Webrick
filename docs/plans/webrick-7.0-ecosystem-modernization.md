# Webrick 7.0 — ecosystem modernization and production release plan

**Status:** Planning only — no implementation authorized by this commit. Proposed next release: **7.0** (maintainer approves final version). Baseline: published [6.2](https://github.com/infocyph/Webrick/releases/tag/6.2), main at `ac194c6a23a937b5a60314a55f9b102c456d1505`. Snapshot: 2027-01-01.

## Non-negotiable execution rules

- Objective: fastest practical, secure, feature-rich, resource-efficient PHP routing/HTTP kernel; performance first after correctness and security. Minimize source files, classes/interfaces/traits/enums, methods, wrappers, call depth, allocations, branches, loaded code and dependency footprint. Smaller is a goal, not permission to sacrifice correctness, transport ownership, public capability, security, test coverage or clarity. No artificial byte target, minification, mega-classes, merged unrelated responsibilities or new general-purpose framework abstractions.
- Follow the complete [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), all 13 sections, including pre-implementation, context recovery and completion checkpoints, across every source file. Snapshot for this review: PHPForge main `c04e4e6134d4365198a79e69d64557754dce5e1f`; reread current principles before each implementation phase. Security, type safety, ownership and correctness are not tradeoffs for throughput.
- Planning-only PR initially. No src, tests, composer.json, workflow, tag or release changes in the plan commit. Implementation begins only on maintainer direction; no automatic merge or publication.
- One actionable checkbox = one complete task = one implementation commit (including tests and tracker update). Execute in dependency order; avoid repeated partial commits or claiming a task done for merely adding scaffolding. Multiple complete tasks may be processed per session. Fix failed gates before advancing dependent work. Every checked task must reference its commit and test/workflow evidence in the tracker; update counts in the same commit. For deferred/rejected proposals, record decision, evidence and reason; a blocked task is not completed. Never reduce the denominator to disguise remaining work.
- GitHub Actions only for QA, analysis and release certification; use Ubuntu-latest and cancel superseded runs with workflow concurrency, avoid duplicated triggers. During execution retain necessary QA/analysis, defer nonmandatory long-running smoke/performance/soak qualification until candidate readiness; run all required gates before release. Do not disable failures, add broad skips, fake dependencies or widen existing suppression policies.
- No new Composer requirements or dev requirements. Keep current package set; use the new versions of existing ecosystem dependencies. Optional libraries/extensions stay optional and unavailable capabilities fail explicitly. No accidental hard dependency on Runwire, CacheLayer, Pathwise, Opis, PSR-7/17 or tracing exporters.
- Major release allows intentional breaking contract changes, but no gratuitous feature removal or compatibility layer. Document each breaking contract, its reason, scope and migration; old artifact compatibility is not a release objective. Prefer existing native PHP/SPL and upstream public capabilities; no independently reimplemented runtime, cache, container or application framework.
- Use xxh128 for non-cryptographic identities (xxh3 where measured/appropriate), SHA3-256 for new cryptographic hashing where appropriate; preserve required protocol/standard algorithms, authenticated encryption, suitable password KDFs, HMAC, CSPRNG and constant-time comparison. No xxHash used as a security proof. Existing secure wire/cache signatures only change with explicit versioned migration.
- Report actual measured results, not claims of universal fastest or most secure. Preserve evidence and fail closed on unknown certification results.

## Why a major release, not a dependency-only patch?

Webrick 6.2 is already a substantial router/kernel with Fused (general-purpose default), Generated (topology-specialized) and Sharded (lazy large-route) matchers, compiled release artifacts, native HTTP request/response, optional PSR bridge, middleware, signed URLs, host-owned scopes and risk admission, and SAPI/CLI/Swoole/OpenSwoole/RoadRunner/optional Runwire H1/H2 adapters. Preserve these capabilities. Most important observed changes are dependency/contract changes, not confirmed new Webrick bugs: InterMix 12 changes artifact and strict fallback semantics; Runwire 5 changes streaming/content coding and task integration; CacheLayer 4.3 changes optional freshness/fencing, tier recovery and counter capabilities. A simple widening of the Runwire dev constraint (existing [Dependabot #62](https://github.com/infocyph/Webrick/pull/62)) cannot certify these contracts. The 7.0 recommendation reflects the new required InterMix major, artifact rebuilding and potential intentional API cleanup; do not assume every proposed optimization is needed or faster.

### Composer target (planning, not yet applied)

| Section | Package | 6.2 | Proposed 7.0 |
|---|---|---|---|
| require | php | ^8.4 | ^8.4 |
| require | ext-filter | * | * |
| require | infocyph/intermix | ^11.3 | **^12.0** |
| require | psr/cache | ^3.0 | ^3.0 |
| require | psr/log | ^3.0.2 | ^3.0.2 |
| require-dev | ext-curl | * | * |
| require-dev | ext-redis | * | * |
| require-dev | infocyph/cachelayer | ^4.2 | **^4.3** |
| require-dev | infocyph/pathwise | ^4.3 | ^4.3 |
| require-dev | infocyph/phpforge | dev-main@dev | dev-main@dev |
| require-dev | infocyph/runwire | ^4.0.1 | **^5.0** |
| require-dev | opis/closure | ^4.5 | ^4.5 |
| require-dev | psr/http-factory | ^1.1 | ^1.1 |
| require-dev | psr/http-message | ^2.0 | ^2.0 |

[InterMix 12.0](https://github.com/infocyph/InterMix/releases/tag/12.0), [CacheLayer 4.3](https://github.com/infocyph/CacheLayer/releases/tag/4.3), [Runwire 5.0](https://github.com/infocyph/Runwire/releases/tag/5.0) and [Pathwise 4.3](https://github.com/infocyph/Pathwise/releases/tag/4.3) are published. Existing PSR/Opis stable constraint families remain; [PSR Cache 3.0.0](https://github.com/php-fig/cache/tree/3.0.0), PSR Log 3.0.2, PSR HTTP Factory 1.1, PSR HTTP Message 2.0 and Opis Closure 4.5 remain the checked target families. PHPForge tracks main; do not inject a new stability policy. Reverify latest stable compatible releases and actual Composer resolution when implementation starts and before release; GitHub release/tag evidence is not a substitute for Composer solver results. Update suggest descriptions to CacheLayer 4.3 / Pathwise 4.3 / Runwire 5, preserve the existing optional extensions/packages. PHP 8.4/8.5/8.6 matrix where released/available; Runwire 5 requires 64-bit and optional host/extension combinations must be verified. Do not add ArrayKit, DBLayer, Foundation or other ecosystem packages just because they have newer releases.

## Architecture and non-goals

Build path: registration/attributes -> canonical route definitions -> matcher + compiled execution plans -> InterMix runtime graph -> trusted release manifest and immutable artifact generation -> host boot. Request path: host transport -> validated request and scope -> cheap gates -> matcher and route outcome -> compiled dispatch/middleware -> response policy and emitter -> host-owned writer/stream -> balanced cleanup. Optional response-cache, counters, risk provider, storage and telemetry remain explicit integration points. No build/graph reconstruction in the normal hot path. Prefer native path; PSR bridge only when requested.

- InterMix 12 strict compilation rejects graphs requiring fallback; explicitly distinguish truly source-free strict artifacts from declared hybrid/host fallback, rebuild old artifacts, retain safe loader validation and cache cold-start expectations.
- Runwire 5 optional integration: use verified public streaming/backpressure and coding policy where beneficial. ClientStreamingBody and ResponseTransfer::body() are upstream streaming surfaces, not presumed replacements for inbound Webrick emission; verify lifecycle and contracts before adoption. Application/host owns loop, cancellation and worker lifecycle. Outbound RFC 8441 WebSockets, outbound client/DNS and supervisor changes are not automatically inbound Webrick features.
- CacheLayer 4.3 optional capabilities: memo, rememberMultiple/rememberFresh/rememberFenced, atomicExchange, bounded/sliding counters, tier lag/read recovery; use only where application semantics and provider support justify them. No stale/security bypass or unsupported atomicity assumption; PSR-6 stays default portable contract. Redis Cluster phpredis >=6.3 when that integration requires it; validate real backend support.
- Preserve 6.2 HTTP semantics, host separation, bounded multipart default (8 MiB with explicit raw-body opt-out), streaming/range and conditional handling, middleware order and host-owned pre-bcrypt risk admission. No HTTP/3, QUIC/WebTransport, Workerman restoration, native C/Rust extension, new HTTP server stack, full framework/auth implementation, Foundation/DBLayer development, new storage/transport backend, or speculative protocol/API expansion. No dependence on unshipped Runwire-Core/Cells roadmaps. Evaluate optional feature candidates in their assigned tasks, approve only a proven Webrick-owned use case, with explicit performance/security cost and test contract.

## Source baseline and simplification target

Measured from the Git tree at main (raw bytes of blobs under src/, not archive size or generated output): **209 files; 1,210,055 bytes (~1.21 MB)**. Router: 78 files/556,155 bytes; Runtime: 23/110,218; Middleware: 27/158,085; Request: 22/154,752; Response: 29/123,180; Support: 14/66,295; other source: 16/40,360. Record actual type/method counts at P00. Target as low as reasonably possible, preferably below baseline even with feature work. Keep consistent metrics, add per-file/type/method dispositions and benchmark impact. Every new abstraction must replace measurable duplication or enforce a real contract; public extension surface should remain only where needed. No forced mergers, arbitrary LOC target, feature sacrifice, hiding code outside src, or treating maximum size as target. Measured final source growth requires justification; significant growth requires approval.

## Evidence and release gates

- Baseline [6.2 release](https://github.com/infocyph/Webrick/releases/tag/6.2), [previous production plan](https://github.com/infocyph/Webrick/blob/a2ea5fd6e87b24317c87c6993ef4b45c229e2a05/docs/plans/webrick-production-remediation.md), [playground feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/webrick.md), [6.2 source tree](https://github.com/infocyph/Webrick/tree/ac194c6a23a937b5a60314a55f9b102c456d1505).
- Historic 6.2 qualification includes [security/standards](https://github.com/infocyph/Webrick/actions/runs/47735972347), [Runwire integration](https://github.com/infocyph/Webrick/actions/runs/47735972003), [99 route tuples](https://github.com/infocyph/Webrick/actions/runs/47736003002), [A/A](https://github.com/infocyph/Webrick/actions/runs/47735993391) and [A/B qualification](https://github.com/infocyph/Webrick/actions/runs/47735997478). These were historic run IDs, not evidence for the new head; reproduce on release candidate. Older Foundation app-level 158 HTTP tuples and 18 historical failures (browser/session, multipart, producer cleanup) were on earlier cross-library versions; reproduce Webrick-owned behavior independently, classify external scope honestly.
- Existing workflow entry points: security-standards.yml, runwire-integration.yml, http-aa-control.yml, playground-candidate.yml, runtime-release-certification.yml, release-acceptance.yml. Preserve mandatory QA and actual release certification; check definitions and current applicability before altering triggers; no passing claim from unrun jobs.
- Same-host/same-runner A/A controls and paired A/B against immutable 6.2, isolated installs when InterMix 11 and 12 cannot coexist, same logical work and data; report dependency deltas. Use default critical median RPM regression max 2%, A/A variance <=2.5%, preserve existing scenario-specific budgets, p95/p99, CPU, memory, error rate and 30-minute soak. Require stable credible evidence, not one noisy result. Release requires all relevant regressions fixed or explicit pre-approved exception with evidence. Comparative “fastest” claims require comparable external benchmarks; none is asserted here.
- All checkboxes initially unchecked; no development or test execution is represented by this plan. Evidence format per task: commit SHA, affected contracts, test/workflow/run link, before/after metrics if applicable, outcome/blocker. Record baseline and per-phase totals incrementally in this file.

## Execution tracker — 0/131 completed (0%)

| Phase | Scope | Done / total | Status |
|---|---|---:|---|
| P00 | Baseline, scope and execution discipline | 0/10 | Pending |
| P01 | Composer and ecosystem compatibility | 0/10 | Pending |
| P02 | Build-time DI and release artifacts | 0/10 | Pending |
| P03 | Route registration, matching and URL semantics | 0/12 | Pending |
| P04 | Dispatch, middleware and request scope | 0/10 | Pending |
| P05 | Runwire 5 and persistent runtime integration | 0/12 | Pending |
| P06 | HTTP request, response and interoperability | 0/12 | Pending |
| P07 | Cache, throttling and admission | 0/11 | Pending |
| P08 | Security, privacy and standards | 0/11 | Pending |
| P09 | Whole-source simplification and performance engineering | 0/12 | Pending |
| P10 | Qualification and performance certification | 0/12 | Pending |
| P11 | Documentation, migration and release readiness | 0/9 | Pending |
| **Total** | | **0/131** | **Planning only** |

Sequential phases are the default, with prerequisites explicitly verified before dependent work. P09 is continuous during earlier batches and closes only after every source disposition; P10 final qualification starts once relevant implementation and correctness gates pass. Update this table alongside checkboxes.

### P00 — Baseline, scope and execution discipline

- [ ] **P00-01** — Capture the immutable 6.2 tag/main SHA, PHPForge revision, complete src/test/docs/workflow inventories and dependency resolutions (including transitive versions and extension/OS support); publish baseline evidence in this tracker.
- [ ] **P00-02** — Map every 6.2 public entry point, native/PSR message contract, matcher, middleware, extension hook, host adapter and CLI option to its tests and intended 7.0 disposition; identify real coverage gaps rather than assuming missing features.
- [ ] **P00-03** — Reproduce existing security and standards, unit, integration and Runwire jobs against untouched 6.2; record pre-existing failures separately, resolve or explicitly block affected migration tasks.
- [ ] **P00-04** — Inventory 6.2 release notes, previous production-remediation tracker and playground feedback; map each outstanding Webrick-owned concern to an acceptance task below; mark Foundation/other owner issues as external with handoff evidence.
- [ ] **P00-05** — Record baseline src bytes, PHP files, declared classes/interfaces/traits/enums, public/private/protected methods, callable helpers, runtime load/autoload count, OPcache and memory metrics; classify generated artifacts separately.
- [ ] **P00-06** — Capture route datasets and request workloads for 6.2; retain historic acceptance evidence without treating it as fresh 7.0 certification; define controlled same-runner comparison fixtures and measurement protocol.
- [ ] **P00-07** — Audit existing six workflows, PHPForge commands and analyzer exceptions; plan one effective trigger per check, Ubuntu-latest, cancel superseded runs, QA/analysis during development and explicit release-only qualification.
- [ ] **P00-08** — Create the capability/compatibility ledger for SAPI, CLI, Swoole/OpenSwoole, RoadRunner, Runwire and optional extensions; identify release-required versus opt-in features, limits, ownership and unavailable capabilities.
- [ ] **P00-09** — Record breaking API and artifact decisions before changing them; require user-facing migration guidance and evidence for each deliberate removal; preserve behavioral feature coverage.
- [ ] **P00-10** — Freeze the task list and applicable acceptance budgets before implementation; record any new discovered work as explicit numbered tasks with rationale and updated totals, never silently broaden or shrink completion.


### P01 — Composer and ecosystem compatibility

- [ ] **P01-01** — Resolve the latest stable versions for every existing require/require-dev entry using official release metadata and Composer on QA; apply the dependency table below with no added direct packages; retain stable preference and verify transitive conflicts.
- [ ] **P01-02** — Upgrade hard InterMix dependency to ^12.0, run clean lowest-allowed and latest-compatible installs on all supported PHP versions, inspect real public API changes and validate no hidden dev-only runtime dependency.
- [ ] **P01-03** — Upgrade optional Runwire development lane to ^5.0, verify the 64-bit PHP requirement, supported event-loop/runtime combinations and unavailable runtime behavior; keep mandatory install independent of Runwire.
- [ ] **P01-04** — Upgrade CacheLayer development lane to ^4.3; verify PSR-6 and specific atomic counter/freshness/fencing availability, provider-specific Redis/Valkey/Redis Cluster conditions and InterMix/Runwire interaction.
- [ ] **P01-05** — Keep Pathwise ^4.3 as optional application-storage integration; validate stream/upload ownership and documented safe publication boundary without embedding its storage/auth policies or optional SFTP dependencies.
- [ ] **P01-06** — Check PSR cache/log/factory/message and Opis Closure compatibility with all actual installed versions; keep closure compilation and PSR bridge opt-in; test no-dev installs with optional packages absent.
- [ ] **P01-07** — Verify PHP 8.4 floor, 8.5 and 8.6 lanes against real availability and extension compatibility; record explicit unsupported optional runtime combinations rather than faking a green job.
- [ ] **P01-08** — Audit all Composer suggestions, plugins, autoload files, archive exclusions, minimum-stability, and PHPForge dev-main policies; avoid global stability relaxation, redundant autoloading and dependency expansion.
- [ ] **P01-09** — Update ecosystem integration examples and compatibility table together with constraints; remove outdated Runwire 4-only/InterMix 11-only wording after migration and document upstream release URLs and version-specific limitations.
- [ ] **P01-10** — Validate published-package shape, optimized/classmap-authoritative autoload where supported, clean no-dev install and optional missing-extension behavior; reconcile existing Dependabot PR #62 without merging it automatically or changing that branch.


### P02 — Build-time DI and release artifacts

- [ ] **P02-01** — Audit Router/Build/ReleaseCompiler, ReleaseArtifactLoader, ReleaseManifestLoader, RouterArtifactCompiler/Loader and Runtime/InterMixRuntime against InterMix 12 public contracts; map artifact identities and failure paths.
- [ ] **P02-02** — Adopt explicit strict compilation where source-free operation is promised: incomplete graph, fallback reasons, runtime hooks or runtime-only islands must fail before publication, with bounded redacted diagnostics.
- [ ] **P02-03** — Keep explicit documented hybrid/host-owned runtime fallback for real dynamic graphs; no silent strict-to-hybrid downgrade, no service discovery, container rebuild or reflective handler resolution on normal compiled requests.
- [ ] **P02-04** — Validate generated route/handler/middleware execution plans, typed/named/variadic/reference parameters, constructors, attributes and service lifetime semantics with InterMix 12 compiled and dynamic paths.
- [ ] **P02-05** — Rebuild release/definition cache artifacts for 12.0 format and invalidate incompatible prior artifacts; fail closed on bad schema, version, executable payload, source identity or partial deployment, with clear rebuild guidance.
- [ ] **P02-06** — Validate atomic generation publication, manifest selection, trusted roots, permissions and generation-pointer and concurrent-reader behavior; preserve prior artifact trust boundary and deterministic rollback semantics.
- [ ] **P02-07** — Review manifest/fingerprint algorithms: nonsecurity identities use canonical xxh128; integrity/authentication retain appropriate cryptographic algorithms and existing prescribed wire formats. Do not equate checksum with authenticity.
- [ ] **P02-08** — Audit closure artifact encoding, trusted executable loading, classmap/OPcache preload and host config boundaries; ensure untrusted route input cannot influence executable paths or serialized object loading.
- [ ] **P02-09** — Reduce duplicated route metadata serialization, loader validation and release/compiler wrapper calls where semantically identical, preserving manifest validation, ownership and artifact error differentiation.
- [ ] **P02-10** — Prove deterministic cold build, fresh boot, warmed OPcache, repeated worker boot, stale artifact rejection, explicit hybrid and strict source-free dispatch; document artifact migration and deploy/rollback paths.


### P03 — Route registration, matching and URL semantics

- [ ] **P03-01** — Audit Registrar, GroupScope, Collection, CompiledCollection, Route, CompiledRoute and AttributeRouteLoader: unify shared registration normalization and validate group, attribute, middleware and route ordering semantics.
- [ ] **P03-02** — Preserve the Fused default and Generated/Sharded selective modes; define actual selection criteria from route topology and memory/latency evidence, rather than making any one matcher universally preferable.
- [ ] **P03-03** — Audit shared CanonicalMatcherIndex, compact/compiled compiler, constraint opcodes, validators and dynamic engines for duplicate representations, allocations, call hops and cold/hot cache overhead; consolidate only equivalent work.
- [ ] **P03-04** — Certify matcher equivalence for literal, dynamic, optional, wildcard, nested, constrained and overlapping routes; include deterministic precedence, method mismatch, 404/405/OPTIONS/HEAD and custom method behavior.
- [ ] **P03-05** — Preserve host-specific routing and cache identity, exact/wildcard host precedence, normalized authority and port behavior; extend cross-host isolation regressions for all matchers and warm/cold caches.
- [ ] **P03-06** — Certify canonical path and query treatment (encoded delimiters, malformed encoding, repeated separators, root/trailing slash, Unicode policy and case), preventing disagreement between matcher, authorization and signed URL.
- [ ] **P03-07** — Test constraint registry and typed RouteArgumentBinder for int bounds, compound types, invalid/missing input, named/default arguments, optional args and deterministic 400 versus 404 outcomes.
- [ ] **P03-08** — Protect Sharded generation identity and bounded caches against unbounded unknown host/path growth; verify corrupt shard handling, atomic replacement, shard load latency and large-route memory.
- [ ] **P03-09** — Compare Generated specialization on disjoint route families with shared fallback semantics; remove redundant generated metadata/dispatch work only when correctness and measured throughput improve.
- [ ] **P03-10** — Audit named route/reverse URL generation and duplicates, scheme/host overrides, query canonicalization, expiration and signed URLs; preserve deterministic round-trips and verify all matcher adapters and cache generations.
- [ ] **P03-11** — Test route metadata fingerprint collision handling, deterministic generated output and cross-process cache compatibility; retain existing matcher schemas (Fused 19/Sharded 22) unless change requires explicit version bump and migration.
- [ ] **P03-12** — Qualify large route datasets, host counts, deep nested dynamics, misses, adversarial bounded patterns, cache warmup and cold worker startup on each matcher; demonstrate parity, throughput, memory and predictable tail behavior.


### P04 — Dispatch, middleware and request scope

- [ ] **P04-01** — Audit RouterKernel/CompiledRouterKernel, Dispatcher/RuntimeDispatcher and compiled middleware pipeline; derive one canonical dispatch/short-circuit/error contract and eliminate duplicate paths only where measurable and equivalent.
- [ ] **P04-02** — Validate pre-routing gates before expensive dispatch/body parsing and correct error, maintenance, risk, CORS/preflight, OPTIONS and missing-route behavior; enforce explicit middleware ordering.
- [ ] **P04-03** — Review aliases, runtime descriptors, tagged middleware and binding; pre-resolve immutable handler/descriptor data at build time, preserve host-selected request instances and avoid container lookup per unnecessary call.
- [ ] **P04-04** — Validate request/response mutability and scope boundaries for dynamic and compiled dispatch; ensure no static/global service leakage, request state reuse, or middleware instance contamination between concurrent requests.
- [ ] **P04-05** — Use InterMix 12 host scope and task-local context where supported, including explicit borrowed runtime ownership; ensure balanced open/close, cancellation, nested invocation and exception cleanup.
- [ ] **P04-06** — Preserve attribute middleware registration, route/group/global ordering and deduplication contract with explicit exceptions; test short-circuited downstream calls and double invocation prevention.
- [ ] **P04-07** — Certify error mapping, PHP error bridge and writer failures for committed/uncommitted responses, 4xx/5xx semantics, sanitized production output and no duplicate emission.
- [ ] **P04-08** — Audit runtime capability and scope bridge interfaces for real extension contracts versus unnecessary wrapper/adapter types; consolidate shared work without collapsing transport-specific behavior.
- [ ] **P04-09** — Measure native no-middleware and realistic middleware dispatch, callable invocation and cold versus warm resolution; remove redundant allocations, copied arrays and re-parsing only with evidence.
- [ ] **P04-10** — Validate request-scoped context, current route, trace identifiers, Vary accumulation, cache memo and cleanup after normal, exceptional, cancelled and nested execution across supported hosts.


### P05 — Runwire 5 and persistent runtime integration

- [ ] **P05-01** — Inspect Runwire 5 published API and upstream migration notes against Runtime/Http/RunwireRuntimeAdapter, Application, ApplicationFactory, Binding and InterMixScopeBridge; record removed/renamed APIs and ownership contracts first.
- [ ] **P05-02** — Adapt the host-owned H1/H2 runtime contract to Runwire 5 without taking ownership of workers, scheduler, event loop, process supervisor, sockets or graceful draining; retain standalone Webrick install.
- [ ] **P05-03** — Validate request metadata/authority and body adapters, transport cancellation and bounded body streaming under partial reads, client disconnect, read timeout and cancellation; do not eagerly materialize large streams.
- [ ] **P05-04** — Review RunwireRequestBodyStream, RunwireResponseContinuation and ResponseWriterSupport against Runwire 5 streaming and flow-control APIs; use an upstream helper only when it actually supports this inbound response contract.
- [ ] **P05-05** — Certify backpressure, partial writes, flush, streaming generator continuation, cancellation, destructor/finally and producer disposal; close sources exactly once without duplicate output or abandoned Fiber/callback retention.
- [ ] **P05-06** — Decide a single content-coding owner per response (Webrick middleware or explicit Runwire HttpCompressionPolicy), with correct eligibility, negotiated gzip/br/zstd where available, identity fallback, headers/Vary and no double compression or unsafe implicit body decoding.
- [ ] **P05-07** — Validate streaming response/file/range and conditional output with compression, content length, HEAD and no-body status rules for H1/H2; preserve correct framing and bounded buffers.
- [ ] **P05-08** — Forward InterMix 12 borrowed Runwire context and task cancellation through CacheLayer 4.3 only at supported boundaries; ensure no duplicate runtime startup, loop, shared global state or dropped cancellation.
- [ ] **P05-09** — Validate concurrent requests/stream multiplexing and worker reuse across H1/H2, sync and coroutine hosts; isolate request scopes, transport cancellation, deadlines, trace/cache context and failure outcomes.
- [ ] **P05-10** — Exercise runtime startup/drain/reload, cancellation, transport failures, real network streaming and graceful cleanup; document removed upstream socket activation/dedicated PTY only where deployment applies, not as Webrick feature loss.
- [ ] **P05-11** — Evaluate Runwire 5 outbound H2 WebSockets, eligible WebSocket compression, async DNS and supervision only for legitimate Webrick integration needs; they are not an inbound WebSocket server contract. No new WebSocket router without evidence, approved API and task ledger.
- [ ] **P05-12** — Verify adapter parity and explicit unsupported modes for SAPI/CLI, Swoole/OpenSwoole, RoadRunner and Runwire; preserve ownership and actual capabilities rather than claiming equivalent protocol support.


### P06 — HTTP request, response and interoperability

- [ ] **P06-01** — Audit native Message/ServerRequest/Request, HeaderBag, RequestHeaders, Uri and UriServerParams; centralize uniform grammar/normalization with host-specific boundaries preserved.
- [ ] **P06-02** — Certify framing and body-size checks even when payload limit is disabled, headers/count/line limits, Content-Length consistency, transfer semantics, multiple headers and malformed request rejection across transports.
- [ ] **P06-03** — Test JSON, form/query, XML only with extension, content type and negotiation, charset/error handling and raw-body availability; enforce bounded parsing and avoid duplicated materialization.
- [ ] **P06-04** — Audit MultipartForm, RoutingFormInput, UploadedFilesNormalizer/Collection and UploadedFile; retain default 8 MiB bound, explicit raw-body opt-out, nested form/file parity, stream ownership, cleanup and verified native SAPI upload sources.
- [ ] **P06-05** — Verify application-level Pathwise upload handoff, limits, success/failure and cleanup without assuming remote mutation retry, overwrites or trusting client filenames/checksums; preserve transport/library separation.
- [ ] **P06-06** — Certify native and optional PSR-7/17 bridge messages, attribute/header/URI/body/file conversion, immutable PSR semantics and resource ownership; native path must not allocate PSR wrappers unless requested.
- [ ] **P06-07** — Audit Response, FileBody, emitter family, stream and header utilities; unify shared header/body behavior without hiding transport-specific commitment and streaming contracts.
- [ ] **P06-08** — Certify conditional validators, If-Range exact dates, ETag strength and metadata, byte ranges, multipart range bounds and 304/412/416/HEAD/no-body semantics; no invalid replacement of error statuses.
- [ ] **P06-09** — Test redirects, Location uniqueness and safe generation, Content-Disposition, header folding/line grammar, multiple Set-Cookie values, negotiated language/content, Cache-Control and Vary preservation.
- [ ] **P06-10** — Verify SSE/streamed production and file transfers where already supported by emitter/host contract; establish bounded memory, flushing, cleanup and cancellation; document unsupported host buffering rather than promise universal streaming.
- [ ] **P06-11** — Audit existing response/view factory extension seam, errors and native builder convenience methods; remove redundant constructors/delegates only with equivalent output, no expansion into template or application framework.
- [ ] **P06-12** — Certify HTTP behavior under standalone SAPI, CLI and actual selected persistent runtimes with raw network/adapter tests; cover aborts, nonseekable resources, long requests and resource ownership.


### P07 — Cache, throttling and admission

- [ ] **P07-01** — Audit ResponseCacheMiddleware, CachePolicy, CacheValidatorsMiddleware, VaryAccumulatorMiddleware and cache identity: preserve PSR-6 generic contract and optional CacheLayer-specific capabilities.
- [ ] **P07-02** — Verify CacheLayer 4.3 integration using actual optional provider APIs; test adapter behavior when absent, failure, partial read, evicted value or unsupported atomic/fenced feature; avoid mandatory provider dependency.
- [ ] **P07-03** — Protect response cache isolation across host/tenant/route, authorization/private responses, cookies, query and Vary dimensions; enforce policy before lookup and publication, avoid stale response or cross-user reuse.
- [ ] **P07-04** — Evaluate request-scoped memo and batch reads only for real repeated safe cache lookups; cap memo and clear at request end; no cached admission or authorization decisions beyond explicitly safe scope.
- [ ] **P07-05** — Evaluate freshness, fenced resolver publication and tier lag/recovery only for eligible public response-cache entries; hard expiration, invalidation and failure semantics must be explicit; no stale authorization/security policy bypass.
- [ ] **P07-06** — Audit ThrottleMiddleware, AtomicCounterInterface and optional CacheLayer adapter for bounded atomic increments, conditional resets, sliding expiration, provider capability detection, limits and correct clock/window semantics.
- [ ] **P07-07** — Test concurrent shared limits and state changes across workers/providers, Redis/Valkey/cluster, backend failure, reset and retry; distinguish native atomic guarantees from non-atomic fallback; no silent unsafe fail-open.
- [ ] **P07-08** — Preserve host-owned pre-bcrypt admission decision allow/challenge/deny/unavailable; test no password work or framework coupling in Webrick, bounded/pseudonymous signals and explicit fail policy with timeouts.
- [ ] **P07-09** — Certify throttle, response cache and admission key namespaces, identity domain separation, collision and version behavior; preserve existing v5 throttle/v7 response cache key contracts unless migration is explicitly documented.
- [ ] **P07-10** — Test middleware order including rate/gate, security, cache, conditional response and compression; no cache hit that bypasses required security gates; prove cleanup of request-local cache/trace state.
- [ ] **P07-11** — Qualify response cache hit/miss, write/invalidate, bounded memory, distributed failure and counter/admission pressure under load; prefer CacheLayer reusable policy/operations over Webrick duplicate infrastructures where supported.


### P08 — Security, privacy and standards

- [ ] **P08-01** — Review all HTTP/request/route/proxy trust boundaries: explicit trusted proxies and host allow policy, scheme/authority consistency, credential forwarding and independent isolation across hosts; preserve 6.2 security remediation.
- [ ] **P08-02** — Audit input sanitizer and route constraints for bounded work, encoding ambiguities and validation placement; avoid sanitizing away security-relevant distinctions or unbounded regex effort.
- [ ] **P08-03** — Review cookie encryption/decryption, CSRF, signed/temporary URLs, key lifetimes and comparison, domain/scope/expiry, session store contract and rotation; preserve cryptographic safety and migration.
- [ ] **P08-04** — Apply hashing policy: prefer xxh128 (xxh3 only where justified) for non-adversarial identity; SHA3-256/HMAC-SHA3-256 where appropriate for new cryptographic identity/authentication, mandated protocol algorithms and existing secure tagged formats except explicit migration; constant-time comparison where needed.
- [ ] **P08-05** — Audit CORS/security policies, credentialed origins, preflight, response header injection, cross-origin policies, content type, compression of secret-bearing responses and secure defaults; verify no security middleware bypass.
- [ ] **P08-06** — Review route-cache/compiled artifact directories, upload/download and file-body boundaries, path traversal/symlink policy, trusted executable loading and resource limits; distinguish deployment-controlled roots from hostile concurrent mutation threat model.
- [ ] **P08-07** — Review telemetry/logging/diagnostics for bounded values and redaction of credentials, tokens, cookies, sensitive query and body data; avoid instrumentation overhead when disabled and never mask cancellation.
- [ ] **P08-08** — Audit every current PHPForge skip/taint exception against exact sanitizer boundary, digest and test; remove obsolete compatibility suppressions and continuation suppressions where migration allows; no broad ignore or blanket baseline.
- [ ] **P08-09** — Run dependency audit, CodeQL/security policy, Psalm taint analysis and focused regression/fuzz/property tests on approved fixtures; fix findings at root cause; report real new vulnerabilities privately.
- [ ] **P08-10** — Verify standards actually used (HTTP semantics, caching, PSR contracts) and capability truthfulness; ensure per-host security controls, bounded processing and clear fail-closed behavior for security-critical failures.
- [ ] **P08-11** — Record threat model, residual limits and security acceptance evidence; block release for unresolved material security defects, unverified cross-host isolation or falsely advertised guarantees.


### P09 — Whole-source simplification and performance engineering

- [ ] **P09-01** — Create per-file, per-type and per-method disposition ledger for all 209 baseline src files plus additions: keep, inline, merge, delete, or replace with justified evidence; cover public/protected extension contracts and external usages.
- [ ] **P09-02** — Review all router definition/route/container/dispatch abstractions and helper functions; eliminate one-use wrappers, repeated transformation, duplicated metadata and avoidable virtual dispatch when ownership and semantics permit.
- [ ] **P09-03** — Review all matcher compilers/indexes/validators/engines and traits; share identical canonical structures/validation and remove obsolete formats or dead branches only after contract/migration approval; retain specialized hot paths where measured.
- [ ] **P09-04** — Review all request/core/response/emitter/headers/range/conditional types; consolidate identical helpers, avoid double buffering/copying, choose SPL/native PHP structures when justified by workload and maintain clean boundaries.
- [ ] **P09-05** — Review all middleware, maintenance, throttle/cache/risk and telemetry types; merge real overlap, avoid empty abstractions, build-time compose immutable configuration, keep distinct policy responsibilities and backend guarantees.
- [ ] **P09-06** — Review all runtime transports, scope bridges, continuation/request/body/resource helpers and interop; remove unnecessary glue via actual upstream contracts; keep distinct host ownership, cancellation and adapters when required.
- [ ] **P09-07** — Review Constants, Exceptions, Http, Interfaces, Interop, Support, facade and functions plus all other source; remove orphan/dead symbols and unused aliases, prefer clear native types/constants where stronger and avoid multi-class dumping or mega-methods.
- [ ] **P09-08** — Apply PHPForge 13 sections to every source file, with typed constants/fields and explicit boundaries, no unnecessary reflection, immutable or scoped state, narrow exceptions and deterministic cleanup; record no-op dispositions where needed.
- [ ] **P09-09** — Profile hot dispatch, matcher and middleware paths allocation/call counts, CPU, memory, OPcache and I/O; eliminate redundant parsing, hashing, container calls, array copying, include/require and per-request metadata loading.
- [ ] **P09-10** — Profile cold startup/build/cache warmup, large route sets, miss-heavy traffic and long-lived worker RSS; bound all request-influenced collections and caches, verify stable startup and worker density.
- [ ] **P09-11** — Compare each structural batch against correctness and cost, document before/after files, types, methods, bytes, loaded count and benchmark deltas; reject cosmetic reductions, compressed formatting or feature removals masquerading as simplification.
- [ ] **P09-12** — Complete full-source review and validate final source inventory against 209 files/1,210,055 bytes baseline; prefer net reduction, explain unavoidable measured growth and obtain explicit approval for material unexplained increase.


### P10 — Qualification and performance certification

- [ ] **P10-01** — Maintain GitHub Actions QA/analysis with Ubuntu-latest and cancellation of superseded runs, avoid redundant push/PR duplication and noisy nonmandatory perf workers until release candidate; never skip failing checks to proceed.
- [ ] **P10-02** — Run real supported PHP 8.4/8.5/8.6 minimum/latest dependency matrix, required extension lanes, optional integrations and no-dev/no-optional install; distinguish upstream unavailable combinations and blockers.
- [ ] **P10-03** — Run PHPUnit/Pest via repository PHPForge pipeline, static PHPStan/Psalm, style, type coverage, dependency/security audit and CodeQL where configured; resolve all actionable findings, no broad suppressions.
- [ ] **P10-04** — Re-run 6.2 standalone route acceptance (historical 99 tuples plus relevant new cases), all three matcher equivalence, registration/compiled/hybrid/runtime parity, host separation, HTTP streams/uploads and cache/security regression matrix.
- [ ] **P10-05** — Reproduce previous Webrick-owned production feedback with independent fixtures on the updated stack: signed URL, attribute middleware, compiled method/domain/preflight/negotiation, admission, multipart/stream and producer cleanup; external app tuples do not count as standalone pass/fail.
- [ ] **P10-06** — Validate optional providers, extension/host capability matrix, process startup/graceful draining, request scope and cache recovery under actual failure injection; document truthful skipped unsupported lanes without claiming success.
- [ ] **P10-07** — Establish A/A noise floor against immutable 6.2 and a candidate control, pin workload/runner/runtime/route dataset/concurrency/worker counts and record warmup, run order, dependency sets, repetitions, median and variance.
- [ ] **P10-08** — Run A/B same-runner paired benchmarks versus 6.2 using separate dependency installs where version constraints differ; record total-stack performance and isolate dependency impact where feasible, equal semantics and workloads.
- [ ] **P10-09** — Qualify stable hot-path median RPM regression <=2% and A/A variance <=2.5% (or documented pre-approved workload-specific budget); retain historical lane-specific tail/error budgets, p50/p95/p99, CPU, allocations, RSS/peak, startup and OPcache.
- [ ] **P10-10** — Benchmark Fused/Generated/Sharded on small, large and complex route workloads; native dispatch, realistic middleware, cache hits/misses, security gates, cold/warm compiled artifacts and Runwire H1/H2; prove no material regression or unsupported universal speed claims.
- [ ] **P10-11** — Run release-only acceptance workflows including real H1/H2, 30-minute sustained soak and comparable host/route/runtime scenarios; assess tail latency, error rate, resource growth, cancellation and worker density under steady load.
- [ ] **P10-12** — Record raw workflow/run/commit IDs, configuration, results, failures and deviations; an inconclusive benchmark is not a pass. Block on material slowdown, leaks, incorrect results, regression or missing mandatory proof.


### P11 — Documentation, migration and release readiness

- [ ] **P11-01** — Update README, docs/getting-started, docs/guides, docs/advanced and docs/deployments to match actual 7.0 public API; include capability and package version matrix and smallest practical native example.
- [ ] **P11-02** — Document InterMix 11→12 artifact rebuild/cold cache, strict vs hybrid, deployment/rollback, optional Runwire 4→5 and CacheLayer 4.2→4.3, PHP/extension requirements and explicitly broken public APIs.
- [ ] **P11-03** — Document routing/matcher choice with measured data, cache artifact version, host isolation, runtime parity, streaming/compression ownership, failure/cancellation and request limits; distinguish library and host responsibilities.
- [ ] **P11-04** — Update security/operations docs, signed URL/cookie/cache identity migration if changed, upload/authorization boundaries, unsupported Workerman/HTTP3 and optional-component behavior.
- [ ] **P11-05** — Review and test all examples and CLI help, clean install/archive and documentation build, remove obsolete release-only compatibility code/obsolete examples and temporary artifacts only after verification.
- [ ] **P11-06** — Review every capability decision and tracker checkpoint against evidence; close resolved PR review threads, resolve mandatory QA failures, repeat final full-source PHPForge and public API audit.
- [ ] **P11-07** — Summarize 6.2→7.0 dependency, size/type/method, latency/RPM, memory, security, feature and compatibility deltas with actual evidence; do not promise best-in-class without fair external comparable testing.
- [ ] **P11-08** — Verify final candidate commit, all mandatory GitHub Actions green, qualification artifacts linked and no unresolved blockers; no publish, tag, merge or tracker deletion without maintainer authorization.
- [ ] **P11-09** — After approval, prepare release notes and handoff; preserve tracker in PR history and remove temporary plan only if maintainer directs, keeping final release docs and actionable migration guidance.

## Decision and evidence ledger

| Decision / gate | Proposed disposition | Evidence / status |
|---|---|---|
| Release major | 7.0 proposed; required InterMix major and artifact migration | Pending maintainer approval |
| InterMix strict vs hybrid | Strict rejects fallback; explicit hybrid only where needed | P02 pending |
| Runwire response streaming/content coding | Single owner, retain native bridge where upstream helper is not equivalent | P05 pending |
| Optional fresh/fenced/batched cache features | Only if safe semantics, real provider capability and measured value; no security-gate bypass | P07 pending |
| New inbound protocol support | No HTTP/3/Workerman/new server; outbound Runwire upgrades do not imply server API | P05 pending |
| Structural removals | No feature sacrifice; evidence and contract migration where necessary | P09 pending |
| PHP and optional host matrix | Certify actual combinations, track unavailable lanes | P01/P10 pending |
| Security and performance | Mandatory gates, no universal superiority claims before proof | P08/P10 pending |

**Release authorization:** no development starts until instructed; no auto-merge, tag, publication or tracker cleanup. No other repository is modified by this PR.
