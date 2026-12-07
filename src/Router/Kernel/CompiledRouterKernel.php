<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Kernel;

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\Webrick\Constants\HttpMethodEnum;
use Infocyph\Webrick\Exceptions\MethodNotAllowedException;
use Infocyph\Webrick\Exceptions\RouteNotFoundException;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Headers\HeaderPolicy;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Build\CompiledRouterArtifact;
use Infocyph\Webrick\Router\Build\ExecutionKind;
use Infocyph\Webrick\Router\Build\ExecutionPlan;
use Infocyph\Webrick\Router\Build\ReleaseArtifactLoader;
use Infocyph\Webrick\Router\Build\RouterArtifactLoader;
use Infocyph\Webrick\Router\Constraint\Registry as ConstraintRegistry;
use Infocyph\Webrick\Router\Dispatch\MiddlewareAliases;
use Infocyph\Webrick\Router\Dispatch\RuntimeDispatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\MatchOutcome;
use Infocyph\Webrick\Router\Matching\MatchOutcomeType;
use Infocyph\Webrick\Router\Runtime\PreRoutingGateInterface;
use Infocyph\Webrick\Router\Runtime\RoutingInput;
use Infocyph\Webrick\Router\Runtime\RuntimeStageProfiler;
use Infocyph\Webrick\Router\Url\SignedUrlConfig;
use Infocyph\Webrick\Router\Url\UrlGenerator;
use Infocyph\Webrick\Router\Url\UrlGeneratorRegistry;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestContext;
use Infocyph\Webrick\Runtime\InterMixRuntime;
use Psr\Log\LoggerInterface;
use Throwable;

