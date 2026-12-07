<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Dispatch;

use Infocyph\Webrick\Exceptions\HttpException;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Build\CompiledRouterArtifact;
use Infocyph\Webrick\Router\Build\ExecutionKind;
use Infocyph\Webrick\Router\Build\ExecutionPlan;
use Infocyph\Webrick\Router\Build\RouteCapability;
use Infocyph\Webrick\Runtime\InterMixRuntime;
use JsonSerializable;
use UnexpectedValueException;

/** Runtime-plane dispatcher for already-compiled route execution plans. */
final class RuntimeDispatcher
{
    private readonly bool $hasGlobalMiddleware;

    private readonly RuntimeDescriptorInvoker $resolver;

    /** @var array<string,CompiledMiddlewarePipeline> */
    private array $pipelines = [];

    /** @var list<mixed>|null */
    private ?array $postGlobal = null;

    /** @var list<mixed>|null */
    private ?array $preGlobal = null;

    public function __construct(
        private readonly InterMixRuntime $runtime,
        private readonly CompiledRouterArtifact $artifact,
    ) {
        $this->resolver = new RuntimeDescriptorInvoker($runtime->container());
        $this->hasGlobalMiddleware = $artifact->hasGlobalMiddleware();
    }

    /**
     * @param array<string,string> $vars
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws HttpException
     */
    public function dispatch(int $routeIndex, ExecutionPlan $plan, Request $request, array $vars): Response
    {
        // CORS/Produces presence is immutable build-time route metadata.
        // Avoid hydrating matcher-only CompiledRoute objects for ordinary routes.
        $attributes = ($plan->capabilities & (RouteCapability::CORS | RouteCapability::PRODUCES)) !== 0
            ? $this->artifact->routeAttributesForIndex($routeIndex)
            : [];
        if ($vars !== []) {
            $attributes['route_params'] = $vars;
            $attributes['route.params'] = $vars;
            $attributes['params'] = $vars;
        }
        if ($attributes !== []) {
            $request = $request->withAttributes($attributes);
        }

        if ($plan->kind !== ExecutionKind::MIDDLEWARE_PIPELINE && !$this->hasGlobalMiddleware) {
            return $this->invokeTerminal($plan, $request, $vars);
        }

        $pipeline = $this->pipelineFor($plan);

        return $pipeline instanceof CompiledMiddlewarePipeline
            ? $pipeline->handle($request)
            : $this->invokeTerminal($plan, $request, $vars);
    }

    /**
     * @param array<string,string> $vars
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws HttpException
     */
    public function dispatchDirectRouteArgs(ExecutionPlan $plan, array $vars): Response
    {
        /** @var callable $handler */
        $handler = $plan->handler;

        return $this->response($handler(...$this->orderedRouteArguments($plan, $vars)));
    }

    public function dispatchDirectZeroArg(ExecutionPlan $plan): Response
    {
        /** @var callable $handler */
        $handler = $plan->handler;

        return $this->response($handler());
    }

    /**
     * @param array<string,string> $vars
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws HttpException
     */
    public function dispatchWithoutRequest(ExecutionPlan $plan, array $vars): Response
    {
        if ($plan->requiresRequest() || $plan->kind === ExecutionKind::MIDDLEWARE_PIPELINE) {
            throw new UnexpectedValueException('Execution plan requires a full Request.');
        }

        return match ($plan->terminalKind) {
            ExecutionKind::DIRECT_ZERO_ARG => $this->dispatchDirectZeroArg($plan),
            ExecutionKind::DIRECT_ROUTE_ARGS => $this->dispatchDirectRouteArgs($plan, $vars),
            ExecutionKind::COMPILED_INVOKE => $this->response($this->resolveDescriptor($plan->resolverSpec(), RouteArgumentBinder::bind($vars, $plan->integerRouteArguments))),
            ExecutionKind::DIRECT_REQUEST, ExecutionKind::MIDDLEWARE_PIPELINE => throw new UnexpectedValueException(
                'Execution plan cannot run without Request.',
            ),
        };
    }

    public function hasGlobalMiddleware(): bool
    {
        return $this->hasGlobalMiddleware;
    }

    /**
     * @throws \UnexpectedValueException
     */
    public function pipelineRequiresScope(ExecutionPlan $plan): bool
    {
        if ($plan->kind !== ExecutionKind::MIDDLEWARE_PIPELINE && !$this->hasGlobalMiddleware) {
            return false;
        }

        return $this->pipelineFor($plan)?->requiresScope() ?? false;
    }

