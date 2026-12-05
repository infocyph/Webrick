<?php

declare(strict_types=1);

use Infocyph\Webrick\Middleware\CacheValidatorsMiddleware;
use Infocyph\Webrick\Response\Response;

describe('CacheValidatorsMiddleware', function () {
    it('returns not modified when a generated dynamic validator matches', function () {
        $middleware = new CacheValidatorsMiddleware(autoEtagMinSize: 1);
        $body = str_repeat('a', 32);
        $etag = '"' . hash('xxh128', $body) . '"';
        $called = false;

        $response = $middleware(
            mockRequest('GET', '/dynamic', ['If-None-Match' => $etag]),
            static function () use (&$called, $body): Response {
                $called = true;

                return Response::create($body);
            },
        );

        expect($called)->toBeTrue()
            ->and($response->getStatusCode())->toBe(304)
            ->and($response->getHeaderLine('ETag'))->toBe($etag)
            ->and((string) $response->getBody())->toBe('');
    });

    it('preserves selected representation metadata in conditional responses', function (): void {
        $middleware = new CacheValidatorsMiddleware();
        $headers = [
            'ETag' => '"report"',
            'Vary' => 'Accept-Encoding, Origin',
            'Cache-Control' => 'private, max-age=60',
            'Content-Location' => '/report',
            'Expires' => 'Sat, 05 Dec 2026 00:00:00 GMT',
            'Access-Control-Allow-Origin' => 'https://experiment.test',
            'Set-Cookie' => ['sid=one; Secure; HttpOnly', 'theme=dark; Secure'],
            'Content-Encoding' => 'gzip',
            'Content-Length' => '4',
        ];
        $response = $middleware(
            mockRequest('GET', '/report', ['If-None-Match' => '"report"']),
            static fn(): Response => Response::create('data', 200, $headers),
        );

        expect($response->getStatusCode())->toBe(304)
            ->and($response->getHeaderLine('ETag'))->toBe('"report"')
            ->and($response->getHeaderLine('Vary'))->toBe('Accept-Encoding, Origin')
            ->and($response->getHeaderLine('Cache-Control'))->toBe('private, max-age=60')
            ->and($response->getHeaderLine('Content-Location'))->toBe('/report')
            ->and($response->getHeaderLine('Expires'))->toBe('Sat, 05 Dec 2026 00:00:00 GMT')
            ->and($response->getHeaderLine('Access-Control-Allow-Origin'))->toBe('https://experiment.test')
            ->and($response->getHeader('Set-Cookie'))->toBe($headers['Set-Cookie'])
            ->and($response->hasHeader('Content-Length'))->toBeFalse()
            ->and($response->hasHeader('Content-Encoding'))->toBeFalse()
            ->and($response->getStringBody())->toBe('');
    });

    it('does not replace an existing non-success status with a conditional response', function (int $status): void {
        $middleware = new CacheValidatorsMiddleware();
        $original = Response::create('original', $status, ['ETag' => '"report"']);
        $response = $middleware(
            mockRequest('GET', '/report', ['If-None-Match' => '*']),
            static fn(): Response => $original,
        );

        expect($response)->toBe($original);
    })->with([301, 403, 404, 412, 500, 503]);

    it('does not reuse synthetic validators across dynamic representations', function () {
        $middleware = new CacheValidatorsMiddleware(autoEtagMinSize: 1);
        $firstBody = str_repeat('a', 32);
        $secondBody = str_repeat('b', 32);

        $first = $middleware(
            mockRequest('GET', '/dynamic'),
            static fn () => Response::create($firstBody),
        );
        $firstTag = $first->getHeaderLine('ETag');

        $called = false;
        $second = $middleware(
            mockRequest('GET', '/dynamic', ['If-None-Match' => $firstTag]),
            static function () use (&$called, $secondBody): Response {
                $called = true;

                return Response::create($secondBody);
            },
        );

        expect($firstTag)
            ->toBe('"' . hash('xxh128', $firstBody) . '"')
            ->and($called)->toBeTrue()
            ->and($second->getStatusCode())->toBe(200)
            ->and($second->getHeaderLine('ETag'))->toBe('"' . hash('xxh128', $secondBody) . '"');
    });
});
