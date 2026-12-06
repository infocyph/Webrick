Runwire Runtime
===============

Webrick can run behind Runwire 4.0.1 or later through its optional native runtime bridge. Runwire is **not** a production dependency of Webrick: ordinary SAPI/shared-hosting installs and Webrick's direct Swoole/OpenSwoole and RoadRunner adapters remain first-class paths.

Use Runwire 4.0.1 or later for HTTP/1.1 and HTTP/2 graceful-drain admission boundaries, expected broken-pipe stream-write handling, and bounded worker-fatal diagnostics. Runwire owns worker replacement and drain deadlines; Webrick uses the host's normal application lifecycle.

Choose the Runwire bridge when the application wants Runwire to own runtime selection, worker/process lifecycle, request cancellation/deadlines, drain/shutdown behavior and runtime metrics while Webrick remains the HTTP routing/application kernel.

Ownership boundary
------------------

The integration is intentionally layered:

.. code:: text

   Runwire host / runtime driver
       -> RunwireRuntimeApplicationFactory
       -> RunwireRuntimeApplication
       -> RuntimeServer
       -> RunwireRuntimeAdapter
       -> CompiledRouterKernel
       -> application routes

Responsibilities stay with one owner:

- **Runwire** owns runtime selection, native portable/prefork operation, supported host drivers, request lifecycle, cancellation/deadlines, admission, drain/shutdown and runtime metrics.
- **Webrick** owns request normalization into its runtime context, routing, middleware, application response semantics and exactly-once response-writer completion.
- **InterMix** owns logical DI scope identity and propagation.
- **The host application/framework** owns the application ``ContainerBuilder``, compiled release artifacts, configuration and the final runtime choice.

Do not add a second lifecycle engine, a second request-scope store or a second response completion path around this bridge.

Runwire also enforces explicit authorization for *outbound* PSR HTTP bridge requests.
Webrick's native inbound router and runtime adapter do not invoke that
outbound bridge. A host using it independently must configure explicit
trusted destination authorization under Runwire's contract; do not
assume that upgrading the inbound Webrick bridge grants outbound access.

InterMix 11 borrowed request scope
----------------------------------

When the host also uses InterMix's Runwire integration, register its runtime
inputs on the application ``ContainerBuilder`` before the graph is finalized:

.. code:: php

   use Infocyph\InterMix\Integration\Runwire\RunwireIntegration;
   use Infocyph\Webrick\Runtime\Http\RunwireInterMixScopeBridge;

   RunwireInterMixScopeBridge::registerInputs($builder);

After Runwire selects a concrete ``RuntimeContext``, bind the host-owned
``RunwireIntegration`` to that exact runtime and supply it to
``RunwireRuntimeAdapter``:

.. code:: php

   $interMixRunwire = new RunwireIntegration($container);
   $interMixRunwire->bind($runtimeContext);

   $adapter = new RunwireRuntimeAdapter(
       runtimeContext: $runtimeContext,
       interMix: $interMixRunwire,
   );
   $server = new RuntimeServer($kernel, $adapter);

For a host that already owns a live InterMix ``ScopeContext``, supply a
``scopeContext`` resolver to the adapter. Webrick then attaches that exact
scope through InterMix 11 instead of opening a second request scope. An optional
``coroutineScope`` resolver can expose the exact Runwire ``CoroutineScope`` to
injected consumers when the selected runtime supports Runwire coroutines.

The bridge rejects completed request contexts, mismatched runtime identities and
an InterMix integration belonging to a different container. Without this
optional bridge, compiled routes keep the ordinary Webrick scope behavior and
zero-scope routes stay on the direct fast path.

Application factory handoff
---------------------------

A compiled host can reuse the same application-owned InterMix production container and Webrick kernel used by other deployment modes, then expose that kernel to Runwire:

