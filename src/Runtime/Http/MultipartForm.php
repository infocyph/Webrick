<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Runtime\Http;

use Infocyph\Webrick\Exceptions\HttpException;
use Infocyph\Webrick\Request\Core\StringBody;
use Infocyph\Webrick\Request\Core\UploadedFile;
use Infocyph\Webrick\Request\Core\UploadedFileCollection;
use Infocyph\Webrick\Support\HttpUtils;

/** Request-local decoder for a transport body already admitted by a byte ceiling. @internal */
final class MultipartForm
{
    private const int MAX_HEADER_BYTES = 8192;

    private const int MAX_PARTS = 256;

    /**
     * @return array{fields:array<string,mixed>,files:UploadedFileCollection}
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     * @throws \InvalidArgumentException
     */
    public static function decode(string $body, string $contentType): array
    {
        $delimiter = self::delimiter($body, $contentType);
        $cursor = strlen($delimiter);
        $fields = [];
        $files = [];
        $parts = 0;
        while (substr($body, $cursor, 2) !== '--') {
            if (++$parts > self::MAX_PARTS) {
                throw HttpException::payloadTooLarge('Too many multipart parts.');
            }
            [$headers, $value, $cursor] = self::part($body, $delimiter, $cursor);
            self::storePart($fields, $files, $headers, $value);
        }

        $tail = substr($body, $cursor + 2);
        if ($tail !== '' && $tail !== "\r\n") {
            throw HttpException::badRequest('Invalid multipart closing delimiter.');
        }

        $uploads = [];
        foreach (array_keys($files) as $name) {
            if ($files[$name] instanceof UploadedFile || is_array($files[$name])) {
                $uploads[$name] = $files[$name];
            }
        }

        return ['fields' => $fields, 'files' => new UploadedFileCollection($uploads)];
    }

    /** @throws \InvalidArgumentException */
    public static function validateLimit(?int $limit): void
    {
        if ($limit !== null && $limit <= 0) {
            throw new \InvalidArgumentException('maxMultipartBytes must be positive.');
        }
    }

    /**
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     * @throws \InvalidArgumentException
     */
    private static function delimiter(string $body, string $contentType): string
    {
        $boundary = self::parameters($contentType, 'multipart/form-data')['boundary'] ?? '';
        if (preg_match("~\A[0-9A-Za-z'()+_,./:=? -]{1,70}\z~D", $boundary) !== 1 || str_ends_with($boundary, ' ')) {
            throw HttpException::badRequest('Invalid multipart boundary.');
        }
        $delimiter = '--' . $boundary;
        if (!str_starts_with($body, $delimiter)) {
            throw HttpException::badRequest('Invalid multipart opening delimiter.');
        }

        return $delimiter;
    }

    /**
     * @return array<string,string>
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     */
    private static function headers(string $block): array
    {
        $headers = [];
        foreach (explode("\r\n", $block) as $line) {
            if (preg_match('/\A([A-Za-z0-9-]+):[ \t]*([^\x00-\x08\x0A-\x1F\x7F]*)\z/D', $line, $match) !== 1) {
                throw HttpException::badRequest('Malformed multipart part header.');
            }
            $name = strtolower($match[1]);
            if (isset($headers[$name]) || $name === 'content-transfer-encoding') {
                throw HttpException::badRequest('Unsupported multipart part header.');
            }
            $headers[$name] = trim($match[2]);
        }

        return $headers;
    }

    /**
     * @param array<string,mixed> $target
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     */
    private static function insert(array &$target, string $name, string|UploadedFile $value): void
    {
        if (strlen($name) > 256 || preg_match('/\A([A-Za-z_][A-Za-z0-9_.-]*)(?:\[[A-Za-z0-9_.-]*\]){0,8}\z/D', $name, $match) !== 1) {
            throw HttpException::badRequest('Invalid multipart field name.');
        }
        $root = $match[1];
        preg_match_all('/\[([A-Za-z0-9_.-]*)\]/', $name, $segments);
        $keys = $segments[1];
        if ($keys === []) {
            if (array_key_exists($root, $target)) {
                throw HttpException::badRequest('Duplicate multipart field.');
            }
            $target[$root] = $value;

            return;
        }
        $nested = $target[$root] ?? [];
        if (!is_array($nested)) {
            throw HttpException::badRequest('Conflicting multipart field shape.');
        }
        $target[$root] = self::insertNested($nested, $keys, $value);
    }

