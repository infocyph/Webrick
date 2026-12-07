<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Tests\Unit;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\RequestBodyInterface;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\RequestContext as RunwireRequestContext;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeCapabilities as RunwireCapabilities;
use Infocyph\Runwire\RuntimeContext as RunwireContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Runtime\Http\RunwireRequestBodyStream;
use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;
use Infocyph\Webrick\Runtime\Http\RunwireTransportCancellation;
use Infocyph\Webrick\Runtime\Http\ResponseWriterSupport;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestExecution;

final class RunwireAdapterBodyFixture implements RequestBodyInterface
{
    private int $offset = 0;

    public int $readCalls = 0;

    public function __construct(private readonly string $body) {}

    #[\Override]
    public function bufferedBytes(): int
    {
        return strlen($this->body) - $this->offset;
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->offset >= strlen($this->body);
    }

    #[\Override]
    public function onData(callable $callback): RequestBodyInterface
    {
        if (!$this->eof()) {
            Closure::fromCallable($callback)($this);
        }

        return $this;
    }

    #[\Override]
    public function onEnd(callable $callback): RequestBodyInterface
    {
        Closure::fromCallable($callback)($this);

        return $this;
    }

    /**
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function read(int $maxBytes = PHP_INT_MAX): string
    {
        ++$this->readCalls;
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Maximum body read length cannot be negative.');
        }
        if ($maxBytes === 0 || $this->eof()) {
            return '';
        }

        $chunk = substr($this->body, $this->offset, $maxBytes);
        $this->offset += strlen($chunk);

        return $chunk;
    }

    #[\Override]
    public function receivedBytes(): int
    {
        return strlen($this->body);
    }

    #[\Override]
    public function trailers(): Headers
    {
        return new Headers();
    }
}

final class RunwireAdapterWriterFixture implements ResponseWriterInterface
{
    use \Infocyph\Webrick\Tests\Fixture\RunwireTerminalWriterTrait;

    /** @var list<string> */
    public array $chunks = [];

    public int $endCalls = 0;

    public bool $ended = false;

    public Headers $headers;

    public bool $pressureOnWrite = false;

    public int $startCalls = 0;

    public bool $started = false;

    public int $status = 0;

    public function __construct()
    {
        $this->headers = new Headers();
    }

    #[\Override]
    public function end(string $finalChunk = ''): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }
        if ($finalChunk !== '') {
            $this->chunks[] = $finalChunk;
        }
        ++$this->endCalls;
        $this->ended = true;
        $this->notifyTerminal();

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    #[\Override]
    public function isEnded(): bool
    {
        return $this->ended;
    }

    #[\Override]
    public function isStarted(): bool
    {
        return $this->started;
    }

    #[\Override]
    public function onDrain(callable $callback): ResponseWriterInterface
    {
        Closure::fromCallable($callback)($this);

        return $this;
    }

    #[\Override]
    public function start(int $status = 200, ?Headers $headers = null): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }
        if ($this->started) {
            return new WriteResult(WriteState::ACCEPTED, 0);
        }

        ++$this->startCalls;
        $this->headers = $headers ?? new Headers();
        $this->started = true;
        $this->status = $status;

        return new WriteResult(WriteState::ACCEPTED, 0);
    }

    #[\Override]
    public function write(string $chunk): WriteResult
    {
        if ($this->ended) {
            return new WriteResult(WriteState::CLOSED, 0);
        }
        $this->chunks[] = $chunk;

        return new WriteResult($this->pressureOnWrite ? WriteState::PRESSURED : WriteState::ACCEPTED, strlen($chunk));
    }
}

/**
 * @throws \InvalidArgumentException
 * @throws \OverflowException
 */
function runwire_adapter_request(
    string $method = 'GET',
    string $target = '/',
    ProtocolVersion $version = ProtocolVersion::HTTP_1_1,
    ?RunwireAdapterBodyFixture $body = null,
    ?RunwireRequestContext $context = null,
): HttpRequest {
    return new HttpRequest(
        method: $method,
        target: $target,
        version: $version,
        headers: Headers::fromArray(['Host' => 'example.test']),
        body: $body ?? new RunwireAdapterBodyFixture(''),
        context: $context,
    );
}

