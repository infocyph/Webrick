<?php

declare(strict_types=1);

use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Runtime\RoutingInput;
use Infocyph\Webrick\Runtime\Http\RoadRunnerRuntimeAdapter;
use Infocyph\Webrick\Runtime\Http\RuntimeCapabilities;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestContext;
use Infocyph\Webrick\Runtime\Http\SapiRuntimeAdapter;
use Infocyph\Webrick\Runtime\Http\SwooleRuntimeAdapter;

/**
 * @throws \InvalidArgumentException
 */
function runtime_adapter_context(string $method = 'GET'): RuntimeRequestContext
{
    return new RuntimeRequestContext(
        new RoutingInput($method, '/runtime'),
        static fn(): Request => Request::fake(method: $method, uri: '/runtime'),
        new RuntimeCapabilities('test', persistent: true),
    );
}

test('existing runtime adapters retain their capability contracts', function (): void {
    $sapi = SapiRuntimeAdapter::current(transportCompression: true, transportRequestLimits: true)->capabilities();
    $swoole = SwooleRuntimeAdapter::swoole(true, true)->capabilities();
    $openSwoole = SwooleRuntimeAdapter::openSwoole(true, true)->capabilities();
    $roadRunnerAdapter = new RoadRunnerRuntimeAdapter(
        static function (int $status, string|\Generator $body, array $headers, bool $final): void {
            unset($status, $body, $headers, $final);
        },
        sendfileMiddleware: true,
        transportCompression: true,
        transportRequestLimits: true,
    );
    $roadRunner = $roadRunnerAdapter->capabilities();

    expect($sapi->concurrent)->toBeFalse()
        ->and($sapi->nativeStreaming)->toBeTrue()
        ->and($sapi->nativeFile)->toBeFalse()
        ->and($sapi->transportCompression)->toBeTrue()
        ->and($sapi->transportRequestLimits)->toBeTrue()
        ->and($swoole->name)->toBe('swoole')
        ->and($swoole->persistent)->toBeTrue()
        ->and($swoole->concurrent)->toBeTrue()
        ->and($swoole->nativeStreaming)->toBeTrue()
        ->and($swoole->nativeFile)->toBeTrue()
        ->and($openSwoole->name)->toBe('openswoole')
        ->and($openSwoole->concurrent)->toBeTrue()
        ->and($roadRunner->name)->toBe('roadrunner')
        ->and($roadRunner->persistent)->toBeTrue()
        ->and($roadRunner->concurrent)->toBeFalse()
        ->and($roadRunner->nativeStreaming)->toBeTrue()
        ->and($roadRunner->nativeFile)->toBeTrue();
});

test('swoole normalization stays request local and materializes the request lazily', function (): void {
    $nativeRequest = new class {
        /** @var array<string,mixed> */
        public array $cookie = ['sid' => 'abc'];

        /** @var array<string,mixed> */
        public array $files = [];

        /** @var array<string,mixed> */
        public array $get = ['page' => '2'];

        /** @var array<string,mixed> */
        public array $header = [
            'host' => 'Example.test:8443',
            'content-type' => 'application/json',
            'origin' => 'https://experiment.test',
            'x-csrf-token' => 'synthetic-proof',
        ];

        /** @var array<string,mixed> */
        public array $post = [];

        public int $rawContentCalls = 0;

        /** @var array<string,mixed> */
        public array $server = [
            'request_method' => 'POST',
            'request_uri' => '/orders',
            'query_string' => 'page=2',
            'server_protocol' => 'HTTP/2',
            'remote_addr' => '127.0.0.1',
            'server_port' => 8443,
            'server_name' => 'Example.test',
            'request_scheme' => 'https',
        ];

        public function rawContent(): string
        {
            $this->rawContentCalls++;

            return '{"order":1}';
        }
    };
    $nativeResponse = new \stdClass();
    $context = SwooleRuntimeAdapter::swoole()->context($nativeRequest, $nativeResponse, withHost: true);

    expect($context->routing->method)->toBe('POST')
        ->and($context->routing->path)->toBe('/orders')
        ->and($context->routing->host)->toBe('example.test')
        ->and($context->nativeRequest)->toBe($nativeRequest)
        ->and($context->nativeResponse)->toBe($nativeResponse)
        ->and($nativeRequest->rawContentCalls)->toBe(0);

    $request = $context->request();

    expect($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getPath())->toBe('/orders')
        ->and($request->query('page'))->toBe('2')
        ->and($request->cookie('sid'))->toBe('abc')
        ->and($request->getHeaderLine('Origin'))->toBe('https://experiment.test')
        ->and($request->getHeaderLine('X-CSRF-Token'))->toBe('synthetic-proof')
        ->and($nativeRequest->rawContentCalls)->toBe(1)
        ->and($context->request())->toBe($request)
        ->and($nativeRequest->rawContentCalls)->toBe(1);
});

