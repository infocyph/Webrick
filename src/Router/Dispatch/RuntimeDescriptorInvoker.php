<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Dispatch;

use Closure;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use UnexpectedValueException;

/** Resolves Webrick runtime descriptors through the finalized InterMix runtime. */
final readonly class RuntimeDescriptorInvoker
{
    public function __construct(private RuntimeContainerInterface $runtime) {}

    /**
     * Resolve declared services with their configured lifetime; fresh construction
     * is reserved for classes that have no explicit container definition.
     * @param class-string $class
     * @throws \InvalidArgumentException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function instance(string $class, bool $allowUnboundFallback = false): object
    {
        if ($this->runtime->has($class)) {
            $instance = $this->runtime->get($class);
            if (!is_object($instance)) {
                throw new UnexpectedValueException('Runtime resolver service must be an object.');
            }

            return $instance;
        }

        if (!$allowUnboundFallback) {
            return $this->runtime->make($class);
        }

        try {
            return $this->runtime->make($class);
        } catch (\Throwable $error) {
            $reflection = new \ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            if ($reflection->isInstantiable() && ($constructor === null || array_all($constructor->getParameters(), static fn(\ReflectionParameter $parameter): bool => $parameter->isOptional()))) {
                try {
                    return $reflection->newInstance();
                } catch (\ReflectionException $reflectionError) {
                    throw new \InvalidArgumentException("Failed to instantiate middleware class '{$class}'.", 0, $reflectionError);
                }
            }

            throw new \InvalidArgumentException("Failed to instantiate middleware class '{$class}'.", 0, $error);
        }
    }

    /**
     * @param array<array-key,mixed>|callable|string $descriptor
     * @param array<int|string,mixed> $arguments
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     */
    public function resolve(array|callable|string $descriptor, array $arguments = [], bool $middleware = false): mixed
    {
        if (is_array($descriptor)) {
            return $this->resolveArray($descriptor, $arguments, $middleware);
        }
        if (is_string($descriptor)) {
            return $this->resolveString($descriptor, $arguments);
        }

        return $this->runtime->invoke($descriptor, $arguments);
    }

    /**
     * @param array<array-key,mixed> $descriptor
     * @param array<int|string,mixed> $arguments
     * @throws \UnexpectedValueException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \InvalidArgumentException
     */
    private function resolveArray(array $descriptor, array $arguments, bool $middleware): mixed
    {
        if (
            count($descriptor) !== 2
            || !is_string($descriptor[0])
            || !is_string($descriptor[1])
            || !class_exists($descriptor[0])
        ) {
            throw new UnexpectedValueException('Runtime resolver array must contain a class and method.');
        }

        if (is_callable($descriptor)) {
            return $this->runtime->invoke(Closure::fromCallable($descriptor), $arguments);
        }

        $instance = $this->instance($descriptor[0], allowUnboundFallback: $middleware && $descriptor[1] === '__invoke');
        $callable = [$instance, $descriptor[1]];
        if (!is_callable($callable)) {
            throw new UnexpectedValueException('Runtime resolver method is not callable.');
        }

        return $this->runtime->invoke(Closure::fromCallable($callable), $arguments);
    }

    /**
     * @param array<int|string,mixed> $arguments
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \UnexpectedValueException
     */
    private function resolveString(string $descriptor, array $arguments): mixed
    {
        if (function_exists($descriptor)) {
            return $this->runtime->invoke(Closure::fromCallable($descriptor), $arguments);
        }
        if ($this->runtime->has($descriptor)) {
            return $this->resolveValue($this->runtime->get($descriptor), $arguments);
        }
        if (class_exists($descriptor)) {
            return $this->runtime->make($descriptor, $arguments);
        }

        throw new UnexpectedValueException("Runtime resolver '{$descriptor}' is not resolvable.");
    }

    /**
     * @param array<int|string,mixed> $arguments
     */
    private function resolveValue(mixed $resolved, array $arguments): mixed
    {
        if (!is_callable($resolved)) {
            return $resolved;
        }

        return $this->runtime->invoke(Closure::fromCallable($resolved), $arguments);
    }
}
