<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Exceptions\MethodNotAllowedException;
use Infocyph\Webrick\Exceptions\RouteNotFoundException;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Dispatch\Dispatcher;
use Infocyph\Webrick\Router\Dispatch\MiddlewareAliases;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedCacheGeneration;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Route\CompiledRoute;
use Infocyph\Webrick\Router\Route\Route;
use Infocyph\Webrick\Support\RouteCache;
use Symfony\Component\Process\Process;

dataset('cached matcher modes', [
    'sharded' => ['sharded', static fn(): MatcherInterface => ShardedMatcher::make()],
    'fused' => ['fused', static fn(): MatcherInterface => FusedMatcher::make()],
    'generated' => ['generated', static fn(): MatcherInterface => GeneratedMatcher::make()],
]);

final class CachedClassHandlerFixture
{
    /** @return array{ok: true} */
    public static function handle(): array
    {
        return ['ok' => true];
    }
}

final class CachedLateStaticHandlerFixture extends CachedStaticHandlerBaseFixture {}

class CachedStaticHandlerBaseFixture
{
    /** @return array{class:class-string} */
    public static function identify(): array
    {
        return ['class' => static::class];
    }
}

final class CachedInvokableHandlerFixture
{
    /** @return array{handler:'invokable'} */
    public function __invoke(): array
    {
        return ['handler' => 'invokable'];
    }
}

final class CachedInstanceMethodHandlerFixture
{
    /** @return array{handler:'instance'} */
    public function handle(): array
    {
        return ['handler' => 'instance'];
    }
}

/** @throws \UnexpectedValueException */
function cachedMatcherNext(Request $request, Closure $next): Response
{
    $response = $next($request);
    if (!$response instanceof Response) {
        throw new UnexpectedValueException('Cached matcher middleware returned a non-response value.');
    }

    return $response;
}

/**
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 */
function cachedMatcherDispatcher(string $scope): Dispatcher
{
    return new Dispatcher(
        ContainerBuilder::create('webrick.tests.matcher.' . $scope . '.' . bin2hex(random_bytes(4)))
            ->input(Request::class)
            ->build(),
    );
}

function cachedMatcherPath(string $prefix, string $mode): string
{
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '-' . $mode . '-' . uniqid('', true);

    return $mode === 'sharded' ? $path : $path . '.php';
}

test('GeneratedMatcher matches static and dynamic routes', function (): void {
    $matcher = GeneratedMatcher::make();

    $static = CompiledRoute::fromRoute(
        (new Route('GET', '/hello', static fn(): string => 'ok'))
            ->withDomain('example.com'),
    );
    $dynamic = CompiledRoute::fromRoute(
        (new Route('GET', '/hello/{name}', static fn(): string => 'ok'))
            ->withDomain('example.com'),
    );

    $matcher->add($static);
    $matcher->add($dynamic);
    $matcher->finalize();

    [$r1, $p1] = $matcher->match('GET', 'example.com', '/hello');
    expect($r1->getPath())->toBe('/hello')
        ->and($p1)->toBe([]);

    [$r2, $p2] = $matcher->match('GET', 'example.com', '/hello/alice');
    expect($r2->getPath())->toBe('/hello/{name}')
        ->and($p2)->toBe(['name' => 'alice']);

    expect(fn() => $matcher->match('POST', 'example.com', '/hello'))
        ->toThrow(MethodNotAllowedException::class);

    expect(fn() => $matcher->match('GET', 'example.com', '/missing'))
        ->toThrow(RouteNotFoundException::class);
});

