Runwire Runtime Performance
===========================

Webrick 6 carries forward a focused PHPBench fixture for the optional Runwire 4 runtime bridge in ``benchmarks/RunwireRuntimeBench.php``. The purpose is to keep the adapter, request-promotion, scope and response-writing costs visible without adding a second benchmark harness or a production dependency.

Measurement setup
-----------------

The historical Runwire 2.1 release-validation measurements below came from the existing PHPForge benchmark job on Ubuntu 24.04 with Xdebug disabled. PHPForge invoked PHPBench with:

.. code:: text

   vendor/bin/phpbench run --report=aggregate --output=json --progress=none \
       --bootstrap=vendor/autoload.php \
       --config=vendor/infocyph/phpforge/resources/phpbench.json \
       --revs=10 --iterations=3 --warmup=1 benchmarks

The table reports PHPBench ``mode`` values in microseconds. These are microbenchmarks of individual bridge operations, not end-to-end network latency or sustainable request throughput.

.. list-table:: Runwire bridge measurements
   :header-rows: 1
   :widths: 42 20 20 18

   * - Operation
     - PHP 8.4.25
     - PHP 8.5.10
     - What it measures
   * - Runwire context normalization
     - **9.18 µs**
     - **14.38 µs**
     - Native Runwire request to lightweight ``RuntimeRequestContext`` without forcing a full Webrick ``Request``.
   * - Fixed response write
     - **10.76 µs**
     - **17.06 µs**
     - Adapter context plus a small plaintext response through the Runwire writer contract.
   * - Full Request promotion
     - **26.30 µs**
     - **44.25 µs**
     - Lazy promotion from the runtime context into the complete Webrick ``Request`` representation.
   * - InterMix request-scope round trip
     - **0.80 µs**
     - **1.00 µs**
     - Enter and leave an otherwise empty Webrick request scope through ``InterMixRuntime``.
   * - Three-chunk streaming response write
     - **12.52 µs**
     - **19.48 µs**
     - Adapter context plus a three-chunk streamed response with an accepting writer.

The same PHP 8.4 benchmark run measured the existing development-kernel closure dispatch at about **7.89 µs** and static-controller dispatch at about **9.10 µs**; PHP 8.5 measured those at about **12.29 µs** and **14.81 µs** respectively. Cross-PHP differences therefore affect the wider benchmark suite as well and should not be interpreted as a Runwire-only regression.

Interpretation
--------------

The measurements support the current architecture rather than a new optimization layer:

- lightweight Runwire normalization is materially cheaper than eagerly promoting every request to a complete Webrick ``Request``;
- full ``Request`` promotion is intentionally paid only when the matched execution plan requires request-dependent behavior;
- an empty InterMix request-scope enter/leave is a sub-microsecond-to-one-microsecond operation in these runs;
- fixed and small streamed responses remain bounded adapter operations and do not introduce a second output queue;
- the benchmark exposed no isolated regression that justified adding a cache, scheduler, alternate scope store or special response pipeline.

That earlier release review required **no production-code tuning**. Preserving the existing lazy-request and zero-scope paths is preferable to adding complexity without a measured benefit.

Benchmark limits
----------------

The PHPForge matrix covers PHP 8.4, 8.5 and 8.6 and uploads raw benchmark artifacts, but this repository does not configure a checked-in ``benchmark_result_file`` / ``benchmark_baseline_file`` pair for PHPForge's automatic regression comparison. The benchmark job therefore records and validates execution, while release decisions still require direct inspection of the measured bridge costs and representative application benchmarks.

Do not turn the numbers above into universal latency budgets. For production decisions, measure the selected Runwire host/driver with representative routes, middleware, request/response sizes, concurrency, transport protocol, OPcache settings and real downstream work. End-to-end throughput, p50/p95/p99 latency, failures, CPU and memory remain the authoritative deployment measures.

Release decision
----------------

For the historical Runwire 2.1 adapter review (not current Runwire 4 certification):

