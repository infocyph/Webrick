Matcher Cache Reference
=======================

``RouteCache`` builds matcher cache artifacts only. It is a build-plane optimization for ``GeneratedMatcher``, ``FusedMatcher``, or ``ShardedMatcher``; it does not boot ``RouterKernel``, create URL services, or initialize an InterMix runtime.

The complete production application artifact is a separate concern handled by ``RouteCompiler``, ``RouterArtifactCompiler``, and ``ReleaseCompiler``.

Modes
-----

.. list-table:: Matcher-cache modes
   :header-rows: 1
   :widths: 14 16 25 45

   * - Matcher
     - Cache location
     - Measured role
     - Approximate guidance
   * - ``fused``
     - PHP file
     - **default/general production matcher**
     - Valid across the measured range; generally the safer warm-latency/artifact choice from roughly 2,250 routes onward.
   * - ``generated``
     - PHP file
     - **small-to-medium/simple-topology specialization**
     - Strong measured candidate through roughly 1,500 routes in the historical synthetic envelope and near parity around 1,750–2,000; benchmark explicitly beyond that.
   * - ``sharded``
     - directory
     - **cold-boot / bounded-working-set specialization**
     - Evaluate once several-thousand-route cache boot or loaded state becomes material; particularly useful when workers touch only part of a large table.

The older route-count envelope below is historical guidance. For the December 2026 qualified candidate and the separate dense-family specialization measurements, see :doc:`matcher`. Full timed acceptance has passed for that measured revision.

Prefer an explicit ``matcher`` value in deployment tooling. Start from ``fused`` when the route topology has not been measured, but do not dismiss Generated for low-thousands simple route tables: the completed crossover study widened its evidence-based envelope substantially.

A practical starting guide is:

- **below ~1,000 routes:** Fused is the safe default; Generated is a strong benchmark candidate for simple/static/distinct route sets;
- **~1,000–1,500 routes:** benchmark Fused and Generated; the historical synthetic envelope materially favored Generated;
- **~1,500–2,250 routes:** treat this as a crossover zone and benchmark both;
- **~2,250–5,000 routes:** normally prefer Fused; keep Generated only for a repeatable topology-specific win and begin considering Sharded if startup/working-set pressure appears;
- **~5,000–10,000 routes:** Fused for fully resident warm throughput, Sharded for lazy boot/residency; Generated is not a general choice;
- **10,000+ routes:** benchmark Fused and Sharded side by side.

Route count is not an automatic selector. Generated showed non-monotonic isolated results at some larger sizes, but at 5,000 routes the historical envelope also exposed a severe generated-code cliff: about **69.001 µs** warm versus **1.745 µs** Fused, with a roughly **26.04 MB** cache artifact versus **9.76 MB** Fused. Sharded's final cached candidate-group memoization reduced its warm overhead substantially, bringing 5,000/10,000-route warm measurements to roughly **2.24/2.41 µs** while retaining lazy first-shard loading.

Qualified 10,000-route artifact profile
---------------------------------------

The December 2026 pre-B39 comparison measured the following candidate
medians (four samples). Artifact size is decimal MB, cold boot and build
time are milliseconds, and first hit is in microseconds.

.. list-table::
   :header-rows: 1

   * - Metric
     - Fused
     - Generated
     - Sharded
   * - Build (ms)
     - 861
     - 1249
     - 550
   * - Artifact (MB)
     - 23.13
     - 53.94
     - 20.48
   * - Cold boot (ms)
     - 120.24
     - 290.09
     - 0.114
   * - First hit (µs)
     - 37.88
     - 92.37
     - 729.09

Sharded loads only required registered shards; first-hit latency includes
that work. The generated representation trades artifact footprint for
topology-specific dispatch speed. These figures describe one synthetic
route corpus, not an automatic matcher-selection threshold.

PHP API
-------

.. code:: php

   use Infocyph\Webrick\Support\RouteCache;

   $artifact = RouteCache::build([
       'matcher' => 'fused',
       'cache' => __DIR__ . '/../.route-cache/fused.php',
       'routes' => __DIR__ . '/../routes.php',
       'attributeDirs' => [
           'App\\Http\\' => __DIR__ . '/../src/Http',
       ],
   ]);

