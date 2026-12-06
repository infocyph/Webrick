<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Request\Core;

use Infocyph\Webrick\Constants\HttpMethodEnum;
use Infocyph\Webrick\Constants\MediaTypeEnum;
use Infocyph\Webrick\Interfaces\BodyStream;
use Infocyph\Webrick\Request\Http\RequestHeaders;
use Infocyph\Webrick\Support\HttpUtils;
use InvalidArgumentException;

/**
 * Native Webrick server-request model.
 */
class ServerRequest extends Message
{
    private const array VALID = [
        HttpMethodEnum::GET->value,
        HttpMethodEnum::POST->value,
        HttpMethodEnum::PUT->value,
        HttpMethodEnum::DELETE->value,
        HttpMethodEnum::PATCH->value,
        HttpMethodEnum::HEAD->value,
        HttpMethodEnum::OPTIONS->value,
        HttpMethodEnum::CONNECT->value,
        HttpMethodEnum::TRACE->value,
    ];

    private const array VARIABLE_ORDER = ['P', 'G', 'C', 'S', 'E'];

    private static bool $methodOverrideConfigurationFrozen = false;

    private static bool $methodParamOverride = false;

    /** @var array<string,mixed> */
    private array $attributes = [];

    private bool $checkEnv = false;

    /** @var array<string,mixed> */
    private array $cookie;

    private ?string $effectiveMethod = null;

    private ?UploadedFileCollection $filesCollection = null;

    /** @var array<string,UploadedFile|array<array-key,mixed>>|null */
    private ?array $filesHydrated = null;

    /** @var array<string,mixed> */
    private array $filesSpec;

    private ?RequestHeaders $headersFacade = null;

    private string $method;

    /** @var array<string,mixed> */
    private array $query;

    private ?string $rawBody = null;

    /** @var array<string,mixed> */
    private array $server;

    private Uri $uri;

    /** @var array<string,mixed>|null */
    private ?array $variableMap = null;

    /**
     * @param array<array-key,mixed> $server
     * @param array<array-key,mixed> $headers
     * @param array<array-key,mixed>|object|null $parsed
     * @param array<array-key,mixed>|UploadedFileCollection $files
     * @param array<array-key,mixed>|null $query
     * @param array<array-key,mixed> $cookies
     * @throws \InvalidArgumentException
     */
    public function __construct(
        string $method,
        Uri|string $uri,
        array $server = [],
        array $headers = [],
        ?BodyStream $body = null,
        string $httpVer = '1.1',
        private array|object|null $parsed = null,
        array|UploadedFileCollection $files = [],
        private ?string $requestTarget = null,
        ?array $query = null,
        array $cookies = [],
    ) {
        parent::__construct($headers, $body, $httpVer);
        $this->method = HttpMethodEnum::normalize($method);
        $this->requestTarget = self::validateRequestTarget($this->requestTarget);
        $this->uri = $uri instanceof Uri ? $uri : new Uri($uri);
        $this->server = self::stringMap($server);
        if ($files instanceof UploadedFileCollection) {
            $this->filesSpec = [];
            $this->filesHydrated = $files->all();
            $this->filesCollection = $files;
        } else {
            $this->filesSpec = self::stringMap($files);
        }
        $this->cookie = self::stringMap($cookies);
        $this->query = server_request_query_parameters($query, $this->uri);

        if (!$this->hasHeader('Host') && $this->uri->getHost() !== '') {
            $this->headers['Host'] = [self::uriHostHeader($this->uri)];
        }
    }

    #[\Override]
    protected function __clone()
    {
        parent::__clone();
        $this->headersFacade = null;
        $this->rawBody = null;
        $this->effectiveMethod = null;
        $this->refreshVariableMap();
    }

    public function __get(string $key): mixed
    {
        $this->buildVariableMap();
        $variables = $this->variableMap ?? [];
        if (array_key_exists($key, $variables)) {
            return $variables[$key];
        }
        if ($this->checkEnv && ($value = getenv($key)) !== false) {
            return $this->variableMap[$key] = $value;
        }

        return null;
    }

