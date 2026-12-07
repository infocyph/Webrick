# Webrick

A fast, framework-neutral HTTP routing kernel for PHP 8.4+ with deploy-time
compilation, persistent-runtime adapters, signed URLs, native response bodies,
and production-grade middleware.

[![Security & Standards](https://github.com/infocyph/Webrick/actions/workflows/security-standards.yml/badge.svg)](https://github.com/infocyph/Webrick/actions/workflows/security-standards.yml)
![Packagist Downloads](https://img.shields.io/packagist/dt/infocyph/webrick?color=green)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
![Packagist Version](https://img.shields.io/packagist/v/infocyph/webrick)
![Packagist PHP Version](https://img.shields.io/packagist/dependency-v/infocyph/webrick/php)

## Webrick 6.2 architecture

Webrick has two explicit planes:

- **Development/build plane** — `Registrar`, `RouteCompiler`, matcher-cache tools,
  reflection and route discovery are allowed here.
- **Compiled production plane** — `CompiledRouterKernel` consumes a verified
  Webrick artifact plus the **host-selected** InterMix `ProductionContainer`.

The application owns its InterMix graph. Webrick never silently selects a
container, imports application providers into a hidden graph, or infers a DI
runtime from an environment string.

### Highlights

- Three matcher modes: Fused for general production, Generated for measured topology-specific wins, and Sharded for lazy cache residency.
- Direct compact route indexes, adaptive multi-level literal discrimination and specialized Generated lookup tables for large disjoint dynamic route families, with order-preserving fallback for complex constraints.
- Explicit match outcomes for FOUND / 404 / 405 / automatic OPTIONS handling.
- Lazy request promotion and capability-driven compiled dispatch.
- Native string and file response bodies; stream objects only at interop boundaries.
- SAPI/CLI emitters plus dedicated Swoole/OpenSwoole and RoadRunner runtime adapters.
- Optional Runwire 4.0.1+ application/runtime bridge for native portable/prefork and supported host-driver deployments without making Runwire a Webrick production requirement.
- Request-local state and explicit InterMix scopes for persistent workers.
- Signed/temporary URLs, range requests, conditional responses and cache policy handling.
- Negotiation, compression, cache validators, PSR-6 response caching and Vary handling.
- Gateway hardening, request limits, CORS/security policies, optional cookie encryption and atomic throttling.
- Optional route-specific risk admission with host-supplied allow/challenge/deny/unavailable decisions, route opt-in and explicit shadow mode.
- Request-local telemetry, maintenance mode, explicit input transformation and development-only response linting.
- Bounded native multipart decoding for Runwire, with an explicit raw-stream opt-out.
- Optional PSR-7 and CacheLayer interoperability without making either part of the hot core.

## Requirements

- PHP 8.4+ (CI covers PHP 8.4, 8.5 and 8.6)
- Composer 2.x and `ext-filter`
- InterMix `^11.3`

Install:

```bash
composer require infocyph/webrick
```

CacheLayer remains optional:

```bash
composer require infocyph/cachelayer:^4.2
```

Use it only when an application chooses a CacheLayer-backed PSR-6 store or
atomic-counter adapter. Webrick core does not initialize CacheLayer. Webrick 6
tests the optional integration against CacheLayer 4.x; response-cache, throttle,
and encrypted-cookie backing namespaces were versioned for the major upgrade.
Response-cache v7 and throttle v5 use SHA3-256 identities; existing cache
entries are not reused and active throttle windows reset. Masked CSRF proofs
now use HMAC-SHA3-256 exclusively; refresh previously issued SHA-256 proofs.
Raw CSRF tokens are unchanged. Coordinate worker upgrades and rebuild matcher
caches before activation.

Runwire also remains optional. The native Runwire 4 bridge supports HTTP/1.1 and HTTP/2; HTTP/3 is outside its supported Webrick integration scope. A host that selects the Runwire runtime bridge
provides a compatible Runwire 4.0.1+ installation; ordinary Webrick/SAPI use and
Webrick's direct runtime adapters do not require it. When the host also uses
InterMix's Runwire integration, Webrick borrows that exact request/scope context
instead of opening a parallel DI scope.

## Development boot

The host creates the InterMix graph and passes its InterMix 11 runtime container to the registrar
kernel:

```php
<?php

declare(strict_types=1);

use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Emitter\DefaultEmitter;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Facade\Router as Route;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Webrick;
use Psr\Log\NullLogger;

require __DIR__ . '/vendor/autoload.php';

$builder = Webrick::standaloneDevelopment();
// Register the application's services/providers on $builder here.
$runtime = $builder->build();

$kernel = RouterKernel::bootWithRegistrar(
    log: new NullLogger(),
    matcher: GeneratedMatcher::make(),
    register: static function (Registrar $registrar): void {
        Route::get('/', static fn() => Response::plaintext('Hello Webrick', 200));
        Route::get('/users/{id:int}', static fn(string $id) => Response::json([
            'id' => (int) $id,
        ]), 'users.show');
    },
    invoker: $runtime,
);

$request = Request::fromGlobals();
(new DefaultEmitter())->emit($kernel->handle($request), $request);
```

`RouterKernel` is intentionally the development/registrar path. It always uses
request scoping and never stores the active request as a container singleton.

## Production compilation

Production uses coordinated Webrick + InterMix release artifacts. The host owns
one `ContainerBuilder`; Webrick contributes to that same graph rather than
creating a second one.

```php
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Router\Build\ReleaseCompiler;

$builder = ContainerBuilder::create('app');
// Register every application definition/provider before compilation.

$manifest = (new ReleaseCompiler())->compile(
    builder: $builder,
    register: $register,
    environment: 'production',
    configFingerprint: $configFingerprint,
    intermixPath: __DIR__ . '/var/intermix.php',
    routerPath: __DIR__ . '/var/webrick.php',
    releaseManifestPath: __DIR__ . '/var/release.json',
    registrarOptions: $registrarOptions,
    preGlobal: $preGlobal,
    postGlobal: $postGlobal,
);
```

`ReleaseCompiler` publishes both the JSON tooling manifest and an OPcache-friendly
PHP runtime manifest next to it. Deploy the InterMix artifact, Webrick artifact
and both manifests as one immutable release set, then replace workers only after
the full set is available.

## Compiled production boot

The host recreates the same builder configuration, loads the coordinated release
metadata, chooses the InterMix production runtime, and gives it to Webrick
explicitly:

```php
use Infocyph\Webrick\Response\Emitter\DefaultEmitter;
use Infocyph\Webrick\Router\Build\ReleaseManifestLoader;
use Infocyph\Webrick\Router\Kernel\CompiledRouterKernel;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Psr\Log\NullLogger;

$release = (new ReleaseManifestLoader())->load(__DIR__ . '/var/release.json');

$container = $builder->productionPrevalidated(
    $release['intermix']['path'],
    $release['intermix']['digest'],
);

$kernel = CompiledRouterKernel::fromPrevalidatedArtifact(
    log: new NullLogger(),
    matcher: GeneratedMatcher::make(),
    container: $container,
    artifactPath: $release['webrick']['path'],
    trustedArtifactFingerprint: $release['webrick']['fingerprint'],
    environment: $release['environment'],
    configFingerprint: $release['config_fingerprint'],
);

$response = $kernel->handle();
(new DefaultEmitter())->emit($response);
```

`ReleaseManifestLoader` prefers the generated PHP runtime manifest and falls back
to JSON when the PHP manifest is not present. The InterMix `digest`, Webrick
`digest`, and Webrick artifact `fingerprint` are xxh128 deployment identities.
Current coordinated manifests also include SHA-256 source identities, which
`ReleaseArtifactLoader` verifies before executing artifact PHP. Compatible older
metadata falls back to its xxh128 identities. Deployment metadata and executable
artifacts must remain under trusted, immutable host ownership.

For standalone compiled SAPI applications, prefer `handle()` without eagerly
constructing `Request::fromGlobals()`. `CompiledRouterKernel` promotes globals to
a full `Request` only when the matched execution plan actually needs one. The
synchronous emitter also accepts a nullable request and falls back to SAPI globals
for request-method-sensitive emission such as HEAD.

Pass an explicit Webrick `Request` when the host already owns/adapts the request
or when application code requires it. Use `fromCompiledArtifact()` instead when
a trusted external artifact fingerprint is not available. Prevalidated mode is
only appropriate when release metadata comes from an immutable deployment
boundary outside runtime-writable artifact paths.

## Persistent runtimes

**Breaking change:** Direct Workerman integration has been removed. Migrate to Runwire 4.0.1+ using a supported runtime driver, or use the standalone SAPI integration. Runwire does not provide a Workerman driver.

Webrick's direct Swoole/OpenSwoole and RoadRunner integrations use
`RuntimeAdapterInterface` and `RuntimeServer`. Runtime choice is explicit at
worker bootstrap; Webrick does not perform per-request environment or extension
discovery.

Runwire 4.0.1+ is an optional alternative host runtime. A Runwire-hosted Webrick
application composes `RunwireRuntimeApplicationFactory` /
`RunwireRuntimeApplication` with `RuntimeServer` and `RunwireRuntimeAdapter`
around the same compiled kernel. Runwire remains authoritative for runtime
selection, lifecycle, cancellation/deadlines, admission, drain/shutdown and
metrics; Webrick owns HTTP response semantics and Runwire writer completion
exactly once. Direct Webrick adapters are not proxied through Runwire.

Runtime adapters own native request/response handles, transport compression,
request-size capabilities, streaming and sendfile behavior. Request state is
never stored in static current-request/current-response fields.

Classic synchronous SAPIs use `DefaultEmitter`; CLI uses `CliEmitter`. If a host
framework owns response emission, return/adapt the Webrick response instead of
emitting it twice.

See the Runwire deployment guide in the [Webrick documentation](https://docs.infocyph.com/projects/webrick/) for the host/application handoff contract.

## Matcher cache tooling

`route:cache` now means **matcher cache only**. It is a build-plane optimization
and does not boot a request kernel or DI container:

```bash
php ./webrick route:cache --matcher=generated --cache=.route-cache/generated.php --routes=routes.php
php ./webrick route:cache --matcher=fused --cache=.route-cache/fused.php --routes=routes.php
php ./webrick route:cache --matcher=sharded --cache=.route-cache --routes=routes.php
```

Clear matcher cache artifacts with:

```bash
php ./webrick route:clear --matcher=sharded --cache=.route-cache --aggressive=1
```

Rebuild existing Fused (format 19) and Sharded (format 22) route caches when upgrading. Adaptive dynamic buckets now persist only their selected dispatch representation; Sharded uses length-delimited XXH128 shard identities with duplicate filename rejection. Build and publish the replacement artifacts before serving traffic. Stale formats are rejected.

Compiled production release artifacts are a separate concern and are produced
through `ReleaseCompiler`.

## URL generation

```php
use DateTimeImmutable;
use Infocyph\Webrick\Router\Facade\Router as Route;
use Infocyph\Webrick\Router\Url\SignedUrlConfig;

$url = Route::urlFor('users.show', ['id' => 42]);
$signed = Route::signedUrlFor('users.show', ['id' => 42]);
$temp = Route::temporaryUrlFor('users.show', ['id' => 42], ttl: 900);
$until = Route::temporaryUrlUntil(
    'users.show',
    new DateTimeImmutable('+15 minutes'),
    ['id' => 42],
);

$absolute = Route::signedUrlFor(
    'users.show',
    ['id' => 42],
    absolute: true,
    payloadMode: SignedUrlConfig::MODE_ABSOLUTE,
);
```

Signing and verification share deterministic URI/query normalization. Key
rotation, ignored query parameters, leeway and absolute/relative payload modes
are configured through `SignedUrlConfig`.

## Middleware

Compiled production middleware is resolved and prepared before traffic. Empty
middleware routes retain a direct zero-pipeline path. Direct closures/functions
avoid DI scope work when their compiled execution plan does not require it.

Input sanitization is explicit transformation, not blanket security. Cookie
encryption, OpenTelemetry and CacheLayer-backed features remain optional.
`ResponseLinterMiddleware` is development/test tooling and should not be
registered in production.

## Interoperability

Webrick's native `Request` and `Response` are optimized internal HTTP types. PSR
interop is explicit through `Interop\Psr7`; installing PSR HTTP interfaces and a
factory is optional.

When embedding Webrick in another framework:

```php
$webrickRequest = $requestAdapter->toWebrick($frameworkRequest);
$webrickResponse = $kernel->handle($webrickRequest);

return $responseAdapter->fromWebrick($webrickResponse);
```

The host remains responsible for its application lifecycle, container,
configuration, logging and final response emission. Application-level acceptance
belongs to the consuming framework; Webrick qualification runs independently.

## Benchmarks

- `benchmark/` contains the standalone matcher/control runner.
- `benchmarks/` contains structured PhpBench benchmarks for matcher, dispatch,
  cache, ETag, signed-URL behavior, and Runwire adapter/scope/streaming overhead.

Use same-run ratios against controls and judge sustainable successful full HTTP
throughput, not isolated microbenchmark wins. Runtime bridge microbenchmarks are
diagnostics, not an end-to-end throughput claim. Routine PR CI runs QA,
static/security analysis, functional integration, harness self-tests and
package checks. Security & Standards runs on ordinary pull requests,
main/master pushes, schedules and manual dispatch. Timed PHPForge benchmarks
are not part of routine PR CI. Dedicated qualification refs launch standalone
routing, source-identical A/A, and full A/B acceptance with live HTTP/1.1 and
HTTP/2 checks, a 30-minute soak and all three matcher comparisons. Full release
acceptance requires successful ordinary checks and passing runtime budgets;
application-framework readiness is outside this library's qualification.

## Security

Do not disclose suspected vulnerabilities in a public issue, discussion or pull
request. Follow [SECURITY.md](SECURITY.md) and use GitHub private vulnerability
reporting.

Webrick uses PHPForge for automated tests, static/taint analysis, dependency
auditing, architecture checks and release-readiness gates.

## Documentation

Full documentation: https://docs.infocyph.com/projects/webrick/

For 6.2 upgrades, see the migration guide in the documentation's Guides section. The 6.2 line includes explicit compatibility breaks: direct Workerman and HTTP/3 support are removed, old masked CSRF proofs must be refreshed, and existing matcher artifacts must be rebuilt.

The [December 2026 qualification](https://github.com/infocyph/Webrick/actions/runs/47735997478)
passed the full HTTP regression budgets and 30-minute worker soak. Its 4,096-route
homogeneous dynamic fixture demonstrates substantial matcher-level gains; these
are topology-specific measurements, not universal application speedups. See the
matcher and runtime performance guides for reproducible figures and migration
requirements.

Webrick is MIT licensed. See [LICENSE](LICENSE).