    /**
     * @param array<array-key,mixed> $target
     * @param list<string> $keys
     * @return array<array-key,mixed>
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     */
    private static function insertNested(array $target, array $keys, string|UploadedFile $value): array
    {
        $key = array_shift($keys);
        if ($key === null) {
            throw HttpException::badRequest('Invalid multipart field path.');
        }
        if (preg_match('/\A[0-9]+\z/D', $key) === 1 && (int) $key > 1_000_000) {
            throw HttpException::badRequest('Multipart numeric field index is too large.');
        }
        if ($key === '') {
            if ($keys === []) {
                $target[] = $value;
            } else {
                $target[] = self::insertNested([], $keys, $value);
            }

            return $target;
        }
        if ($keys === []) {
            if (array_key_exists($key, $target)) {
                throw HttpException::badRequest('Duplicate multipart field.');
            }
            $target[$key] = $value;

            return $target;
        }
        $nested = $target[$key] ?? [];
        if (!is_array($nested)) {
            throw HttpException::badRequest('Conflicting multipart field shape.');
        }
        $target[$key] = self::insertNested($nested, $keys, $value);

        return $target;
    }

    /** @throws \Infocyph\Webrick\Exceptions\HttpException */
    private static function nextDelimiter(string $body, string $needle, int $offset): int
    {
        $length = strlen($needle);
        while (($position = strpos($body, $needle, $offset)) !== false) {
            $suffix = substr($body, $position + $length, 2);
            if ($suffix === "\r\n" || ($suffix === '--' && (
                $position + $length + 2 === strlen($body)
                || substr($body, $position + $length + 2, 2) === "\r\n"
            ))) {
                return $position;
            }
            $offset = $position + $length;
        }

        throw HttpException::badRequest('Incomplete multipart body.');
    }

    /**
     * @return array<string,string>
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     * @throws \InvalidArgumentException
     */
    private static function parameters(string $header, string $expected): array
    {
        $tokens = HttpUtils::splitQuoted($header, ';', true);
        if ($tokens === null) {
            throw HttpException::badRequest('Invalid multipart media type or disposition.');
        }
        if (strtolower(array_shift($tokens) ?? '') !== $expected) {
            throw HttpException::badRequest('Invalid multipart media type or disposition.');
        }
        $parameters = [];
        foreach ($tokens as $token) {
            $equals = strpos($token, '=');
            if ($equals === false) {
                throw HttpException::badRequest('Invalid multipart parameter.');
            }
            $name = strtolower(trim(substr($token, 0, $equals)));
            if (preg_match('/\A[A-Za-z0-9_-]+\z/D', $name) !== 1 || isset($parameters[$name])) {
                throw HttpException::badRequest('Invalid or duplicate multipart parameter.');
            }
            $parameters[$name] = self::parameterValue(trim(substr($token, $equals + 1)));
        }

        return $parameters;
    }

    /** @throws \Infocyph\Webrick\Exceptions\HttpException */
    private static function parameterValue(string $value): string
    {
        if (preg_match('/\A"(?:[^"\\\\\x00-\x1F\x7F]|\\\\[\x20-\x7E])*"\z/D', $value) === 1) {
            $value = preg_replace('/\\\\(.)/s', '$1', substr($value, 1, -1));
            if (!is_string($value)) {
                throw HttpException::badRequest('Invalid multipart quoted parameter.');
            }
        } elseif (preg_match("/\A[A-Za-z0-9!#$%&'*+.^_|~\x60-]+\z/D", $value) !== 1) {
            throw HttpException::badRequest('Invalid multipart token parameter.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw HttpException::badRequest('Invalid multipart parameter bytes.');
        }

        return $value;
    }

    /**
     * @return array{0:array<string,string>,1:string,2:int}
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     */
    private static function part(string $body, string $delimiter, int $cursor): array
    {
        if (substr($body, $cursor, 2) !== "\r\n") {
            throw HttpException::badRequest('Invalid multipart delimiter.');
        }
        $start = $cursor + 2;
        $end = strpos($body, "\r\n\r\n", $start);
        if ($end === false || $end - $start > self::MAX_HEADER_BYTES) {
            throw HttpException::badRequest('Invalid multipart part headers.');
        }
        $headers = self::headers(substr($body, $start, $end - $start));
        $start = $end + 4;
        $end = self::nextDelimiter($body, "\r\n" . $delimiter, $start);

        return [$headers, substr($body, $start, $end - $start), $end + 2 + strlen($delimiter)];
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $files
     * @param array<string,string> $headers
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     * @throws \InvalidArgumentException
     */
    private static function storePart(array &$fields, array &$files, array $headers, string $value): void
    {
        $disposition = self::parameters($headers['content-disposition'] ?? '', 'form-data');
        $name = $disposition['name'] ?? '';
        $filename = $disposition['filename'] ?? null;
        if ($filename === null) {
            self::insert($fields, $name, $value);

            return;
        }
        if ($filename === '' && $value !== '') {
            throw HttpException::badRequest('Invalid empty multipart filename.');
        }
        self::insert($files, $name, new UploadedFile(
            new StringBody($value),
            strlen($value),
            $filename === '' ? UPLOAD_ERR_NO_FILE : UPLOAD_ERR_OK,
            $filename,
            $headers['content-type'] ?? null,
        ));
    }
}