test('GeneratedMatcher boots from generated cache file', function (): void {
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-generated-' . uniqid('', true) . '.php';

    try {
        RouteCache::build([
            'matcher' => 'generated',
            'cache' => $file,
            'register' => static function (Registrar $r): void {
                $r->group(
                    domain: 'example.com',
                    callback: static function (Registrar $g): void {
                        $g->get('/hello', static fn(): string => 'ok', 'hello.route');
                    },
                );
            },
        ]);

        expect(is_file($file))->toBeTrue();

        $reader = GeneratedMatcher::make()->enableCache($file);
        expect($reader->canBootFromCache())->toBeTrue();
        $reader->finalize();

        [$hit, $params] = $reader->match('GET', 'example.com', '/hello');
        expect($hit->getPath())->toBe('/hello')
            ->and($params)->toBe([])
            ->and($reader->resolveAlias('hello.route'))->toBe(['/hello', 'example.com']);
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

test('RouteCache build replaces an existing generated cache', function (): void {
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-generated-refresh-' . uniqid('', true) . '.php';

    try {
        RouteCache::build([
            'matcher' => 'generated',
            'cache' => $file,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/old', static fn(): string => 'old');
            },
        ]);

        RouteCache::build([
            'matcher' => 'generated',
            'cache' => $file,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/new', static fn(): string => 'new');
            },
        ]);

        $reader = GeneratedMatcher::make()->enableCache($file);
        expect($reader->canBootFromCache())->toBeTrue();
        $reader->finalize();

        [$hit] = $reader->match('GET', 'localhost', '/new');
        expect($hit->getPath())->toBe('/new')
            ->and(fn() => $reader->match('GET', 'localhost', '/old'))
            ->toThrow(RouteNotFoundException::class);
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

test('sharded readers pin their immutable generation across cache refreshes', function (): void {
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-sharded-refresh-' . uniqid('', true);

    try {
        RouteCache::build([
            'matcher' => 'sharded',
            'cache' => $directory,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/old', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);
        $existingReader = ShardedMatcher::make()->enableCache($directory);
        expect($existingReader->canBootFromCache())->toBeTrue();
        $existingReader->finalize();

        RouteCache::build([
            'matcher' => 'sharded',
            'cache' => $directory,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/new', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);
        $newReader = ShardedMatcher::make()->enableCache($directory);
        expect($newReader->canBootFromCache())->toBeTrue();
        $newReader->finalize();

        expect($existingReader->match('GET', 'localhost', '/old')[0]->getPath())->toBe('/old')
            ->and($newReader->match('GET', 'localhost', '/new')[0]->getPath())->toBe('/new')
            ->and(fn() => $existingReader->match('GET', 'localhost', '/new'))
            ->toThrow(RouteNotFoundException::class);
    } finally {
        RouteCache::clear([
            'matcher' => 'sharded',
            'cache' => $directory,
            'aggressive' => true,
        ]);
    }
});

test('all matcher cache builds coexist across refreshes', function (): void {
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-colocated-' . uniqid('', true);
    $fused = $directory . DIRECTORY_SEPARATOR . '__routes.php';
    $generated = $directory . DIRECTORY_SEPARATOR . '__generated.php';
    $sharded = $directory . DIRECTORY_SEPARATOR . '__manifest.php';
    mkdir($directory);

    $register = static function (Registrar $registrar): void {
        $registrar->get('/cached', static fn(): string => 'ok');
    };

    try {
        RouteCache::build(['matcher' => 'fused', 'cache' => $fused, 'register' => $register]);
        RouteCache::build(['matcher' => 'generated', 'cache' => $generated, 'register' => $register]);
        RouteCache::build(['matcher' => 'sharded', 'cache' => $directory, 'register' => $register]);

        expect(is_file($sharded))->toBeTrue()
            ->and(is_file($fused))->toBeTrue()
            ->and(is_file($generated))->toBeTrue();

        foreach ([
            ['fused', $fused],
            ['generated', $generated],
            ['sharded', $directory],
        ] as [$matcher, $cache]) {
            RouteCache::build(['matcher' => $matcher, 'cache' => $cache, 'register' => $register]);

            expect(is_file($sharded))->toBeTrue()
                ->and(is_file($fused))->toBeTrue()
                ->and(is_file($generated))->toBeTrue();
        }
    } finally {
        RouteCache::clear([
            'matcher' => 'sharded',
            'cache' => $directory,
            'aggressive' => true,
        ]);
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});

test('fresh route caches dispatch alias middleware lazily without development kernel boot', function (
    string $mode,
    Closure $makeMatcher,
    string $routeName,
    string $middlewareAlias,
): void {
    $cache = cachedMatcherPath('webrick-fresh', $mode);
    $resolved = 0;
    MiddlewareAliases::reset();
    MiddlewareAliases::register($middlewareAlias, static function () use (&$resolved): Closure {
        $resolved++;

        return static fn(Request $request, Closure $next): Response => cachedMatcherNext($request, $next);
    });

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar) use ($routeName, $middlewareAlias): void {
                $registrar->get('/cached', static fn(): Response => Response::json(['ok' => true]), [
                    'name' => $routeName,
                    'middleware' => [$middlewareAlias],
                ]);
            },
        ]);

        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        expect($matcher->canBootFromCache())->toBeTrue();
        $matcher->finalize();
        if (!$matcher instanceof FusedMatcher && !$matcher instanceof ShardedMatcher && !$matcher instanceof GeneratedMatcher) {
            throw new UnexpectedValueException('Cached matcher dataset returned an unsupported matcher.');
        }

        expect($matcher->resolveAlias($routeName))->toBe(['/cached', null])
            ->and($matcher->middlewareRequirements())->toBe([$middlewareAlias])
            ->and($resolved)->toBe(0);

        [$route, $vars] = $matcher->match('GET', 'localhost', '/cached');
        $response = cachedMatcherDispatcher($mode)->dispatch(
            $route,
            Request::fake(uri: 'http://localhost/cached'),
            $vars,
        );

        expect($response->getStatusCode())->toBe(200)
            ->and($resolved)->toBe(1);
    } finally {
        MiddlewareAliases::reset();
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes')->with([
    'ordinary aliases' => ['cached.route', 'lazy'],
    'numeric aliases' => ['123', '789'],
]);

test('class-handler caches use scalar route payloads in every matcher mode', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-scalar', $mode);

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/class-handler', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);

        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        $matcher->finalize();
        [$route, $vars] = $matcher->match('GET', 'localhost', '/class-handler');
        $response = cachedMatcherDispatcher($mode)->dispatch(
            $route,
            Request::fake(uri: 'http://localhost/class-handler'),
            $vars,
        );

        expect($route->getHandler())->toBe([CachedClassHandlerFixture::class, 'handle'])
            ->and((string) $response->getBody())->toBe('{"ok":true}');
    } finally {
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');

test('safe first-class static handlers become native cache descriptors in every matcher mode', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-first-class', $mode);

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                $captured = 'kept';
                $registrar->get('/static-callable', CachedLateStaticHandlerFixture::identify(...));
                $registrar->get('/captured-closure', static fn(): array => ['value' => $captured]);
            },
        ]);

        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        $matcher->finalize();
        [$staticRoute, $staticVars] = $matcher->match('GET', 'localhost', '/static-callable');
        [$capturedRoute, $capturedVars] = $matcher->match('GET', 'localhost', '/captured-closure');

        expect($staticRoute->getHandler())
            ->toBe([CachedLateStaticHandlerFixture::class, 'identify'])
            ->and($capturedRoute->getHandler())->toBeInstanceOf(Closure::class);

        $dispatcher = cachedMatcherDispatcher($mode);
        $staticResponse = $dispatcher->dispatch(
            $staticRoute,
            Request::fake(uri: 'http://localhost/static-callable'),
            $staticVars,
        );
        $capturedResponse = $dispatcher->dispatch(
            $capturedRoute,
            Request::fake(uri: 'http://localhost/captured-closure'),
            $capturedVars,
        );

        expect((string) $staticResponse->getBody())
            ->toBe('{"class":"' . CachedLateStaticHandlerFixture::class . '"}')
            ->and((string) $capturedResponse->getBody())
            ->toBe('{"value":"kept"}');
    } finally {
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');

test('object-backed handlers retain their binding in every matcher mode', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-object-handler', $mode);

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/invokable', new CachedInvokableHandlerFixture());
                $registrar->get('/instance', [new CachedInstanceMethodHandlerFixture(), 'handle']);
            },
        ]);

        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        $matcher->finalize();
        [$invokable, $invokableVars] = $matcher->match('GET', 'localhost', '/invokable');
        [$instance, $instanceVars] = $matcher->match('GET', 'localhost', '/instance');
        $dispatcher = cachedMatcherDispatcher($mode);

        $invokableResponse = $dispatcher->dispatch(
            $invokable,
            Request::fake(uri: 'http://localhost/invokable'),
            $invokableVars,
        );
        $instanceResponse = $dispatcher->dispatch(
            $instance,
            Request::fake(uri: 'http://localhost/instance'),
            $instanceVars,
        );

        expect((string) $invokableResponse->getBody())->toBe('{"handler":"invokable"}')
            ->and((string) $instanceResponse->getBody())->toBe('{"handler":"instance"}');
    } finally {
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');

test('route caches expose only registered middleware alias requirements', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-middleware-meta', $mode);
    MiddlewareAliases::register('auth', static fn(): Closure => static fn(
        Request $request,
        Closure $next,
    ): Response => cachedMatcherNext($request, $next));

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/secured', [CachedClassHandlerFixture::class, 'handle'], [
                    'middleware' => ['auth:admin', CachedInvokableHandlerFixture::class],
                ]);
            },
        ]);

        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        $matcher->finalize();

        expect($matcher->middlewareRequirements())->toBe(['auth']);
    } finally {
        MiddlewareAliases::reset();
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');

test('staged cache validation preserves the active artifact on failure', function (): void {
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-atomic-' . uniqid('', true) . '.php';
    file_put_contents($file, "<?php return ['value' => 'active'];\n");

    try {
        expect(fn() => \Infocyph\Webrick\Router\Matching\matcher_write_validated_atomic_php_file(
            $file,
            "<?php return ['value' => 'invalid'];\n",
            static function (): void {
                throw new UnexpectedValueException('rejected');
            },
        ))->toThrow(RuntimeException::class, 'validation failed');

        expect(is_file($file))->toBeTrue();
        expect(require $file)->toBe(['value' => 'active']);
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

test('stale cache formats fail clearly in every matcher mode', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-stale', $mode);

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/cached', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);

        if ($mode === 'sharded') {
            $pointer = $cache . DIRECTORY_SEPARATOR . '__current';
            if (is_link($pointer) || is_file($pointer)) {
                unlink($pointer);
            }
        }
        $artifact = $mode === 'sharded' ? $cache . DIRECTORY_SEPARATOR . '__manifest.php' : $cache;
        $source = file_get_contents($artifact);
        if (!is_string($source)) {
            throw new UnexpectedValueException('Expected the cached matcher artifact to be readable.');
        }
        $staleSource = preg_replace("/'_version' => \\d+/", "'_version' => 0", $source, 1);
        expect($staleSource)->toBeString()->not->toBe($source);
        file_put_contents($artifact, $staleSource);

        $reader = makeTestMatcher($makeMatcher)->enableCache($cache);
        expect(static function () use ($reader): void {
            if (!$reader->canBootFromCache()) {
                throw new RuntimeException('Cache unexpectedly unavailable.');
            }
            $reader->finalize();
            $reader->match('GET', 'localhost', '/cached');
        })->toThrow(RuntimeException::class, 'Stale');
    } finally {
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');

test('sharded generation activation rejects the previous filename format before dispatch', function (): void {
    $cache = cachedMatcherPath('webrick-stale-generation', 'sharded');

    try {
        [$generation, $directory] = ShardedCacheGeneration::create($cache);
        if (!mkdir($directory, 0775)) {
            throw new RuntimeException('Unable to create stale generation fixture.');
        }
        ShardedCacheGeneration::publish($cache, 20, $generation, []);
        $reader = ShardedMatcher::make()->enableCache($cache);
        expect(static fn(): bool => $reader->canBootFromCache())
            ->toThrow(RuntimeException::class, 'Stale');
    } finally {
        RouteCache::clear([
            'matcher' => 'sharded',
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
});

test('sharded warmup publishes successive generations without symlink support', function (): void {
    $cache = cachedMatcherPath('webrick-no-symlink', 'sharded');

    try {
        $process = new Process([
            PHP_BINARY,
            '-d',
            'disable_functions=symlink',
            '-r',
            <<<'PHP'
                require $argv[1];
                use Infocyph\Webrick\Router\Matching\ShardedCacheGeneration;

                foreach (['first', 'second'] as $middleware) {
                    [$generation, $directory] = ShardedCacheGeneration::create($argv[2]);
                    if (!mkdir($directory)) {
                        throw new RuntimeException('Unable to create the generation fixture.');
                    }
                    ShardedCacheGeneration::publish($argv[2], 22, $generation, [$middleware]);
                    if (ShardedCacheGeneration::resolve($argv[2], 22) !== $directory
                        || ShardedCacheGeneration::middlewareRequirements($argv[2], 22) !== [$middleware]) {
                        throw new RuntimeException('The newly published cache generation is unavailable.');
                    }
                }
                PHP,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $cache,
        ], timeout: 10);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    } finally {
        RouteCache::clear([
            'matcher' => 'sharded',
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
});

test('named middleware resolver families replace stale application bindings', function (): void {
    MiddlewareAliases::reset();

    try {
        MiddlewareAliases::registerResolver(
            static fn(string $alias): bool => $alias === 'family',
            static fn(): string => 'first',
            'application.family',
        );
        MiddlewareAliases::registerResolver(
            static fn(string $alias): bool => $alias === 'family',
            static fn(): string => 'second',
            'application.family',
        );

        expect(MiddlewareAliases::resolveString('family'))->toBe('second');
    } finally {
        MiddlewareAliases::reset();
    }
});


test('numeric first path segments remain distinct in all persisted matcher modes', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-numeric-prefix', $mode);
    $prefixes = ['0', '1', '01', '1e0', '-1'];

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $registrar->get('/' . $prefix . '/{id}', [CachedClassHandlerFixture::class, 'handle']);
                }
                $registrar->get('/123/static', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);

        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        expect($matcher->canBootFromCache())->toBeTrue();
        $matcher->finalize();
        foreach ($prefixes as $prefix) {
            [$route, $vars] = $matcher->match('GET', 'localhost', '/' . $prefix . '/abc');
            expect($route->getPath())->toBe('/' . $prefix . '/{id}')
                ->and($vars)->toBe(['id' => 'abc']);
        }
        [$route, $vars] = $matcher->match('GET', 'localhost', '/123/static');
        expect($route->getPath())->toBe('/123/static')->and($vars)->toBe([]);
        expect(static fn() => $matcher->match('GET', 'localhost', '/001/abc'))
            ->toThrow(RouteNotFoundException::class);
        expect(static fn() => $matcher->match('POST', 'localhost', '/1/abc'))
            ->toThrow(MethodNotAllowedException::class);
    } finally {
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');


test('dense adaptive routes preserve named arguments and method discovery in every cache mode', function (
    string $mode,
    Closure $makeMatcher,
): void {
    $cache = cachedMatcherPath('webrick-adaptive-cross-product', $mode);

    try {
        RouteCache::build([
            'matcher' => $mode,
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                for ($i = 0; $i < 625; ++$i) {
                    $a = intdiv($i, 125);
                    $b = intdiv($i, 25) % 5;
                    $c = intdiv($i, 5) % 5;
                    $d = $i % 5;
                    $registrar->get("/cross/{id}/{$a}/{$b}/{$c}/{$d}/{name}", [CachedClassHandlerFixture::class, 'handle']);
                }
                $registrar->post('/cross/{id}/3/2/4/1/{name}', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);
        $matcher = makeTestMatcher($makeMatcher)->enableCache($cache);
        expect($matcher->canBootFromCache())->toBeTrue();
        $matcher->finalize();
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            [$route, $vars] = $matcher->match($method, 'localhost', '/cross/42/3/2/4/1/alice');
            expect($route->getPath())->toBe('/cross/{id}/3/2/4/1/{name}')
                ->and($vars)->toBe(['id' => '42', 'name' => 'alice']);
        }
        expect(static fn() => $matcher->match('DELETE', 'localhost', '/cross/42/3/2/4/1/alice'))
            ->toThrow(MethodNotAllowedException::class);
        expect(static fn() => $matcher->match('GET', 'localhost', '/cross/42/03/2/4/1/alice'))
            ->toThrow(RouteNotFoundException::class);
        expect(static fn() => $matcher->match('GET', 'localhost', '/cross/42/3/2/5/1/alice'))
            ->toThrow(RouteNotFoundException::class);
    } finally {
        RouteCache::clear([
            'matcher' => $mode,
            'cache' => $cache,
            'aggressive' => true,
        ]);
    }
})->with('cached matcher modes');


test('generated method discovery does not build named route parameters', function (): void {
    $cache = cachedMatcherPath('webrick-generated-method-existence', 'generated');

    try {
        RouteCache::build([
            'matcher' => 'generated',
            'cache' => $cache,
            'register' => static function (Registrar $registrar): void {
                $registrar->get('/existence/{id}/{name}', [CachedClassHandlerFixture::class, 'handle']);
                $registrar->post('/existence/{id}/{name}', [CachedClassHandlerFixture::class, 'handle']);
            },
        ]);
        $source = file_get_contents($cache);
        if (!is_string($source)) {
            throw new UnexpectedValueException('Expected generated matcher source.');
        }
        expect($source)->not->toContain('$params = ');
        $matcher = GeneratedMatcher::make()->enableCache($cache);
        $matcher->finalize();
        [$route, $params] = $matcher->match('HEAD', 'localhost', '/existence/42/alice');
        expect($route->getPath())->toBe('/existence/{id}/{name}')
            ->and($params)->toBe(['id' => '42', 'name' => 'alice']);
        expect(static fn() => $matcher->match('DELETE', 'localhost', '/existence/42/alice'))
            ->toThrow(MethodNotAllowedException::class);
    } finally {
        RouteCache::clear(['matcher' => 'generated', 'cache' => $cache, 'aggressive' => true]);
    }
});


test('sharded readers keep middleware requirements pinned to their active generation', function (): void {
    $cache = cachedMatcherPath('webrick-generation-pin', 'sharded');
    MiddlewareAliases::register('generation-first', CachedInvokableHandlerFixture::class);
    MiddlewareAliases::register('generation-second', CachedInvokableHandlerFixture::class);

    try {
        $first = CompiledRoute::fromRoute(new Route('GET', '/first', [CachedClassHandlerFixture::class, 'handle']))
            ->withMiddleware(['generation-first']);
        $builder = ShardedMatcher::make()->enableCache($cache)->enableCacheWrite();
        $builder->add($first);
        $builder->finalize();

        $reader = ShardedMatcher::make()->enableCache($cache);
        $reader->finalize();

        $second = CompiledRoute::fromRoute(new Route('GET', '/second', [CachedClassHandlerFixture::class, 'handle']))
            ->withMiddleware(['generation-second']);
        $builder = ShardedMatcher::make()->enableCache($cache)->enableCacheWrite();
        $builder->add($second);
        $builder->finalize();

        $next = ShardedMatcher::make()->enableCache($cache);
        $next->finalize();
        expect($reader->middlewareRequirements())->toBe(['generation-first'])
            ->and($reader->matchCompiled('GET', '*', '/first'))->toBe($first->getIndex())
            ->and($next->middlewareRequirements())->toBe(['generation-second'])
            ->and($next->matchCompiled('GET', '*', '/second'))->toBe($second->getIndex());
    } finally {
        MiddlewareAliases::reset();
        RouteCache::clear(['matcher' => 'sharded', 'cache' => $cache, 'aggressive' => true]);
    }
});
