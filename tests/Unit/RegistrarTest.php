<?php

declare(strict_types=1);

use Infocyph\Webrick\Interfaces\RouteInterface;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Facade\Router as RouterFacade;
use Infocyph\Webrick\Router\Dispatch\MiddlewareAliases;
use Infocyph\Webrick\Router\Route\Collection;

describe('Registrar', function () {
    beforeEach(function () {
        $this->routes = new Collection();
        $this->registrar = new Registrar(
            routes: $this->routes,
            autoSlashRedirect: false,
            exposeUrlServices: false,
        );
    });

    it('registers GET routes', function () {
        $this->registrar->get('/users', fn() => Response::json([]), 'users.index');

        $route = $this->routes->findByName('users.index') ?? throw new LogicException('Expected the users.index route to be registered.');

        expect($route)->not->toBeNull();
        expect($route->getMethod())->toBe('GET')
            ->and($route->getPath())->toBe('/users')
            ->and($route->getName())->toBe('users.index');
    });

    it('registers POST routes', function () {
        $this->registrar->post('/users', fn() => Response::json([]), 'users.store');

        $route = $this->routes->findByName('users.store');
        if (!$route instanceof RouteInterface) {
            throw new LogicException('Expected the users.store route to be registered.');
        }

        expect($route->getMethod())->toBe('POST');
    });

    it('registers routes with middleware', function () {
        $this->registrar->get('/admin', fn() => 'admin', [
            'middleware' => ['AuthMiddleware'],
        ]);

        $routes = $this->routes->all();
        expect($routes[0]->getMiddlewares())->toBe(['AuthMiddleware']);
    });

    it('defers middleware alias factories until dispatch', function () {
        $resolved = 0;
        MiddlewareAliases::reset();
        MiddlewareAliases::register('expensive', static function () use (&$resolved): Closure {
            $resolved++;

            return static fn(Request $request, Closure $next): mixed => $next($request);
        });

        $this->registrar->get('/lazy', fn() => 'lazy', [
            'middleware' => ['expensive:one'],
        ]);

        expect($resolved)->toBe(0)
            ->and($this->routes->all()[0]->getMiddlewares())->toBe(['expensive:one']);

        MiddlewareAliases::reset();
    });

    it('registers resource routes', function () {
        $this->registrar->resource('posts', '/posts', 'PostController');

        $index = $this->routes->findByName('posts.index');
        $create = $this->routes->findByName('posts.create');
        $store = $this->routes->findByName('posts.store');
        $show = $this->routes->findByName('posts.show');
        $edit = $this->routes->findByName('posts.edit');
        $update = $this->routes->findByName('posts.update');
        $destroy = $this->routes->findByName('posts.destroy');

        if (!$index instanceof RouteInterface || !$store instanceof RouteInterface
            || !$update instanceof RouteInterface || !$destroy instanceof RouteInterface) {
            throw new LogicException('Expected all resource route methods to be registered.');
        }

        expect($index)->not
            ->toBeNull()
            ->and($create)->not
            ->toBeNull()
            ->and($store)->not
            ->toBeNull()
            ->and($show)->not
            ->toBeNull()
            ->and($edit)->not
            ->toBeNull()
            ->and($update)->not
            ->toBeNull()
            ->and($destroy)->not
            ->toBeNull();

        expect($index->getMethod())->toBe('GET')
            ->and($store->getMethod())->toBe('POST')
            ->and($update->getMethod())->toBe('PUT')
            ->and($destroy->getMethod())->toBe('DELETE');
    });

    it('handles route groups', function () {
        $this->registrar->group(
            prefix: '/api',
            namePrefix: 'api.',
            callback: function (Registrar $r) {
                $r->get('/users', fn() => 'users', 'users');
            },
        );

        $route = $this->routes->findByName('api.users') ?? throw new LogicException('Expected the api.users route to be registered.');

        expect($route)->not->toBeNull();
        expect($route->getPath())->toBe('/api/users')
            ->and($route->getName())->toBe('api.users');
    });

    it('does not assign the group name prefix to unnamed routes', function () {
        $this->registrar->group(prefix: '/api', namePrefix: 'api.', callback: static function (Registrar $r): void {
            $r->get('/one', static fn(): string => 'one');
            $r->get('/two', static fn(): string => 'two');
            $r->get('/named', static fn(): string => 'named', 'named');
        });

        $routes = $this->routes->all();
        expect($routes[0]->getName())->toBeNull()
            ->and($routes[1]->getName())->toBeNull()
            ->and($this->routes->findByName('api.named'))->toBe($routes[2])
            ->and($this->routes->findByName('api.'))->toBeNull();
    });

    it('handles nested groups', function () {
        $this->registrar->group(
            prefix: '/admin',
            namePrefix: 'admin.',
            callback: function (Registrar $r) {
                $r->group(
                    prefix: '/users',
                    namePrefix: 'users.',
                    callback: function (Registrar $r2) {
                        $r2->get('/', fn() => 'list', 'index');
                    },
                );
            },
        );

        $route = $this->routes->findByName('admin.users.index') ?? throw new LogicException('Expected the admin.users.index route to be registered.');

        expect($route)->not->toBeNull();
        // Accept with or without trailing slash
        $path = $route->getPath();
        expect(in_array($path, ['/admin/users', '/admin/users/'], true))
            ->toBeTrue()
            ->and($route->getName())->toBe('admin.users.index');
    });

    it('applies group middleware', function () {
        $this->registrar->group(
            prefix: '/api',
            middleware: ['ApiMiddleware'],
            callback: function (Registrar $r) {
                $r->get('/test', fn() => 'test');
            },
        );

        $routes = $this->routes->all();
        expect($routes[0]->getMiddlewares())->toContain('ApiMiddleware');
    });
});

test('router facade public verb dispatch uses the registrar fallback', function (): void {
    $routes = new Collection();
    $registrar = new Registrar(
        routes: $routes,
        autoSlashRedirect: false,
        exposeUrlServices: false,
    );
    RouterFacade::setInstance($registrar);

    try {
        $route = RouterFacade::get('/facade', static fn(): string => 'ok', 'facade.route');

        expect($route->getPath())->toBe('/facade')
            ->and($route->getMethod())->toBe('GET')
            ->and($routes->findByName('facade.route'))->toBe($route);
    } finally {
        RouterFacade::reset();
    }
});
