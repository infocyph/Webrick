<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Build;

use Closure;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Router\Dispatch\MiddlewareAliases;
use Infocyph\Webrick\Router\Dispatch\RuntimeMiddlewareDescriptor;
use Infocyph\Webrick\Router\Route\CompiledRoute;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/** Build-plane handler and middleware inspector. */
final class HandlerCompiler
{
    /**
     * @throws \InvalidArgumentException
     */
    public function compile(CompiledRoute $route): ExecutionPlan
    {
        $handler = $this->normalizeHandler($route->getHandler());
        $middleware = $this->compileMiddlewareList($route->getMiddlewares());
        $parameters = $this->reflect($handler)->getParameters();
        [$routeArguments, $integerArguments] = $this->routeArgumentNames($parameters, $route->getVariables());
        $terminalKind = $this->terminalKind($handler, $parameters, $routeArguments);
        $kind = $middleware === [] ? $terminalKind : ExecutionKind::MIDDLEWARE_PIPELINE;

        return new ExecutionPlan(
            routeId: RouteIdentity::forRoute($route),
            kind: $kind,
            terminalKind: $terminalKind,
            handler: $handler,
            middleware: $middleware,
            routeArguments: $routeArguments,
            capabilities: $this->capabilities(
                $route,
                $parameters,
                $kind,
                $terminalKind,
                $this->middlewareRequiresScope($middleware),
                $routeArguments,
            ),
            integerRouteArguments: $integerArguments,
        );
    }

