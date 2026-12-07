<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

/**
 * Owns immutable sharded-cache generation creation and manifest activation.
 */
final class ShardedCacheGeneration
{
    public const string DIRECTORY = '__directory.php';

    private const string MANIFEST = '__manifest.php';

    private const string METADATA = '__metadata.php';

    private const string POINTER = '__current';

    /** @throws \RuntimeException */
    public static function assertShardPathAvailable(string $file): void
    {
        // Generation paths are new; a repeated filename must never overwrite a shard.
        if (\file_exists($file) || \is_link($file)) {
            throw new \RuntimeException('Duplicate sharded route-cache filename; generation not published.');
        }
    }

    /**
     * @return array{0:string,1:string}
     * @throws \RuntimeException
     */
    public static function create(string $cacheDir): array
    {
        if (!\is_dir($cacheDir) && !\mkdir($cacheDir, 0775, true) && !\is_dir($cacheDir)) {
            throw new \RuntimeException("Cannot create cache dir {$cacheDir}");
        }

        $generation = 'generation-' . \date('YmdHis') . '-' . \bin2hex(\random_bytes(6));

        return [$generation, $cacheDir . \DIRECTORY_SEPARATOR . $generation];
    }

    /**
     * @return list<string>
     * @throws \RuntimeException
     */
    public static function middlewareRequirements(string $cacheDir, int $version, ?string $active = null): array
    {
        $active ??= self::resolve($cacheDir, $version);
        if ($active === null) {
            return [];
        }
        $metadata = $active . \DIRECTORY_SEPARATOR . self::METADATA;
        if (!\is_file($metadata)) {
            throw new \RuntimeException('Sharded route-cache metadata is missing. Rebuild the route cache.');
        }
        $blob = require $metadata;
        if (!\is_array($blob) || ($blob['_version'] ?? null) !== $version) {
            throw new \RuntimeException('Stale sharded route-cache metadata. Rebuild the route cache.');
        }

        return matcher_normalize_middleware_requirements($blob['_middleware'] ?? []);
    }

    /**
     * @param list<string> $middleware
     * @throws \RuntimeException
     */
    public static function publish(string $cacheDir, int $version, string $generation, array $middleware): void
    {
        self::writeMetadata($cacheDir, $version, $generation, $middleware);
        $pointer = $cacheDir . \DIRECTORY_SEPARATOR . self::POINTER;
        $temporary = self::stagePointer($pointer, $generation);

        try {
            self::writeManifest($cacheDir, $version, $generation, $middleware);

            // Without an existing pointer the published manifest already selects this generation.
            if (!self::ignoringWarnings(static fn(): bool => \rename($temporary, $pointer)) && self::resolvePointer($cacheDir) !== null) {
                throw new \RuntimeException('Unable to activate the new sharded route-cache generation.');
            }
        } finally {
            if (\is_link($temporary) || \is_file($temporary)) {
                self::ignoringWarnings(static fn(): bool => \unlink($temporary));
            }
        }
    }

    /**
     * @return array<array-key,array<array-key,true>>
     * @throws \RuntimeException
     */
    public static function readDirectory(string $active, int $version): array
    {
        $file = $active . \DIRECTORY_SEPARATOR . self::DIRECTORY;
        if (!\is_file($file)) {
            throw new \RuntimeException('Sharded route-cache directory is missing. Rebuild the route cache.');
        }
        $blob = require $file;
        if (!\is_array($blob) || ($blob['_version'] ?? null) !== $version || !\is_array($blob['_data'] ?? null)) {
            throw new \RuntimeException('Invalid sharded route-cache directory. Rebuild the route cache.');
        }
        $data = $blob['_data'];
        $hash = $blob['_hash'] ?? null;
        if (!\is_string($hash) || !\hash_equals($hash, \hash('xxh128', \serialize($data)))) {
            throw new \RuntimeException('Sharded route-cache directory hash mismatch.');
        }

        return self::validateDirectory($data);
    }

    /**
     * @throws \RuntimeException
     */
    public static function resolve(string $cacheDir, int $version): ?string
    {
        $pointed = self::resolvePointer($cacheDir);
        if ($pointed !== null) {
            $metadata = $pointed . \DIRECTORY_SEPARATOR . self::METADATA;
            if (!\is_file($metadata)) {
                throw new \RuntimeException('Sharded route-cache metadata is missing. Rebuild the route cache.');
            }
            $blob = require $metadata;
            if (!\is_array($blob) || ($blob['_version'] ?? null) !== $version) {
                throw new \RuntimeException('Stale sharded route-cache metadata. Rebuild the route cache.');
            }

            return $pointed;
        }

        $manifest = self::manifestPath($cacheDir);
        if (!\is_file($manifest)) {
            return null;
        }

        $blob = require $manifest;
        if (!\is_array($blob) || ($blob['_version'] ?? null) !== $version) {
            throw new \RuntimeException('Stale sharded route-cache manifest. Rebuild the route cache.');
        }
        $generation = $blob['_generation'] ?? null;
        if (!\is_string($generation)) {
            throw new \RuntimeException('Invalid sharded route-cache generation identifier.');
        }

        return self::activeDirectory($cacheDir, $generation);
    }

