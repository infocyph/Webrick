<?php

declare(strict_types=1);

use Fiber;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Integration\Runwire\RunwireIntegration;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\RequestContext as RunwireRequestContext;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeCapabilities as RunwireCapabilities;
use Infocyph\Runwire\RuntimeContext as RunwireContext;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Runtime\Http\RunwireInterMixScopeBridge;
use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;
use Infocyph\Webrick\Runtime\InterMixRuntime;
use LogicException;

final readonly class RunwireBridgeScopedMarker
{
    public function __construct(public string $id) {}
}

final class RunwireBridgeScopeProbe
{
    public static int $runwireLeaves = 0;

    public static function reset(): void
    {
        self::$runwireLeaves = 0;
    }

    public static function scopeLeft(string $scope, RuntimeContainerInterface $container): void
    {
        unset($container);
        if ($scope === 'runwire.request') {
            ++self::$runwireLeaves;
        }
    }
}

final class RunwireBridgeBodyFixture implements RequestBodyInterface
{
    #[\Override]
    public function bufferedBytes(): int
    {
        return 0;
    }

    #[\Override]
    public function eof(): bool
    {
        return true;
    }

    #[\Override]
    public function onData(callable $callback): RequestBodyInterface
    {
        unset($callback);

        return $this;
    }

    #[\Override]
    public function onEnd(callable $callback): RequestBodyInterface
    {
        $callback($this);

        return $this;
    }

    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        unset($maxBytes);

        return '';
    }

    #[\Override]
    public function receivedBytes(): int
    {
        return 0;
    }

    #[\Override]
    public function trailers(): Headers
    {
        return new Headers();
    }
}

final class RunwireBridgeWriterFixture implements ResponseWriterInterface
{
    use \Infocyph\Webrick\Tests\Fixture\RunwireTerminalWriterTrait;

    private bool $ended = false;

    private bool $started = false;

    #[\Override]
    public function end(string $finalChunk = ''): WriteResult
    {
        unset($finalChunk);
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }

        $this->ended = true;
        $this->notifyTerminal();

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    #[\Override]
    public function isEnded(): bool
    {
        return $this->ended;
    }

    #[\Override]
    public function isStarted(): bool
    {
        return $this->started;
    }

    #[\Override]
    public function onDrain(callable $callback): ResponseWriterInterface
    {
        unset($callback);

        return $this;
    }

