<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Middleware;

use Closure;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Cookies\Cookie;
use Infocyph\Webrick\Response\Cookies\CookieJar;
use Infocyph\Webrick\Response\Response;
use InvalidArgumentException;
use LengthException;
use Psr\Cache\CacheItemPoolInterface;
use Random\RandomException;
use RuntimeException;

/** Authenticated cookie encryption with immutable key selection. */
final readonly class CookieEncryptionMiddleware
{
    private const string CACHE_PREFIX = 'enc_cookie.v2.';

    private const string MODE_BROTLI = 'b';

    private const string MODE_GZIP = 'g';

    private const string MODE_NONE = '0';

    private const string MODE_STORE = 'S:';

    private const string MODE_ZSTD = 'z';

    private const string STORE_BLOB_V1 = 'C1:';

    private const string STORE_SEP = ':';

    private const string V1_BYTE = '1';

    private CookieAttributeApplier $cookieAttributeApplier;

    private bool $hasGzip;

    private bool $hasZstd;

    /** @var list<string> */
    private array $keys;

    private int $kid;

    /**
     * @param string|array<int,string> $keyOrKeys
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function __construct(
        #[\SensitiveParameter]
        string|array $keyOrKeys,
        private string $cookiePrefix = 'enc_',
        private int $maxBytes = 3_800,
        private ?CacheItemPoolInterface $store = null,
        private int $storeTtl = 86_400,
        private bool $dropOnDecryptFailure = true,
        private bool $forceSecure = true,
        private bool $forceHttpOnly = true,
        private ?string $defaultSameSite = 'Lax',
        int $activeKid = 0,
    ) {
        if (!\extension_loaded('openssl')) {
            throw new RuntimeException('Cookie encryption requires ext-openssl.');
        }

        $keys = is_array($keyOrKeys) ? array_values($keyOrKeys) : [$keyOrKeys];
        if ($keys === []) {
            throw new InvalidArgumentException('At least one key is required.');
        }
        foreach ($keys as $i => $key) {
            if (strlen($key) !== 32) {
                throw new InvalidArgumentException("Key #{$i} must be 32 bytes (AES-256).");
            }
        }
        if (count($keys) > 256) {
            throw new InvalidArgumentException('At most 256 keys are supported.');
        }
        if (!isset($keys[$activeKid])) {
            throw new InvalidArgumentException("Unknown key id {$activeKid}.");
        }
        if ($this->maxBytes < 256 || $this->maxBytes > 4096) {
            throw new InvalidArgumentException('maxBytes must be 256–4096.');
        }

        $this->keys = $keys;
        $this->kid = $activeKid;
        $this->hasZstd = function_exists('zstd_compress') && function_exists('zstd_uncompress');
        $this->hasGzip = function_exists('gzdeflate') && function_exists('gzinflate');
        $this->cookieAttributeApplier = new CookieAttributeApplier(
            forceSecure: $this->forceSecure,
            forceHttpOnly: $this->forceHttpOnly,
            defaultSameSite: $this->defaultSameSite,
        );
    }

    /**
     * @param Closure(Request):Response $next
     * @throws \LengthException
     * @throws \Random\RandomException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function __invoke(Request $req, Closure $next): Response
    {
        $incoming = $req->getCookieParams();
        $req = $req->withCookieParams(CookieDecryption::all(
            $incoming,
            $this->cookiePrefix,
            $this->dropOnDecryptFailure,
            fn(string $name, string $cipher): mixed => $this->decrypt($name, $cipher),
        ));

        return $this->encryptAll($next($req), $incoming);
    }

    /**
     * Return a new middleware instance with a different active encryption key.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function rotateToKid(int $kid): self
    {
        if (!isset($this->keys[$kid])) {
            throw new InvalidArgumentException("Unknown key id {$kid}.");
        }
        if ($kid === $this->kid) {
            return $this;
        }

        return new self(
            keyOrKeys: $this->keys,
            cookiePrefix: $this->cookiePrefix,
            maxBytes: $this->maxBytes,
            store: $this->store,
            storeTtl: $this->storeTtl,
            dropOnDecryptFailure: $this->dropOnDecryptFailure,
            forceSecure: $this->forceSecure,
            forceHttpOnly: $this->forceHttpOnly,
            defaultSameSite: $this->defaultSameSite,
            activeKid: $kid,
        );
    }

    private function aad(string $baseName, int $kid, string $mode): string
    {
        return $baseName . '|' . $kid . '|' . $mode;
    }

    /**
     * @param non-empty-array<int,string> $segments
     * @param array<string,bool|string> $attrs
     * @throws \InvalidArgumentException
     */
    private function appendEncryptedSegments(CookieJar $jar, string $baseName, array $segments, array $attrs): CookieJar
    {
        foreach ($segments as $index => $segment) {
            $name = $index === 1 ? $baseName : $baseName . '.p' . $index;
            $cookie = $this->cookieAttributeApplier->apply(
                Cookie::make($name, $segment, secure: false, httpOnly: false),
                $attrs,
            );
            $jar = $jar->add($cookie);
        }

        return $jar;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertSupportedProtectedName(string $name): void
    {
        $baseName = substr($name, strlen($this->cookiePrefix));
        if ($baseName === '' || str_contains($baseName, '.')) {
            throw new InvalidArgumentException(
                'Protected cookie names must contain a non-empty dot-free base after the configured prefix.',
            );
        }
    }

    /** @return array{0:string,1:string} */
    private function bestCompress(#[\SensitiveParameter] string $plaintext): array
    {
        $best = $plaintext;
        $mode = self::MODE_NONE;
        if ($this->hasZstd && ($compressed = zstd_compress($plaintext, 3)) !== false && strlen($compressed) < strlen($best)) {
            $best = $compressed;
            $mode = self::MODE_ZSTD;
        }
        if (function_exists('brotli_compress') && function_exists('brotli_uncompress') && is_string($compressed = \brotli_compress($plaintext, 4)) && strlen($compressed) < strlen($best)) {
            $best = $compressed;
            $mode = self::MODE_BROTLI;
        }
        if ($this->hasGzip && ($compressed = gzdeflate($plaintext, 4)) !== false && strlen($compressed) < strlen($best)) {
            $best = $compressed;
            $mode = self::MODE_GZIP;
        }

        return [$best, $mode];
    }

    private function decodeCacheBlobV1(string $blob): ?string
    {
        $body = substr($blob, strlen(self::STORE_BLOB_V1));
        $position = strpos($body, self::STORE_SEP);
        if ($position === false) {
            return null;
        }
        $checksum = substr($body, 0, $position);
        $cipher = substr($body, $position + 1);
        if ($checksum === '' || $cipher === '' || !hash_equals($checksum, substr(hash('sha3-256', $cipher), 0, 8))) {
            return null;
        }

        return base64_decode($cipher, true) === false ? null : $cipher;
    }

    private function decompress(string $mode, #[\SensitiveParameter] string $payload): mixed
    {
        return match ($mode) {
            self::MODE_ZSTD => $this->hasZstd ? zstd_uncompress($payload) : null,
            self::MODE_BROTLI => function_exists('brotli_uncompress') && function_exists('brotli_compress') ? \brotli_uncompress($payload) : null,
            self::MODE_GZIP => $this->hasGzip ? gzinflate($payload) : null,
            self::MODE_NONE => $payload,
            default => null,
        };
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function decrypt(string $baseName, string $cipher): mixed
    {
        $resolved = $this->resolveCipherInput($cipher);
        if ($resolved === null) {
            return null;
        }
        $frame = $this->parseCipherFrame($resolved);

        return $frame === null ? null : $this->decryptFrame($baseName, $frame);
    }

    private function decryptAndDecompress(
        string $baseName,
        string $mode,
        int $kid,
        #[\SensitiveParameter]
        string $key,
        string $iv,
        string $tag,
        string $ciphertext,
    ): mixed {
        $plain = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->aad($baseName, $kid, $mode),
        );
        if ($plain === false) {
            return null;
        }
        $decoded = $this->decompress($mode, $plain);

        return $decoded === false ? null : $decoded;
    }

    /** @param array{mode:string,kid:?int,iv:string,tag:string,ct:string} $frame */
    private function decryptFrame(string $baseName, array $frame): mixed
    {
        foreach ($this->keysToTry($frame['kid']) as [$kid, $key]) {
            $decoded = $this->decryptAndDecompress(
                $baseName,
                $frame['mode'],
                $kid,
                $key,
                $frame['iv'],
                $frame['tag'],
                $frame['ct'],
            );
            if ($decoded !== null) {
                return $decoded;
            }
        }

        return null;
    }

    private function encodeCacheBlobV1(string $cipher): string
    {
        return self::STORE_BLOB_V1 . substr(hash('sha3-256', $cipher), 0, 8) . self::STORE_SEP . $cipher;
    }

    /**
     * @param array<string,mixed> $incoming
     * @throws \Random\RandomException
     * @throws \LengthException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function encryptAll(Response $response, array $incoming): Response
    {
        $setCookies = $response->getHeader('Set-Cookie');
        if ($setCookies === []) {
            return $response;
        }

        $jar = new CookieJar();
        foreach ($setCookies as $line) {
            $parts = $this->parseSetCookie($line);
            if ($parts === null || !str_starts_with($parts['name'], $this->cookiePrefix)) {
                $jar = $jar->raw($line);

                continue;
            }

            $this->assertSupportedProtectedName($parts['name']);
            $segments = $this->encryptSegments($parts['name'], rawurldecode($parts['value']));
            $lastIndex = max(array_keys($segments));
            $jar = $this->appendEncryptedSegments($jar, $parts['name'], $segments, $parts['attrs']);
            $jar = $this->expireStaleSegments($jar, $parts['name'], $lastIndex, $parts['attrs'], $incoming);
        }

        return $jar->apply($response->withoutHeader('Set-Cookie'));
    }

    /** @throws RandomException|RuntimeException */
    private function encryptBlob(string $baseName, #[\SensitiveParameter] string $plaintext): string
    {
        [$payload, $mode] = $this->bestCompress($plaintext);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $payload,
            'aes-256-gcm',
            $this->keys[$this->kid],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->aad($baseName, $this->kid, $mode),
        );
        if ($ciphertext === false) {
            throw new RuntimeException('Cookie encryption failed.');
        }

        return base64_encode(self::V1_BYTE . $mode . chr($this->kidByte()) . $iv . $tag . $ciphertext);
    }

    /**
     * @return non-empty-array<int,string>
     * @throws RandomException|LengthException|RuntimeException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function encryptSegments(string $baseName, #[\SensitiveParameter] string $plaintext): array
    {
        $cipher = $this->encryptBlob($baseName, $plaintext);
        if (strlen($cipher) <= $this->maxBytes) {
            return [1 => $cipher];
        }

        /** @var int<256,4096> $maxBytes Validated by the constructor. */
        $maxBytes = $this->maxBytes;
        $parts = str_split($cipher, $maxBytes);
        if (count($parts) <= 10) {
            return array_combine(range(1, count($parts)), $parts);
        }
        if ($this->store === null) {
            throw new LengthException('Encrypted cookie exceeds safe size even after chunking; enable server-side storage or reduce payload.');
        }
        $id = bin2hex(random_bytes(16));
        $item = $this->store->getItem(self::CACHE_PREFIX . $id);
        $item->set($this->encodeCacheBlobV1($cipher))->expiresAfter($this->storeTtl);
        if (!$this->store->save($item)) {
            throw new RuntimeException('Unable to persist oversized encrypted cookie payload.');
        }

        return [1 => self::MODE_STORE . $id];
    }

    /**
     * @param array<string,bool|string> $attrs
     * @param array<string,mixed> $incoming
     * @throws \InvalidArgumentException
     */
    private function expireStaleSegments(
        CookieJar $jar,
        string $baseName,
        int $lastIndex,
        array $attrs,
        array $incoming,
    ): CookieJar {
        $pattern = '/^' . preg_quote($baseName, '/') . '\.p(\d+)$/D';
        foreach ($incoming as $name => $_value) {
            if (preg_match($pattern, $name, $matches) !== 1) {
                continue;
            }
            $index = (int) $matches[1];
            if ($index <= $lastIndex) {
                continue;
            }
            $cookie = $this->cookieAttributeApplier->apply(
                Cookie::make($name, '', secure: false, httpOnly: false),
                $attrs,
            )->expire();
            $jar = $jar->add($cookie);
        }

        return $jar;
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function fromStore(string $id): mixed
    {
        if ($this->store === null) {
            return null;
        }
        $item = $this->store->getItem(self::CACHE_PREFIX . $id);

        return $item->isHit() ? $item->get() : null;
    }

    /** @return list<array{0:int,1:string}> */
    private function keysToTry(?int $kid): array
    {
        if ($kid === null) {
            return array_map(
                static fn(int $index, string $key): array => [$index, $key],
                array_keys($this->keys),
                $this->keys,
            );
        }

        return isset($this->keys[$kid]) ? [[$kid, $this->keys[$kid]]] : [];
    }

    /**
     * @phpstan-return int<0,255>
     * @psalm-return int<min,255>
     * @throws \RuntimeException
     */
    private function kidByte(): int
    {
        if ($this->kid > 255) {
            throw new RuntimeException('Key id must be within byte range.');
        }

        return $this->kid;
    }

    /** @return array{mode:string,kid:?int,iv:string,tag:string,ct:string}|null */
    private function parseCipherFrame(string $cipher): ?array
    {
        $raw = base64_decode($cipher, true);
        if ($raw === false) {
            return null;
        }

        $offset = 0;
        $v1 = ($raw[0] ?? null) === self::V1_BYTE;
        if ($v1) {
            $offset = 1;
        }
        $mode = $raw[$offset] ?? null;
        if (!is_string($mode)) {
            return null;
        }
        $offset++;

        $kid = null;
        if ($v1) {
            $kid = ord($raw[$offset] ?? "\x00");
            $offset++;
        }
        $iv = substr($raw, $offset, 12);
        $offset += 12;
        $tag = substr($raw, $offset, 16);
        $offset += 16;
        if (strlen($iv) !== 12 || strlen($tag) !== 16) {
            return null;
        }

        return ['mode' => $mode, 'kid' => $kid, 'iv' => $iv, 'tag' => $tag, 'ct' => substr($raw, $offset)];
    }

    /** @return array{name:string,value:string,attrs:array<string,bool|string>}|null */
    private function parseSetCookie(string $line): ?array
    {
        $chunks = array_map(trim(...), explode(';', $line));
        $first = $chunks[0];
        $separator = strpos($first, '=');
        if ($separator === false) {
            return null;
        }
        $name = substr($first, 0, $separator);
        $value = substr($first, $separator + 1);
        $attrs = [];
        for ($i = 1, $count = count($chunks); $i < $count; $i++) {
            if ($chunks[$i] === '') {
                continue;
            }
            $pair = explode('=', $chunks[$i], 2);
            $attrs[strtolower(trim($pair[0]))] = isset($pair[1]) ? trim($pair[1]) : true;
        }

        return ['name' => trim($name), 'value' => $value, 'attrs' => $attrs];
    }

    /**
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function resolveCipherInput(string $cipher): ?string
    {
        if (!str_starts_with($cipher, self::MODE_STORE)) {
            return $cipher;
        }

        $id = substr($cipher, strlen(self::MODE_STORE));
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            return null;
        }

        $stored = $this->fromStore($id);
        if (!is_string($stored) || !str_starts_with($stored, self::STORE_BLOB_V1)) {
            return null;
        }

        return $this->decodeCacheBlobV1($stored);
    }
}