.. code:: php

   use Infocyph\Runwire\Http\HttpRequest;
   use Infocyph\Runwire\Http\ResponseWriterInterface;
   use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;
   use Infocyph\Webrick\Runtime\Http\RunwireRuntimeApplicationFactory;
   use Infocyph\Webrick\Runtime\Http\RuntimeServer;
   use Infocyph\Webrick\Runtime\InterMixRuntime;

   // $container and $kernel come from the application's coordinated
   // InterMix + Webrick compiled release.
   $interMixRuntime = new InterMixRuntime($container);
   $server = new RuntimeServer($kernel, new RunwireRuntimeAdapter());

   $applicationFactory = new RunwireRuntimeApplicationFactory(
       handler: static function (
           HttpRequest $request,
           ResponseWriterInterface $writer,
       ) use ($server): void {
           $server->handle($request, $writer);
       },
       requestCleanup: static function () use ($interMixRuntime): void {
           $interMixRuntime->resetCurrentExecutionScope();
       },
   );

Pass ``$applicationFactory`` to the Runwire-selected host/driver bootstrap. The Runwire runtime context is supplied to the factory by Runwire; Webrick does not infer it from SAPI names, extensions or environment variables on each request.

The cleanup callback is a defensive carrier-local reset after normal scope unwinding. It does not replace InterMix 11's own ``withinScope()`` / ``withinScopeContext()`` cleanup and must not become a request-ID keyed scope registry.

Response completion
-------------------

``RunwireRuntimeAdapter`` is the single owner of Runwire response-writer completion for a Webrick request. ``RunwireRuntimeApplication`` deliberately forwards requests to Runwire's lifecycle with lifecycle-level response completion disabled, even when a host calls ``handle(..., completeResponse: true)``.

This prevents duplicate ``end()`` calls and keeps lazy/streamed Webrick response production inside the owning request scope until body production finishes.

Runwire terminal observers remain authoritative for lifecycle completion:
writer ``onTerminal()`` observers fire exactly once, including late
registration after the response has already ended. ``RunwireRuntimeApplication``
also forwards Runwire's ``healthy()`` and ``healthFailure()`` state so host
health transitions are not reimplemented in Webrick.

Webrick owns only its inner I/O continuation Fiber. Body-readiness and
backpressure callbacks may resume that inner Fiber; ordinary handler suspension
is returned to the caller-owned Fiber and Webrick never resumes a
scheduler-owned Fiber behind its owner.

Request bodies and forms
------------------------

Runwire may dispatch an application after the HTTP request head is normalized while body bytes are still arriving. ``RunwireRequestBodyStream`` therefore keeps the body incremental and, only inside the managed Runwire application continuation, suspends the owning request Fiber until body data, body completion or request cancellation becomes visible. It does not spin, block the process or introduce a second input queue.

Ordinary routing and non-multipart request creation still do not consume the body. APIs that explicitly require the complete payload, such as Webrick raw/JSON/XML parsing, may consume the remaining bounded Runwire stream and wait for later chunks as needed. A caller that reads only a prefix leaves the remainder unread.

``application/x-www-form-urlencoded`` payloads are parsed lazily by Webrick's request layer when the selected runtime did not already provide parsed form data. If form ``_method`` routing is explicitly enabled and no override header is present, the Runwire adapter consumes a supported form only because routing itself requires it, then replays the same bytes/parsed values into the eventual Webrick ``Request`` so the body is not lost. The adapter bounds this otherwise pre-middleware parse to 8 MiB by default; configure ``RunwireRuntimeAdapter(maxRoutingFormBytes: ...)`` with a positive ceiling matched to the host's request admission limits. An oversized routing form is rejected with HTTP 413 before route matching, with no partial form passed to the handler. This limit does not replace Runwire's transport-level body-size, cancellation or deadline policy.

Native Runwire ``multipart/form-data`` is normally decoded when a matched execution plan materializes a full request, after any pre-routing admission gate. If form ``_method`` routing is explicitly enabled without an override header, native multipart decoding instead occurs before matching, bounded by the smaller of ``maxRoutingFormBytes`` and ``maxMultipartBytes``. The decoded fields and uploads are reused without a second body read. Keep form override disabled when admission must precede all body decoding. The default ``maxMultipartBytes`` ceiling is 8 MiB; larger bodies produce HTTP 413. Configure a positive limit appropriate to the host, or ``RunwireRuntimeAdapter(maxMultipartBytes: null)`` to retain the previous raw-stream-only contract for application-owned decoding. The decoder preserves exact raw bytes, ordinary form fields, nested bracket arrays, binary and zero-length named uploads. It limits parts to 256, individual part headers to 8 KiB, field nesting to eight dimensions and numeric indices to 1,000,000. Ambiguous duplicate fields, malformed delimiters, unsupported transfer encodings and extended MIME syntax are rejected rather than partially decoded. Uploaded bytes are held in request-local streams; client filenames are metadata, never filesystem paths. Storage policy remains the application's responsibility. Set transport body limits independently. Other runtime adapters retain host-parsed uploads.