    public function __isset(string $key): bool
    {
        return $this->__get($key) !== null;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function __set(string $name, mixed $value): void
    {
        throw new InvalidArgumentException('Request is immutable');
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public static function createFromGlobals(): self
    {
        $server = self::stringMap($_SERVER);
        $bodyHandle = fopen('php://input', 'rb') ?: fopen('php://temp', 'rb');
        if (!is_resource($bodyHandle)) {
            throw new \RuntimeException('Unable to open request input stream.');
        }

        $body = new Stream($bodyHandle);
        $protocol = self::serverString($server, 'SERVER_PROTOCOL');
        $httpVersion = str_starts_with($protocol, 'HTTP/') ? substr($protocol, 5) : '1.1';
        $request = new self(
            self::serverString($server, 'REQUEST_METHOD', HttpMethodEnum::GET->value),
            Uri::fromServerParams($server),
            $server,
            RequestHeaders::extractFromServer($server),
            $body,
            $httpVersion,
            self::stringMap($_POST),
            $_FILES === [] ? [] : new UploadedFileCollection(UploadedFilesNormalizer::normaliseSapi(self::stringMap($_FILES))),
            query: $_GET === [] ? null : self::stringMap($_GET),
            cookies: self::stringMap($_COOKIE),
        );

        if (
            in_array(
                $request->method,
                [HttpMethodEnum::PUT->value, HttpMethodEnum::PATCH->value, HttpMethodEnum::DELETE->value],
                true,
            )
            && HttpUtils::baseMediaType($request->getHeaderLine('Content-Type'))
                === MediaTypeEnum::FORM_URLENCODED->base()
        ) {
            parse_str((string) $body, $form);
            $request = $request->withParsedBody(self::stringMap($form));
        }

        return $request;
    }

    public static function freezeMethodOverrideConfiguration(): void
    {
        self::$methodOverrideConfigurationFrozen = true;
    }

    public static function getMethodParamOverride(): bool
    {
        return self::$methodParamOverride;
    }

    /**
     * @throws \LogicException
     */
    public static function setMethodParamOverride(bool $enabled): void
    {
        if (self::$methodOverrideConfigurationFrozen) {
            throw new \LogicException('Method-override configuration is frozen for production runtime.');
        }
        self::$methodParamOverride = $enabled;
    }

    public function expectsJson(): bool
    {
        return $this->isAjax() || array_any(
            $this->headers()->accept('Accept'),
            static fn(string $mediaType): bool => HttpUtils::isJsonContentType($mediaType),
        );
    }

    /** @throws \InvalidArgumentException */
    public function expectsXml(): bool
    {
        return array_any(
            $this->headers()->accept('Accept'),
            static fn(string $mediaType): bool => HttpUtils::isXmlContentType($mediaType),
        );
    }

    /** @return UploadedFile|array<array-key,mixed>|null */
    public function file(?string $key = null): UploadedFile|array|null
    {
        $files = $this->getUploadedFiles();
        $value = $key === null ? $files : ($files[$key] ?? null);

        return is_array($value) || $value instanceof UploadedFile ? $value : null;
    }

    public function files(): UploadedFileCollection
    {
        return $this->getUploadedFilesCollection();
    }

    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    /** @return array<string,mixed> */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /** @return array<string,mixed> */
    public function getCookieParams(): array
    {
        return $this->cookie;
    }

    public function getEffectiveMethod(): string
    {
        if ($this->effectiveMethod !== null) {
            return $this->effectiveMethod;
        }

        $verb = $this->method;
        if (!in_array($verb, self::VALID, true)) {
            return $this->effectiveMethod = $verb;
        }

        return $this->effectiveMethod = match ($verb) {
            HttpMethodEnum::HEAD->value => HttpMethodEnum::GET->value,
            HttpMethodEnum::POST->value => $this->methodOverride() ?? HttpMethodEnum::POST->value,
            default => $verb,
        };
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    /** @return array<array-key,mixed>|object|null */
    public function getParsedBody(): array|object|null
    {
        if (
            $this->parsed === null
            && HttpUtils::baseMediaType($this->getHeaderLine('Content-Type'))
                === MediaTypeEnum::FORM_URLENCODED->base()
        ) {
            parse_str($this->raw(), $form);
            $this->parsed = self::stringMap($form);
            $this->refreshVariableMap();
        }

        return $this->parsed;
    }

    /** @return array<string,mixed> */
    public function getQueryParams(): array
    {
        return $this->query;
    }

    public function getRequestTarget(): string
    {
        if ($this->requestTarget !== null) {
            return $this->requestTarget;
        }

        $target = $this->uri->getPath() ?: '/';
        if ($this->uri->getQuery() !== '') {
            $target .= '?' . $this->uri->getQuery();
        }

        return $target;
    }

    /** @return array<string,mixed> */
    public function getServerParams(): array
    {
        return $this->server;
    }

    /** @return array<string,UploadedFile|array<array-key,mixed>> */
    public function getUploadedFiles(): array
    {
        // Resolve inherited private storage in its declaring lexical scope.
        return $this->filesHydrated ??= UploadedFilesNormalizer::normalise(
            (static fn(self $request): array => $request->filesSpec)($this),
        );
    }

    public function getUploadedFilesCollection(): UploadedFileCollection
    {
        return $this->filesCollection ??= new UploadedFileCollection($this->getUploadedFiles());
    }

    public function getUri(): Uri
    {
        return $this->uri;
    }

    public function headers(): RequestHeaders
    {
        return $this->headersFacade ??= new RequestHeaders($this);
    }

    public function isAjax(): bool
    {
        $header = $this->server['HTTP_X_REQUESTED_WITH'] ?? $this->getHeaderLine('X-Requested-With');

        return is_string($header) && strcasecmp($header, 'xmlhttprequest') === 0;
    }

    public function raw(): string
    {
        return $this->rawBody ??= (string) $this->body;
    }

    public function withAttribute(string $name, mixed $value): static
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;

        return $clone;
    }

    /** @param array<string,mixed> $attributes */
    public function withAttributes(array $attributes): static
    {
        if ($attributes === []) {
            return $this;
        }

        $clone = clone $this;
        foreach ($attributes as $name => $value) {
            $clone->attributes[$name] = $value;
        }

        return $clone;
    }

    /** @param array<array-key,mixed> $cookies */
    public function withCookieParams(array $cookies): static
    {
        $clone = clone $this;
        $clone->cookie = self::stringMap($cookies);
        $clone->refreshVariableMap();

        return $clone;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function withMethod(string $method): static
    {
        $clone = clone $this;
        $clone->method = HttpMethodEnum::normalize($method);

        return $clone;
    }

    public function withoutAttribute(string $name): static
    {
        if (!array_key_exists($name, $this->attributes)) {
            return $this;
        }

        $clone = clone $this;
        unset($clone->attributes[$name]);

        return $clone;
    }

    /** @param array<array-key,mixed>|object|null $data */
    public function withParsedBody(object|array|null $data): static
    {
        $clone = clone $this;
        $clone->parsed = $data;
        $clone->refreshVariableMap();

        return $clone;
    }

    /** @param array<array-key,mixed> $query */
    public function withQueryParams(array $query): static
    {
        $clone = clone $this;
        $clone->query = self::stringMap($query);
        $clone->refreshVariableMap();

        return $clone;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function withRequestTarget(string $requestTarget): static
    {
        $requestTarget = self::validateRequestTarget($requestTarget)
            ?? throw new InvalidArgumentException('Request-target must not be null.');

        $clone = clone $this;
        $clone->requestTarget = $requestTarget;

        return $clone;
    }

    /** @param array<array-key,mixed> $uploadedFiles */
    public function withUploadedFiles(array $uploadedFiles): static
    {
        $clone = clone $this;
        $clone->filesSpec = self::stringMap($uploadedFiles);
        $clone->filesHydrated = null;
        $clone->filesCollection = null;

        return $clone;
    }

    public function withUri(Uri $uri, bool $preserveHost = false): static
    {
        $clone = clone $this;
        $clone->uri = $uri;
        if (!$preserveHost) {
            if ($uri->getHost() === '') {
                unset($clone->headers['Host']);
            } else {
                $clone->headers['Host'] = [self::uriHostHeader($uri)];
            }
        } elseif ($uri->getHost() !== '' && !$clone->hasHeader('Host')) {
            $clone->headers['Host'] = [self::uriHostHeader($uri)];
        }

        return $clone;
    }

    /** @param array<string,mixed> $server */
    private static function serverString(array $server, string $key, string $default = ''): string
    {
        $value = $server[$key] ?? null;

        return is_string($value) ? $value : $default;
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

    private static function uriHostHeader(Uri $uri): string
    {
        return $uri->getHost() . ($uri->getPort() !== null ? ':' . $uri->getPort() : '');
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateRequestTarget(?string $requestTarget): ?string
    {
        if ($requestTarget === null) {
            return null;
        }
        if (
            $requestTarget === ''
            || str_contains($requestTarget, '#')
            || preg_match('/[\x00-\x20\x7F]/', $requestTarget) === 1
        ) {
            throw new InvalidArgumentException('Invalid HTTP request-target.');
        }

        return $requestTarget;
    }

    private function buildVariableMap(): void
    {
        if ($this->variableMap !== null) {
            return;
        }

        $parsed = $this->getParsedBody();
        $sources = [
            'G' => $this->query,
            'P' => is_array($parsed) ? self::stringMap($parsed) : [],
            'C' => $this->cookie,
            'S' => $this->server,
        ];
        $map = [];

        foreach (self::VARIABLE_ORDER as $source) {
            if ($source === 'E') {
                $map += self::stringMap($_ENV);

                continue;
            }
            $map += $sources[$source];
        }

        $this->variableMap = $map;
        $this->checkEnv = true;
    }

    private function isFormPost(): bool
    {
        return $this->method === HttpMethodEnum::POST->value
            && HttpUtils::isFormContentType($this->getHeaderLine('Content-Type'));
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function methodOverride(): ?string
    {
        $header = $this->getHeaderLine('X-HTTP-Method-Override');
        if ($header === '') {
            $header = $this->getHeaderLine('HTTP-Method-Override');
        }
        if ($header !== '') {
            $candidate = HttpMethodEnum::normalize($header);

            return in_array($candidate, self::VALID, true) ? $candidate : null;
        }

        if (!self::$methodParamOverride || !$this->isFormPost()) {
            return null;
        }

        $parsed = $this->getParsedBody();
        $override = is_array($parsed) ? ($parsed['_method'] ?? null) : null;
        if (!is_string($override)) {
            return null;
        }
        $candidate = HttpMethodEnum::normalize($override);

        return in_array($candidate, self::VALID, true) ? $candidate : null;
    }

    private function refreshVariableMap(): void
    {
        $this->variableMap = null;
        $this->checkEnv = false;
    }
}

/**
 * @param array<array-key,mixed>|null $query
 * @return array<string,mixed>
 */
function server_request_query_parameters(?array $query, Uri $uri): array
{
    if ($query !== null) {
        return server_request_string_map($query);
    }
    if ($uri->getQuery() === '') {
        return [];
    }

    parse_str($uri->getQuery(), $uriQuery);

    return server_request_string_map($uriQuery);
}

/**
 * @param array<array-key,mixed> $value
 * @return array<string,mixed>
 */
function server_request_string_map(array $value): array
{
    $map = [];
    foreach ($value as $key => $entry) {
        if (is_string($key)) {
            $map[$key] = $entry;
        }
    }

    return $map;
}
