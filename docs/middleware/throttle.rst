Throttle Middleware
===================

Fixed-window admission control for request identities, configurable limits,
window lengths and weighted costs. The production constructor requires a
Webrick ``AtomicCounterInterface``. A generic PSR-6 pool is available only as an
explicit approximate development fallback; sharing a PSR-6 pool does not make
read-modify-write atomic across workers.

Configuration
-------------

Use an application-owned atomic counter implementation, or install the
optional CacheLayer integration:

.. code:: bash

   composer require infocyph/cachelayer:^4.2

.. code:: php

   use Infocyph\CacheLayer\Counter\AtomicCounters;
   use Infocyph\Webrick\Interop\CacheLayer\AtomicCounterAdapter;
   use Infocyph\Webrick\Middleware\ThrottleMiddleware;

   $counter = new AtomicCounterAdapter(AtomicCounters::redis('throttle'));
   $throttle = new ThrottleMiddleware(
       max: 60,
       window: 60,
       scope: 'api',
       counterStore: $counter,
   );

Configure the shared Redis/Valkey connection through CacheLayer and the host
application. Webrick does not provision a distributed store. An application
that implements Webrick's counter interface directly does not need CacheLayer.

Constructor Parameters
~~~~~~~~~~~~~~~~~~~~~~

.. list-table::
   :header-rows: 1
   :widths: 27 24 49

   * - Parameter
     - Default
     - Contract
   * - ``max``
     - 1
     - Positive integer capacity per window.
   * - ``window``
     - 1
     - Positive integer window duration in seconds.
   * - ``pool``
     - null
     - PSR-6 pool for explicit approximate development mode.
   * - ``retryAsDate``
     - false
     - Render Retry-After as a date rather than delta seconds.
   * - ``identifierResolver``
     - null
     - Optional Request-to-string closure; defaults to trusted client_ip or REMOTE_ADDR.
   * - ``emitStandardRateLimit``
     - true
     - Emit the RateLimit fields in addition to X-RateLimit fields.
   * - ``scope``
     - global
     - Non-empty logical bucket namespace.
   * - ``costAttribute``
     - rate_cost.thm
     - Request attribute supplying a positive integer cost.
   * - ``bypass``
     - null
     - Explicit Request-to-bool closure.
   * - ``counterStore``
     - null
     - Webrick AtomicCounterInterface; required for production.
   * - ``allowApproximateFallback``
     - false
     - Explicitly enable non-atomic PSR-6 development fallback.

Usage Patterns
--------------

Register the middleware in the host-owned application graph or attach it to
a route. For a compiled production application, prepare route and global
middleware during compilation, not inside a handler.

Multiple Throttle Buckets
-------------------------

Use independent scopes for global and protected-route limits. Share the
authoritative atomic store but keep the policy scopes distinct.

.. code:: php

   $global = new ThrottleMiddleware(
       max: 1000, window: 60, scope: 'global', counterStore: $counter,
   );
   $login = new ThrottleMiddleware(
       max: 5, window: 300, scope: 'login', counterStore: $counter,
   );

Attach the login bucket only to the intended authentication route.
For authenticated per-user limits, provide a resolver that uses a verified
identity from upstream authentication. Do not use raw forwarded headers,
unverified cookies, API keys or attacker-controlled fingerprints as trusted
identities. An upstream trusted-proxy policy must establish client_ip.

Weighted costs
~~~~~~~~~~~~~~

Set the configured cost attribute in an earlier middleware or request
preparation step, before the throttle executes. Costs are clamped to at least
one; the handler cannot retroactively change the admission decision.

Bypass
~~~~~~

Leave health checks outside the protected route scope when appropriate.
A bypass callback should only depend on trusted application policy and
verified identity, not untrusted forwarded IPs or an arbitrary client header.

Headers Emitted
---------------

Successful responses receive X-RateLimit-Limit, X-RateLimit-Remaining and
X-RateLimit-Reset (Unix timestamp). With emitStandardRateLimit enabled,
RateLimit-Limit, RateLimit-Remaining, RateLimit-Reset (seconds) and
RateLimit-Policy are also emitted.

Rejected requests raise ``HttpException`` with status 429, Retry-After and
rate-limit metadata. The kernel error boundary renders the response. When
calling the middleware directly in a unit test, assert the exception rather
than expecting a returned 429 Response.

Redis Backend (Recommended)
---------------------------

Use an atomic counter implementation backed by a shared, appropriately
configured store for concurrent workers and multiple application instances.
A local APCu/file/PSR-6 fallback is not a distributed admission boundary.
Keep worker clocks synchronized and configure store durability, failure
behavior and expiration as part of application deployment.

Algorithm (Fixed Window)
------------------------

Windows are aligned to Unix timestamps. Webrick derives a bounded, hashed
cache key from the scope, resolved identity and window start, using an
explicit scope-length boundary and a full SHA3-256 digest. Version 5 counter keys replace version 4;
coordinate worker upgrades because existing windows use a different namespace
and counters restart on the new version. Atomic
reservation increments the counter by the request cost and associates the
remaining window TTL. A value above capacity rejects the request. Rejected
attempts remain counted until the current window expires.

Testing
-------

The unit tests cover fixed windows, costs, independent identities, bypass and
HTTP exceptions. The concurrent atomic-counter regression verifies the exact
admission budget, and playground workloads exercise the Redis integration.
For single-process tests only, construct an explicit PSR-6 fallback:

.. code:: php

   use Infocyph\CacheLayer\Cache\Cache;

   $testThrottle = new ThrottleMiddleware(
       max: 3,
       window: 60,
       pool: Cache::memory('throttle-test'),
       allowApproximateFallback: true,
   );

See :doc:`../advanced/testing` for a direct invocation example.

Monitoring & Alerts
-------------------

Record aggregate accepted/rejected counts, counter-store failures, latency
and policy scope at the application telemetry boundary. Do not log raw
credentials or use high-cardinality client identifiers as metrics labels.

Troubleshooting
---------------

Check that all workers use the same authoritative counter store, the intended
scope and stable verified identity. Validate expiry and clock alignment.
A local-only store cannot enforce a global budget.

Performance Considerations
--------------------------

Measure end-to-end admitted and rejected throughput, tail latency, contention
and store failure behavior. The atomic path reserves capacity in one logical
counter operation; actual transport work depends on the adapter. Do not
replace it with a separate read/write or manually pipeline unrelated counter
mutations as a substitute for atomic admission.

Security Considerations
-----------------------

Throttling protects a defined application resource budget; it is not complete
network DDoS mitigation or authentication. Keep authentication, edge policy,
trusted proxy handling and optional route-specific risk admission independent.
Choose limits and scopes from representative workload evidence.