Streaming, backpressure and cancellation
----------------------------------------

Response streaming uses Runwire's ``WriteResult`` and ``onDrain()`` contract. When a non-terminal ``start()`` or ``write()`` is accepted but pressured, Webrick suspends only its response-production continuation until Runwire signals drain or the authoritative Runwire request context is cancelled. Webrick does not create a second output queue.

Cancellation or deadline expiry wakes an input/body wait or response-pressure wait so the request lifecycle can unwind immediately. Webrick stops further response production, does not call ``end()`` after cancellation, and Runwire's lifecycle performs normal request completion/cleanup.

A pressured terminal ``end()`` is already an accepted terminal response from Webrick's application-lifetime perspective. Webrick therefore does not retain request-scoped application state merely to wait for the lower transport buffer to flush after the writer has ended.

Deployment modes covered
------------------------

The Webrick 6 acceptance suite verifies the Runwire application factory against:

- native portable mode;
- native prefork mode;
- FPM host driver;
- FrankenPHP host driver;
- RoadRunner host driver;
- Swoole host driver.

HTTP/1.1 request/response parity is covered through the complete application bridge. HTTP/2 acceptance verifies request/stream isolation at the Runwire application boundary.

Direct Webrick runtimes remain valid
------------------------------------

Direct Workerman integration has been removed. Migrate to a supported Runwire driver or standalone SAPI; Runwire does not provide a Workerman driver.

Selecting Runwire is optional. Existing Webrick runtime adapters are not proxied through Runwire:

- synchronous Apache/FPM/LiteSpeed-style applications may continue to use the compiled kernel plus ``DefaultEmitter``;
- Webrick's direct Swoole/OpenSwoole and RoadRunner adapters remain available;
- a host that already owns request/response adaptation may continue to use the framework integration boundary directly.

Choose one runtime/emission path at bootstrap and keep it stable for the worker lifecycle.

Foundation / application handoff
--------------------------------

Foundation or another framework should consume the Runwire bridge from outside Webrick rather than becoming a Webrick dependency.

The host integration should:

1. own one application ``ContainerBuilder`` and contribute Webrick/application definitions to that graph;
2. compile InterMix and Webrick artifacts as one immutable release set;
3. boot one ``CompiledRouterKernel`` per worker/process lifecycle;
4. choose direct SAPI/direct Webrick runtime adapters or the Runwire factory at host bootstrap;
5. when using the InterMix 11 Runwire integration, bind it to the exact Runwire runtime and borrow the host request/scope context rather than creating a parallel scope;
6. avoid a second response emitter/completion path;
7. preserve Webrick's zero-scope compiled route path when a route needs neither a ``Request`` nor scoped DI.

No Foundation, Infbyte or application package is required by Webrick for this contract.

Release checklist
-----------------

- Compile and deploy the coordinated InterMix + Webrick release artifacts before worker start.
- Keep Runwire optional unless the selected host runtime actually uses it.
- Instantiate ``RuntimeServer`` / ``RunwireRuntimeApplicationFactory`` once per application lifecycle, not per request.
- Let Runwire own cancellation, deadlines, admission, drain and shutdown.
- Let Webrick own HTTP response semantics and writer completion exactly once.
- Use Runwire's request-cleanup lifecycle slot only for defensive carrier reset; request/scope ownership stays with Runwire + InterMix 11.
- Keep native Runwire request bodies streaming; only explicit full-payload consumers should materialize them.
- Match native multipart decoding limits to transport admission; opt out for application-owned streaming multipart decoding. Upload storage remains application-owned.
- Do not retain native request/response handles, Webrick ``Request`` objects or scoped services in process-global/static state.
- Benchmark the selected runtime with representative traffic; microbenchmarks describe bridge overhead, not sustainable end-to-end throughput.