    #[\Override]
    public function start(int $status = 200, ?Headers $headers = null): WriteResult
    {
        unset($status, $headers);
        $this->started = true;

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    #[\Override]
    public function write(string $chunk): WriteResult
    {
        return new WriteResult(WriteState::ACCEPTED, strlen($chunk));
    }
}

/**
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 */
function runwire_bridge_builder(): ContainerBuilder
{
    $builder = ContainerBuilder::create('webrick.runwire.bridge.' . bin2hex(random_bytes(6)));
    RunwireInterMixScopeBridge::registerInputs($builder);
    $builder
        ->input(Request::class)
        ->factory(
            RunwireBridgeScopedMarker::class,
            static fn(): RunwireBridgeScopedMarker => new RunwireBridgeScopedMarker(bin2hex(random_bytes(6))),
            LifetimeEnum::Scoped,
        )
        ->onScopeLeave('runwire.request', [RunwireBridgeScopeProbe::class, 'scopeLeft']);

    return $builder;
}

/**
 * @throws \OverflowException
 * @throws \InvalidArgumentException
 */
function runwire_bridge_request(RunwireRequestContext $context): HttpRequest
{
    return new HttpRequest(
        method: 'GET',
        target: '/bridge',
        version: ProtocolVersion::HTTP_1_1,
        headers: Headers::fromArray(['Host' => 'example.test']),
        body: new RunwireBridgeBodyFixture(),
        context: $context,
    );
}


/**
 * @throws LogicException When the runtime did not install an InterMix scope bridge.
 */
function runwire_bridge_require_scope(
    \Infocyph\Webrick\Runtime\Http\RuntimeRequestContext $context,
): \Infocyph\Webrick\Runtime\Http\RuntimeScopeBridgeInterface {
    return $context->scopeBridge
        ?? throw new LogicException('Runwire InterMix scope bridge was not installed.');
}

/**
 * @param callable():bool $callback
 * @throws LogicException
 * @throws \UnexpectedValueException
 */
function runwire_bridge_within_bool(
    \Infocyph\Webrick\Runtime\Http\RuntimeRequestContext $context,
    InterMixRuntime $runtime,
    Request $request,
    callable $callback,
): bool {
    $result = runwire_bridge_require_scope($context)->withinScope($runtime, $request, $callback);
    if (!is_bool($result)) {
        throw new \UnexpectedValueException('Runwire scope bridge must return a boolean.');
    }

    return $result;
}

beforeEach(function (): void {
    RunwireBridgeScopeProbe::reset();
});

test('runwire bridge seeds source-free native compiled inputs without rebuilding a host graph', function (): void {
    $path = sys_get_temp_dir() . '/webrick-native-runwire-' . bin2hex(random_bytes(8)) . '.php';
    $builder = ContainerBuilder::create('webrick.native.runwire.' . bin2hex(random_bytes(6)));
    RunwireInterMixScopeBridge::registerInputs($builder);
    $builder->input(Request::class);
    $runtime = RunwireContext::standalone();
    $integration = null;

    try {
        $report = $builder->compile($path, strict: true);
        expect($report['skipped'])->toBe([]);
        $container = ContainerBuilder::loadProductionArtifact($path, $report['graph']);
        unset($builder);
        $integration = new RunwireIntegration($container);
        $integration->bind($runtime);
        $adapter = new RunwireRuntimeAdapter(runtimeContext: $runtime, interMix: $integration);
        $interMix = new InterMixRuntime($container);

        foreach (['/first', '/second'] as $uri) {
            $requestContext = RunwireRequestContext::create($runtime);
            $context = $adapter->context(runwire_bridge_request($requestContext), new RunwireBridgeWriterFixture());
            $request = Request::fake(uri: $uri);
            $resolved = runwire_bridge_require_scope($context)->withinScope($interMix, $request,
                static function () use ($container, $interMix): array {
                    $scope = $interMix->captureScopeContext();
                    $child = new Fiber(static function () use ($interMix, $scope, $container): array {
                        $value = $interMix->withinScopeContext($scope,
                            static fn(): array => [$container->get(RunwireContext::class),
                                $container->get(RunwireRequestContext::class), $container->get(Request::class)]);
                        if (!is_array($value)) {
                            throw new \UnexpectedValueException('Runwire child scope returned a non-array value.');
                        }

                        return $value;
                    });
                    $child->start();
                    $result = $child->getReturn();
                    if (!is_array($result)) {
                        throw new \UnexpectedValueException('Runwire child scope did not return an array.');
                    }

                    return $result;
                });
            if (!is_array($resolved)) {
                throw new \UnexpectedValueException('Runwire scope bridge must return an array.');
            }
            expect($resolved)->toBe([$runtime, $requestContext, $request]);
            expect(fn(): mixed => $container->get(Request::class))
                ->toThrow(\Infocyph\InterMix\Exceptions\ContainerException::class);
        }
    } finally {
        $integration?->release($runtime);
        if (is_link($path)) {
            unlink($path);
        }
        $root = $path . '.builds';
        if (is_dir($root)) {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                if (!$entry instanceof \SplFileInfo) {
                    throw new \UnexpectedValueException('Unexpected compiled artifact entry.');
                }

                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }
});

test('runwire bridge opens one InterMix request scope and preserves exact runtime identities', function (): void {
    $builder = runwire_bridge_builder();
    $container = $builder->build();
    $runtime = RunwireContext::standalone();
    $requestContext = RunwireRequestContext::create($runtime);
    $integration = new RunwireIntegration($container);
    $integration->bind($runtime);
    $adapter = new RunwireRuntimeAdapter(runtimeContext: $runtime, interMix: $integration);
    $context = $adapter->context(
        runwire_bridge_request($requestContext),
        new RunwireBridgeWriterFixture(),
    );
    $request = Request::fake(uri: '/bridge');
    $interMix = new InterMixRuntime($container);

    expect($context->scopeBridge)->toBeInstanceOf(RunwireInterMixScopeBridge::class);

    $resolved = runwire_bridge_require_scope($context)->withinScope(
        $interMix,
        $request,
        static fn(): array => [
            $container->get(RunwireContext::class),
            $container->get(RunwireRequestContext::class),
            $container->get(Request::class),
            $container->get(RunwireBridgeScopedMarker::class),
        ],
    );

    if (!is_array($resolved)) {
        throw new \UnexpectedValueException('Runwire scope bridge did not return a result array.');
    }

    expect($resolved[0])->toBe($runtime)
        ->and($resolved[1])->toBe($requestContext)
        ->and($resolved[2])->toBe($request)
        ->and($resolved[3])->toBeInstanceOf(RunwireBridgeScopedMarker::class)
        ->and(RunwireBridgeScopeProbe::$runwireLeaves)->toBe(1);

    $integration->release($runtime);
});

test('runwire bridge attaches an exact borrowed InterMix scope without opening a second request scope', function (): void {
    $builder = runwire_bridge_builder();
    $container = $builder->build();
    $runtime = RunwireContext::standalone();
    $requestContext = RunwireRequestContext::create($runtime);
    $integration = new RunwireIntegration($container);
    $integration->bind($runtime);
    $request = Request::fake(uri: '/borrowed');
    $interMix = new InterMixRuntime($container);

    $sameMarker = $container->withinScope(
        'host.request',
        static function (RuntimeContainerInterface $active) use (
            $runtime,
            $requestContext,
            $integration,
            $request,
            $interMix,
        ): bool {
            $parent = $active->get(RunwireBridgeScopedMarker::class);
            $scopeContext = $active->captureScopeContext();
            $fiber = new Fiber(
                static function () use (
                    $runtime,
                    $requestContext,
                    $integration,
                    $scopeContext,
                    $request,
                    $interMix,
                    $parent,
                ): bool {
                    $adapter = new RunwireRuntimeAdapter(
                        runtimeContext: $runtime,
                        interMix: $integration,
                        scopeContext: static function (HttpRequest $native) use ($scopeContext): \Infocyph\InterMix\DI\ScopeContext {
                            unset($native);

                            return $scopeContext;
                        },
                    );
                    $context = $adapter->context(
                        runwire_bridge_request($requestContext),
                        new RunwireBridgeWriterFixture(),
                    );

                    return runwire_bridge_within_bool($context,
                        $interMix,
                        $request,
                        static fn(): bool => $interMix->get(RunwireBridgeScopedMarker::class) === $parent,
                    );
                },
            );
            $fiber->start();
            $value = $fiber->getReturn();
            if (!is_bool($value)) {
                throw new \UnexpectedValueException('Runwire bridge child returned a non-boolean value.');
            }

            return $value;
        },
        [
            RunwireContext::class => $runtime,
            RunwireRequestContext::class => $requestContext,
            Request::class => $request,
        ],
    );

    expect($sameMarker)->toBeTrue()
        ->and(RunwireBridgeScopeProbe::$runwireLeaves)->toBe(0);

    $integration->release($runtime);
});

test('runwire bridge rejects a borrowed scope captured for another live request', function (): void {
    $builder = runwire_bridge_builder();
    $container = $builder->build();
    $runtime = RunwireContext::standalone();
    $requestAContext = RunwireRequestContext::create($runtime);
    $requestBContext = RunwireRequestContext::create($runtime);
    $requestA = Request::fake(uri: '/tenant-a');
    $requestB = Request::fake(uri: '/tenant-b');
    $integration = new RunwireIntegration($container);
    $integration->bind($runtime);
    $interMix = new InterMixRuntime($container);
    $callbackState = new class {
        public bool $ran = false;
    };

    $container->withinScope(
        'host.request',
        static function (RuntimeContainerInterface $active) use (
            $runtime,
            $requestAContext,
            $requestBContext,
            $requestA,
            $requestB,
            $integration,
            $interMix,
            $callbackState,
        ): void {
            $scopeContext = $active->captureScopeContext();
            $fiber = new Fiber(
                static function () use (
                    $runtime,
                    $requestBContext,
                    $requestB,
                    $integration,
                    $interMix,
                    $scopeContext,
                    $callbackState,
                ): void {
                    $adapter = new RunwireRuntimeAdapter(
                        runtimeContext: $runtime,
                        interMix: $integration,
                        scopeContext: static function (HttpRequest $native) use ($scopeContext): \Infocyph\InterMix\DI\ScopeContext {
                            unset($native);

                            return $scopeContext;
                        },
                    );
                    $context = $adapter->context(
                        runwire_bridge_request($requestBContext),
                        new RunwireBridgeWriterFixture(),
                    );

                    expect(fn(): mixed => runwire_bridge_require_scope($context)->withinScope(
                        $interMix,
                        $requestB,
                        static function () use ($callbackState): void {
                            $callbackState->ran = true;
                        },
                    ))->toThrow(LogicException::class, 'different Runwire request');
                },
            );
            $fiber->start();

            expect($fiber->isTerminated())->toBeTrue()
                ->and($active->get(RunwireRequestContext::class))->toBe($requestAContext)
                ->and($active->get(Request::class))->toBe($requestA);
        },
        [
            RunwireContext::class => $runtime,
            RunwireRequestContext::class => $requestAContext,
            Request::class => $requestA,
        ],
    );

    expect($callbackState->ran)->toBeFalse();

    $integration->release($runtime);
});

test('runwire bridge keeps interleaved request scopes isolated', function (): void {
    $builder = runwire_bridge_builder();
    $container = $builder->build();
    $runtime = RunwireContext::standalone();
    $integration = new RunwireIntegration($container);
    $integration->bind($runtime);
    $interMix = new InterMixRuntime($container);
    $adapter = new RunwireRuntimeAdapter(runtimeContext: $runtime, interMix: $integration);
    $requestA = RunwireRequestContext::create($runtime);
    $requestB = RunwireRequestContext::create($runtime);
    $contextA = $adapter->context(runwire_bridge_request($requestA), new RunwireBridgeWriterFixture());
    $contextB = $adapter->context(runwire_bridge_request($requestB), new RunwireBridgeWriterFixture());

    $makeFiber = static function (
        \Infocyph\Webrick\Runtime\Http\RuntimeRequestContext $context,
        RunwireRequestContext $expected,
        string $path,
    ) use ($interMix): Fiber {
        return new Fiber(static function () use ($context, $expected, $path, $interMix): bool {
            return runwire_bridge_within_bool($context,
                $interMix,
                Request::fake(uri: $path),
                static function () use ($interMix, $expected): bool {
                    $marker = $interMix->get(RunwireBridgeScopedMarker::class);
                    $requestContext = $interMix->get(RunwireRequestContext::class);
                    expect(Fiber::suspend($marker))->toBeNull();

                    return $requestContext === $expected
                        && $interMix->get(RunwireBridgeScopedMarker::class) === $marker;
                },
            );
        });
    };

    $fiberA = $makeFiber($contextA, $requestA, '/a');
    $fiberB = $makeFiber($contextB, $requestB, '/b');
    $markerA = $fiberA->start();
    $markerB = $fiberB->start();

    expect($markerA)->toBeInstanceOf(RunwireBridgeScopedMarker::class)
        ->and($markerB)->toBeInstanceOf(RunwireBridgeScopedMarker::class)
        ->and($markerA)->not->toBe($markerB);

    $fiberB->resume();
    $fiberA->resume();

    expect($fiberA->getReturn())->toBeTrue()
        ->and($fiberB->getReturn())->toBeTrue()
        ->and(RunwireBridgeScopeProbe::$runwireLeaves)->toBe(2);

    $integration->release($runtime);
});

test('runwire bridge rejects completed requests and conflicting runtime bindings', function (): void {
    $builder = runwire_bridge_builder();
    $container = $builder->build();
    $runtime = RunwireContext::standalone();
    $other = RunwireContext::standalone();
    $integration = new RunwireIntegration($container);
    $integration->bind($runtime);

    expect(fn() => new RunwireRuntimeAdapter(runtimeContext: $other, interMix: $integration))
        ->toThrow(LogicException::class, 'different runtimes');

    $requestContext = RunwireRequestContext::create($runtime);
    $adapter = new RunwireRuntimeAdapter(runtimeContext: $runtime, interMix: $integration);
    $context = $adapter->context(
        runwire_bridge_request($requestContext),
        new RunwireBridgeWriterFixture(),
    );
    $otherContainer = runwire_bridge_builder()->build();
    expect(fn(): mixed => runwire_bridge_require_scope($context)->withinScope(
        new InterMixRuntime($otherContainer),
        Request::fake(uri: '/wrong-container'),
        static fn(): null => null,
    ))->toThrow(LogicException::class, 'different container');

    $requestContext->complete();

    expect(fn(): mixed => runwire_bridge_require_scope($context)->withinScope(
        new InterMixRuntime($container),
        Request::fake(uri: '/completed'),
        static fn(): null => null,
    ))->toThrow(LogicException::class, 'Completed Runwire request context');

    $integration->release($runtime);
});

test('runwire bridge exposes the exact host coroutine scope when capability is available', function (): void {
    $runtime = RunwireContext::fromCapabilities(
        new RunwireCapabilities(
            RuntimeDriver::NATIVE,
            supportsRunwireCoroutines: true,
        ),
        'webrick-coroutine',
        concurrent: true,
    );
    $builder = runwire_bridge_builder();
    $container = $builder->build();
    $integration = new RunwireIntegration($container);
    $integration->bind($runtime);
    $requestContext = RunwireRequestContext::create($runtime);
    $interMix = new InterMixRuntime($container);

    $sameScope = new CoroutineRuntime()->run(
        static function (CoroutineScope $scope) use (
            $runtime,
            $integration,
            $requestContext,
            $interMix,
        ): bool {
            $adapter = new RunwireRuntimeAdapter(
                runtimeContext: $runtime,
                interMix: $integration,
                coroutineScope: static function (HttpRequest $native) use ($scope): CoroutineScope {
                    unset($native);

                    return $scope;
                },
            );
            $context = $adapter->context(
                runwire_bridge_request($requestContext),
                new RunwireBridgeWriterFixture(),
            );

            return runwire_bridge_within_bool($context,
                $interMix,
                Request::fake(uri: '/coroutine'),
                static fn(): bool => $interMix->get(CoroutineScope::class) === $scope,
            );
        },
    );

    expect($sameScope)->toBeTrue()
        ->and(RunwireBridgeScopeProbe::$runwireLeaves)->toBe(1);

    $integration->release($runtime);
});
