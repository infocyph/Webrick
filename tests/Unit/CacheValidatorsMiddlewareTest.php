<?php

declare(strict_types=1);

use Infocyph\Webrick\Middleware\CacheValidatorsMiddleware;
use Infocyph\Webrick\Middleware\CompressionMiddleware;
use Infocyph\Webrick\Request\Request;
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

    it('revalidates the selected encoded representation without losing Vary', function (): void {
        $validator = new CacheValidatorsMiddleware();
        $compress = new CompressionMiddleware(minBytes: 1, prefOrder: ['gzip'], etagMode: CompressionMiddleware::ETAG_STRONG_RECOMP);
        $body = str_repeat('report-line', 128);
        $handler = static fn(): Response => Response::create($body, 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'public, max-age=60']);
        $pipeline = static fn(Request $request): Response => $validator($request, static fn(Request $current): Response => $compress($current, $handler));
        $identity = $pipeline(mockRequest('GET', '/report', ['Accept-Encoding' => 'identity']));
        $encoded = $pipeline(mockRequest('GET', '/report', ['Accept-Encoding' => 'gzip']));
        $tag = $encoded->getHeaderLine('ETag');
        $cached = $pipeline(mockRequest('GET', '/report', ['Accept-Encoding' => 'gzip', 'If-None-Match' => $tag]));

        expect($tag)->not->toBe('')
            ->and($cached->getStatusCode())->toBe(304)
            ->and($cached->getHeaderLine('ETag'))->toBe($tag)
            ->and($cached->getHeaderLine('Vary'))->toBe('Accept-Encoding')
            ->and($cached->getHeaderLine('Cache-Control'))->toBe('public, max-age=60')
            ->and($cached->getStringBody())->toBe('');
        if (function_exists('gzencode') && function_exists('gzdecode')) {
            expect($encoded->getHeaderLine('Content-Encoding'))->toBe('gzip')
                ->and(gzdecode((string) $encoded->getBody()))->toBe($body)
                ->and($tag)->not->toBe($identity->getHeaderLine('ETag'));
        } else {
            expect($encoded->getHeaderLine('Content-Encoding'))->toBe('')
                ->and($encoded->getStringBody())->toBe($body);
        }
    });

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