test('runwire capabilities stay conservative until a concrete runtime is supplied', function (): void {
    $capabilities = new RunwireRuntimeAdapter()->capabilities();

    expect($capabilities->name)->toBe('runwire')
        ->and($capabilities->persistent)->toBeFalse()
        ->and($capabilities->concurrent)->toBeFalse()
        ->and($capabilities->nativeStreaming)->toBeTrue()
        ->and($capabilities->nativeFile)->toBeFalse()
        ->and($capabilities->transportRequestLimits)->toBeTrue()
        ->and($capabilities->nativeRequestStreaming)->toBeTrue()
        ->and($capabilities->cancellationVisibility)->toBeTrue()
        ->and($capabilities->transportDrainVisibility)->toBeTrue();
});

test('runwire capabilities derive persistence and concurrency from the supplied runtime', function (): void {
    $runtime = RunwireContext::fromCapabilities(
        new RunwireCapabilities(
            RuntimeDriver::NATIVE,
            persistentProcess: true,
            persistentApplication: true,
            supportsRunwireCoroutines: true,
        ),
        'webrick-test',
        concurrent: true,
    );
    $capabilities = new RunwireRuntimeAdapter(runtimeContext: $runtime)->capabilities();

    expect($capabilities->persistent)->toBeTrue()
        ->and($capabilities->concurrent)->toBeTrue();
});

test('runwire adapter rejects a request from a different configured runtime', function (): void {
    $expected = RunwireContext::standalone();
    $other = RunwireContext::standalone();
    $adapter = new RunwireRuntimeAdapter(runtimeContext: $expected);
    $request = runwire_adapter_request(
        context: RunwireRequestContext::create($other),
    );

    expect(fn() => $adapter->context($request, new RunwireAdapterWriterFixture()))
        ->toThrow(RuntimeException::class, 'bound to a different runtime');
});

test('runwire request normalization remains lazy and exposes live execution state', function (): void {
    $body = new RunwireAdapterBodyFixture('payload');
    $runwireContext = RunwireRequestContext::standalone('runwire-request-1', 100);
    $request = new HttpRequest(
        method: 'POST',
        target: 'https://example.test/orders?page=2',
        version: ProtocolVersion::HTTP_2,
        headers: Headers::fromArray([
            'Host' => 'example.test',
            'Cookie' => 'sid=a%20b; theme=dark',
            'Origin' => 'https://experiment.test',
            'X-CSRF-Token' => 'synthetic-proof',
            'X-Repeat' => ['a', 'b'],
        ]),
        body: $body,
        peerAddress: '127.0.0.1:51000',
        localAddress: '10.0.0.1:443',
        encrypted: true,
        context: $runwireContext,
    );
    $writer = new RunwireAdapterWriterFixture();
    $context = new RunwireRuntimeAdapter()->context($request, $writer, withHost: true);

    expect($context->routing->method)->toBe('POST')
        ->and($context->routing->path)->toBe('/orders')
        ->and($context->routing->host)->toBe('example.test')
        ->and($context->nativeRequest)->toBe($request)
        ->and($context->nativeResponse)->toBe($writer)
        ->and($body->readCalls)->toBe(0);

    $webRequest = $context->request();
    $execution = $webRequest->getAttribute(RuntimeRequestExecution::ATTRIBUTE);
    if (!$execution instanceof RuntimeRequestExecution) {
        throw new UnexpectedValueException('Runwire request execution metadata is missing.');
    }

    expect($webRequest->getMethod())->toBe('POST')
        ->and($webRequest->getProtocolVersion())->toBe('2')
        ->and($webRequest->getUri()->getScheme())->toBe('https')
        ->and($webRequest->getUri()->getHost())->toBe('example.test')
        ->and($webRequest->getUri()->getPath())->toBe('/orders')
        ->and($webRequest->query('page'))->toBe('2')
        ->and($webRequest->cookie('sid'))->toBe('a b')
        ->and($webRequest->cookie('theme'))->toBe('dark')
        ->and($webRequest->getHeaderLine('Origin'))->toBe('https://experiment.test')
        ->and($webRequest->getHeaderLine('X-CSRF-Token'))->toBe('synthetic-proof')
        ->and($webRequest->getHeader('X-Repeat'))->toBe(['a', 'b'])
        ->and($webRequest->server('HTTP_X_REPEAT'))->toBe('a, b')
        ->and($webRequest->server('HTTP_COOKIE'))->toBe('sid=a%20b; theme=dark')
        ->and($webRequest->server('HTTP_HOST'))->toBe('example.test')
        ->and($webRequest->server('REMOTE_ADDR'))->toBe('127.0.0.1')
        ->and($webRequest->server('REMOTE_PORT'))->toBe('51000')
        ->and($webRequest->server('SERVER_ADDR'))->toBe('10.0.0.1')
        ->and($webRequest->server('SERVER_PORT'))->toBe('443')
        ->and($body->readCalls)->toBe(0)
        ->and($execution->requestId)->toBe('runwire-request-1')
        ->and($execution->startMonotonicNanoseconds)->toBe(100)
        ->and($execution->cancelled())->toBeFalse()
        ->and((string) $webRequest->getBody())->toBe('payload')
        ->and($body->readCalls)->toBe(1);

    $runwireContext->cancel(CancellationReason::TRANSPORT_CANCELLED);

    expect($execution->cancelled())->toBeTrue()
        ->and($execution->cancellationReason())->toBe(CancellationReason::TRANSPORT_CANCELLED->value)
        ->and($context->request())->toBe($webRequest);
});

