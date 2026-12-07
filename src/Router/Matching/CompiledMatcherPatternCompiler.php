<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

use Infocyph\Webrick\Router\Constraint\Registry as ConstraintRegistry;
use LogicException;
use UnexpectedValueException;

/**
 * Internal PCRE construction helpers for the compiled matcher IR.
 *
 * @phpstan-type SegmentSpec array<string,mixed>
 */
final class CompiledMatcherPatternCompiler
{
    /** @param list<SegmentSpec> $segments */
    public static function isCompilable(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (($segment['type'] ?? null) !== 'var') {
                continue;
            }

            $regex = $segment['regex'] ?? null;
            if (!is_string($regex) || !ConstraintRegistry::isCombinedPcreSafeSegmentRegex($regex)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<SegmentSpec> $segments
     * @param array<string,string> $fragments Compile-bucket-local normalized segment patterns.
     * @return array{0:string,1:list<string>}
     * @throws \UnexpectedValueException
     * @throws \LogicException
     */
    public static function positionalPattern(array $segments, array &$fragments = []): array
    {
        if ($segments === []) {
            return ['/*', []];
        }

        $parts = [];
        $params = [];
        foreach ($segments as $segment) {
            $type = $segment['type'] ?? null;
            if ($type === 'lit') {
                $literal = $segment['val'] ?? null;
                if (!is_string($literal)) {
                    throw new UnexpectedValueException('Compiled matcher literal is invalid.');
                }
                $parts[] = preg_quote($literal, '~');

                continue;
            }
            if ($type !== 'var') {
                throw new UnexpectedValueException('Compiled matcher segment type is invalid.');
            }

            $regex = $segment['regex'] ?? null;
            $name = $segment['name'] ?? null;
            if (!is_string($regex) || !is_string($name) || $name === '') {
                throw new LogicException('Non-PCRE matcher segment cannot enter the positional fast lane.');
            }

            $inner = $fragments[$regex] ??= self::nonCapturing(self::segmentInner($regex));
            $parts[] = '(' . $inner . ')';
            $params[] = $name;
        }

        return ['/*' . implode('/', $parts) . '/*', $params];
    }

    /**
     * @param list<SegmentSpec> $segments
     * @param array<string,string> $fragments Compile-bucket-local normalized segment patterns.
     * @return non-empty-string
     * @throws \UnexpectedValueException
     * @throws \LogicException
     */
    public static function predicate(array $segments, array &$fragments = []): string
    {
        if ($segments === []) {
            return '~\\A/*\\z~D';
        }

        $parts = [];
        foreach ($segments as $segment) {
            $type = $segment['type'] ?? null;
            if ($type === 'lit') {
                $literal = $segment['val'] ?? null;
                if (!is_string($literal)) {
                    throw new UnexpectedValueException('Compiled matcher literal is invalid.');
                }
                $parts[] = preg_quote($literal, '~');

                continue;
            }
            if ($type !== 'var' || !is_string($segment['regex'] ?? null)) {
                throw new LogicException('Non-PCRE matcher segment cannot enter allowed-method fast dispatch.');
            }

            $regex = $segment['regex'];
            $inner = $fragments[$regex] ??= self::nonCapturing(self::segmentInner($regex));
            $parts[] = '(?:' . $inner . ')';
        }

        $regex = '~\\A/*' . implode('/', $parts) . '/*\\z~D';
        if (preg_match($regex, '') === false) {
            throw new UnexpectedValueException('Failed to compile allowed-method route predicate.');
        }

        return $regex;
    }

    private static function escapeDelimiter(string $pattern, string $delimiter): string
    {
        $out = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === $delimiter && self::isUnescaped($pattern, $i)) {
                $out .= '\\';
            }
            $out .= $char;
        }

        return $out;
    }

    private static function isUnescaped(string $pattern, int $offset): bool
    {
        $slashes = 0;
        for ($index = $offset - 1; $index >= 0 && $pattern[$index] === '\\'; $index--) {
            $slashes++;
        }

        return ($slashes % 2) === 0;
    }

    private static function nonCapturing(string $inner): string
    {
        $out = '';
        $escaped = false;
        $class = false;
        for ($i = 0, $length = strlen($inner); $i < $length; $i++) {
            $char = $inner[$i];
            if ($escaped) {
                $out .= $char;
                $escaped = false;

                continue;
            }
            if ($char === '\\') {
                $out .= $char;
                $escaped = true;

                continue;
            }
            if ($char === '[' || ($char === ']' && $class)) {
                $class = $char === '[';
                $out .= $char;

                continue;
            }
            $out .= !$class && $char === '(' && ($inner[$i + 1] ?? '') !== '?' ? '(?:' : $char;
        }

        return $out;
    }

    /**
     * @throws \UnexpectedValueException
     */
    private static function segmentInner(string $regex): string
    {
        if (!str_starts_with($regex, '#\\A') || !str_ends_with($regex, '\\z#D')) {
            throw new UnexpectedValueException('Compiled matcher segment regex has an unsupported form.');
        }

        $inner = substr($regex, 3, -4);
        if ($inner === '') {
            throw new UnexpectedValueException('Compiled matcher segment regex cannot be empty.');
        }

        return self::escapeDelimiter($inner, '~');
    }
}