    /**
     * @param array<string,string> $vars
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws HttpException
     */
    private function invokeTerminal(ExecutionPlan $plan, Request $request, array $vars): Response
    {
        if (!$plan->requiresRequest() && $plan->terminalKind !== ExecutionKind::DIRECT_REQUEST) {
            return $this->dispatchWithoutRequest($plan, $vars);
        }

        /** @var callable $direct */
        $direct = $plan->handler;
        $result = match ($plan->terminalKind) {
            ExecutionKind::DIRECT_REQUEST => $direct($request),
            ExecutionKind::COMPILED_INVOKE => $this->resolveDescriptor(
                $plan->resolverSpec(),
                RouteArgumentBinder::bind($vars, $plan->integerRouteArguments) + ['request' => $request],
            ),
            ExecutionKind::DIRECT_ZERO_ARG => $direct(),
            ExecutionKind::DIRECT_ROUTE_ARGS => $direct(...$this->orderedRouteArguments($plan, $vars)),
            ExecutionKind::MIDDLEWARE_PIPELINE => throw new UnexpectedValueException(
                'Middleware pipeline cannot be used as a terminal execution kind.',
            ),
        };

        return $this->response($result);
    }

    /**
     * @return array<array-key,mixed>|bool|float|int|JsonSerializable|string|null
     * @throws \UnexpectedValueException
     */
    private function normalizeResponsePayload(mixed $value): array|bool|float|int|JsonSerializable|string|null
    {
        if (is_array($value) || $value instanceof JsonSerializable) {
            return $value;
        }
        if ($value === null || is_bool($value) || is_float($value) || is_int($value) || is_string($value)) {
            return $value;
        }

        throw new UnexpectedValueException(
            'Unsupported handler response type: ' . get_debug_type($value) . '.',
        );
    }

    /**
     * @param array<string,string> $vars
     * @return list<int|string>
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws HttpException
     */
    private function orderedRouteArguments(ExecutionPlan $plan, array $vars): array
    {
        $bound = $plan->integerRouteArguments === []
            ? $vars
            : RouteArgumentBinder::bind($vars, $plan->integerRouteArguments);
        $arguments = [];
        foreach ($plan->routeArguments as $name) {
            if (!array_key_exists($name, $vars)) {
                throw new UnexpectedValueException("Missing compiled route argument '{$name}'.");
            }
            $arguments[] = $bound[$name];
        }

        return $arguments;
    }

    /**
     * @throws \UnexpectedValueException
     */
    private function pipelineFor(ExecutionPlan $plan): ?CompiledMiddlewarePipeline
    {
        if (isset($this->pipelines[$plan->routeId])) {
            return $this->pipelines[$plan->routeId];
        }

        $middleware = $this->pipelineMiddleware($plan);
        if ($middleware === []) {
            return null;
        }

        return $this->pipelines[$plan->routeId] = new CompiledMiddlewarePipeline(
            $middleware,
            fn(Request $current): Response => $this->invokeTerminal(
                $plan,
                $current,
                $this->routeVariables($current),
            ),
            $this->runtime,
        );
    }

    /** @return list<mixed> */
    private function pipelineMiddleware(ExecutionPlan $plan): array
    {
        $middleware = $this->preGlobal();
        foreach ($plan->middleware as $entry) {
            $middleware[] = $entry;
        }
        foreach ($this->postGlobal() as $entry) {
            $middleware[] = $entry;
        }

        return $middleware;
    }

    /** @return list<mixed> */
    private function postGlobal(): array
    {
        $this->postGlobal ??= $this->withTagged(
            $this->artifact->postGlobal(),
            $this->artifact->postGlobalTags,
        );

        return $this->postGlobal;
    }

    /** @return list<mixed> */
    private function preGlobal(): array
    {
        $this->preGlobal ??= $this->withTagged(
            $this->artifact->preGlobal(),
            $this->artifact->preGlobalTags,
        );

        return $this->preGlobal;
    }

    /**
     * @param array<array-key,mixed>|callable|string|null $descriptor
     * @param array<int|string,mixed> $arguments
     * @throws \UnexpectedValueException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \InvalidArgumentException
     */
    private function resolveDescriptor(array|callable|string|null $descriptor, array $arguments = []): mixed
    {
        if ($descriptor === null) {
            throw new UnexpectedValueException('Compiled resolver descriptor must not be null.');
        }

        return $this->resolver->resolve($descriptor, $arguments);
    }

    private function response(mixed $result): Response
    {
        return $result instanceof Response
            ? $result
            : Response::json($this->normalizeResponsePayload($result));
    }

    /** @return array<string,string> */
    private function routeVariables(Request $request): array
    {
        $value = $request->getAttribute('route_params', []);
        if (!is_array($value)) {
            return [];
        }

        $variables = [];
        foreach ($value as $name => $item) {
            if (is_string($name) && is_string($item)) {
                $variables[$name] = $item;
            }
        }

        return $variables;
    }

    /**
     * @param list<mixed> $explicit
     * @param list<string> $tags
     * @return list<mixed>
     */
    private function withTagged(array $explicit, array $tags): array
    {
        foreach ($tags as $tag) {
            $explicit[] = new RuntimeTaggedMiddleware($tag, $this->runtime);
        }

        return $explicit;
    }
}