    /**
     * @throws \RuntimeException
     */
    private static function activeDirectory(string $cacheDir, string $generation): string
    {
        if (\preg_match('/^generation-[A-Za-z0-9-]+$/D', $generation) !== 1) {
            throw new \RuntimeException('Invalid sharded route-cache generation identifier.');
        }

        $active = $cacheDir . \DIRECTORY_SEPARATOR . $generation;
        if (!\is_dir($active)) {
            throw new \RuntimeException('Published sharded route-cache generation is missing.');
        }

        return $active;
    }

    private static function ignoringWarnings(\Closure $operation): mixed
    {
        \set_error_handler(static fn(): bool => true);

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }

    private static function manifestPath(string $cacheDir): string
    {
        return $cacheDir . \DIRECTORY_SEPARATOR . self::MANIFEST;
    }

    /**
     * @throws \RuntimeException
     */
    private static function resolvePointer(string $cacheDir): ?string
    {
        $pointer = $cacheDir . \DIRECTORY_SEPARATOR . self::POINTER;
        $generation = \is_link($pointer)
            ? self::ignoringWarnings(static fn(): string|false => \readlink($pointer))
            : null;
        // An older symlink may have been atomically replaced since is_link().
        if (!\is_string($generation) && \is_file($pointer)) {
            $generation = \file_get_contents($pointer, length: 256);
        }
        if ($generation === null) {
            return null;
        }
        if (!\is_string($generation)) {
            throw new \RuntimeException('Unable to read the sharded route-cache generation pointer.');
        }

        return self::activeDirectory($cacheDir, $generation);
    }

    /** @throws \RuntimeException */
    private static function stagePointer(string $pointer, string $generation): string
    {
        if (\function_exists('symlink')) {
            $link = \dirname($pointer) . \DIRECTORY_SEPARATOR . '.current-' . \bin2hex(\random_bytes(6));
            if (self::ignoringWarnings(static fn(): bool => \symlink($generation, $link))) {
                return $link;
            }
        }

        $temporary = matcher_allocate_atomic_cache_stage($pointer);
        $written = self::ignoringWarnings(static fn(): bool => \file_put_contents($temporary, $generation) === \strlen($generation)
            && \chmod($temporary, 0644));
        if (!$written) {
            self::ignoringWarnings(static fn(): bool => \unlink($temporary));

            throw new \RuntimeException('Unable to stage the sharded route-cache generation pointer.');
        }

        return $temporary;
    }

    /**
     * @param array<array-key,mixed> $data
     * @return array<array-key,array<array-key,true>>
     * @throws \RuntimeException
     */
    private static function validateDirectory(array $data): array
    {
        $directory = [];
        foreach ($data as $host => $buckets) {
            if (!\is_array($buckets) || $buckets === []) {
                throw new \RuntimeException('Invalid sharded route-cache host directory.');
            }
            if (\array_any($buckets, static fn(mixed $present): bool => $present !== true)) {
                throw new \RuntimeException('Invalid sharded route-cache directory entry.');
            }
            $directory[$host] = \array_fill_keys(\array_keys($buckets), true);
        }
        if (!isset($directory['*']['__root'])) {
            throw new \RuntimeException('Sharded route-cache directory is missing its wildcard root.');
        }

        return $directory;
    }

    /**
     * @param list<string> $middleware
     * @throws \RuntimeException
     */
    private static function writeManifest(string $cacheDir, int $version, string $generation, array $middleware): void
    {
        $php = "<?php\nreturn [\n"
            . "    '_version' => {$version},\n"
            . "    '_generation' => " . \var_export($generation, true) . ",\n"
            . "    '_middleware' => " . \var_export($middleware, true) . ",\n"
            . "];\n";

        matcher_write_validated_atomic_php_file(
            self::manifestPath($cacheDir),
            $php,
            static function (array $blob) use ($generation, $middleware, $version): void {
                if (($blob['_version'] ?? null) !== $version) {
                    throw new \UnexpectedValueException('Generated sharded manifest has an invalid format version.');
                }
                if (($blob['_generation'] ?? null) !== $generation) {
                    throw new \UnexpectedValueException('Generated sharded manifest has an invalid generation.');
                }
                if (($blob['_middleware'] ?? null) !== $middleware) {
                    throw new \UnexpectedValueException('Generated sharded manifest has invalid middleware metadata.');
                }
            },
        );
    }

    /**
     * @param list<string> $middleware
     * @throws \RuntimeException
     */
    private static function writeMetadata(string $cacheDir, int $version, string $generation, array $middleware): void
    {
        $file = $cacheDir . \DIRECTORY_SEPARATOR . $generation . \DIRECTORY_SEPARATOR . self::METADATA;
        $php = "<?php\nreturn [\n"
            . "    '_version' => {$version},\n"
            . "    '_middleware' => " . \var_export($middleware, true) . ",\n"
            . "];\n";
        matcher_write_validated_atomic_php_file(
            $file,
            $php,
            static function (array $blob) use ($middleware, $version): void {
                if (($blob['_version'] ?? null) !== $version || ($blob['_middleware'] ?? null) !== $middleware) {
                    throw new \UnexpectedValueException('Generated sharded metadata is invalid.');
                }
            },
        );
    }
}