/** Strict production kernel backed only by verified compiled artifacts. */
final readonly class CompiledRouterKernel
{
    private RoutingControlRenderer $controlRenderer;

    private RuntimeDispatcher $dispatcher;

    private ErrorHandler $errorHandler;

    private bool $hasGlobalMiddleware;

    private MatcherInterface $matcher;

    private InterMixRuntime $runtime;

    /**
     * @throws \InvalidArgumentException
     * @throws \UnexpectedValueException
     * @throws \LogicException
     */
    private function __construct(
        LoggerInterface $log,
        private CompiledRouterArtifact $artifact,
        MatcherInterface $matcher,
        ProductionContainer $container,
        ?ErrorHandler $errorHandler,
        string $urlBaseUri,
        ?string $signKey,
        ?int $signedDefaultTtl,
        ?SignedUrlConfig $signedUrlConfig,
        private ?RuntimeStageProfiler $profiler,
        private bool $routeErrorsThroughErrorHandler,
        private ?PreRoutingGateInterface $preRoutingGate,
    ) {
        if (!$matcher->canBootFromCache()) {
            foreach ($artifact->routes() as $route) {
                $matcher->add($route);
            }
        }
        $matcher->finalize();
        $this->profiler?->mark('matcher_boot');

        $this->matcher = $matcher;
        $this->runtime = new InterMixRuntime($container);
        $this->dispatcher = new RuntimeDispatcher($this->runtime, $artifact);
        $this->hasGlobalMiddleware = $this->dispatcher->hasGlobalMiddleware();
        $this->errorHandler = $errorHandler ?? new ErrorHandler(logger: $log, debug: false);
        $this->controlRenderer = new RoutingControlRenderer($log);
        $this->profiler?->mark('dispatcher_boot');

        UrlGeneratorRegistry::bind(new UrlGenerator($urlBaseUri, $artifact->aliases, $signKey, $signedDefaultTtl, $signedUrlConfig));
        UrlGeneratorRegistry::freeze();
        MiddlewareAliases::freeze();
        ConstraintRegistry::freeze();
        HeaderPolicy::freeze();
        Request::freezeTrustedProxyConfiguration();
        Request::freezeMethodOverrideConfiguration();
        $this->profiler?->mark('kernel_boot');
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function fromCompiledArtifact(
        LoggerInterface $log,
        MatcherInterface $matcher,
        ProductionContainer $container,
        string $artifactPath,
        string $environment,
        string $configFingerprint,
        ?ErrorHandler $errorHandler = null,
        string $urlBaseUri = '',
        ?string $signKey = null,
        ?int $signedDefaultTtl = null,
        ?SignedUrlConfig $signedUrlConfig = null,
        ?RuntimeStageProfiler $profiler = null,
        bool $routeErrorsThroughErrorHandler = false,
        ?PreRoutingGateInterface $preRoutingGate = null,
    ): self {
        $artifact = new RouterArtifactLoader()->load($artifactPath, $environment, $configFingerprint);
        $profiler?->mark('router_artifact_load');

        return new self(
            $log,
            $artifact,
            $matcher,
            $container,
            $errorHandler,
            $urlBaseUri,
            $signKey,
            $signedDefaultTtl,
            $signedUrlConfig,
            $profiler,
            $routeErrorsThroughErrorHandler,
            $preRoutingGate,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function fromPrevalidatedArtifact(
        LoggerInterface $log,
        MatcherInterface $matcher,
        ProductionContainer $container,
        string $artifactPath,
        string $trustedArtifactFingerprint,
        string $environment,
        string $configFingerprint,
        ?ErrorHandler $errorHandler = null,
        string $urlBaseUri = '',
        ?string $signKey = null,
        ?int $signedDefaultTtl = null,
        ?SignedUrlConfig $signedUrlConfig = null,
        ?RuntimeStageProfiler $profiler = null,
        bool $routeErrorsThroughErrorHandler = false,
        ?PreRoutingGateInterface $preRoutingGate = null,
    ): self {
        $artifact = new RouterArtifactLoader()->loadPrevalidated(
            $artifactPath,
            $trustedArtifactFingerprint,
            $environment,
            $configFingerprint,
        );
        $profiler?->mark('router_artifact_load');

        return new self(
            $log,
            $artifact,
            $matcher,
            $container,
            $errorHandler,
            $urlBaseUri,
            $signKey,
            $signedDefaultTtl,
            $signedUrlConfig,
            $profiler,
            $routeErrorsThroughErrorHandler,
            $preRoutingGate,
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public static function fromReleaseManifest(
        LoggerInterface $log,
        MatcherInterface $matcher,
        ContainerBuilder $builder,
        string $releaseManifestPath,
        string $environment,
        string $configFingerprint,
        ?ErrorHandler $errorHandler = null,
        string $urlBaseUri = '',
        ?string $signKey = null,
        ?int $signedDefaultTtl = null,
        ?SignedUrlConfig $signedUrlConfig = null,
        ?RuntimeStageProfiler $profiler = null,
        bool $routeErrorsThroughErrorHandler = false,
        ?PreRoutingGateInterface $preRoutingGate = null,
    ): self {
        $release = new ReleaseArtifactLoader()->load(
            $builder,
            $releaseManifestPath,
            $environment,
            $configFingerprint,
            $profiler,
        );

        return new self(
            $log,
            $release['artifact'],
            $matcher,
            $release['container'],
            $errorHandler,
            $urlBaseUri,
            $signKey,
            $signedDefaultTtl,
            $signedUrlConfig,
            $profiler,
            $routeErrorsThroughErrorHandler,
            $preRoutingGate,
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function handle(?Request $request = null): Response
    {
        try {
            $routing = $request instanceof Request
                ? RoutingInput::fromRequest($request, $this->artifact->hasDomainRoutes)
                : RoutingInput::fromGlobals($this->artifact->hasDomainRoutes);
            $this->profiler?->mark('routing_input');

            if ($this->preRoutingGate !== null) {
                $response = $this->evaluatePreRoutingGate($routing, $this->preRoutingGate);
                if ($response !== null) {
                    if ($routing->method === HttpMethodEnum::HEAD->value) {
                        $response = self::headResponse($response);
                    }
                    $this->profiler?->mark('response_ready');

                    return $response;
                }
            }

            $response = $this->dispatchRoutingInput($routing, $request);

            if ($routing->method === HttpMethodEnum::HEAD->value) {
                $response = self::headResponse($response);
            }
            $this->profiler?->mark('response_ready');

            return $response;
        } catch (Throwable $exception) {
            $response = $this->renderException($exception, $request);
            $this->profiler?->mark('error_render');

            if (isset($routing) && $routing->method === HttpMethodEnum::HEAD->value) {
                $response = self::headResponse($response);
            }

            return $response;
        }
    }

    /**
     * @param callable(Response): void|null $responseConsumer
     * @throws \Throwable
     */
    public function handleRuntime(RuntimeRequestContext $context, ?callable $responseConsumer = null): Response
    {
        $request = null;

        try {
            try {
                $response = $context->preRoutingResponse;
                if ($response === null && $this->preRoutingGate !== null) {
                    $response = $this->evaluatePreRoutingGate($context->routing, $this->preRoutingGate);
                }
                if ($response !== null) {
                    if ($context->routing->method === HttpMethodEnum::HEAD->value) {
                        $response = self::headResponse($response);
                    }
                    $response = $this->consumeRuntimeResponse($response, $responseConsumer);
                    $this->profiler?->mark('response_ready');

                    return $response;
                }

                $response = $this->dispatchRoutingInput($context->routing, $request, $context, $responseConsumer);
                if ($context->routing->method === HttpMethodEnum::HEAD->value) {
                    $response = self::headResponse($response);
                }
                $this->profiler?->mark('response_ready');

                return $response;
            } catch (RuntimeResponseWriteException $failure) {
                throw $failure;
            } catch (Throwable $exception) {
                return $this->consumeRuntimeFailure($exception, $request, $context, $responseConsumer);
            }
        } catch (RuntimeResponseWriteException $failure) {
            throw $failure->failure;
        }
    }

    public function requiresHostRouting(): bool
    {
        return $this->artifact->hasDomainRoutes;
    }

    /**
     * @param list<string> $allowed
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private static function automaticOptionsResponse(array $allowed): Response
    {
        $methods = [];
        foreach ($allowed as $method) {
            $method = HttpMethodEnum::normalize($method);
            if ($method !== '') {
                $methods[$method] = true;
            }
        }
        if (isset($methods[HttpMethodEnum::GET->value])) {
            $methods[HttpMethodEnum::HEAD->value] = true;
        }
        $methods[HttpMethodEnum::OPTIONS->value] = true;

        return Response::noContent(['Allow' => implode(', ', array_keys($methods))]);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function headResponse(Response $response): Response
    {
        if (!$response->hasHeader('Content-Length')) {
            $size = $response->getBodySize();
            if ($size !== null) {
                $response = $response->withHeader('Content-Length', (string) $size);
            }
        }

        return $response->withBody('');
    }

    /**
     * @param callable(Response):void|null $responseConsumer
     * @throws \Infocyph\Webrick\Router\Kernel\RuntimeResponseWriteException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function consumeRuntimeFailure(
        Throwable $exception,
        ?Request $request,
        RuntimeRequestContext $context,
        ?callable $responseConsumer,
    ): Response {
        $response = $this->renderException($exception, $request, $context);
        $this->profiler?->mark('error_render');
        if ($context->routing->method === HttpMethodEnum::HEAD->value) {
            $response = self::headResponse($response);
        }

        return $this->consumeRuntimeResponse($response, $responseConsumer);
    }

    /**
     * @throws \Infocyph\Webrick\Router\Kernel\RuntimeResponseWriteException
     */
    private function consumeRuntimeResponse(Response $response, ?callable $responseConsumer): Response
    {
        if ($responseConsumer === null) {
            return $response;
        }

        try {
            $responseConsumer($response);
        } catch (Throwable $failure) {
            throw new RuntimeResponseWriteException($failure);
        }

        return $response;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function controlOutcomeResponse(
        MatchOutcome $outcome,
        RoutingInput $routing,
        ?Request &$request,
        ?RuntimeRequestContext $runtimeContext,
    ): Response {
        if ($outcome->type === MatchOutcomeType::AUTO_OPTIONS) {
            return self::automaticOptionsResponse($outcome->allowed);
        }
        if (!$this->routeErrorsThroughErrorHandler) {
            return $this->controlRenderer->render($routing, $outcome);
        }

        $request ??= $runtimeContext?->request() ?? Request::fromGlobals();
        $error = $outcome->type === MatchOutcomeType::METHOD_NOT_ALLOWED
            ? new MethodNotAllowedException($routing->method, $routing->path, $outcome->allowed)
            : new RouteNotFoundException($routing->method, $routing->path);

        return $this->errorHandler->renderThrowable($request, $error);
    }

    /**
     * @throws \UnexpectedValueException
     * @throws \Infocyph\Webrick\Router\Kernel\RuntimeResponseWriteException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function dispatchRoutingInput(
        RoutingInput $routing,
        ?Request &$request,
        ?RuntimeRequestContext $runtimeContext = null,
        ?callable $responseConsumer = null,
    ): Response {
        $match = $this->matchRoutingInput($routing);
        $this->profiler?->mark('match');

        if (is_int($match)) {
            $routeIndex = $match;
            $vars = [];
        } elseif (is_array($match)) {
            $routeIndex = $match[0];
            $vars = $match[1];
        } else {
            $response = $this->controlOutcomeResponse($match, $routing, $request, $runtimeContext);
            $this->profiler?->mark('dispatch');

            return $this->consumeRuntimeResponse($response, $responseConsumer);
        }

        $plan = $this->artifact->planForIndex($routeIndex);
        $pipeline = $plan->kind === ExecutionKind::MIDDLEWARE_PIPELINE || $this->hasGlobalMiddleware;
        if (!$pipeline && !$plan->requiresRequest()) {
            $response = $this->dispatchWithoutRequest($plan, $vars, $responseConsumer, $runtimeContext);
            $this->profiler?->mark('dispatch');

            return $response;
        }
        $request ??= $runtimeContext?->request() ?? Request::fromGlobals();
        $response = $this->dispatchWithRequest($routeIndex, $plan, $request, $vars, $responseConsumer, $runtimeContext);
        $this->profiler?->mark('dispatch');

        return $response;
    }

    /**
     * @param array<string,string> $vars
     * @throws \RuntimeException
     */
    private function dispatchWithoutRequest(
        ExecutionPlan $plan,
        array $vars,
        ?callable $responseConsumer = null,
        ?RuntimeRequestContext $runtimeContext = null,
    ): Response {
        if (!$plan->requiresScope()) {
            $response = match ($plan->terminalKind) {
                ExecutionKind::DIRECT_ZERO_ARG => $this->dispatcher->dispatchDirectZeroArg($plan),
                ExecutionKind::DIRECT_ROUTE_ARGS => $this->dispatcher->dispatchDirectRouteArgs($plan, $vars),
                default => $this->dispatcher->dispatchWithoutRequest($plan, $vars),
            };

            return $this->consumeRuntimeResponse($response, $responseConsumer);
        }
        $response = $this->withinRequestScope(
            $runtimeContext,
            null,
            fn() => $this->consumeRuntimeResponse(
                $this->dispatcher->dispatchWithoutRequest($plan, $vars),
                $responseConsumer,
            ),
        );
        if (!$response instanceof Response) {
            throw new \RuntimeException('Compiled request scope must return Response.');
        }

        return $response;
    }

    /**
     * @param array<string,string> $vars
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function dispatchWithRequest(
        int $routeIndex,
        ExecutionPlan $plan,
        Request $request,
        array $vars,
        ?callable $responseConsumer = null,
        ?RuntimeRequestContext $runtimeContext = null,
    ): Response {
        $requiresScope = $plan->requiresScope() || $this->dispatcher->pipelineRequiresScope($plan);
        if (!$requiresScope) {
            return $this->consumeRuntimeResponse(
                $this->dispatcher->dispatch($routeIndex, $plan, $request, $vars),
                $responseConsumer,
            );
        }
        $response = $this->withinRequestScope(
            $runtimeContext,
            $request,
            fn() => $this->consumeRuntimeResponse(
                $this->dispatcher->dispatch($routeIndex, $plan, $request, $vars),
                $responseConsumer,
            ),
        );
        if (!$response instanceof Response) {
            throw new \RuntimeException('Compiled request scope must return Response.');
        }

        return $response;
    }

    private function evaluatePreRoutingGate(
        RoutingInput $routing,
        PreRoutingGateInterface $gate,
    ): ?Response {
        $response = $gate->evaluate($routing);
        $this->profiler?->mark('pre_routing_gate');

        return $response;
    }

    /**
     * @return int|array{0:int,1:array<string,string>}|MatchOutcome
     * @throws \LogicException
     */
    private function matchRoutingInput(RoutingInput $routing): int|array|MatchOutcome
    {
        if ($routing->method === '' || $routing->host === '' || $routing->path === '') {
            throw new \LogicException('Routing input must be canonical before compiled matching.');
        }

        return $this->matcher->matchCompiled($routing->method, $routing->host, $routing->path);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function renderException(
        Throwable $exception,
        ?Request $request,
        ?RuntimeRequestContext $runtimeContext = null,
    ): Response {
        if (!$request instanceof Request) {
            try {
                $request = $runtimeContext?->request() ?? Request::fromGlobals();
            } catch (Throwable) {
                $request = Request::fake();
            }
        }

        return $this->errorHandler->renderThrowable($request, $exception);
    }

    private function withinRequestScope(
        ?RuntimeRequestContext $runtimeContext,
        ?Request $request,
        callable $callback,
    ): mixed {
        if ($runtimeContext?->scopeBridge !== null) {
            return $runtimeContext->scopeBridge->withinScope($this->runtime, $request, $callback);
        }

        return $this->runtime->withinScope(
            RuntimeRequestContext::REQUEST_SCOPE,
            $callback,
            $request instanceof Request && $this->runtime->has(Request::class) ? [Request::class => $request] : [],
        );
    }
}