test('runwire response mapping preserves headers body semantics and exactly once completion', function (): void {
    $adapter = new RunwireRuntimeAdapter();
    $writer = new RunwireAdapterWriterFixture();
    $context = $adapter->context(
        runwire_adapter_request(version: ProtocolVersion::HTTP_2),
        $writer,
    );

    $adapter->write(
        Response::create('hello', 201, [
            'Set-Cookie' => ['a=1', 'b=2'],
            'Connection' => 'close',
        ]),
        $context,
    );

    expect($writer->status)->toBe(201)
        ->and($writer->startCalls)->toBe(1)
        ->and($writer->endCalls)->toBe(1)
        ->and($writer->isEnded())->toBeTrue()
        ->and($writer->chunks)->toBe(['hello'])
        ->and($writer->headers->all('set-cookie'))->toBe(['a=1', 'b=2'])
        ->and($writer->headers->first('content-length'))->toBe('5')
        ->and($writer->headers->has('connection'))->toBeFalse();
});

test('runwire response mapping keeps head body suppression and streaming chunk order', function (): void {
    $adapter = new RunwireRuntimeAdapter();
    $headWriter = new RunwireAdapterWriterFixture();
    $headContext = $adapter->context(runwire_adapter_request(method: 'HEAD'), $headWriter);

    $adapter->write(Response::create('hidden'), $headContext);

    expect($headWriter->chunks)->toBe([])
        ->and($headWriter->headers->first('content-length'))->toBe('6')
        ->and($headWriter->endCalls)->toBe(1);

    $streamWriter = new RunwireAdapterWriterFixture();
    $streamContext = $adapter->context(runwire_adapter_request(), $streamWriter);
    $adapter->write(Response::stream(static fn(): iterable => ['a', 'b', 'c'], status: 202), $streamContext);

    expect($streamWriter->status)->toBe(202)
        ->and($streamWriter->chunks)->toBe(['a', 'b', 'c'])
        ->and($streamWriter->startCalls)->toBe(1)
        ->and($streamWriter->endCalls)->toBe(1);
});


test('runwire streaming preserves scalar callback output but rejects non-string yielded chunks', function (): void {
    $adapter = new RunwireRuntimeAdapter();
    $writer = new RunwireAdapterWriterFixture();
    $context = $adapter->context(runwire_adapter_request(), $writer);

    $adapter->write(Response::stream(static fn(): int => 42), $context);
    expect($writer->chunks)->toBe(['42'])
        ->and($writer->endCalls)->toBe(1);

    $invalidWriter = new RunwireAdapterWriterFixture();
    $invalidContext = $adapter->context(runwire_adapter_request(), $invalidWriter);
    expect(fn() => $adapter->write(Response::stream([42]), $invalidContext))
        ->toThrow(UnexpectedValueException::class, 'must yield strings');
});


