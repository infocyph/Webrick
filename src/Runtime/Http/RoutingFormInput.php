<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Runtime\Http;

use Closure;
use Infocyph\Webrick\Constants\HttpMethodEnum;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Support\HttpUtils;

final readonly class RoutingFormInput
{
    /**
     * Resolve form data only when routing can observe a `_method` field.
     *
     * @param array<string,mixed> $server
     * @param Closure():array<string,mixed> $resolve
     * @return array<string,mixed>
     */
    public static function resolve(array $server, Closure $resolve): array
    {
        return self::requiresForm($server) ? $resolve() : [];
    }

    /** @param array<string,mixed> $server */
    public static function requiresForm(array $server): bool
    {
        $method = $server['REQUEST_METHOD'] ?? null;
        if (!is_string($method) || HttpMethodEnum::normalize($method) !== HttpMethodEnum::POST->value) {
            return false;
        }
        if (!Request::getMethodParamOverride()) {
            return false;
        }

        foreach (['HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_HTTP_METHOD_OVERRIDE'] as $key) {
            $header = $server[$key] ?? null;
            if (is_string($header) && $header !== '') {
                return false;
            }
        }

        $contentType = $server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? null;
        if (!is_string($contentType) || !HttpUtils::isFormContentType($contentType)) {
            return false;
        }

        return true;
    }
}