test('roadrunner keeps fixed responses and head suppression on the same writer contract', function (): void {
    /** @var list<array{status:int,body:string|\Generator,headers:array<string,list<string>>,final:bool}> $writes */
    $writes = [];
    $adapter = new RoadRunnerRuntimeAdapter(
        static function (int $status, string|\Generator $body, array $headers, bool $final) use (&$writes): void {
            $writes[] = [
                'status' => $status,
                'body' => $body,
                'headers' => $headers,
                'final' => $final,
            ];
        },
    );

    $adapter->write(
        Response::create('hello', 201, ['X-Runtime' => 'roadrunner']),
        runtime_adapter_context(),
    );
    $adapter->write(
        Response::create('hidden', 200, ['X-Runtime' => 'head']),
        runtime_adapter_context('HEAD'),
    );

    expect($writes)->toHaveCount(2)
        ->and($writes[0]['status'])->toBe(201)
        ->and($writes[0]['body'])->toBe('hello')
        ->and($writes[0]['headers']['Content-Length'])->toBe(['5'])
        ->and($writes[0]['final'])->toBeTrue()
        ->and($writes[1]['status'])->toBe(200)
        ->and($writes[1]['body'])->toBe('')
        ->and($writes[1]['headers']['Content-Length'])->toBe(['6'])
        ->and($writes[1]['final'])->toBeTrue();
});

test('swoole streaming writes nonempty chunks in order and ends exactly once', function (bool $openSwoole): void {
    $adapter = $openSwoole ? SwooleRuntimeAdapter::openSwoole() : SwooleRuntimeAdapter::swoole();
    $nativeRequest = new class {
        /** @var array<string,mixed> */
        public array $server = ['server_protocol' => 'HTTP/1.1'];
    };
    $nativeResponse = new class {
        /** @var list<string> */
        public array $chunks = [];

        public int $endCalls = 0;

        /** @var array<string,string|list<string>> */
        public array $headers = [];

        public int $statusCode = 0;

        public function end(?string $body = null): bool
        {
            $this->endCalls++;
            if ($body !== null && $body !== '') {
                $this->chunks[] = $body;
            }

            return true;
        }

        /** @param string|list<string> $value */
        public function header(string $name, string|array $value): bool
        {
            $this->headers[$name] = $value;

            return true;
        }

        public function status(int $status): bool
        {
            $this->statusCode = $status;

            return true;
        }

        public function write(string $chunk): bool
        {
            $this->chunks[] = $chunk;

            return true;
        }
    };
    $context = new RuntimeRequestContext(
        new RoutingInput('GET', '/stream'),
        static fn(): Request => Request::fake(uri: '/stream'),
        $adapter->capabilities(),
        $nativeRequest,
        $nativeResponse,
    );
    $response = Response::stream(static fn(): iterable => ['', 'a', '', 'b', 'c', ''], status: 202);

    $adapter->write($response, $context);

    expect($nativeResponse->statusCode)->toBe(202)
        ->and($nativeResponse->chunks)->toBe(['a', 'b', 'c'])
        ->and($nativeResponse->endCalls)->toBe(1)
        ->and($nativeResponse->headers)->not->toHaveKey('Content-Length');
})->with([false, true]);

test('runtime adapters reject missing native transport handles', function (): void {
    expect(fn(): RuntimeRequestContext => SwooleRuntimeAdapter::swoole()->context())
        ->toThrow(\RuntimeException::class, 'Swoole runtime requires native request and response objects.');

    $roadRunner = new RoadRunnerRuntimeAdapter(
        static function (int $status, string|\Generator $body, array $headers, bool $final): void {
            unset($status, $body, $headers, $final);
        },
    );
    expect(fn(): RuntimeRequestContext => $roadRunner->context(new \stdClass()))
        ->toThrow(\RuntimeException::class, 'RoadRunner runtime requires a PSR-style server request object.');
});


test('roadrunner preserves failed nested PSR uploads without opening their streams', function (int $error): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $upload = $this->createMock(\Psr\Http\Message\UploadedFileInterface::class);
    $upload->method('getError')->willReturn($error);
    $upload->method('getSize')->willReturn(0);
    $upload->method('getClientFilename')->willReturn('example.bin');
    $upload->method('getClientMediaType')->willReturn('application/octet-stream');
    $upload->expects($this->never())->method('getStream');
    $native = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
    $uri = $this->createMock(\Psr\Http\Message\UriInterface::class);
    $uri->method('getPath')->willReturn('/upload');
    $uri->method('getHost')->willReturn('example.test');
    $uri->method('getScheme')->willReturn('http');
    $native->method('getUri')->willReturn($uri);
    $native->method('getMethod')->willReturn('POST');
    $native->method('getProtocolVersion')->willReturn('1.1');
    $native->method('getUploadedFiles')->willReturn(['attachments' => ['document' => $upload]]);
    $native->method('getBody')->willReturn($this->createMock(\Psr\Http\Message\StreamInterface::class));

    $adapter = new RoadRunnerRuntimeAdapter(static function (int $status, string|\Generator $body, array $headers, bool $final): void {
        unset($status, $body, $headers, $final);
    });
    $request = $adapter->context($native)->request();
    $attachments = $request->file('attachments');
    if (!is_array($attachments) || !($attachments['document'] ?? null) instanceof \Infocyph\Webrick\Request\Core\UploadedFile) {
        throw new UnexpectedValueException('Failed upload metadata was lost.');
    }

    $document = $attachments['document'];
    expect($document->getError())->toBe($error)
        ->and($document->getSize())->toBe(0)
        ->and($document->getClientFilename())->toBe('example.bin')
        ->and($document->getClientMediaType())->toBe('application/octet-stream');
    expect(fn() => $document->getStream())->toThrow(RuntimeException::class);
})->with([UPLOAD_ERR_NO_FILE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_EXTENSION]);


