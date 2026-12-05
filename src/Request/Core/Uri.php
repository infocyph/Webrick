<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Request\Core;

use InvalidArgumentException;

/**
 * Per-instance URI components are stored as independent mutable values.
 */
final class Uri implements \Stringable
{
    private string $fragment;

    private string $host;

    private string $pass;

    private string $path;

    private ?int $port;

    private string $query;

    private string $scheme;

    private string $user;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(string $uri = '')
    {
        if ($uri === '') {
            $this->scheme = '';
            $this->user = '';
            $this->pass = '';
            $this->host = '';
            $this->port = null;
            $this->path = '/';
            $this->query = '';
            $this->fragment = '';

            return;
        }

        $parts = parse_url($uri);
        if ($parts === false) {
            throw new InvalidArgumentException("Invalid URI: {$uri}");
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $rawHost = $parts['host'] ?? '';
        $port = $parts['port'] ?? null;

        $this->scheme = $scheme;
        $this->user = $parts['user'] ?? '';
        $this->pass = $parts['pass'] ?? '';
        $this->host = $rawHost !== '' ? self::normalizeHost($rawHost) : '';
        $this->port = $port === $this->defaultPort($scheme) ? null : $port;
        $this->path = self::normalizePath($parts['path'] ?? '');
        $this->query = $this->filterQuery($parts['query'] ?? '');
        $this->fragment = $this->filterFragment($parts['fragment'] ?? '');
    }

    #[\Override]
    public function __toString(): string
    {
        $uri = $this->scheme !== '' ? $this->scheme . ':' : '';
        $authority = $this->getAuthority();
        if ($authority !== '') {
            $uri .= '//' . $authority;
        }
        $uri .= $this->path;
        if ($this->query !== '') {
            $uri .= '?' . $this->query;
        }
        if ($this->fragment !== '') {
            $uri .= '#' . $this->fragment;
        }

        return $uri;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function from(string $raw): self
    {
        return new self($raw);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function fromComponents(
        string $scheme = '',
        string $host = '',
        ?int $port = null,
        string $path = '/',
        string $query = '',
        string $fragment = '',
        string $user = '',
        string $pass = '',
    ): self {
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new InvalidArgumentException("Invalid port: {$port}");
        }

        $uri = new self();
        $uri->scheme = strtolower($scheme);
        $uri->user = $user;
        $uri->pass = $pass;
        $uri->host = $host !== '' ? self::normalizeHost($host) : '';
        $uri->port = $port === $uri->defaultPort($uri->scheme) ? null : $port;
        $uri->path = self::normalizePath($path);
        $uri->query = $uri->filterQuery($query);
        $uri->fragment = $uri->filterFragment($fragment);

        return $uri;
    }

    /**
     * @param array<string,mixed> $srv
     * @throws \InvalidArgumentException
     */
    public static function fromServerParams(array $srv, ?int $trustedProxyFlags = null): self
    {
        $scheme = UriServerParams::detectScheme($srv, $trustedProxyFlags);
        [$host, $port] = UriServerParams::detectHostPort($srv, $trustedProxyFlags);
        [$path, $query, $fragment] = self::splitRequestTarget(UriServerParams::detectRequestUri($srv));

        return self::fromComponents($scheme, $host, $port, $path, $query, $fragment);
    }

    public static function normalizePath(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        $absolute = $path[0] === '/';
        if ($absolute && !str_contains($path, '//') && !str_contains($path, '/.')) {
            return $path;
        }

        $trailingSlash = str_ends_with($path, '/') || str_ends_with($path, '/.') || str_ends_with($path, '/..');
        $stack = [];
        foreach (explode('/', $path) as $segment) {
            self::appendNormalizedSegment($stack, $segment, $absolute);
        }

        $normalized = ($absolute ? '/' : '') . implode('/', $stack);
        if ($normalized === '') {
            $normalized = $absolute ? '/' : '.';
        }
        if ($trailingSlash && $normalized !== '/' && $normalized !== '.') {
            $normalized .= '/';
        }

        return $normalized;
    }

    public static function normalizeQueryString(string $qs): string
    {
        if ($qs === '') {
            return '';
        }
        $pairs = preg_split('/[&;]+/', $qs, -1, PREG_SPLIT_NO_EMPTY);
        if ($pairs === false) {
            return '';
        }

        $bucket = [];
        foreach ($pairs as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $bucket[rawurldecode($key)][] = rawurldecode($value);
        }
        ksort($bucket, SORT_STRING);

        $out = '';
        foreach ($bucket as $key => $values) {
            $encodedKey = rawurlencode($key);
            foreach ($values as $value) {
                $encodedValue = rawurlencode($value);
                $out .= $encodedKey . ($encodedValue === '' ? '' : '=' . $encodedValue) . '&';
            }
        }

        return rtrim($out, '&');
    }

    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }
        $authority = $this->host;
        $info = $this->getUserInfo();
        if ($info !== '') {
            $authority = $info . '@' . $authority;
        }
        if ($this->port !== null) {
            $authority .= ':' . $this->port;
        }

        return $authority;
    }

