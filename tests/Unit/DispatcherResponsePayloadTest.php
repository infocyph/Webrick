<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Dispatch\RouteArgumentBinder;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Psr\Log\NullLogger;

/**
 * @param list<callable> $middleware
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 */
function dispatchResponsePayloadForTest(mixed $payload, array $middleware = []): Response
{
    $kernel = RouterKernel::bootWithRegistrar(
        log: new NullLogger,
        matcher: FusedMatcher::make(),
        register: static function (Registrar $registrar) use ($middleware, $payload): void {
            $registrar->get('/payload', static fn(): mixed => $payload, ['middleware' => $middleware]);
        },
        invoker: ContainerBuilder::create('webrick.tests.dispatcher-payload')->input(Request::class)->build(),
    );

    return $kernel->handle(mockRequest('GET', '/payload'));
}

test('fast dispatch preserves route handler array payloads', function (): void {
    foreach ([
        'empty array' => [[], '[]'],
        'flat list' => [[1, 2, 3], '[1,2,3]'],
        'list of records' => [[['id' => 1], ['id' => 2]], '[{"id":1},{"id":2}]'],
        'associative array with a nested list' => [['ok' => true, 'data' => [1, 2]], '{"ok":true,"data":[1,2]}'],
        'sparse numeric array' => [[2 => 'a', 5 => 'b'], '{"2":"a","5":"b"}'],
        'mixed nested arrays' => [[
            'records' => [['id' => 1], 2],
            'flags' => [true, false],
        ], '{"records":[{"id":1},2],"flags":[true,false]}'],
    ] as [$payload, $expected]) {
        $response = dispatchResponsePayloadForTest($payload);

        expect((string) $response->getBody())->toBe($expected);
    }
});

test('middleware terminal preserves route handler array payloads', function (): void {
    $middleware = [
        static function (Request $request, Closure $next): Response {
            $response = $next($request);
            if (!$response instanceof Response) {
                throw new UnexpectedValueException('Dispatcher middleware must receive a Response.');
            }

            return $response;
        },
    ];

    foreach ([
        [1, 2, 3],
        [['id' => 1], ['id' => 2]],
        ['ok' => true, 'data' => [1, 2]],
        [2 => 'a', 5 => 'b'],
    ] as $payload) {
        $response = dispatchResponsePayloadForTest($payload, $middleware);

        expect((string) $response->getBody())->toBe(json_encode($payload, JSON_THROW_ON_ERROR));
    }
});

test('dispatcher preserves existing non-array route result behavior', function (): void {
    $jsonSerializable = new class implements JsonSerializable {
        #[\Override]
        public function jsonSerialize(): mixed
        {
            return ['serialized' => true];
        }
    };

    foreach ([
        [null, 'null'],
        [true, 'true'],
        [42, '42'],
        [1.5, '1.5'],
        ['text', '"text"'],
        [$jsonSerializable, '{"serialized":true}'],
    ] as [$payload, $expected]) {
        $response = dispatchResponsePayloadForTest($payload);

        expect((string) $response->getBody())->toBe($expected);
    }

    $response = dispatchResponsePayloadForTest(Response::plaintext('already a response', 202));

    expect($response->getStatusCode())->toBe(202)
        ->and((string) $response->getBody())->toBe('already a response');
});

test('dynamic dispatch preserves request injection and integer route binding', function (): void {
    $kernel = RouterKernel::bootWithRegistrar(
        log: new NullLogger,
        matcher: FusedMatcher::make(),
        register: static function (Registrar $registrar): void {
            $registrar->get('/static', static fn(Request $request): Response => Response::plaintext($request->getUri()->getPath(), 200));
            $registrar->get('/item/{id:int}', static fn(int $id): Response => Response::plaintext((string) $id, 200));
        },
        invoker: ContainerBuilder::create('webrick.tests.dispatcher-binding')->input(Request::class)->build(),
    );

    expect($kernel->handle(mockRequest('GET', '/static'))->getStringBody())->toBe('/static')
        ->and($kernel->handle(mockRequest('GET', '/item/0042'))->getStringBody())->toBe('42')
        ->and($kernel->handle(mockRequest('GET', '/item/' . PHP_INT_MAX))->getStringBody())->toBe((string) PHP_INT_MAX)
        ->and($kernel->handle(mockRequest('GET', '/item/' . PHP_INT_MAX . '0'))->getStatusCode())->toBe(400)
        ->and($kernel->handle(mockRequest('GET', '/static'))->getStringBody())->toBe('/static');
});

test('route argument binding preserves non-string injection and absent arguments', function (): void {
    $request = mockRequest('GET', '/binding');
    $arguments = ['id' => '0042', 'request' => $request, 'count' => 7, 'label' => '0009'];

    expect(RouteArgumentBinder::bind($arguments, ['id', 'request', 'count', 'missing']))
        ->toBe(['id' => 42, 'request' => $request, 'count' => 7, 'label' => '0009']);
});


test('compiled middleware retains request-local arguments across repeated dispatch', function (): void {
    $kernel = RouterKernel::bootWithRegistrar(
        log: new NullLogger,
        matcher: FusedMatcher::make(),
        register: static function (Registrar $registrar): void {
            $registrar->get('/direct/{id}', static fn(string $id): Response => Response::plaintext($id), [
                'middleware' => [static function (Request $request, Closure $next): Response {
                    $response = $next($request);
                    if (!$response instanceof Response) {
                        throw new UnexpectedValueException('Expected a compiled middleware Response.');
                    }

                    return $response->withHeader('X-Request-Path', $request->getUri()->getPath());
                }],
            ]);
        },
        invoker: ContainerBuilder::create('webrick.tests.dispatcher-native-middleware')->input(Request::class)->build(),
    );
    foreach (['first', 'second'] as $id) {
        $response = $kernel->handle(mockRequest('GET', '/direct/' . $id));
        expect($response->getStringBody())->toBe($id)
            ->and($response->getHeaderLine('X-Request-Path'))->toBe('/direct/' . $id);
    }
});
