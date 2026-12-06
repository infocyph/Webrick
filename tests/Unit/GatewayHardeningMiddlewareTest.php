<?php

declare(strict_types=1);

use Infocyph\Webrick\Exceptions\HttpException;
use Infocyph\Webrick\Middleware\GatewayHardeningMiddleware;
use Infocyph\Webrick\Request\Core\Uri;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

/**
 * @param array<string, mixed> $server
 * @throws \InvalidArgumentException
 */
function gatewayRequest(array $server, string $uri = 'http://origin.example/resource'): Request
{
    return new Request('GET', new Uri($uri), $server);
}

test('gateway ignores forwarded context from an untrusted peer', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['origin.example'],
        enforceHttps: false,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '203.0.113.20',
        'HTTP_HOST' => 'origin.example',
        'SERVER_PORT' => '80',
        'REQUEST_URI' => '/resource',
        'HTTP_X_FORWARDED_FOR' => '8.8.8.8',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'attacker.example',
    ]);

    $response = $gateway($request, static function (Request $normalized): Response {
        expect($normalized->getUri()->getScheme())->toBe('http')
            ->and($normalized->getUri()->getHost())->toBe('origin.example')
            ->and($normalized->getAttribute('client_ip'))->toBe('203.0.113.20')
            ->and($normalized->getAttribute('is_trusted_proxy'))->toBeFalse();

        return Response::json(['ok' => true]);
    });

    expect($response->getStatusCode())->toBe(200);
});

test('gateway normalizes trusted proxy context before security checks', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['public.example'],
        enforceHttps: true,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '10.0.0.9',
        'HTTP_HOST' => 'internal.example:8080',
        'SERVER_PORT' => '8080',
        'REQUEST_URI' => '/resource?x=1',
        'HTTP_X_FORWARDED_FOR' => '8.8.8.8, 10.0.0.8',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'public.example',
        'HTTP_X_FORWARDED_PORT' => '443',
    ]);

    $response = $gateway($request, static function (Request $normalized): Response {
        expect((string) $normalized->getUri())->toBe('https://public.example/resource?x=1')
            ->and($normalized->getAttribute('client_ip'))->toBe('8.8.8.8')
            ->and($normalized->getAttribute('peer_ip'))->toBe('10.0.0.9')
            ->and($normalized->getAttribute('is_trusted_proxy'))->toBeTrue()
            ->and($normalized->getAttribute('effective_scheme'))->toBe('https')
            ->and($normalized->getAttribute('effective_host'))->toBe('public.example')
            ->and($normalized->getAttribute('effective_port'))->toBeNull();

        return Response::json(['ok' => true]);
    });

    expect($response->getStatusCode())->toBe(200);
});

test('gateway resolves an IPv6 client through an IPv6 trusted proxy', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['2001:db8:feed::/48'],
        trustedHosts: ['origin.example'],
        enforceHttps: false,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '2001:db8:feed:1::9',
        'HTTP_HOST' => 'origin.example',
        'SERVER_PORT' => '80',
        'REQUEST_URI' => '/resource',
        'HTTP_FORWARDED' => 'for="[2001:db8:abcd::42]"',
    ]);

    $response = $gateway($request, static function (Request $normalized): Response {
        expect($normalized->getAttribute('client_ip'))->toBe('2001:db8:abcd::42')
            ->and($normalized->getAttribute('peer_ip'))->toBe('2001:db8:feed:1::9')
            ->and($normalized->getAttribute('is_trusted_proxy'))->toBeTrue();

        return Response::json(['ok' => true]);
    });

    expect($response->getStatusCode())->toBe(200);
});

test('gateway keeps proxy policies isolated between instances', function (): void {
    $trusting = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['public.example'],
        enforceHttps: false,
    );
    $strict = new GatewayHardeningMiddleware(
        trustedProxyCidrs: [],
        trustedHosts: ['origin.example'],
        enforceHttps: false,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '10.0.0.9',
        'HTTP_HOST' => 'origin.example',
        'SERVER_PORT' => '80',
        'REQUEST_URI' => '/',
        'HTTP_X_FORWARDED_HOST' => 'public.example',
    ]);

    $trusting($request, static fn(Request $r): Response => Response::json(['host' => $r->getUri()->getHost()]));
    $response = $strict($request, static function (Request $normalized): Response {
        expect($normalized->getUri()->getHost())->toBe('origin.example');

        return Response::json(['ok' => true]);
    });

    expect($response->getStatusCode())->toBe(200);
});