    public function getFragment(): string
    {
        return $this->fragment;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getUserInfo(): string
    {
        return $this->user === '' ? '' : ($this->pass === '' ? $this->user : "{$this->user}:{$this->pass}");
    }

    public function withFragment(string $fragment): self
    {
        $fragment = $this->filterFragment($fragment);

        return $fragment === $this->fragment ? $this : $this->withComponent('fragment', $fragment);
    }

    public function withHost(string $host): self
    {
        $host = $host !== '' ? self::normalizeHost($host) : '';

        return $host === $this->host ? $this : $this->withComponent('host', $host);
    }

    public function withPath(string $path): self
    {
        $path = self::normalizePath($path);

        return $path === $this->path ? $this : $this->withComponent('path', $path);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function withPort(?int $port): self
    {
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new InvalidArgumentException("Invalid port: {$port}");
        }
        $port = $port === $this->defaultPort($this->scheme) ? null : $port;

        return $port === $this->port ? $this : $this->withComponent('port', $port);
    }

    public function withQuery(string $query): self
    {
        $query = $this->filterQuery($query);

        return $query === $this->query ? $this : $this->withComponent('query', $query);
    }

    public function withScheme(string $scheme): self
    {
        $scheme = strtolower($scheme);
        if ($scheme === $this->scheme) {
            return $this;
        }
        $clone = clone $this;
        $clone->scheme = $scheme;
        if ($clone->port === $clone->defaultPort($scheme)) {
            $clone->port = null;
        }

        return $clone;
    }

    public function withUserInfo(string $user, ?string $password = null): self
    {
        if ($user === $this->user && ($password ?? '') === $this->pass) {
            return $this;
        }
        $clone = clone $this;
        $clone->user = $user;
        $clone->pass = $password ?? '';

        return $clone;
    }

    /** @param list<string> $stack */
    private static function appendNormalizedSegment(array &$stack, string $segment, bool $absolute): void
    {
        if ($segment === '' || $segment === '.') {
            return;
        }
        if ($segment !== '..') {
            $stack[] = $segment;

            return;
        }
        if ($stack !== [] && end($stack) !== '..') {
            array_pop($stack);

            return;
        }
        if (!$absolute) {
            $stack[] = '..';
        }
    }

    /** @return array{string,string,string} */
    private static function splitRequestTarget(string $target): array
    {
        $fragment = '';
        $hash = strpos($target, '#');
        if ($hash !== false) {
            $fragment = substr($target, $hash + 1);
            $target = substr($target, 0, $hash);
        }
        $query = '';
        $question = strpos($target, '?');
        if ($question !== false) {
            $query = substr($target, $question + 1);
            $target = substr($target, 0, $question);
        }

        return [$target === '' ? '/' : $target, $query, $fragment];
    }

    /**
     * Normalize and validate an individual host without constructing a URI.
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    public static function normalizeHost(string $host): string
    {
        if ($host === '' || preg_match('/[\x00-\x20\x7f\/\\\\@?#]/', $host) === 1) {
            throw new InvalidArgumentException("Invalid host: {$host}");
        }
        if ($host[0] === '[') {
            return self::ipv6Host($host);
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii(
                $host,
                IDNA_NONTRANSITIONAL_TO_ASCII,
                defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 0,
            );
            if ($ascii === false) {
                throw new InvalidArgumentException("Invalid host: {$host}");
            }
            $host = $ascii;
        }

        $host = strtolower($host);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }
        if (strlen($host) > 254 || preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)(?:\.(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?))*\.?$/D', $host) !== 1) {
            throw new InvalidArgumentException("Invalid host: {$host}");
        }

        return $host;
    }

    private function defaultPort(string $scheme): ?int
    {
        return match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    private function filterFragment(string $fragment): string
    {
        return ltrim($fragment, '#');
    }

    private function filterQuery(string $query): string
    {
        return ltrim($query, '?');
    }

    /**
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    private static function ipv6Host(string $host): string
    {
        if (!str_ends_with($host, ']')) {
            throw new InvalidArgumentException("Invalid host: {$host}");
        }
        $ip = substr($host, 1, -1);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw new InvalidArgumentException("Invalid host: {$host}");
        }

        return '[' . strtolower($ip) . ']';
    }

    private function withComponent(string $property, mixed $value): self
    {
        $clone = clone $this;
        $clone->{$property} = $value;

        return $clone;
    }
}