test('swoole sends only nonempty file segments using native sendfile', function (bool $openSwoole, int $length): void {
    $adapter = $openSwoole ? SwooleRuntimeAdapter::openSwoole() : SwooleRuntimeAdapter::swoole();
    $nativeRequest = new class {
        /** @var array<string,mixed> */
        public array $server = ['server_protocol' => 'HTTP/1.1'];
    };
    $nativeResponse = new class {
        /** @var list<array{string,int,int}> */
        public array $files = [];

        /** @var array<string,string|list<string>> */
        public array $headers = [];

        public int $endCalls = 0;

        public function status(int $status): bool
        {
            return $status === 200;
        }

        /** @param string|list<string> $value */
        public function header(string $name, string|array $value): bool
        {
            $this->headers[$name] = $value;

            return true;
        }

        public function sendfile(string $path, int $offset, int $length): bool
        {
            $this->files[] = [$path, $offset, $length];

            return true;
        }

        public function end(): bool
        {
            $this->endCalls++;

            return true;
        }
    };
    $context = new RuntimeRequestContext(
        new RoutingInput('GET', '/file'),
        static fn(): Request => Request::fake(uri: '/file'),
        $adapter->capabilities(),
        $nativeRequest,
        $nativeResponse,
    );
    $response = new Response(200, new \Infocyph\Webrick\Response\Body\FileBody(__FILE__, 1, $length));
    $adapter->write($response, $context);

    expect($nativeResponse->files)->toBe($length === 0 ? [] : [[__FILE__, 1, $length]])
        ->and($nativeResponse->endCalls)->toBe($length === 0 ? 1 : 0)
        ->and($nativeResponse->headers['Content-Length'])->toBe((string) $length);
})->with([false, true], [0, 2]);


test('swoole routing preserves method override header lists without selecting ambiguous values', function (bool $openSwoole, string $header): void {
    $adapter = $openSwoole ? SwooleRuntimeAdapter::openSwoole() : SwooleRuntimeAdapter::swoole();
    $native = new class {
        /** @var array<string,mixed> */
        public array $server = ['request_method' => 'POST', 'request_uri' => '/override'];

        /** @var array<string,mixed> */
        public array $header = [];

        public function rawContent(): string
        {
            return '';
        }
    };
    $native->header[$header] = ['PATCH'];
    $context = $adapter->context($native, new \stdClass());
    expect($context->routing->method)->toBe('PATCH')
        ->and($context->request()->getEffectiveMethod())->toBe('PATCH');

    $native->header[$header] = ['PATCH', 'DELETE'];
    expect(fn() => $adapter->context($native, new \stdClass()))
        ->toThrow(InvalidArgumentException::class, 'Invalid HTTP method token.');
})->with([false, true], ['x-http-method-override', 'http-method-override']);


test('roadrunner filters connection-specific headers for multiplexed host metadata', function (string $version, bool $multiplexed): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }
    $native = $this->createMock(\Psr\Http\Message\ServerRequestInterface::class);
    $native->method('getProtocolVersion')->willReturn($version);
    /** @var array<string,list<string>> $written */
    $written = [];
    $adapter = new RoadRunnerRuntimeAdapter(
        static function (int $status, string|\Generator $body, array $headers, bool $final) use (&$written): void {
            unset($status, $body, $final);
            $written = $headers;
        },
    );
    $context = new RuntimeRequestContext(
        new RoutingInput('GET', '/headers'),
        static fn(): Request => Request::fake(uri: '/headers'),
        $adapter->capabilities(),
        $native,
    );
    $adapter->write(Response::create('ok', 200, ['Connection' => 'X-Hop', 'X-Hop' => 'one', 'X-End' => 'two']), $context);

    expect(isset($written['Connection']))->toBe(!$multiplexed)
        ->and(isset($written['X-Hop']))->toBe(!$multiplexed)
        ->and($written['X-End'])->toBe(['two'])
        ->and($written['Content-Length'])->toBe(['2']);
})->with([['1.1', false], ['2', true], ['2.0', true], ['4', true]]);
