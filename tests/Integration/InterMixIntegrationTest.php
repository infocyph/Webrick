<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceProviderInterface;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Response\View\ViewFactoryInterface;
use Infocyph\Webrick\Response\View\ViewResponder;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Dispatch\MiddlewareAliases;
use Infocyph\Webrick\Router\Dispatch\MiddlewarePipeline;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Psr\Log\NullLogger;

if (! class_exists('InterMixFreshController', false)) {
    final readonly class InterMixFreshController
    {
        /**
         * @throws \RuntimeException
         * @throws \InvalidArgumentException
         */
        public function hello(string $name): Response
        {
            return Response::json(['hello' => $name]);
        }
    }
}

if (! class_exists('InterMixMiddlewareDependency', false)) {
    final readonly class InterMixMiddlewareDependency
    {
        public function __construct(public string $marker) {}
    }
}

if (! class_exists('InterMixNeedsDiMiddleware', false)) {
    final readonly class InterMixNeedsDiMiddleware
    {
        public function __construct(private InterMixMiddlewareDependency $dep) {}

        /**
         * @param Closure(Request):Response $next
         * @throws \InvalidArgumentException
         */
        public function __invoke(Request $request, Closure $next): Response
        {
            return $next($request)->withHeader('X-DI-Marker', $this->dep->marker);
        }
    }
}

if (! class_exists('InterMixProvidedService', false)) {
    final readonly class InterMixProvidedService
    {
        public function __construct(public string $value) {}
    }
}

if (! class_exists('InterMixScopedMarker', false)) {
    final readonly class InterMixScopedMarker
    {
        public function __construct(public string $id) {}
    }
}

if (! class_exists('InterMixTaggedPreMiddleware', false)) {
    final readonly class InterMixTaggedPreMiddleware
    {
        /**
         * @param Closure(Request):Response $next
         * @throws \InvalidArgumentException
         */
        public function __invoke(Request $request, Closure $next): Response
        {
            return $next($request)->withHeader('X-Tagged-Pre', 'yes');
        }
    }
}

if (! class_exists('InterMixTaggedPostMiddleware', false)) {
    final readonly class InterMixTaggedPostMiddleware
    {
        /**
         * @param Closure(Request):Response $next
         * @throws \InvalidArgumentException
         */
        public function __invoke(Request $request, Closure $next): Response
        {
            return $next($request)->withHeader('X-Tagged-Post', 'yes');
        }
    }
}

if (! class_exists('InterMixDirectFactoryTaggedMiddleware', false)) {
    final readonly class InterMixDirectFactoryTaggedMiddleware
    {
        public function __construct(public int $instance) {}

        /**
         * @param Closure(Request):Response $next
         * @throws \InvalidArgumentException
         */
        public function __invoke(Request $request, Closure $next): Response
        {
            return $next($request)->withHeader('X-Factory-Instance', (string) $this->instance);
        }
    }
}

if (! class_exists('InterMixTestProvider', false)) {
    final readonly class InterMixTestProvider implements ServiceProviderInterface
    {
        /**
         * @throws \Infocyph\InterMix\Exceptions\ContainerException
         */
        #[\Override]
        public function register(ContainerBuilder $builder): void
        {
            $builder->value(
                InterMixProvidedService::class,
                new InterMixProvidedService('from-provider'),
            );
            $builder->factory(
                InterMixScopedMarker::class,
                static fn(): InterMixScopedMarker => new InterMixScopedMarker(
                    \bin2hex(\random_bytes(6)),
                ),
                LifetimeEnum::Scoped,
            );
            $builder->autowire(
                'webrick.mw.pre',
                InterMixTaggedPreMiddleware::class,
                lifetime: LifetimeEnum::Transient,
                tags: ['webrick.middleware.pre'],
            );
            $builder->autowire(
                'webrick.mw.post',
                InterMixTaggedPostMiddleware::class,
                lifetime: LifetimeEnum::Transient,
                tags: ['webrick.middleware.post'],
            );
        }
    }
}

/**
 * Test host bootstrap for the Webrick 6 development kernel.
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 */
function intermixBuilderForTest(): ContainerBuilder
{
    return ContainerBuilder::create('webrick.test.' . bin2hex(random_bytes(6)))
        ->releaseIdentity('webrick-tests')
        ->input(Request::class);
}

/**
 * @return list<string>
 * @throws InvalidArgumentException For malformed test middleware-tag options.
 */
function intermixTestTagList(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value)) {
        throw new InvalidArgumentException('InterMix test middleware tags must be a list.');
    }

    $tags = [];
    foreach ($value as $tag) {
        if (!is_string($tag)) {
            throw new InvalidArgumentException('InterMix test middleware tag must be a string.');
        }
        $tags[] = $tag;
    }

    return $tags;
}