test('runwire request form reads are bounded without losing accepted bytes', function (): void {
    $token = RunwireRequestContext::standalone()->cancellation;
    $accepted = new RunwireAdapterBodyFixture('name=abc');
    $acceptedStream = new \Infocyph\Webrick\Runtime\Http\RunwireRequestBodyStream($accepted, $token);

    expect($acceptedStream->getContentsUpTo(8))->toBe('name=abc')
        ->and($accepted->readCalls)->toBe(1);

    $rejected = new RunwireAdapterBodyFixture(str_repeat('a', 20));
    $rejectedStream = new \Infocyph\Webrick\Runtime\Http\RunwireRequestBodyStream($rejected, $token);
    expect($rejectedStream->getContentsUpTo(8))->toBeNull()
        ->and($rejected->readCalls)->toBe(0)
        ->and(fn() => $rejectedStream->getContentsUpTo(0))
        ->toThrow(InvalidArgumentException::class);
});

test('runwire adapter rejects nonpositive early routing form budgets', function (): void {
    expect(fn() => new RunwireRuntimeAdapter(maxRoutingFormBytes: 0))
        ->toThrow(InvalidArgumentException::class);
});

test('runwire adapter detects transport pressure instead of overrunning the writer', function (): void {
    $adapter = new RunwireRuntimeAdapter();
    $writer = new RunwireAdapterWriterFixture();
    $writer->pressureOnWrite = true;
    $context = $adapter->context(runwire_adapter_request(), $writer);

    expect(fn(): null => $adapter->write(Response::stream(static fn(): iterable => ['a', 'b']), $context))
        ->toThrow(RuntimeException::class, 'requires drain continuation');

    expect($writer->chunks)->toBe(['a'])
        ->and($writer->endCalls)->toBe(0);
});

test('runwire adapter rejects missing or mismatched native handles', function (): void {
    $adapter = new RunwireRuntimeAdapter();

    expect(fn() => $adapter->context())
        ->toThrow(RuntimeException::class, 'Runwire runtime requires HttpRequest and ResponseWriterInterface handles.');
    expect(fn() => $adapter->context(runwire_adapter_request(), new stdClass()))
        ->toThrow(RuntimeException::class, 'Runwire runtime requires HttpRequest and ResponseWriterInterface handles.');
});

test('runwire HTTP1 header fast path preserves arrays and HTTP2 status filtering', function (): void {
    $normal = Response::create('hello', 200, [
        'X-Repeated' => ['one', 'two'],
        'Connection' => 'keep-alive',
    ]);
    expect(ResponseWriterSupport::headerMap($normal, false))->toBe($normal->getHeaders());

    $http2 = ResponseWriterSupport::headerMap(
        Response::create('hello', 200, [
            'Connection' => 'X-Hop',
            'X-Hop' => 'excluded',
            'X-Repeated' => ['one', 'two'],
        ]),
        true,
    );
    expect($http2)->not->toHaveKey('Connection')
        ->and($http2)->not->toHaveKey('X-Hop')
        ->and($http2['X-Repeated'] ?? null)->toBe(['one', 'two']);

    $noContent = ResponseWriterSupport::headerMap(
        Response::create('', 204, ['Content-Length' => '100', 'X-Repeated' => ['one', 'two']]),
        false,
    );
    expect($noContent)->not->toHaveKey('Content-Length')
        ->and($noContent['X-Repeated'] ?? null)->toBe(['one', 'two']);

    expect(ResponseWriterSupport::withKnownLength($normal->getHeaders(), 5))
        ->toBe($normal->getHeaders() + ['Content-Length' => ['5']])
        ->and(ResponseWriterSupport::withKnownLength(['content-length' => ['7']], 5))
        ->toBe(['content-length' => ['7']])
        ->and(ResponseWriterSupport::withKnownLength(['X-Repeated' => ['one', 'two']], null))
        ->toBe(['X-Repeated' => ['one', 'two']]);
});

test('runwire HTTP1 writer appends known length without discarding repeated headers', function (): void {
    $adapter = new RunwireRuntimeAdapter();
    $writer = new RunwireAdapterWriterFixture();
    $context = $adapter->context(runwire_adapter_request(), $writer);
    $adapter->write(Response::create('hello', 200, ['X-Repeated' => ['one', 'two']]), $context);

    expect($writer->headers->first('content-length'))->toBe('5')
        ->and($writer->headers->all('x-repeated'))->toBe(['one', 'two'])
        ->and($writer->chunks)->toBe(['hello'])
        ->and($writer->startCalls)->toBe(1)
        ->and($writer->endCalls)->toBe(1);
});