- no new runtime dependency was introduced for performance work;
- no production runtime code was changed solely to chase microbenchmark numbers;
- lazy request promotion remains mandatory for the optimized compiled path;
- zero-scope compiled routes remain free of InterMix request-scope work;
- Runwire remains the transport/lifecycle owner and Webrick does not add a competing scheduler or buffering layer;
- future tuning should require a reproducible regression in this fixture or representative end-to-end application measurements.

Current release qualification
-----------------------------

The December 7, 2026 qualified source ``7ab13e4`` passed A/A and full A/B
acceptance using PHP 8.5.13, Runwire 4.0.1, InterMix 11.3, identical
Composer locks and GitHub-hosted Ubuntu runners. The HTTP reference was
``8c6cf8c``, not the published 6.0.4 tag. Eight crossed trial pairs per
workload/concurrency yielded 1,024 validated measurement rows per runtime.
Concurrency levels were 1, 5, 20 and 50. The SAPI lane used Nginx and a
two-worker PHP-FPM pool; the Runwire lane used native HTTP workers.

.. list-table:: Ordinary HTTP workloads at 50 concurrent connections
   :header-rows: 1

   * - Workload
     - SAPI RPM
     - SAPI p99 (ms)
     - Runwire RPM
     - Runwire p99 (ms)
   * - Static
     - 71099
     - 43.77
     - 646996
     - 4.93
   * - Dynamic
     - 70308
     - 44.25
     - 614625
     - 5.20
   * - JSON
     - 67375
     - 46.12
     - 528617
     - 6.04
   * - Stream
     - 70450
     - 44.49
     - 517782
     - 6.15
   * - Upload
     - 63892
     - 48.80
     - 410491
     - 8.14
   * - 404
     - 69628
     - 44.67
     - 589448
     - 5.38
   * - 405
     - 69277
     - 44.83
     - 573030
     - 5.54
   * - File
     - 64942
     - 47.71
     - 388254
     - 8.48
   * - Range
     - 64824
     - 48.04
     - 376259
     - 8.79

Across 36 ordinary comparisons per runtime, median successful-throughput
improvement was 1.89% (SAPI) and 0.86% (Runwire); median p99 improvement was
1.93% and 1.08%. Worst Runwire ordinary throughput regression was 0.16% and
worst p99 regression 3.97%; all SAPI ordinary throughput and p99 comparisons
improved. Maximum measured RSS increase across all workloads was 0.32 MiB
(SAPI) and 0.27 MiB (Runwire). The unchanged 2% throughput, 15% p99 and
32 MiB RSS gates passed. Relative protected-route/stress results are
diagnostic; their correctness and absolute safety limits also passed.

The 30-minute persistent-worker soak completed 3,285 cycles and 328
deliberate cancellation probes, with two planned recycles and zero
unexpected unhealthy, restart or exit events. Runtime memory went from
14 to 18 MiB; process-tree RSS from 130,000 to 141,836 KiB. Final queued
bytes and rejected requests were zero. These values are from the soak
summary and do not imply zero memory growth or universal production limits.

Evidence: `full A/B run <https://github.com/infocyph/Webrick/actions/runs/47735997478>`__,
`A/A run <https://github.com/infocyph/Webrick/actions/runs/47735993391>`__,
`SAPI results <https://github.com/infocyph/Webrick/actions/runs/47735997478/artifacts/16027291370>`__,
`Runwire results <https://github.com/infocyph/Webrick/actions/runs/47735997478/artifacts/16027510753>`__,
and `soak evidence <https://github.com/infocyph/Webrick/actions/runs/47735997478/artifacts/16025736603>`__.

Absolute RPM and p99 are workload- and hardware-specific, and cross-runtime
ratios are descriptive of these hosted configurations only. Matcher
microbenchmarks are distinct from application throughput. See :doc:`testing`
for the measurement workflows, budgets and provenance rules.
