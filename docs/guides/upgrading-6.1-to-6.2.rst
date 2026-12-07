Upgrading from Webrick 6.1 to 6.2
==================================

Webrick 6.2.0 preserves the three routing strategies and route-definition
semantics, but intentionally makes the compatibility changes below within
the 6.x series. Review the entire migration before updating a production
application. When upgrading directly from 6.0.4, also follow
:doc:`upgrading-6.0-to-6.1`.

Supported installation and dependencies
---------------------------------------

.. code-block:: bash

   composer require infocyph/webrick:^6.2

Webrick requires PHP 8.4 or later; CI covers PHP 8.4, 8.5 and 8.6. The
required runtime packages include InterMix 11.3+ within its 11.x constraint
and PSR Cache/Log. CacheLayer 4.2+, Pathwise 4.3+ and Runwire 4.0.1+ remain
optional for ordinary SAPI deployments.

Test the application without development dependencies and with its configured
middleware, plugins, route attributes, named arguments and compiled container.

Compiled production artifacts
-----------------------------

Build an InterMix graph and Webrick routes as a coordinated immutable release.
Current ``ReleaseCompiler`` emits SHA-256 source digests for both executable
artifacts. ``ReleaseArtifactLoader`` validates those digests before loading
their PHP. The manifest is **not signed**: keep its bytes, artifact files
and active release directories under trusted, read-only deployment ownership.

Do not promote only the router file, copy sidecars across builds or rewrite
active compiled artifacts in-place. In particular, ``xxh128`` fingerprints
are for compatibility/consistency, not attacker authentication. Existing
6.1 release artifacts should be rebuilt for the 6.2 application instead
of being reused across incompatible source or dependency sets.

See :doc:`../deployments/route-cache-warmup` for the manifest and safe
activation contract.

Request limits and Runwire form routing
---------------------------------------

``RequestLimitsMiddleware`` supports exactly ``maxHeaderBytes``,
``maxHeaderCount``, ``maxBodyBytes`` and ``bodyLimitVerbs``.
It does not implement ``maxUploadSeconds`` or ``violateOnUnknownBody``.
Header-limit failures return 431; overlarge bodies return 413; invalid or
conflicting length framing returns 400 when the relevant body check applies.

Configure slow-upload, overall deadline, connection and transport-level body
limits at Nginx/Apache/Runwire. If a host enables URL-encoded form ``_method``
routing, the Runwire bridge can read the form before route middleware. The
runtime bridge caps this early parse to **8 MiB** by default and rejects
larger forms with 413.

Hosts whose legitimate routing forms need a different ceiling can configure:

.. code-block:: php

   use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;

   $adapter = new RunwireRuntimeAdapter(
       maxRoutingFormBytes: 1_048_576,
   );

Use a positive ceiling compatible with the host's transport request limits.
This is not a general upload limit, a multipart decoder, or a replacement for
transport deadline/cancellation policy.

See :doc:`../middleware/request-limits` and
:doc:`../deployments/runwire` for exact behavior.

Response-stream compatibility
-----------------------------

Scalar output returned by a callable supplied to ``Response::stream()``
remains string-coerced as in 6.0.4. The iterable producer path continues to
require strings for individual emitted chunks; an iterable yielding integers
is not a supported streaming producer.

Test lazy streams, headers, HEAD normalization, range responses, cancellation,
compressed responses and PSR adapters through the selected runtime before
activating a new worker generation.

Telemetry and risk admission
----------------------------

Generated trace, span and request identifiers use the cryptographic
``random_bytes()`` source. The middleware no longer silently falls back to
predictable ``uniqid()`` values if the source fails. If your application
intercepts telemetry exceptions, it must not mint predictable replacement IDs.

The access logger avoids formatting through the default ``NullLogger``;
logged URL paths are bounded and line-break escaped. Consumers of text access
logs should verify their parsing rules.

``RiskAdmissionMiddleware`` is an optional host-wired boundary returning
allow, challenge, deny or unavailable decisions. The application still owns
subject identity, authenticating users, provider integration, security state,
Redis durability and fail-closed policy. No Webrick route provides a hosted
challenge service by default.

Rolling deployment and rollback
-------------------------------

1. Build the application and dependencies in a new immutable release directory.
   Recompile InterMix and Webrick artifacts together; preserve the generated
   manifest and verified source SHA-256 identities.
2. Run PHPForge, PHPStan, Psalm, unit/integration tests, security checks, Sphinx,
   no-development-dependency consumer tests and direct runtime protocol tests.
3. Complete final performance certification on the exact candidate SHA.
   ``Webrick — Full Runtime Release Acceptance`` runs from the dedicated
   ``qualification/webrick-release`` ref or explicit dispatch. A separate
   source-identical A/A workflow checks measurement stability. The nine ordinary
   workloads retain the 2% RPM and 15% p99 limits. All workloads retain response
   and lifecycle validation, applicable latency ceilings and the 32-MiB RSS
   budget. Live protocol checks, matcher comparisons and the 30-minute soak
   remain required. Routine PR QA does not launch timed benchmarks.
4. Drain current PHP-FPM or Runwire workers, switch the active application
   symlink/route to the prebuilt release, restart workers as appropriate for
   OPcache settings and verify health, metrics and transport behavior.
5. For rollback, switch to the **entire** previous immutable application,
   dependency and compiled-artifact generation. Drain the upgraded workers before
   returning to the previous release. Do not mix artifact manifests, router source, DI
   containers or request-scoped services between generations.

No rollout should depend on a green analysis-only CI result while required
performance or security acceptance is missing. Retain the prior release and
operational evidence until the new generation has been proven healthy.

Matcher, runtime and hash migration
-----------------------------------

Both development and compiled dispatch now report malformed or out-of-range
integer route argument binding as HTTP 400 (``HttpException``), rather than
an internal ``InvalidArgumentException``. Route constraint failures still
follow normal match outcomes. Adjust direct dispatcher exception handling
and client error assertions if needed.

Sharded publication can use an atomically replaced regular-file generation
pointer where symbolic links are unavailable. Do not assume the generation
pointer is always a symlink or manipulate it from deployment scripts; use the
cache builder and verify the active generation. Existing workers retain their
pinned generation.

Rebuild Fused (format 19) and Sharded (format 22) route caches before
activation. Rebuild Generated artifacts too to benefit from adaptive and
dense-family specialization, even though their cache format is unchanged.
Sharded uses length-framed XXH128 filename identities and rejects duplicate
filenames during generation. Unknown host/bucket pairs do not populate
request-derived caches. Route parameter/method/constraint contracts remain
unchanged.

Direct Workerman support has been removed; use a supported Runwire driver
or SAPI. Runwire HTTP/3 is outside the integration contract; HTTP/1.1 and
HTTP/2 remain supported. No native matcher extension is required.

Response caching uses
SHA3-256 and the ``webrick.hr.v7.`` namespace; old disposable entries are not
reused. Webrick masked CSRF proofs use HMAC-SHA3-256 exclusively. Previously
issued SHA-256 masked proofs are rejected; clients must refresh their forms or
obtain fresh proofs. Raw CSRF tokens and configured signed-URL algorithms remain
unchanged. Throttle keys use SHA3-256 and the ``webrick.th.v5.`` namespace;
active v4 windows are not migrated and new counters start empty. Activate all
compatible workers together, preferably at a rate-limit window boundary; do
not share traffic between versions with different counter keys. Coordinated
manifest ``source_sha256`` fields retain their established contract.