/**
 * @param list<mixed> $preGlobal
 * @param array<string,mixed> $options
 * @throws InvalidArgumentException For invalid provider and middleware tag configuration.
 * @throws \RuntimeException
 * @throws \LogicException
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 */
function intermixKernelForTest(Closure $register, array $preGlobal = [], array $options = []): RouterKernel
{
    $defaults = [
        'serviceProviders' => [],
        'preGlobalTags' => ['webrick.middleware.pre'],
        'postGlobalTags' => ['webrick.middleware.post'],
        'builder' => null,
        'runtime' => null,
    ];
    $opts = $options + $defaults;

    $runtime = $opts['runtime'] instanceof RuntimeContainerInterface
        ? $opts['runtime']
        : null;

    if (!$runtime instanceof RuntimeContainerInterface) {
        $builder = $opts['builder'] instanceof ContainerBuilder
            ? $opts['builder']
            : intermixBuilderForTest();

        $providers = $opts['serviceProviders'];
        if (!is_array($providers)) {
            throw new InvalidArgumentException('InterMix test service providers must be an array.');
        }
        foreach ($providers as $providerClass) {
            if (!is_string($providerClass) || !is_a($providerClass, ServiceProviderInterface::class, true)) {
                throw new InvalidArgumentException('Test service providers must implement ServiceProviderInterface.');
            }

            $builder->import(new $providerClass());
        }

        $runtime = $builder->build();
    }

    $preTags = intermixTestTagList($opts['preGlobalTags']);
    $postTags = intermixTestTagList($opts['postGlobalTags']);

    return RouterKernel::bootWithRegistrar(
        log: new NullLogger,
        matcher: FusedMatcher::make(),
        register: $register,
        invoker: $runtime,
        registrarOptions: [
            'autoSlashRedirect' => false,
            'exposeUrlServices' => false,
        ],
        preGlobal: $preGlobal,
        postGlobal: [],
        preGlobalTags: $preTags,
        postGlobalTags: $postTags,
    );
}