Supported build options:

+----------------------+---------------------------------------------------------------+
| Key                  | Meaning                                                       |
+======================+===============================================================+
| ``matcher``          | ``generated``, ``fused``, or ``sharded``                      |
+----------------------+---------------------------------------------------------------+
| ``cache``            | required output file/directory                                |
+----------------------+---------------------------------------------------------------+
| ``routes``           | route file; use this or ``register``                          |
+----------------------+---------------------------------------------------------------+
| ``register``         | registration callable; use this or ``routes``                 |
+----------------------+---------------------------------------------------------------+
| ``registrarOptions`` | build-time registrar options such as ``autoSlashRedirect``    |
+----------------------+---------------------------------------------------------------+
| ``signKey``          | optional build-time signing key exposed to legacy route files |
+----------------------+---------------------------------------------------------------+
| ``signedDefaultTtl`` | optional registrar signing default                            |
+----------------------+---------------------------------------------------------------+
| ``signedUrlConfig``  | optional ``SignedUrlConfig``/array                            |
+----------------------+---------------------------------------------------------------+
| ``urlBaseUri``       | optional registrar base URI                                   |
+----------------------+---------------------------------------------------------------+
| ``attributeDirs``    | namespace → directory attribute-discovery map                 |
+----------------------+---------------------------------------------------------------+
| ``attributeClasses`` | explicit attribute route classes                              |
+----------------------+---------------------------------------------------------------+
| ``logger``           | optional PSR-3 build logger                                   |
+----------------------+---------------------------------------------------------------+

There are no runtime middleware, alias-fallback, DI-container, or URL-service binding options. Those concerns do not belong to matcher-cache generation.

CLI
---

.. code:: bash

   php ./webrick route:cache --matcher=fused --cache=.route-cache/fused.php --routes=routes.php
   php ./webrick route:cache --matcher=generated --cache=.route-cache/generated.php --routes=routes.php
   php ./webrick route:cache --matcher=sharded --cache=.route-cache --routes=routes.php

Optional CLI inputs include ``--signkey``, ``--ttl``, ``--attr-dirs``, and ``--attr-classes``.

Build flow
----------

Matcher-cache generation is intentionally simple:

1. create a build-only ``Registrar`` and ``Collection``;
2. execute the route registration input inside a scoped ``Router`` facade binding;
3. compile route definitions once;
4. feed the compiled routes into the selected matcher;
5. enable cache-write mode and finalize the matcher;
6. atomically publish the matcher's cache format.

No request kernel, request scope, controller invocation, middleware pipeline, application container, or response emitter is created.

Cache contents
--------------

Depending on matcher mode, cache artifacts contain the matcher structures required to reconstruct routing state, including route descriptors, alias metadata, middleware alias requirements, constraints and generated/compiled matching data.

Fused persists the precompiled method-first/static-map and combined-PCRE matcher IR. Sharded persists the same matcher IR partitioned into immutable shards and loads only the required groups. Generated persists its separate generated-code strategy.

Fused cache format 19 and Sharded cache format 22 retain only the selected
adaptive or ordinary dynamic dispatch representation. Rebuild older artifacts
before activating upgraded workers. Generated's format is unchanged.

Adaptive buckets use bounded, variable-depth decision nodes.
Sharded cache format 22 retains the fixed 32-character hexadecimal XXH128 identities derived from
length-delimited host and bucket values, rather than sanitized concatenated
names. This separates host-specific and wildcard shards from each other and
from generation metadata. Duplicate generated filenames abort publication instead
of overwriting a shard. The generation version is checked before boot;
rebuild older sharded caches before activating the upgraded workers. Unknown
request-derived host and bucket values do not populate persistent negative
memo tables. The generation-local, hash-verified directory lists registered
host/bucket pairs. Unlisted pairs bypass shard filename hashing and filesystem
probes; a listed but missing file is a corrupt generation, not a route miss.
Only shard identities are loaded at boot, not the route payloads.