test('runwire multipart materialization preserves binary nested uploads and exact body', function (): void {
    $boundary = 'webrick-multipart-boundary';
    $binary = "\x00\xFF\r\n--{$boundary}not-a-delimiter\r\n--{$boundary}--not-a-close\r\n";
    $parts = [
        "Content-Disposition: form-data; name=\"reference\"\r\n\r\nlab-transfer",
        "Content-Disposition: form-data; name=\"document\"; filename=\"binary.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $binary,
        "Content-Disposition: form-data; name=\"attachments[0]\"; filename=\"empty.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n",
        "Content-Disposition: form-data; name=\"attachments[1]\"; filename=\"other.bin\"\r\nContent-Type: application/octet-stream\r\n\r\nattachment",
        "Content-Disposition: form-data; name=\"labels[]\"\r\n\r\none",
        "Content-Disposition: form-data; name=\"labels[]\"\r\n\r\ntwo",
    ];
    $raw = '--' . $boundary . "\r\n" . implode("\r\n--" . $boundary . "\r\n", $parts) . "\r\n--" . $boundary . "--\r\n";
    $body = new RunwireAdapterBodyFixture($raw);
    $native = new HttpRequest(
        method: 'POST',
        target: '/upload',
        version: ProtocolVersion::HTTP_1_1,
        headers: Headers::fromArray(['Host' => 'example.test', 'Content-Type' => 'multipart/form-data; boundary="' . $boundary . '"']),
        body: $body,
        context: RunwireRequestContext::standalone(),
    );
    $context = new RunwireRuntimeAdapter()->context($native, new RunwireAdapterWriterFixture());
    expect($body->readCalls)->toBe(0);
    $request = $context->request();
    $document = $request->file('document');
    $attachments = $request->file('attachments');
    if (!$document instanceof \Infocyph\Webrick\Request\Core\UploadedFile
        || !is_array($attachments)
        || !($attachments[0] ?? null) instanceof \Infocyph\Webrick\Request\Core\UploadedFile
        || !($attachments[1] ?? null) instanceof \Infocyph\Webrick\Request\Core\UploadedFile
    ) {
        throw new UnexpectedValueException('Multipart file collection missing.');
    }

    expect($request->getParsedBody())->toBe(['reference' => 'lab-transfer', 'labels' => ['one', 'two']])
        ->and($document->getSize())->toBe(strlen($binary))
        ->and($document->getStream()->getContents())->toBe($binary)
        ->and($attachments[0]->getSize())->toBe(0)
        ->and($attachments[0]->getError())->toBe(UPLOAD_ERR_OK)
        ->and($attachments[1]->getStream()->getContents())->toBe('attachment')
        ->and((string) $request->getBody())->toBe($raw)
        ->and($context->request())->toBe($request);
});

test('host request translation distinguishes preserved multipart bytes from unavailable raw input', function (): void {
    $server = [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/upload',
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'HTTP_HOST' => 'example.test',
        'HTTP_ORIGIN' => 'https://example.test',
        'HTTP_COOKIE' => 'sid=fixture; theme=dark',
        'HTTP_X_CSRF_TOKEN' => 'synthetic-proof',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=b',
    ];
    $raw = "--b\r\nContent-Disposition: form-data; name=\"reference\"\r\n\r\nlab-transfer\r\n"
        . "--b\r\nContent-Disposition: form-data; name=\"document\"; filename=\"empty.bin\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n\r\n--b--\r\n";
    $factory = new \Infocyph\Runwire\Runtime\Host\HostRequestFactory();
    $adapter = new RunwireRuntimeAdapter();
    $native = $factory->fromServer($server, $raw, 8192);
    $request = $adapter->context($native, new RunwireAdapterWriterFixture())->request();
    $document = $request->file('document');
    if (!$document instanceof \Infocyph\Webrick\Request\Core\UploadedFile) {
        throw new UnexpectedValueException('Host multipart file missing.');
    }

    expect($request->getParsedBody())->toBe(['reference' => 'lab-transfer'])
        ->and($document->getSize())->toBe(0)
        ->and($document->getError())->toBe(UPLOAD_ERR_OK)
        ->and((string) $request->getBody())->toBe($raw)
        ->and($request->cookie('sid'))->toBe('fixture')
        ->and($request->getHeaderLine('Origin'))->toBe('https://example.test')
        ->and($request->getHeaderLine('X-CSRF-Token'))->toBe('synthetic-proof');

    unset($server['HTTP_X_CSRF_TOKEN'], $server['CONTENT_TYPE']);
    $missingToken = $factory->fromServer($server, '', 8192);
    $request = $adapter->context($missingToken, new RunwireAdapterWriterFixture())->request();
    expect($request->getHeaderLine('X-CSRF-Token'))->toBe('')
        ->and($request->cookie('sid'))->toBe('fixture');

    $server['CONTENT_TYPE'] = 'multipart/form-data; boundary=b';
    $missingBody = $factory->fromServer($server, '', 8192);
    $context = $adapter->context($missingBody, new RunwireAdapterWriterFixture());
    try {
        $context->request();
        throw new UnexpectedValueException('Absent multipart body was accepted.');
    } catch (\Infocyph\Webrick\Exceptions\HttpException $failure) {
        expect($failure->getStatusCode())->toBe(400);
    }
});

