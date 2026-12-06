<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Runtime\Http;

use Infocyph\Webrick\Constants\HttpMethodEnum;
use Infocyph\Webrick\Constants\MediaTypeEnum;
use Infocyph\Webrick\Exceptions\HttpException;
use Infocyph\Webrick\Interfaces\BodyStream;
use Infocyph\Webrick\Request\Core\StringBody;
use Infocyph\Webrick\Request\Core\UploadedFileCollection;
use Infocyph\Webrick\Request\Core\Uri;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Support\HttpUtils;

/** Build a full Request only after the compiled execution plan asks for one. */
final readonly class TransportRequestFactory
{
    /**
     * @param array<string,mixed> $server
     * @param array<string,string|list<string>> $headers
     * @param array<string,mixed>|object|null $parsed
     * @param array<string,mixed>|UploadedFileCollection $files
     * @param array<string,mixed>|null $query
     * @param array<string,mixed> $cookies
     * @throws \InvalidArgumentException
     */
    public static function fromParts(
        array $server,
        array $headers,
        string|BodyStream $body = '',
        array|object|null $parsed = null,
        array|UploadedFileCollection $files = [],
        ?array $query = null,
        array $cookies = [],
    ): Request {
        $protocol = self::stringValue($server, 'SERVER_PROTOCOL', 'HTTP/1.1');
        $httpVersion = str_starts_with($protocol, 'HTTP/') ? substr($protocol, 5) : '1.1';

        return new Request(
            HttpMethodEnum::normalize(self::stringValue($server, 'REQUEST_METHOD', HttpMethodEnum::GET->value)),
            Uri::fromServerParams($server),
            $server,
            $headers,
            is_string($body) ? new StringBody($body) : $body,
            $httpVersion,
            $parsed,
            $files,
            query: $query,
            cookies: $cookies,
        );
    }

    /**
     * @param array<string,mixed> $server
     * @param array<string,string|list<string>> $headers
     * @param array<string,mixed>|null $form
     * @param array<string,mixed> $cookies
     * @throws \Infocyph\Webrick\Exceptions\HttpException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \OverflowException
     */
    public static function fromRunwireParts(
        array $server,
        array $headers,
        RunwireRequestBodyStream $bodyStream,
        ?string $rawForm,
        ?array $form,
        string $contentType,
        ?int $maxMultipartBytes,
        array $cookies,
        ?UploadedFileCollection $multipartFiles = null,
    ): Request {
        if ($multipartFiles !== null && $rawForm !== null) {
            return self::fromParts($server, $headers, $rawForm, $form, $multipartFiles, cookies: $cookies);
        }
        if ($maxMultipartBytes === null || HttpUtils::baseMediaType($contentType) !== MediaTypeEnum::MULTIPART_FORM_DATA->base()) {
            return self::fromParts($server, $headers, $rawForm ?? $bodyStream, $form, cookies: $cookies);
        }

        try {
            $body = $bodyStream->getContentsUpTo($maxMultipartBytes);
            if ($body === null) {
                throw HttpException::payloadTooLarge('Multipart request body exceeds the configured limit.');
            }
            $multipart = MultipartForm::decode($body, $contentType);

            return self::fromParts($server, $headers, $body, $multipart['fields'], $multipart['files'], cookies: $cookies);
        } finally {
            // Only this view is closed; Runwire still owns transport cleanup.
            $bodyStream->close();
        }
    }

    /**
     * @return array{raw:?string,fields:array<string,mixed>,files:?UploadedFileCollection,rejection:?Response}|null
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \OverflowException
     */
    public static function resolveRunwireRoutingForm(
        RunwireRequestBodyStream $bodyStream,
        string $contentType,
        int $maxRoutingFormBytes,
        ?int $maxMultipartBytes,
    ): ?array {
        $mediaType = HttpUtils::baseMediaType($contentType);
        $limit = match ($mediaType) {
            MediaTypeEnum::FORM_URLENCODED->base() => $maxRoutingFormBytes,
            MediaTypeEnum::MULTIPART_FORM_DATA->base() => $maxMultipartBytes === null ? null : min($maxRoutingFormBytes, $maxMultipartBytes),
            default => null,
        };
        if ($limit === null) {
            return null;
        }
        $raw = $bodyStream->getContentsUpTo($limit);
        if ($raw === null) {
            return self::rejectedRoutingForm(413);
        }
        if ($mediaType === MediaTypeEnum::MULTIPART_FORM_DATA->base()) {
            try {
                $multipart = MultipartForm::decode($raw, $contentType);

                return ['raw' => $raw, 'fields' => $multipart['fields'], 'files' => $multipart['files'], 'rejection' => null];
            } catch (HttpException $error) {
                return self::rejectedRoutingForm($error->getStatusCode());
            } finally {
                $bodyStream->close();
            }
        }
        parse_str($raw, $parsed);
        /** @var array<array-key,string|array<array-key,mixed>> $parsed Native form parsing produces strings or nested arrays. */

        return ['raw' => $raw, 'fields' => self::stringMap($parsed), 'files' => null, 'rejection' => null];
    }

    /**
     * @return array{raw:null,fields:array<string,mixed>,files:null,rejection:Response}
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private static function rejectedRoutingForm(int $status): array
    {
        return [
            'raw' => null,
            'fields' => [],
            'files' => null,
            'rejection' => Response::json(
                ['error' => $status === 413 ? 'payload_too_large' : 'invalid_multipart'],
                $status,
                ['Cache-Control' => 'no-store'],
            ),
        ];
    }

    /**
     * @param array<array-key,string|array<array-key,mixed>> $value
     * @return array<string,string|array<array-key,mixed>>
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

    /**
     * @param array<string,mixed> $source
     */
    private static function stringValue(array $source, string $key, string $default = ''): string
    {
        $value = $source[$key] ?? null;

        return is_string($value) ? $value : $default;
    }
}
