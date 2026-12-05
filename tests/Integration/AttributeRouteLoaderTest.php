<?php

declare(strict_types=1);

use Infocyph\Webrick\Router\Definition\Attribute\AttributeRouteLoader;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Route\Collection;
use Infocyph\Webrick\Tests\Fixture\TestController;
use Infocyph\Webrick\Tests\Fixture\TestMiddleware;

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
