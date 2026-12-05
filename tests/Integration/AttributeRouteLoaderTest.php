<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Router\Build\RouteCompiler;
use Infocyph\Webrick\Router\Build\RouterArtifactCompiler;
use Infocyph\Webrick\Router\Definition\Attribute\AttributeRouteLoader;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Kernel\CompiledRouterKernel;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Route\Collection;
use Infocyph\Webrick\Tests\Fixture\TestController;
use Infocyph\Webrick\Tests\Fixture\TestMiddleware;
use Psr\Log\NullLogger;

it('discovers routes declared by controller attributes', function (): void {
    $routes = new Collection();
    $registrar = new Registrar($routes);

    AttributeRouteLoader::registerFromDirs(
        $registrar,
        ['Infocyph\\Webrick\\Tests\\Fixture\\' => __DIR__ . '/../Fixtures'],
        AttributeRouteLoader::controllerFileFilter(),
    );

    $route = $routes->findByName('test.hello');

    if ($route === null) {
        throw new RuntimeException('Expected annotated route to be registered.');
    }

    expect($route->getMethod())->toBe('GET')
        ->and($route->getPath())->toBe('/test/hello/{name}');
});

it('preserves middleware separately for repeatable route declarations', function (): void {
    $routes = new Collection();
    AttributeRouteLoader::register(new Registrar($routes), [TestController::class]);
    $protected = $routes->findByName('test.info');
    $public = $routes->findByName('test.info-public');
    if ($protected === null || $public === null) {
        throw new RuntimeException('Expected both repeatable routes.');
    }

    expect($protected->getMiddleware())->toBe([TestMiddleware::class])
        ->and($public->getMiddleware())->toBe([]);
});

it('executes attribute middleware only on its declared route across router modes', function (string $mode, Closure $matcherFactory): void {
    $matcher = $matcherFactory();
    if (!$matcher instanceof MatcherInterface) {
        throw new UnexpectedValueException('Expected matcher.');
    }
    $register = static function (Registrar $registrar): void {
        AttributeRouteLoader::register($registrar, [TestController::class]);
    };
    $builder = ContainerBuilder::create('webrick.attributes.' . bin2hex(random_bytes(6)))
        ->input(Request::class);
    $directory = sys_get_temp_dir() . '/webrick-attributes-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to create attribute fixture.');
    }

    try {
        if ($mode === 'compiled') {
            $build = new RouteCompiler()->compile($register, 'test', 'attribute-parity', preGlobalTags: [], postGlobalTags: []);
            $builder->autowire(TestController::class, TestController::class);
            $builder->autowire(TestMiddleware::class, TestMiddleware::class);
            $builder->compile($directory . '/intermix.php');
            $path = $directory . '/router.php';
            new RouterArtifactCompiler()->compile($build, $path);
            $kernel = CompiledRouterKernel::fromCompiledArtifact(new NullLogger(), $matcher, $builder->production($directory . '/intermix.php'), $path, 'test', 'attribute-parity');
        } else {
            $kernel = RouterKernel::bootWithRegistrar(log: new NullLogger(), matcher: $matcher, register: $register, invoker: $builder->build());
        }

        foreach (['/test/info', '/test/info-public', '/test/info'] as $path) {
            $response = $kernel->handle(Request::fake(uri: $path));
            expect($response->getStatusCode())->toBe(200)
                ->and($response->getHeaderLine('X-Test-Middleware'))->toBe($path === '/test/info' ? 'passed' : '');
        }
    } finally {
        cleanTestCache($directory);
    }
})->with([
    'dynamic fused' => ['dynamic', static fn(): MatcherInterface => FusedMatcher::make()],
    'dynamic sharded' => ['dynamic', static fn(): MatcherInterface => ShardedMatcher::make()],
    'dynamic generated' => ['dynamic', static fn(): MatcherInterface => GeneratedMatcher::make()],
    'compiled fused' => ['compiled', static fn(): MatcherInterface => FusedMatcher::make()],
    'compiled sharded' => ['compiled', static fn(): MatcherInterface => ShardedMatcher::make()],
]);