describe('InterMix integration', function () {
    beforeEach(function () {
        MiddlewareAliases::reset();
    });

    afterEach(function () {
        MiddlewareAliases::reset();
    });

    it('does not reuse class-method route responses across requests', function () {
        $kernel = intermixKernelForTest(static function (Registrar $r): void {
            $r->get('/class/rest/{name}', [InterMixFreshController::class, 'hello']);
        });

        $r1 = $kernel->handle(mockRequest('GET', '/class/rest/Alice'));
        $r2 = $kernel->handle(mockRequest('GET', '/class/rest/Bob'));

        $b1 = json_decode((string) $r1->getBody(), true);
        $b2 = json_decode((string) $r2->getBody(), true);
        if (!is_array($b1) || !is_array($b2)) {
            throw new UnexpectedValueException('InterMix response bodies must decode to JSON objects.');
        }

        expect($r1)->not->toBe($r2)
            ->and($b1['hello'] ?? null)->toBe('Alice')
            ->and($b2['hello'] ?? null)->toBe('Bob');
    });

    it('resolves middleware class-strings through InterMix DI', function () {
        $builder = intermixBuilderForTest()
            ->value(InterMixMiddlewareDependency::class, new InterMixMiddlewareDependency('wired-class'));

        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get('/di/class', static fn () => Response::json(['ok' => true]));
            },
            preGlobal: [InterMixNeedsDiMiddleware::class],
            options: ['builder' => $builder],
        );

        $response = $kernel->handle(mockRequest('GET', '/di/class'));

        expect($response->getStatusCode())
            ->toBe(200)
            ->and($response->getHeaderLine('X-DI-Marker'))->toBe('wired-class');
    });

    it('resolves alias class-strings through InterMix DI', function () {
        $builder = intermixBuilderForTest()
            ->value(InterMixMiddlewareDependency::class, new InterMixMiddlewareDependency('wired-alias'));

        MiddlewareAliases::register('di_alias', InterMixNeedsDiMiddleware::class);

        $kernel = intermixKernelForTest(static function (Registrar $r): void {
            $r->get('/di/alias', static fn () => Response::json(['ok' => true]), [
                'middleware' => ['di_alias'],
            ]);
        }, options: ['builder' => $builder]);

        $response = $kernel->handle(mockRequest('GET', '/di/alias'));

        expect($response->getStatusCode())
            ->toBe(200)
            ->and($response->getHeaderLine('X-DI-Marker'))->toBe('wired-alias');
    });

    it('keeps dynamic and production runtime dispatch behavior in parity', function () {
        $register = static function (Registrar $registrar): void {
            $registrar->get(
                '/parity/{name}',
                static function (
                    string $name,
                    InterMixMiddlewareDependency $dependency,
                ): Response {
                    return Response::json([
                        'name' => $name,
                        'marker' => $dependency->marker,
                    ]);
                },
            );
        };
        $dynamicBuilder = intermixBuilderForTest()
            ->value(
                InterMixMiddlewareDependency::class,
                new InterMixMiddlewareDependency('parity'),
            );
        $productionBuilder = intermixBuilderForTest()
            ->value(
                InterMixMiddlewareDependency::class,
                new InterMixMiddlewareDependency('parity'),
            );
        $compiled = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'webrick-intermix-parity-' . uniqid('', true) . '.php';

        try {
            $dynamic = intermixKernelForTest(
                $register,
                options: [
                    'runtime' => $dynamicBuilder->build(),
                    'preGlobalTags' => [],
                    'postGlobalTags' => [],
                ],
            );

            $productionBuilder->compile($compiled);
            $production = intermixKernelForTest(
                $register,
                options: [
                    'runtime' => $productionBuilder->production($compiled),
                    'preGlobalTags' => [],
                    'postGlobalTags' => [],
                ],
            );

            $request = mockRequest('GET', '/parity/Ada');
            $dynamicResponse = $dynamic->handle($request);
            $productionResponse = $production->handle(mockRequest('GET', '/parity/Ada'));

            expect($dynamicResponse->getStatusCode())->toBe(200)
                ->and($productionResponse->getStatusCode())->toBe(200)
                ->and((string) $productionResponse->getBody())
                ->toBe((string) $dynamicResponse->getBody())
                ->and((string) $productionResponse->getBody())
                ->toBe('{"name":"Ada","marker":"parity"}');
        } finally {
            if (is_link($compiled) || is_file($compiled)) {
                unlink($compiled);
            }
        }
    });

    it('constructs class middleware through the InterMix 11 production runtime', function () {
        $builder = intermixBuilderForTest()
            ->value(
                InterMixMiddlewareDependency::class,
                new InterMixMiddlewareDependency('wired-compiled'),
            );
        $compiled = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-intermix-' . uniqid('', true) . '.php';

        try {
            $builder->compile($compiled);
            $runtime = $builder->production($compiled);

            $kernel = intermixKernelForTest(
                static function (Registrar $registrar): void {
                    $registrar->get('/di/compiled', static fn() => Response::json(['ok' => true]));
                },
                preGlobal: [InterMixNeedsDiMiddleware::class],
                options: ['runtime' => $runtime],
            );

            $response = $kernel->handle(mockRequest('GET', '/di/compiled'));
            expect($response->getStatusCode())
                ->toBe(200)
                ->and($response->getHeaderLine('X-DI-Marker'))->toBe('wired-compiled');
        } finally {
            if (is_file($compiled) && !unlink($compiled)) {
                throw new RuntimeException("Unable to remove compiled InterMix fixture: {$compiled}");
            }
        }
    });

    it('keeps direct pipeline terminal DI while dispatcher avoids duplicate invocation', function () {
        $container = intermixBuilderForTest()
            ->value(
                InterMixMiddlewareDependency::class,
                new InterMixMiddlewareDependency('direct-terminal'),
            )
            ->build();
        $pipeline = new MiddlewarePipeline(
            [],
            static function (Request $request) use ($container): Response {
                $result = $container->invoke(
                    static fn(Request $request, InterMixMiddlewareDependency $dependency): Response => Response::json([
                        'request' => $request->getMethod() === 'GET',
                        'marker' => $dependency->marker,
                    ]),
                    ['request' => $request],
                );
                if (!$result instanceof Response) {
                    throw new UnexpectedValueException('InterMix terminal DI must produce a Response.');
                }

                return $result;
            },
            $container,
        );

        expect((string) $pipeline->handle(mockRequest('GET', '/pipeline'))->getBody())
            ->toBe('{"request":true,"marker":"direct-terminal"}');
    });

    it('uses the same host container for route DI and view rendering', function () {
        $builder = intermixBuilderForTest();
        $factory = new class implements ViewFactoryInterface
        {
            /** @throws UnexpectedValueException For malformed test view data. */
            #[\Override]
            public function render(string $view, array $data = []): string
            {
                $name = $data['name'] ?? 'n/a';
                if (!is_string($name)) {
                    throw new UnexpectedValueException('InterMix test view name must be a string.');
                }

                return "<h1>{$view}: {$name}</h1>";
            }
        };
        $builder->value(ViewFactoryInterface::class, $factory);
        $builder->value(ViewResponder::class, new ViewResponder($factory));

        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get('/view', static function (ViewFactoryInterface $resolvedFactory, ViewResponder $views): Response {
                    if ($resolvedFactory->render('probe', ['name' => 'Host']) !== '<h1>probe: Host</h1>') {
                        throw new RuntimeException('Expected the host-bound view factory.');
                    }

                    return $views->render('hello', ['name' => 'Ada']);
                });
            },
            options: ['builder' => $builder],
        );

        $response = $kernel->handle(mockRequest('GET', '/view'));

        expect($response->getStatusCode())
            ->toBe(200)
            ->and((string) $response->getBody())->toContain('hello: Ada');
    });

    it('uses services imported by the host before kernel boot', function () {
        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get('/provider', static function (InterMixProvidedService $service): Response {
                    return Response::json(['value' => $service->value]);
                });
            },
            options: [
                'serviceProviders' => [InterMixTestProvider::class],
            ],
        );

        $response = $kernel->handle(mockRequest('GET', '/provider'));
        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            throw new UnexpectedValueException('InterMix response body must decode to a JSON object.');
        }

        expect($response->getStatusCode())
            ->toBe(200)
            ->and($body['value'] ?? null)->toBe('from-provider');
    });

    it('auto-composes tagged global middleware from the host InterMix container', function () {
        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get('/tagged', static fn () => Response::json(['ok' => true]));
            },
            options: [
                'serviceProviders' => [InterMixTestProvider::class],
            ],
        );

        $response = $kernel->handle(mockRequest('GET', '/tagged'));

        expect($response->getStatusCode())
            ->toBe(200)
            ->and($response->getHeaderLine('X-Tagged-Pre'))->toBe('yes')
            ->and($response->getHeaderLine('X-Tagged-Post'))->toBe('yes');
    });

    it('resolves tagged direct factories lazily and preserves their lifetime', function (
        LifetimeEnum $lifetime,
        int $expectedAfterFirst,
        int $expectedFactoryCalls,
    ) {
        $factoryCalls = 0;
        $builder = intermixBuilderForTest();
        $builder->factory(
            InterMixDirectFactoryTaggedMiddleware::class,
            static function () use (&$factoryCalls): InterMixDirectFactoryTaggedMiddleware {
                ++$factoryCalls;

                return new InterMixDirectFactoryTaggedMiddleware($factoryCalls);
            },
            $lifetime,
            ['webrick.middleware.pre', 'webrick.middleware.post'],
        );

        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get(
                    '/tagged-factory',
                    static fn(): Response => Response::json(['ok' => true]),
                );
            },
            options: ['builder' => $builder],
        );

        expect($factoryCalls)->toBe(0);

        $first = $kernel->handle(mockRequest('GET', '/tagged-factory'));
        expect($first->getStatusCode())->toBe(200)
            ->and($factoryCalls)->toBe($expectedAfterFirst);

        $second = $kernel->handle(mockRequest('GET', '/tagged-factory'));

        expect($second->getStatusCode())->toBe(200)
            ->and($factoryCalls)->toBe($expectedFactoryCalls);
    })->with([
        'singleton' => [LifetimeEnum::Singleton, 1, 1],
        'scoped' => [LifetimeEnum::Scoped, 1, 2],
        'transient' => [LifetimeEnum::Transient, 2, 4],
    ]);

    it('creates a fresh scoped service instance per request', function () {
        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get('/scope', static function (InterMixScopedMarker $marker): Response {
                    return Response::json(['scope_id' => $marker->id]);
                });
            },
            options: [
                'serviceProviders' => [InterMixTestProvider::class],
                'preGlobalTags' => [],
                'postGlobalTags' => [],
            ],
        );

        $r1 = $kernel->handle(mockRequest('GET', '/scope'));
        $r2 = $kernel->handle(mockRequest('GET', '/scope'));

        $b1 = json_decode((string) $r1->getBody(), true);
        $b2 = json_decode((string) $r2->getBody(), true);
        if (!is_array($b1) || !is_array($b2)) {
            throw new UnexpectedValueException('InterMix response bodies must decode to JSON objects.');
        }

        expect($r1->getStatusCode())->toBe(200)
            ->and($r2->getStatusCode())->toBe(200)
            ->and($b1['scope_id'] ?? null)->not->toBeNull()
            ->and($b2['scope_id'] ?? null)->not->toBeNull()
            ->and($b1['scope_id'] ?? null)->not->toBe($b2['scope_id'] ?? null);
    });

    it('injects the active request through the declared scoped input', function () {
        $kernel = intermixKernelForTest(
            static function (Registrar $r): void {
                $r->get('/request-seed', static function (Request $request): Response {
                    return Response::json(['path' => $request->getUri()->getPath()]);
                });
            },
            options: [
                'preGlobalTags' => [],
                'postGlobalTags' => [],
            ],
        );

        $response = $kernel->handle(mockRequest('GET', '/request-seed'));
        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            throw new UnexpectedValueException('InterMix response body must decode to a JSON object.');
        }

        expect($response->getStatusCode())->toBe(200)
            ->and($body['path'] ?? null)->toBe('/request-seed');
    });
});
