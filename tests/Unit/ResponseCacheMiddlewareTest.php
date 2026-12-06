<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\Webrick\Middleware\ResponseCacheMiddleware;
use Infocyph\Webrick\Request\Core\Uri;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

test('response cache fails open when its backend cannot read', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $store = $this->createMock(CacheItemPoolInterface::class);
    $store->expects($this->exactly(2))
        ->method('getItem')
        ->willThrowException(new RuntimeException('cache read unavailable'));
    $middleware = new ResponseCacheMiddleware($store);
    $calls = 0;

    $response = $middleware(
        Request::fake(uri: 'http://localhost/cache-read'),
        static function () use (&$calls): Response {
            $calls++;

            return Response::json(['ok' => true]);
        },
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($calls)->toBe(1);
});

test('response cache preserves the response when its backend cannot write', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $item = $this->createMock(CacheItemInterface::class);
    $item->method('isHit')->willReturn(false);
    $item->method('set')->willReturnSelf();
    $item->method('expiresAfter')->willReturnSelf();

    $store = $this->createMock(CacheItemPoolInterface::class);
    $store->expects($this->exactly(2))->method('getItem')->willReturn($item);
    $store->expects($this->once())
        ->method('save')
        ->willThrowException(new RuntimeException('cache write unavailable'));
    $middleware = new ResponseCacheMiddleware($store);

    $response = $middleware(
        Request::fake(uri: 'http://localhost/cache-write'),
        static fn(): Response => Response::json(['ok' => true]),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('{"ok":true}');
});

test('response cache serves a CacheLayer hit without invoking the handler again', function (): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-response-hit'));
    $request = Request::fake(uri: 'http://localhost/cache-hit');
    $calls = 0;
    $next = static function () use (&$calls): Response {
        $calls++;

        return Response::json(['call' => $calls]);
    };

    $first = $middleware($request, $next);
    $second = $middleware($request, $next);

    expect((string) $first->getBody())->toBe('{"call":1}')
        ->and((string) $second->getBody())->toBe('{"call":1}')
        ->and($calls)->toBe(1);
});

test('response cache never shares requests carrying credentials or cookies', function (string $header): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-private-' . strtolower($header)));
    $request = Request::fake(uri: 'http://localhost/private')->withHeader($header, 'secret');
    $calls = 0;
    $next = static function () use (&$calls): Response {
        return Response::json(['call' => ++$calls]);
    };

    $middleware($request, $next);
    $middleware($request, $next);

    expect($calls)->toBe(2);
})->with(['Authorization', 'Cookie']);

test('response cache rejects unsafe response privacy signals', function (Response $response): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-response-privacy-' . bin2hex(random_bytes(4))));
    $request = Request::fake(uri: 'http://localhost/privacy');
    $calls = 0;
    $next = static function () use (&$calls, $response): Response {
        ++$calls;

        return $response;
    };

    $middleware($request, $next);
    $middleware($request, $next);

    expect($calls)->toBe(2);
})->with([
    'private' => Response::json(['ok' => true])->withHeader('Cache-Control', 'private'),
    'no-store' => Response::json(['ok' => true])->withHeader('Cache-Control', 'no-store'),
    'set-cookie' => Response::json(['ok' => true])->withAddedHeader('Set-Cookie', 'session=secret'),
    'vary authorization' => Response::json(['ok' => true])->withHeader('Vary', 'Authorization'),
    'vary cookie' => Response::json(['ok' => true])->withHeader('Vary', 'Cookie'),
    'unkeyed vary' => Response::json(['ok' => true])->withHeader('Vary', 'X-Tenant'),
    'vary wildcard' => Response::json(['ok' => true])->withHeader('Vary', '*'),
]);

test('response cache isolates exact query host port and negotiated variants', function (): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-response-variants'));
    $calls = 0;
    $next = static function () use (&$calls): Response {
        return Response::json(['call' => ++$calls]);
    };

    $first = $middleware(Request::fake(uri: 'https://example.test/items?b=2&a=1'), $next);
    $sameValuesDifferentOrder = $middleware(Request::fake(uri: 'https://example.test/items?a=1&b=2'), $next);
    $otherPort = $middleware(Request::fake(uri: 'https://example.test:8443/items?a=1&b=2'), $next);
    $otherQuery = $middleware(Request::fake(uri: 'https://example.test/items?a=2&b=2'), $next);
    $otherAccept = $middleware(
        Request::fake(uri: 'https://example.test/items?a=1&b=2')->withHeader('Accept', 'text/plain'),
        $next,
    );

    expect((string) $first->getBody())->toBe('{"call":1}')
        ->and((string) $sameValuesDifferentOrder->getBody())->toBe('{"call":2}')
        ->and((string) $otherPort->getBody())->toBe('{"call":3}')
        ->and((string) $otherQuery->getBody())->toBe('{"call":4}')
        ->and((string) $otherAccept->getBody())->toBe('{"call":5}')
        ->and($calls)->toBe(5);
});