test('gateway preserves intentional host and port semantics', function (array $server, string $expected): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['*'],
        enforceHttps: false,
    );

    $validatedServer = [];
    foreach ($server as $key => $value) {
        if (!is_string($key) || !is_string($value)) {
            throw new UnexpectedValueException('Gateway fixture server entries must be strings.');
        }
        $validatedServer[$key] = $value;
    }
    $gateway(gatewayRequest($validatedServer), static function (Request $normalized) use ($expected): Response {
        expect((string) $normalized->getUri())->toBe($expected);

        return Response::json(['ok' => true]);
    });
})->with([
    'http default port' => [[
        'REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'public.example', 'SERVER_PORT' => '80',
        'REQUEST_URI' => '/', 'HTTP_X_FORWARDED_PROTO' => 'http', 'HTTP_X_FORWARDED_PORT' => '80',
    ], 'http://public.example/'],
    'https default port' => [[
        'REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'public.example', 'SERVER_PORT' => '80',
        'REQUEST_URI' => '/', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_PORT' => '443',
    ], 'https://public.example/'],
    'custom port' => [[
        'REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'internal.example', 'SERVER_PORT' => '80',
        'REQUEST_URI' => '/', 'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'public.example:8443',
    ], 'https://public.example:8443/'],
    'IPv6 host' => [[
        'REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'internal.example', 'SERVER_PORT' => '80',
        'REQUEST_URI' => '/', 'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => '[2001:db8::1]:8443',
    ], 'https://[2001:db8::1]:8443/'],
    'first forwarded host is authoritative' => [[
        'REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'internal.example', 'SERVER_PORT' => '80',
        'REQUEST_URI' => '/', 'HTTP_X_FORWARDED_HOST' => 'public.example, ignored.example',
    ], 'http://public.example/'],
    'standard Forwarded takes precedence' => [[
        'REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'internal.example', 'SERVER_PORT' => '80',
        'REQUEST_URI' => '/', 'HTTP_FORWARDED' => 'host=standard.example;proto=https',
        'HTTP_X_FORWARDED_HOST' => 'legacy.example',
    ], 'https://standard.example/'],
]);

test('gateway rejects a forwarded host that violates its allow-list', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['public.example'],
        enforceHttps: false,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '10.0.0.2',
        'HTTP_HOST' => 'internal.example',
        'SERVER_PORT' => '80',
        'REQUEST_URI' => '/',
        'HTTP_X_FORWARDED_HOST' => 'evil.example',
    ]);

    expect(fn() => $gateway($request, static fn(): Response => Response::json([])))
        ->toThrow(HttpException::class, 'Untrusted Host header');
});

test('gateway treats non-wildcard allow-list characters literally', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['public[.]example'],
        enforceHttps: false,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '10.0.0.2',
        'HTTP_HOST' => 'internal.example',
        'SERVER_PORT' => '80',
        'REQUEST_URI' => '/',
        'HTTP_X_FORWARDED_HOST' => 'public.example',
    ]);

    expect(fn() => $gateway($request, static fn(): Response => Response::json([])))
        ->toThrow(HttpException::class, 'Untrusted Host header');
});

test('gateway rejects malformed forwarded hosts', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['10.0.0.0/8'],
        trustedHosts: ['*'],
        enforceHttps: false,
    );
    $request = gatewayRequest([
        'REMOTE_ADDR' => '10.0.0.2',
        'HTTP_HOST' => 'internal.example',
        'SERVER_PORT' => '80',
        'REQUEST_URI' => '/',
        'HTTP_X_FORWARDED_HOST' => 'bad host',
    ]);

    expect(fn() => $gateway($request, static fn(): Response => Response::json([])))
        ->toThrow(InvalidArgumentException::class);
});

test('gateway rejects ambiguous or malformed redirect targets', function (string $location): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedHosts: ['origin.example'],
        enforceHttps: false,
    );

    expect(fn() => $gateway(
        Request::fake(uri: 'https://origin.example/'),
        static fn(): Response => new Response(302, '', ['Location' => $location]),
    ))->toThrow(HttpException::class);
})->with([
    'backslash-relative authority' => ['/\\evil.example/path'],
    'backslash authority' => ['\\\\evil.example/path'],
    'backslash absolute' => ['https:\\evil.example/path'],
    'mixed slash authority' => ['//\\evil.example/path'],
    'absolute target without host' => ['https:evil.example/path'],
    'network target without host' => ['///evil.example/path'],
    'userinfo' => ['https://user:pass@origin.example/path'],
    'invalid port' => ['https://origin.example:70000/path'],
    'broken IPv6 authority' => ['https://[2001:db8::1/path'],
]);

test('gateway preserves safe relative same-host and allowed redirect targets', function (string $location): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedHosts: ['origin.example'],
        enforceHttps: false,
    );

    $response = $gateway(
        Request::fake(uri: 'https://origin.example/'),
        static fn(): Response => new Response(302, '', ['Location' => $location]),
    );

    expect($response->getHeaderLine('Location'))->toBe($location);
})->with([
    'absolute path' => ['/local/path'],
    'relative path' => ['local/path'],
    'query reference' => ['?page=2'],
    'fragment reference' => ['#section'],
    'same host absolute' => ['https://origin.example/path'],
    'same host network path' => ['//origin.example/path'],
]);