They do not contain application service instances, current request state, resolved middleware objects, native runtime handles, or an InterMix runtime.

Clearing
--------

.. code:: bash

   php ./webrick route:clear --matcher=fused --cache=.route-cache/fused.php
   php ./webrick route:clear --matcher=generated --cache=.route-cache/generated.php
   php ./webrick route:clear --matcher=sharded --cache=.route-cache

For sharded cache, ``--aggressive=1`` recursively clears generated artifacts while preserving the root ``.gitignore``.

Production release artifacts
----------------------------

Do not confuse matcher cache with the strict Webrick production artifact. ``ReleaseCompiler`` coordinates:

- the host-owned InterMix compiled runtime;
- Webrick compiled routes;
- execution plans and capabilities;
- route aliases;
- global middleware descriptors/tags;
- environment and configuration fingerprints;
- a release manifest containing trusted deployment identities.

Webrick 6 uses coordinated release manifest format 3. The compiler and loaders
share ``ReleaseCompiler::RELEASE_FORMAT``. The generated manifest has this shape:

.. code:: php

   [
       'format' => ReleaseCompiler::RELEASE_FORMAT,
       'environment' => 'production',
       'config_fingerprint' => '...',
       'release_fingerprint' => '...', // xxh128: coordinated manifest identity
       'intermix' => [
           'path' => '/release/intermix.php',
           'digest' => '...', // xxh128: 32 lowercase hex characters
           'graph' => '...',  // xxh128: InterMix definition graph identity
           'build' => '...',  // xxh128: InterMix compiled build identity
           'artifact' => '...',        // generated artifact basename
           'compiled' => [...],        // compiled service IDs
           'skipped' => [...],         // service ID => fallback reason
       ],
       'webrick' => [
           'path' => '/release/webrick.php',
           'meta' => '/release/webrick.php.meta.json',
           'digest' => '...',      // xxh128: deployment/file identity
           'fingerprint' => '...', // xxh128: trusted artifact identity
           'routes' => 42,
       ],
   ]

This is an illustrative schema. Deploy the files emitted by ``ReleaseCompiler``
instead of constructing manifests by hand. The release manifest format is
separate from the router artifact and matcher-cache formats; do not substitute
one format version for another.

The algorithm-specific ``sha256`` field names from earlier releases are not accepted by the Webrick 6 manifest contract.

Runtime manifest loading
------------------------

``ReleaseCompiler`` writes the requested JSON manifest and an OPcache-friendly PHP runtime manifest beside it. Runtime code should use ``ReleaseManifestLoader``:

.. code:: php

   use Infocyph\Webrick\Router\Build\ReleaseManifestLoader;

   $release = (new ReleaseManifestLoader())->load(
       __DIR__ . '/release.json',
   );

The loader prefers the PHP runtime manifest when present and uses JSON as a fallback. Do not add request-time ``file_get_contents()`` / ``json_decode()`` work merely to consume release metadata.

For the trusted production path:

- pass ``intermix.digest`` to ``ContainerBuilder::productionPrevalidated()``;
- pass ``webrick.fingerprint`` to ``CompiledRouterKernel::fromPrevalidatedArtifact()``;
- ``webrick.digest`` remains deployment consistency metadata and is not re-hashed on every prevalidated request.

``CompiledRouterKernel`` consumes the release artifact with the host-selected ``ProductionContainer``.

Deployment rules
----------------

- Build artifacts during CI/deployment, never during ordinary requests.
- Treat generated PHP cache/artifact files as trusted executable deployment data.
- Publish complete release sets atomically from the deployment layer.
- Keep runtime artifacts read-only to serving workers where possible.
- Load release metadata through ``ReleaseManifestLoader`` so the PHP runtime manifest is used when available.
- Rebuild matcher caches and production release artifacts after a Webrick major upgrade or route-schema change.
- Use Fused as the general default; benchmark Generated seriously for simple route sets into the low thousands, and evaluate Sharded around several thousand routes when startup/working-set cost becomes material.
