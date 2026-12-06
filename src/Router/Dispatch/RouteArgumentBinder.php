<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Dispatch;

use InvalidArgumentException;
use ReflectionFunctionAbstract;
use ReflectionNamedType;

/** Converts explicitly integer-typed route parameters at the handler boundary. */
final class RouteArgumentBinder
{
    /**
     * @template T
     * @param array<string,T> $arguments
     * @param list<string> $integerNames
     * @return array<string,T|int>
     * @throws InvalidArgumentException
     */
    public static function bind(array $arguments, array $integerNames): array
    {
        foreach ($integerNames as $name) {
            if (is_string($arguments[$name] ?? null)) {
                $arguments[$name] = self::integer($arguments[$name]);
            }
        }

        return $arguments;
    }

    /** @return list<string> */
    public static function integerParameters(ReflectionFunctionAbstract $reflection): array
    {
        $names = [];
        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === 'int') {
                $names[] = $parameter->getName();
            }
        }

        return $names;
    }

    /** @throws InvalidArgumentException */
    private static function integer(string $value): int
    {
        if (preg_match('/^[+-]?[0-9]+$/D', $value) !== 1) {
            throw new InvalidArgumentException('Route argument is not an integer.');
        }

        $digits = ltrim(ltrim($value, '+-'), '0');
        $normalized = $digits === '' ? '0' : (str_starts_with($value, '-') ? '-' : '') . $digits;
        $integer = filter_var($normalized, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new InvalidArgumentException('Route integer argument is outside the supported range.');
        }

        return $integer;
    }
}
