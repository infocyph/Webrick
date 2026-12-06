<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Runtime\Http;

use Infocyph\InterMix\DI\ScopeContext;
use Infocyph\InterMix\Integration\Runwire\RunwireIntegration;
use Infocyph\Runwire\CancellationToken;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Network\Enum\WriteState;
use Infocyph\Runwire\Network\WriteResult;
use Infocyph\Runwire\RuntimeContext as RunwireContext;
use Infocyph\Webrick\Constants\MediaTypeEnum;
use Infocyph\Webrick\Exceptions\HttpException;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Runtime\RoutingInput;
use Infocyph\Webrick\Support\HttpUtils;
use RuntimeException;

/** Adapts released Runwire HTTP request/writer contracts to Webrick. */
final readonly class RunwireRuntimeAdapter implements RuntimeAdapterInterface
{
    private RunwireRuntimeBinding $binding;

    private RuntimeCapabilities $runtimeCapabilities;

    /**
     * @param (callable(HttpRequest): (?CoroutineScope))|null $coroutineScope
     * @param (callable(HttpRequest): (?ScopeContext))|null $scopeContext
     * @throws \LogicException
     */
    public function __construct(
        ?RunwireContext $runtimeContext = null,
        ?RunwireIntegration $interMix = null,
        ?callable $coroutineScope = null,
        ?callable $scopeContext = null,
        bool $transportCompression = false,
        bool $transportRequestLimits = true,
        private int $maxRoutingFormBytes = 8_388_608,
        private ?int $maxMultipartBytes = 8_388_608,
    ) {
        if ($maxRoutingFormBytes <= 0) {
            throw new \InvalidArgumentException('maxRoutingFormBytes must be positive.');
        }
        if ($maxMultipartBytes !== null && $maxMultipartBytes <= 0) {
            throw new \InvalidArgumentException('maxMultipartBytes must be positive.');
        }
        $this->binding = new RunwireRuntimeBinding(
            $runtimeContext,
            $interMix,
            $coroutineScope,
            $scopeContext,
        );
        $runtime = $this->binding->runtime();
        $this->runtimeCapabilities = new RuntimeCapabilities(
            name: 'runwire',
            persistent: $runtime instanceof RunwireContext && $runtime->persistent,
            concurrent: $runtime instanceof RunwireContext && $runtime->concurrent,
            nativeStreaming: true,
            nativeFile: false,
            transportCompression: $transportCompression,
            transportRequestLimits: $transportRequestLimits,
            nativeRequestStreaming: true,
            cancellationVisibility: true,
            transportDrainVisibility: true,
        );
    }

    #[\Override]
    public function capabilities(): RuntimeCapabilities
    {
        return $this->runtimeCapabilities;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function context(mixed $nativeRequest = null, mixed $nativeResponse = null, bool $withHost = false): RuntimeRequestContext
    {
        if (!$nativeRequest instanceof HttpRequest || !$nativeResponse instanceof ResponseWriterInterface) {
            throw new RuntimeException('Runwire runtime requires HttpRequest and ResponseWriterInterface handles.');
        }

        $routingServer = self::serverParams($nativeRequest, false);
        $runwireContext = $nativeRequest->context;
        $this->binding->assertRequest($runwireContext);
        $scopeBridge = $this->binding->scopeBridge($nativeRequest);
        $bodyStream = new RunwireRequestBodyStream($nativeRequest->body, $runwireContext->cancellation);
        $formResolved = false;
        $form = [];
        $rawForm = null;
        $preRoutingResponse = null;
        $maxRoutingFormBytes = $this->maxRoutingFormBytes;
        $resolveRoutingForm = static function () use (
            $nativeRequest,
            $bodyStream,
            $maxRoutingFormBytes,
            &$formResolved,
            &$form,
            &$rawForm,
            &$preRoutingResponse,
        ): array {
            $contentType = $nativeRequest->headers->first('content-type') ?? '';
            if (HttpUtils::baseMediaType($contentType) !== MediaTypeEnum::FORM_URLENCODED->base()) {
                return [];
            }
            if ($formResolved) {
                return $form;
            }
            $rawForm = $bodyStream->getContentsUpTo($maxRoutingFormBytes);
            if ($rawForm === null) {
                $preRoutingResponse = Response::json(
                    ['error' => 'payload_too_large'],
                    413,
                    ['Cache-Control' => 'no-store'],
                );

                return [];
            }
            parse_str($rawForm, $parsed);
            $form = self::stringMap($parsed);
            $formResolved = true;

            return $form;
        };
        $routingForm = RoutingFormInput::resolve($routingServer, $resolveRoutingForm);
        $execution = new RuntimeRequestExecution(
            requestId: $runwireContext->requestId,
            startMonotonicNanoseconds: $runwireContext->startMonotonicNanoseconds,
            deadlineMonotonicNanoseconds: $runwireContext->deadline()->monotonicNanoseconds,
            cancelled: static fn(): bool => $runwireContext->cancelled(),
            cancellationReason: static fn(): ?string => $runwireContext->cancellation->reason()?->value,
        );

        return new RuntimeRequestContext(
            RoutingInput::fromServer($routingServer, $withHost, $routingForm),
            fn(): Request => $this->materializeRequest($nativeRequest, $bodyStream, $rawForm, $formResolved ? $form : null),
            $this->runtimeCapabilities,
            $nativeRequest,
            $nativeResponse,
            $execution,
            $scopeBridge,
            $preRoutingResponse,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    #[\Override]
    public function write(Response $response, RuntimeRequestContext $context): void
    {
        $request = $context->nativeRequest;
        $writer = $context->nativeResponse;
        if (!$request instanceof HttpRequest || !$writer instanceof ResponseWriterInterface) {
            throw new RuntimeException('Runwire transport handles are unavailable.');
        }
        if ($writer->isStarted() || $writer->isEnded()) {
            throw new RuntimeException('Runwire response writer must be unused when Webrick begins response output.');
        }

        $cancellation = $request->context->cancellation;
        self::assertNotCancelled($cancellation);
        $headers = self::responseHeaders($response, $request->version !== ProtocolVersion::HTTP_1_1);
        self::writeAndAwaitDrain(
            $writer->start($response->getStatusCode(), $headers),
            $writer,
            $cancellation,
            'start',
        );

        if (!ResponseWriterSupport::allowsBody($response, $context)) {
            self::finish($writer, $cancellation);

            return;
        }

        if (!$response->isStreaming() && ($string = $response->getStringBody()) !== null) {
            self::finish($writer, $cancellation, $string);

            return;
        }

        foreach (ResponseWriterSupport::chunks($response) as $chunk) {
            self::assertNotCancelled($cancellation);
            self::writeAndAwaitDrain($writer->write($chunk), $writer, $cancellation, 'write');
        }
        self::finish($writer, $cancellation);
    }

    /** @param array<string,mixed> $cookies */
    private static function appendCookies(array &$cookies, string $header): void
    {
        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);
            $separator = strpos($pair, '=');
            if ($separator === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $separator));
            if ($name !== '' && !array_key_exists($name, $cookies)) {
                $cookies[$name] = urldecode(trim(substr($pair, $separator + 1)));
            }
        }
    }

    /**
     * @param array<string,mixed> $server
     * @return array<string,mixed>
     */
    private static function appendHeaderServerParams(array $server, Headers $headers): array
    {
        $values = [];
        foreach ($headers->fields() as $field) {
            $values[$field->name][] = $field->value;
        }
        foreach ($values as $name => $entries) {
            $key = match ($name) {
                'content-length' => 'CONTENT_LENGTH',
                'content-type' => 'CONTENT_TYPE',
                default => 'HTTP_' . strtoupper(str_replace('-', '_', $name)),
            };
            $server[$key] = implode($name === 'cookie' ? '; ' : ', ', $entries);
        }

        return $server;
    }

    /**
     * @param array<string,mixed> $server
     */
    private static function appendRoutingHeaders(array &$server, Headers $headers): void
    {
        foreach (['content-type', 'x-http-method-override', 'http-method-override'] as $name) {
            $value = $headers->first($name);
            if ($value === null) {
                continue;
            }
            $key = match ($name) {
                'content-type' => 'CONTENT_TYPE',
                'x-http-method-override' => 'HTTP_X_HTTP_METHOD_OVERRIDE',
                default => 'HTTP_HTTP_METHOD_OVERRIDE',
            };
            $server[$key] = $value;
        }

    }

    /**
     * @throws \Infocyph\Webrick\Runtime\Http\RunwireTransportCancellation
     * @throws \RuntimeException
     */
    private static function assertAccepted(WriteResult $result, string $operation): void
    {
        if ($result->accepted()) {
            return;
        }
        if ($result->state === WriteState::CLOSED) {
            throw new RunwireTransportCancellation("Runwire response {$operation} was closed by the transport.");
        }

        throw new RuntimeException("Runwire response {$operation} was rejected: {$result->state->value}.");
    }

    /**
     * @throws \Infocyph\Webrick\Runtime\Http\RunwireTransportCancellation
     */
    private static function assertNotCancelled(CancellationToken $cancellation): void
    {
        if ($cancellation->isCancelled()) {
            throw new RunwireTransportCancellation(
                'Runwire request was cancelled during Webrick response production.',
            );
        }
    }

    /** @return array<string,mixed> */
    private static function baseServerParams(HttpRequest $request): array
    {
        $server = [
            'REQUEST_METHOD' => $request->method,
            'REQUEST_URI' => self::requestUri($request->target),
            'SERVER_PROTOCOL' => 'HTTP/' . $request->version->value,
            'REQUEST_SCHEME' => $request->encrypted ? 'https' : 'http',
        ];
        if ($request->encrypted) {
            $server['HTTPS'] = 'on';
        }
        $host = $request->headers->first('host') ?? self::targetAuthority($request->target);
        if ($host !== null && $host !== '') {
            $server['HTTP_HOST'] = $host;
            $server['SERVER_NAME'] = self::endpointParts($host)[0] ?? $host;
        }

        [$remoteAddress, $remotePort] = self::endpointParts($request->peerAddress);
        if ($remoteAddress !== null) {
            $server['REMOTE_ADDR'] = $remoteAddress;
        }
        if ($remotePort !== null) {
            $server['REMOTE_PORT'] = (string) $remotePort;
        }
        [$localAddress, $localPort] = self::endpointParts($request->localAddress);
        if ($localAddress !== null) {
            $server['SERVER_ADDR'] = $localAddress;
        }
        if ($localPort !== null) {
            $server['SERVER_PORT'] = (string) $localPort;
        }

        self::appendRoutingHeaders($server, $request->headers);

        return $server;
    }

    /** @return array<string,mixed> */
    private static function cookies(Headers $headers): array
    {
        $cookies = [];
        foreach ($headers->all('cookie') as $header) {
            self::appendCookies($cookies, $header);
        }

        return $cookies;
    }

    /** @return array{0:string|null,1:int|null} */
    private static function endpointParts(?string $endpoint): array
    {
        if ($endpoint === null || $endpoint === '') {
            return [null, null];
        }
        if ($endpoint[0] === '[' && preg_match('/^\[(?<host>[^\]]+)\](?::(?<port>\d{1,5}))?$/D', $endpoint, $matches) === 1) {
            return [
                $matches['host'],
                isset($matches['port'][0]) ? (int) $matches['port'] : null,
            ];
        }
        if (filter_var($endpoint, FILTER_VALIDATE_IP) !== false) {
            return [$endpoint, null];
        }
        if (substr_count($endpoint, ':') !== 1) {
            return [$endpoint, null];
        }
        $separator = strpos($endpoint, ':');
        if ($separator === false) {
            return [$endpoint, null];
        }
        $host = substr($endpoint, 0, $separator);
        $port = substr($endpoint, $separator + 1);
        if ($host !== '' && preg_match('/^\d{1,5}$/D', $port) === 1 && (int) $port <= 65_535) {
            return [$host, (int) $port];
        }

        return [$endpoint, null];
    }

    /**
     * @throws \RuntimeException
     */
    private static function finish(
        ResponseWriterInterface $writer,
        CancellationToken $cancellation,
        string $finalChunk = '',
    ): void {
        self::assertNotCancelled($cancellation);
        $result = $writer->end($finalChunk);
        self::assertAccepted($result, 'end');
        if (!$writer->isEnded()) {
            throw new RuntimeException('Runwire response writer did not enter the ended state.');
        }
    }

    /** @return array<string,string|list<string>> */
    private static function headerArray(Headers $headers): array
    {
        $normalized = [];
        foreach ($headers->fields() as $field) {
            $normalized[$field->name][] = $field->value;
        }

        return $normalized;
    }

    /**
     * @param array<string,mixed>|null $form
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \OverflowException
     */
    private function materializeRequest(HttpRequest $nativeRequest, RunwireRequestBodyStream $bodyStream, ?string $rawForm, ?array $form): Request
    {
        $contentType = $nativeRequest->headers->first('content-type') ?? '';
        if ($this->maxMultipartBytes !== null && HttpUtils::baseMediaType($contentType) === MediaTypeEnum::MULTIPART_FORM_DATA->base()) {
            try {
                $body = $bodyStream->getContentsUpTo($this->maxMultipartBytes);
                if ($body === null) {
                    throw HttpException::payloadTooLarge('Multipart request body exceeds the configured limit.');
                }
                $multipart = MultipartForm::decode($body, $contentType);

                return TransportRequestFactory::fromParts(
                    self::serverParams($nativeRequest, true),
                    self::headerArray($nativeRequest->headers),
                    $body,
                    $multipart['fields'],
                    $multipart['files'],
                    cookies: self::cookies($nativeRequest->headers),
                );
            } finally {
                // Only this view is closed; Runwire still owns transport cleanup.
                $bodyStream->close();
            }
        }

        return TransportRequestFactory::fromParts(
            self::serverParams($nativeRequest, true),
            self::headerArray($nativeRequest->headers),
            $rawForm ?? $bodyStream,
            $form,
            cookies: self::cookies($nativeRequest->headers),
        );
    }

    private static function requestUri(string $target): string
    {
        if ($target === '') {
            return '/';
        }
        if ($target === '*' || $target[0] === '/') {
            return $target;
        }

        $parts = parse_url($target);
        if ($parts === false || !isset($parts['scheme'])) {
            return $target;
        }
        $path = $parts['path'] ?? '/';
        $path = $path === '' ? '/' : $path;
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $path . $query;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function responseHeaders(Response $response, bool $http2Or3): Headers
    {
        $headers = ResponseWriterSupport::headerMap($response, $http2Or3);

        return Headers::fromArray(ResponseWriterSupport::withKnownLength(
            $headers,
            ResponseWriterSupport::knownLength($response),
        ));
    }

    /** @return array<string,mixed> */
    private static function serverParams(HttpRequest $request, bool $withHeaders): array
    {
        $server = self::baseServerParams($request);

        return $withHeaders ? self::appendHeaderServerParams($server, $request->headers) : $server;
    }

    /**
     * @param array<array-key,mixed> $value
     * @return array<string,mixed>
     */
    private static function stringMap(array $value): array
    {
        $map = [];
        foreach ($value as $key => $entry) {
            if (is_string($key)) {
                $map[$key] = $entry;
            }
        }

        return $map;
    }

    private static function targetAuthority(string $target): ?string
    {
        $parts = parse_url($target);
        if ($parts === false || !isset($parts['host'])) {
            return null;
        }
        $host = $parts['host'];
        if (str_contains($host, ':') && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }

        return isset($parts['port']) ? $host . ':' . $parts['port'] : $host;
    }

    /**
     * @throws \Infocyph\Webrick\Runtime\Http\RunwireTransportCancellation
     * @throws \LogicException
     * @throws \OverflowException
     * @throws \RuntimeException
     */
    private static function writeAndAwaitDrain(
        WriteResult $result,
        ResponseWriterInterface $writer,
        CancellationToken $cancellation,
        string $operation,
    ): void {
        self::assertAccepted($result, $operation);
        if ($result->pressured()) {
            RunwireResponseContinuation::awaitDrain($writer, $cancellation);
            self::assertNotCancelled($cancellation);
        }
    }
}
