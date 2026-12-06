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
    ): Request {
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
     * @param array<string,mixed> $source
     */
    private static function stringValue(array $source, string $key, string $default = ''): string
    {
        $value = $source[$key] ?? null;

        return is_string($value) ? $value : $default;
    }
}