test('response cache never aliases distinct raw query strings', function (string $firstQuery, string $secondQuery): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-query-' . bin2hex(random_bytes(4))));
    $calls = 0;
    $next = static function (Request $request) use (&$calls): Response {
        ++$calls;

        return Response::json([
            'call' => $calls,
            'query' => $request->getQueryParams(),
        ]);
    };

    $first = new Request('GET', new Uri('https://example.test/items?' . $firstQuery));
    $second = new Request('GET', new Uri('https://example.test/items?' . $secondQuery));

    $middleware($first, $next);
    $middleware($second, $next);

    expect($calls)->toBe(2);
})->with([
    'plus versus encoded plus' => ['q=a+b', 'q=a%2Bb'],
    'semicolon versus ampersand' => ['a=1;b=2', 'a=1&b=2'],
    'scalar and array overwrite order' => ['a=1&a[]=2', 'a[]=2&a=1'],
    'duplicate versus final scalar' => ['a=1&a=2', 'a=2'],
    'encoded delimiter versus delimiter' => ['a=%26b', 'a=&b'],
    'same pairs in different order' => ['a=1&b=2', 'b=2&a=1'],
]);

test('response cache separates negotiation attributes containing binary separators', function (): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-response-binary-key'));
    $request = Request::fake(uri: 'https://example.test/variant');
    $first = $request->withAttribute('negotiated.type', "a\0b")->withAttribute('negotiated.charset', 'c');
    $second = $request->withAttribute('negotiated.type', 'a')->withAttribute('negotiated.charset', "b\0c");
    $calls = 0;
    $next = static function () use (&$calls): Response {
        return Response::json(['call' => ++$calls]);
    };

    expect($middleware($first, $next)->getStringBody())->toBe('{"call":1}')
        ->and($middleware($second, $next)->getStringBody())->toBe('{"call":2}')
        ->and($middleware($first, $next)->getStringBody())->toBe('{"call":1}')
        ->and($middleware($second, $next)->getStringBody())->toBe('{"call":2}')
        ->and($calls)->toBe(2);
});

test('response cache keys are versioned bounded PSR-6 keys', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $item = $this->createMock(CacheItemInterface::class);
    $item->method('isHit')->willReturn(false);
    $item->method('set')->willReturnSelf();
    $item->method('expiresAfter')->willReturnSelf();

    $store = $this->createMock(CacheItemPoolInterface::class);
    $store->expects($this->exactly(2))
        ->method('getItem')
        ->with($this->callback(static fn(string $key): bool => str_starts_with($key, 'webrick.hr.v6.')
            && strlen($key) <= 64))
        ->willReturn($item);
    $store->expects($this->once())->method('save')->willReturn(true);

    $middleware = new ResponseCacheMiddleware($store);
    $middleware(
        Request::fake(uri: 'https://example.test/cache-key'),
        static fn(): Response => Response::json(['ok' => true]),
    );
});

test('response cache reuses GET representation for HEAD without executing the handler again', function (): void {
    $middleware = new ResponseCacheMiddleware(Cache::memory('webrick-head-get'));
    $calls = 0;
    $next = static function (Request $request) use (&$calls): Response {
        ++$calls;

        return Response::create('get-handler')
            ->withHeader('X-Handler-Method', $request->getMethod());
    };

    $get = $middleware(Request::fake(method: 'GET', uri: 'https://example.test/resource'), $next);
    $head = $middleware(Request::fake(method: 'HEAD', uri: 'https://example.test/resource'), $next);
    $getHit = $middleware(Request::fake(method: 'GET', uri: 'https://example.test/resource'), $next);

    expect($get->getHeaderLine('X-Handler-Method'))->toBe('GET')
        ->and($head->getHeaderLine('X-Handler-Method'))->toBe('GET')
        ->and((string) $head->getBody())->toBe('')
        ->and($head->getHeaderLine('Content-Length'))->toBe((string) strlen('get-handler'))
        ->and($getHit->getHeaderLine('X-Handler-Method'))->toBe('GET')
        ->and($calls)->toBe(1);
});
