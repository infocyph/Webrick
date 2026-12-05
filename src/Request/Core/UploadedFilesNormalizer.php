<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Request\Core;

use Closure;

final class UploadedFilesNormalizer
{
    /**
     * @param array<string,mixed> $spec
     * @return array<string,UploadedFile|array<mixed>>
     * @throws \InvalidArgumentException
     */
    public static function normalise(array $spec): array
    {
        return $spec === [] ? [] : self::normaliseWith($spec, UploadedFile::fromSpec(...));
    }

    /**
     * @param array<string,mixed> $spec
     * @return array<string,UploadedFile|array<mixed>>
     * @throws \InvalidArgumentException
     */
    public static function normaliseSapi(array $spec): array
    {
        return $spec === [] ? [] : self::normaliseWith($spec, UploadedFile::fromSapiSpec(...));
    }

    /**
     * @param array<int|string,mixed> $part
     * @param Closure(array{tmp_name:string,size:?int,error:int,name:?string,type:?string}):UploadedFile $factory
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    private static function leafFile(array $part, mixed $tmpName, Closure $factory): UploadedFile
    {
        return $factory([
            'tmp_name' => is_string($tmpName) ? $tmpName : '',
            'size' => isset($part['size']) && is_int($part['size']) ? $part['size'] : null,
            'error' => isset($part['error']) && is_int($part['error']) ? $part['error'] : UPLOAD_ERR_NO_FILE,
            'name' => isset($part['name']) && is_string($part['name']) ? $part['name'] : null,
            'type' => isset($part['type']) && is_string($part['type']) ? $part['type'] : null,
        ]);
    }

    /**
     * @param Closure(array{tmp_name:string,size:?int,error:int,name:?string,type:?string}):UploadedFile $factory
     * @return UploadedFile|array<array-key,mixed>|null
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    private static function normalisePart(mixed $part, Closure $factory): UploadedFile|array|null
    {
        if ($part instanceof UploadedFile) {
            return $part;
        }
        if (!is_array($part)) {
            return null;
        }

        $tmpName = $part['tmp_name'] ?? '';
        if (!is_array($tmpName)) {
            return self::leafFile($part, $tmpName, $factory);
        }

        $size = $part['size'] ?? null;
        $error = $part['error'] ?? null;
        $name = $part['name'] ?? null;
        $type = $part['type'] ?? null;
        if (!is_array($size) || !is_array($error) || !is_array($name) || !is_array($type)) {
            return null;
        }

        return self::unwindNestedFiles([
            'tmp_name' => $tmpName,
            'size' => $size,
            'error' => $error,
            'name' => $name,
            'type' => $type,
        ], $factory);
    }

    /**
     * @param array<string,mixed> $spec
     * @param Closure(array{tmp_name:string,size:?int,error:int,name:?string,type:?string}):UploadedFile $factory
     * @return array<string,UploadedFile|array<mixed>>
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    private static function normaliseWith(array $spec, Closure $factory): array
    {
        $out = [];
        foreach ($spec as $name => $part) {
            $normalized = self::normalisePart($part, $factory);
            if ($normalized !== null) {
                $out[$name] = $normalized;
            }
        }

        return $out;
    }

    /**
     * @param array{tmp_name:array<int|string,mixed>,size:array<int|string,mixed>,error:array<int|string,mixed>,name:array<int|string,mixed>,type:array<int|string,mixed>} $bag
     * @param Closure(array{tmp_name:string,size:?int,error:int,name:?string,type:?string}):UploadedFile $factory
     * @return array<array-key,UploadedFile|array<array-key,mixed>>
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    private static function unwindNestedFiles(array $bag, Closure $factory): array
    {
        $out = [];
        foreach ($bag['tmp_name'] as $idx => $tmpName) {
            $size = $bag['size'][$idx] ?? null;
            $error = $bag['error'][$idx] ?? null;
            $name = $bag['name'][$idx] ?? null;
            $type = $bag['type'][$idx] ?? null;

            if (is_array($tmpName)) {
                if (!is_array($size) || !is_array($error) || !is_array($name) || !is_array($type)) {
                    continue;
                }
                $out[$idx] = self::unwindNestedFiles([
                    'tmp_name' => $tmpName,
                    'size' => $size,
                    'error' => $error,
                    'name' => $name,
                    'type' => $type,
                ], $factory);

                continue;
            }

            $out[$idx] = self::leafFile([
                'size' => $size,
                'error' => $error,
                'name' => $name,
                'type' => $type,
            ], $tmpName, $factory);
        }

        return $out;
    }
}