test('runwire rejects malformed multipart and oversize bodies without partial request exposure', function (string $contentType, string $body, int $limit, int $status): void {
    $native = new HttpRequest(
        method: 'POST',
        target: '/upload',
        version: ProtocolVersion::HTTP_1_1,
        headers: Headers::fromArray(['Host' => 'example.test', 'Content-Type' => $contentType]),
        body: new RunwireAdapterBodyFixture($body),
        context: RunwireRequestContext::standalone(),
    );
    $context = new RunwireRuntimeAdapter(maxMultipartBytes: $limit)->context($native, new RunwireAdapterWriterFixture());

    try {
        $context->request();
        throw new UnexpectedValueException('Malformed multipart was accepted.');
    } catch (\Infocyph\Webrick\Exceptions\HttpException $failure) {
        expect($failure->getStatusCode())->toBe($status);
    }
})->with([
    ['multipart/form-data', '--b--', 8192, 400],
    ['multipart/form-data; boundary=b', "--b\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\nvalue", 8192, 400],
    ['multipart/form-data; boundary=b', "--b\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\na\r\n--b\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\nb\r\n--b--\r\n", 8192, 400],
    ['multipart/form-data; boundary=b', "--b\r\nContent-Disposition: form-data; name=\"field\"\r\nContent-Disposition: form-data; name=\"other\"\r\n\r\na\r\n--b--\r\n", 8192, 400],
    ['multipart/form-data; boundary=b', "--b\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\nvalue\r\n--b--\r\n", 8, 413],
]);

test('runwire multipart body limit must be positive', function (): void {
    expect(fn() => new RunwireRuntimeAdapter(maxMultipartBytes: 0))->toThrow(InvalidArgumentException::class);
});


test('runwire multipart raw-stream opt-out preserves previous request body semantics', function (): void {
    $raw = "--b\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\nvalue\r\n--b--\r\n";
    $body = new RunwireAdapterBodyFixture($raw);
    $native = new HttpRequest(
        method: 'POST',
        target: '/upload',
        version: ProtocolVersion::HTTP_1_1,
        headers: Headers::fromArray(['Host' => 'example.test', 'Content-Type' => 'multipart/form-data; boundary=b']),
        body: $body,
        context: RunwireRequestContext::standalone(),
    );
    $request = new RunwireRuntimeAdapter(maxMultipartBytes: null)
        ->context($native, new RunwireAdapterWriterFixture())->request();

    expect($body->readCalls)->toBe(0)
        ->and($request->getParsedBody())->toBeNull()
        ->and($request->getUploadedFiles())->toBe([])
        ->and($request->getBody()->getContents())->toBe($raw);
});