    /**
     * @param list<mixed> $middleware
     * @return list<mixed>
     * @throws \InvalidArgumentException
     */
    public function compileMiddlewareList(array $middleware): array
    {
        $compiled = [];
        foreach ($middleware as $entry) {
            if (is_string($entry)) {
                $alias = strtolower(trim(explode(':', $entry, 2)[0]));
                if ($alias !== '' && MiddlewareAliases::has($alias)) {
                    $entry = MiddlewareAliases::compileString($entry);
                }
            }
            $compiled[] = $this->normalizeMiddlewareDescriptor($entry);
        }

        return $compiled;
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param list<string> $routeArguments
     */
    private function allParametersAreDirectRouteArguments(array $parameters, array $routeArguments): bool
    {
        $set = array_fill_keys($routeArguments, true);

        return array_all($parameters, static function (ReflectionParameter $parameter) use ($set): bool {
            if (!isset($set[$parameter->getName()])) {
                return false;
            }
            $type = $parameter->getType();

            return $type === null || ($type instanceof ReflectionNamedType && $type->isBuiltin());
        });
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param list<string> $routeArguments
     */
    private function capabilities(
        CompiledRoute $route,
        array $parameters,
        ExecutionKind $kind,
        ExecutionKind $terminalKind,
        bool $middlewareRequiresScope,
        array $routeArguments,
    ): int {
        $mask = 0;
        if ($this->reflectionNeedsRequest($parameters) || $kind === ExecutionKind::MIDDLEWARE_PIPELINE) {
            $mask |= RouteCapability::REQUEST;
        }
        if ($terminalKind === ExecutionKind::COMPILED_INVOKE || $middlewareRequiresScope) {
            $mask |= RouteCapability::SCOPE;
        }
        if ($kind === ExecutionKind::MIDDLEWARE_PIPELINE) {
            $mask |= RouteCapability::MIDDLEWARE;
        }
        if ($route->getDomain() !== null && $route->getDomain() !== '' && $route->getDomain() !== '*') {
            $mask |= RouteCapability::DOMAIN;
        }
        if ($route->getCorsPolicy() !== null) {
            $mask |= RouteCapability::CORS;
        }
        if ($route->getProduces() !== null) {
            $mask |= RouteCapability::PRODUCES;
        }
        if ($routeArguments !== []) {
            $mask |= RouteCapability::ROUTE_ARGS;
        }

        return $mask;
    }

    /** @param list<mixed> $middleware */
    private function middlewareRequiresScope(array $middleware): bool
    {
        return array_any($middleware, fn($descriptor) => !is_callable($descriptor) || (is_string($descriptor) && !function_exists($descriptor)));
    }

    /**
     * @param array{0:object|string,1:string}|string|callable $handler
     * @return array{0:object|string,1:string}|string|callable
     * @throws \InvalidArgumentException
     */
    private function normalizeHandler(array|string|callable $handler): array|string|callable
    {
        if (is_array($handler) && is_object($handler[0]) && is_callable($handler)) {
            return Closure::fromCallable($handler);
        }
        if (is_object($handler) && !$handler instanceof Closure) {
            return Closure::fromCallable($handler);
        }
        if (!is_string($handler)) {
            return $handler;
        }

        return $this->normalizeStringHandler($handler);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function normalizeMiddlewareDescriptor(mixed $entry): mixed
    {
        if ($entry instanceof RuntimeMiddlewareDescriptor || is_callable($entry)) {
            return $entry;
        }
        if (!is_string($entry)) {
            throw new InvalidArgumentException('Unsupported middleware descriptor at build time.');
        }

        return $this->normalizeStringMiddlewareDescriptor($entry);
    }

    /**
     * @return array{0:string,1:string}|string
     * @throws \InvalidArgumentException
     */
    private function normalizeStringHandler(string $handler): array|string
    {
        foreach (['::', '@'] as $separator) {
            $position = strpos($handler, $separator);
            if ($position === false) {
                continue;
            }
            $class = trim(substr($handler, 0, $position));
            $method = trim(substr($handler, $position + strlen($separator)));
            if ($class === '' || $method === '' || !class_exists($class) || !method_exists($class, $method)) {
                throw new InvalidArgumentException("Invalid route handler '{$handler}'.");
            }

            return [$class, $method];
        }

        if (function_exists($handler)) {
            return $handler;
        }
        if (class_exists($handler) && method_exists($handler, '__invoke')) {
            return [$handler, '__invoke'];
        }

        throw new InvalidArgumentException("Route handler '{$handler}' is not resolvable at build time.");
    }

    /**
     * @return array{0:class-string,1:string}|string
     * @throws \InvalidArgumentException
     */
    private function normalizeStringMiddlewareDescriptor(string $entry): array|string
    {
        if (class_exists($entry) && method_exists($entry, '__invoke')) {
            return [$entry, '__invoke'];
        }
        $separator = strpos($entry, '::');
        if ($separator !== false) {
            $class = substr($entry, 0, $separator);
            $method = substr($entry, $separator + 2);
            if ($class !== '' && $method !== '' && class_exists($class) && method_exists($class, $method)) {
                /** @var class-string $class */
                return [$class, $method];
            }
        }
        if (function_exists($entry)) {
            return $entry;
        }

        throw new InvalidArgumentException("Unknown middleware descriptor '{$entry}' during route compilation.");
    }

    private function parameterIsRequest(ReflectionParameter $parameter): bool
    {
        if ($parameter->getName() === 'request') {
            return true;
        }
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return false;
        }

        $name = $type->getName();
        if (in_array($name, ['self', 'static', 'parent'], true)) {
            return false;
        }

        return is_a(Request::class, $name, true);
    }

    /**
     * @param array{0:object|string,1:string}|string|callable $handler
     * @throws \InvalidArgumentException
     */
    private function reflect(array|string|callable $handler): ReflectionFunctionAbstract
    {
        if ($handler instanceof Closure) {
            return new ReflectionFunction($handler);
        }
        if (is_array($handler)) {
            $target = $handler[0];
            if (is_string($target) && !class_exists($target) && !interface_exists($target)) {
                throw new InvalidArgumentException('Unable to inspect an unknown route handler class.');
            }

            return new ReflectionMethod($target, $handler[1]);
        }
        if (is_string($handler) && function_exists($handler)) {
            return new ReflectionFunction($handler);
        }
        if (is_object($handler)) {
            return new ReflectionMethod($handler, '__invoke');
        }

        throw new InvalidArgumentException('Unable to inspect route handler during compilation.');
    }

    /** @param list<ReflectionParameter> $parameters */
    private function reflectionNeedsRequest(array $parameters): bool
    {
        return array_any(
            $parameters,
            fn(ReflectionParameter $parameter): bool => $this->parameterIsRequest($parameter),
        );
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param list<string> $routeVariables
     * @return array{0:list<string>,1:list<string>}
     */
    private function routeArgumentNames(array $parameters, array $routeVariables): array
    {
        $available = array_fill_keys($routeVariables, true);
        $arguments = [];
        $integers = [];
        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            if (!isset($available[$name])) {
                continue;
            }
            $arguments[] = $name;
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === 'int') {
                $integers[] = $name;
            }
        }

        return [$arguments, $integers];
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param list<string> $routeArguments
     */
    private function terminalKind(
        mixed $handler,
        array $parameters,
        array $routeArguments,
    ): ExecutionKind {
        if (!is_callable($handler)) {
            return ExecutionKind::COMPILED_INVOKE;
        }

        if ($parameters === []) {
            return ExecutionKind::DIRECT_ZERO_ARG;
        }
        if (count($parameters) === 1 && $this->parameterIsRequest($parameters[0])) {
            return ExecutionKind::DIRECT_REQUEST;
        }
        if ($routeArguments !== [] && $this->allParametersAreDirectRouteArguments($parameters, $routeArguments)) {
            return ExecutionKind::DIRECT_ROUTE_ARGS;
        }

        return ExecutionKind::COMPILED_INVOKE;
    }
}