test('gateway extracts opt-in JA4 and ASN only from a CIDR-trusted peer', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['127.0.0.1/32'],
        trustedClientIpHeaders: ['X-Verified-Client-IP'],
        trustedJa4Header: 'X-Verified-JA4',
        trustedAsnHeader: 'X-Verified-ASN',
        enforceHttps: false,
    );

    $headers = [
        'X-Verified-Client-IP' => '203.0.113.42',
        'X-Verified-JA4' => 't13d1516h2_8daaf6152771_e5627efa2ab1',
        'X-Verified-ASN' => 'AS13335',
    ];

    $gateway(
        new Request('GET', new Uri('http://origin.example/resource'),
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'origin.example'], $headers),
        static function (Request $request): Response {
            expect($request->getAttribute('client_ip'))->toBe('203.0.113.42')
                ->and($request->getAttribute('is_trusted_proxy'))->toBeTrue()
                ->and($request->getAttribute('risk_verified_ja4'))->toBe('t13d1516h2_8daaf6152771_e5627efa2ab1')
                ->and($request->getAttribute('risk_verified_asn'))->toBe(13335);

            return Response::plaintext('ok');
        },
    );

    $gateway(
        new Request('GET', new Uri('http://origin.example/resource'),
            ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'origin.example'], $headers),
        static function (Request $request): Response {
            expect($request->getAttribute('client_ip'))->toBe('203.0.113.9')
                ->and($request->getAttribute('is_trusted_proxy'))->toBeFalse()
                ->and($request->getAttribute('risk_verified_ja4'))->toBeNull()
                ->and($request->getAttribute('risk_verified_asn'))->toBeNull();

            return Response::plaintext('ok');
        },
    );
});

test('gateway does not activate risk signal extraction without explicit opt in', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['127.0.0.1/32'],
        enforceHttps: false,
    );
    $gateway(
        gatewayRequest(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'origin.example'])
            ->withHeader('X-Verified-JA4', 't13d1516h2_8daaf6152771_e5627efa2ab1'),
        static function (Request $request): Response {
            expect($request->getAttribute('risk_verified_ja4'))->toBeNull()
                ->and($request->getAttribute('risk_verified_asn'))->toBeNull();

            return Response::plaintext('ok');
        },
    );
});

test('gateway rejects malformed trusted risk signals before the handler', function (array $headers): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedProxyCidrs: ['127.0.0.1/32'],
        trustedJa4Header: 'X-Verified-JA4',
        trustedAsnHeader: 'X-Verified-ASN',
        enforceHttps: false,
    );
    $calls = 0;

    expect(fn() => $gateway(
        new Request('GET', new Uri('http://origin.example/resource'),
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'origin.example'], $headers),
        static function () use (&$calls): Response {
            ++$calls;

            return Response::plaintext('unreachable');
        },
    ))->toThrow(HttpException::class);
    expect($calls)->toBe(0);
})->with([
    'duplicate fingerprint header' => [['X-Verified-JA4' => ['t13d1516h2_8daaf6152771_e5627efa2ab1', 't13d1516h2_8daaf6152771_e5627efa2ab1']]],
    'comma injected fingerprint' => [['X-Verified-JA4' => 't13d1516h2_8daaf6152771_e5627efa2ab1,malicious']],
    'invalid fingerprint' => [['X-Verified-JA4' => '<script>']],
    'overlong fingerprint' => [['X-Verified-JA4' => str_repeat('a', 129)]],
    'invalid ASN' => [['X-Verified-ASN' => 'AS-13335']],
    'oversized ASN' => [['X-Verified-ASN' => '4294967296']],
    'duplicate ASN' => [['X-Verified-ASN' => ['AS13335', 'AS13336']]],
    'noncanonical ASN' => [['X-Verified-ASN' => '013335']],
]);

test('gateway rejects untrusted risk header configuration at startup', function (): void {
    expect(fn(): GatewayHardeningMiddleware => new GatewayHardeningMiddleware(
        trustedJa4Header: "X-JA4\r\nInjected: 1",
    ))->toThrow(InvalidArgumentException::class);
    expect(fn(): GatewayHardeningMiddleware => new GatewayHardeningMiddleware(
        trustedAsnHeader: '',
    ))->toThrow(InvalidArgumentException::class);
});


test('gateway rejects multiple Location field values instead of validating a joined string', function (): void {
    $gateway = new GatewayHardeningMiddleware(
        trustedHosts: ['origin.example'],
        enforceHttps: false,
    );

    expect(fn() => $gateway(
        Request::fake(uri: 'https://origin.example/'),
        static fn(): Response => new Response(302, '', ['Location' => ['/local', 'https://evil.example/']]),
    ))->toThrow(HttpException::class, 'Ambiguous redirect target');
});