test('multipart decoder rejects ambiguous field paths and malformed quoted parameters', function (string $parts): void {
    expect(fn() => \Infocyph\Webrick\Runtime\Http\MultipartForm::decode(
        "--b\r\n" . $parts . "\r\n--b--\r\n",
        'multipart/form-data; boundary=b',
    ))->toThrow(\Infocyph\Webrick\Exceptions\HttpException::class);
})->with([
    "Content-Disposition: form-data; name=\"a\"\r\n\r\nvalue\r\n--b\r\nContent-Disposition: form-data; name=\"a[b]\"\r\n\r\nvalue",
    "Content-Disposition: form-data; name=\"a[9223372036854775807]\"\r\n\r\nvalue",
    "Content-Disposition: form-data; name=\"a\"b\"c\"\r\n\r\nvalue",
    "Content-Disposition: form-data; name=\"a[b][c][d][e][f][g][h][i][j]\"\r\n\r\nvalue",
]);


test('runwire reuses routing server metadata for IPv6 and preserves repeated header values', function (): void {
    $native = new HttpRequest(
        method: 'POST',
        target: '/upload',
        version: ProtocolVersion::HTTP_1_1,
        headers: Headers::fromArray([
            'Host' => '[::1]:8080',
            'Content-Type' => 'application/octet-stream',
            'X-Multi' => ['one', 'two'],
            'Cookie' => ['a=1', 'b=2'],
        ]),
        body: new RunwireAdapterBodyFixture('data'),
        peerAddress: '::1',
        localAddress: '[2001:db8::1]:8080',
        context: RunwireRequestContext::standalone(),
    );
    $context = new RunwireRuntimeAdapter()->context($native, new RunwireAdapterWriterFixture(), withHost: true);
    $request = $context->request();

    expect($request->server('REMOTE_ADDR'))->toBe('::1')
        ->and($request->server('SERVER_ADDR'))->toBe('2001:db8::1')
        ->and($request->server('SERVER_PORT'))->toBe('8080')
        ->and($request->server('CONTENT_TYPE'))->toBe('application/octet-stream')
        ->and($request->server('HTTP_X_MULTI'))->toBe('one, two')
        ->and($request->server('HTTP_COOKIE'))->toBe('a=1; b=2')
        ->and($request->cookie('a'))->toBe('1')
        ->and($request->cookie('b'))->toBe('2')
        ->and((string) $request->getBody())->toBe('data');
});


test('runwire routing does not select the first of repeated method override values', function (string $header): void {
    $native = new HttpRequest(
        method: 'POST',
        target: '/override',
        version: ProtocolVersion::HTTP_1_1,
        headers: Headers::fromArray(['Host' => 'example.test', $header => ['PATCH', 'DELETE']]),
        body: new RunwireAdapterBodyFixture(''),
        context: RunwireRequestContext::standalone(),
    );
    expect(fn() => new RunwireRuntimeAdapter()->context($native, new RunwireAdapterWriterFixture()))
        ->toThrow(InvalidArgumentException::class, 'Invalid HTTP method token.');
})->with(['X-HTTP-Method-Override', 'HTTP-Method-Override']);


test('cancelled body reads cannot succeed through EOF or known oversize shortcuts', function (string $payload): void {
    $context = RunwireRequestContext::standalone();
    $body = new RunwireAdapterBodyFixture($payload);
    $stream = new RunwireRequestBodyStream($body, $context->cancellation);
    $context->cancel(CancellationReason::TRANSPORT_CANCELLED);

    expect(fn() => $stream->getContents())->toThrow(CancelledException::class)
        ->and(fn() => $stream->getContentsUpTo(8))->toThrow(CancelledException::class)
        ->and($body->readCalls)->toBe(0);
})->with(['', '0123456789']);

test('runwire accepted writes observe cancellation before advancing the response producer', function (): void {
    $native = runwire_adapter_request();
    $produced = 0;
    $writer = new CallbackResponseWriter(
        static function (int $status, Headers $headers): void {
            unset($status, $headers);
        },
        static function (string $chunk) use ($native): void {
            unset($chunk);
            $native->context->cancel(CancellationReason::TRANSPORT_CANCELLED);
        },
        static function (): void {},
        maxBodyBytes: 4096,
    );
    $adapter = new RunwireRuntimeAdapter();
    $context = $adapter->context($native, $writer);
    $response = Response::stream(static function () use (&$produced): iterable {
        ++$produced;
        yield 'a';
        ++$produced;
        yield 'b';
    }, status: 200);

    expect(fn() => $adapter->write($response, $context))->toThrow(RunwireTransportCancellation::class)
        ->and($produced)->toBe(1)
        ->and($writer->isEnded())->toBeFalse();
});
