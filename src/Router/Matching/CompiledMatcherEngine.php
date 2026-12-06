<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

use Infocyph\Webrick\Constants\HttpMethodEnum;
use Infocyph\Webrick\Router\Build\Artifact\ExecutableRoutePayload;
use Infocyph\Webrick\Router\Route\CompiledRoute;

/**
 * Rich-result adapter over the compact production matcher executor.
 *
 * Routing discrimination is performed exactly once by CompiledMatcherFastEngine.
 * This class only resolves the winning scalar route ID into its central payload
 * and materializes a CompiledRoute when callers explicitly request MatchOutcome.
 *
 * @phpstan-import-type MatcherGroup from CompiledMatcherFastEngine
 * @phpstan-type CompiledMatch int|array{0:int,1:array<string,string>}|MatchOutcome
 */
final class CompiledMatcherEngine
{
    private readonly CompiledMatcherFastEngine $fastEngine;

    /** @var array<int,CompiledRoute> */
    private array $materialized = [];

    public function __construct(?CompiledMatcherFastEngine $fastEngine = null)
    {
        $this->fastEngine = $fastEngine ?? new CompiledMatcherFastEngine();
    }

    /**
     * @param list<MatcherGroup> $hostGroups
     * @param list<MatcherGroup> $wildcardGroups
     * @throws \RuntimeException
     */
    public function match(array $hostGroups, array $wildcardGroups, string $method, string $path): MatchOutcome
    {
        $result = $this->fastEngine->match($hostGroups, $wildcardGroups, $method, $path);

        if ($result instanceof MatchOutcome) {
            return $result;
        }

        return $this->richOutcome($result, $hostGroups, $wildcardGroups, $method);
    }

    /**
     * @param list<MatcherGroup> $hostGroups
     * @param list<MatcherGroup> $wildcardGroups
     * @return CompiledMatch
     * @throws \RuntimeException
     */
    public function matchCompiled(array $hostGroups, array $wildcardGroups, string $method, string $path): int|array|MatchOutcome
    {
        return $this->fastEngine->match($hostGroups, $wildcardGroups, $method, $path);
    }

    /**
     * @phpstan-param MatcherGroup|null $hostGroup
     * @phpstan-param MatcherGroup|null $wildcardGroup
     * @throws \RuntimeException
     */
    public function matchSingle(
        ?array $hostGroup,
        ?array $wildcardGroup,
        string $method,
        string $path,
    ): MatchOutcome {
        $result = $this->fastEngine->matchSingle($hostGroup, $wildcardGroup, $method, $path);
        if ($result instanceof MatchOutcome) {
            return $result;
        }

        $groups = [];
        if ($hostGroup !== null) {
            $groups[] = $hostGroup;
        }
        if ($wildcardGroup !== null) {
            $groups[] = $wildcardGroup;
        }

        return $this->richOutcome($result, $groups, [], $method);
    }

    /**
     * @phpstan-param MatcherGroup|null $hostGroup
     * @phpstan-param MatcherGroup|null $wildcardGroup
     * @return CompiledMatch
     * @throws \RuntimeException
     */
    public function matchSingleCompiled(
        ?array $hostGroup,
        ?array $wildcardGroup,
        string $method,
        string $path,
    ): int|array|MatchOutcome {
        return $this->fastEngine->matchSingle($hostGroup, $wildcardGroup, $method, $path);
    }

    /**
     * @param list<MatcherGroup> $hostGroups
     * @param list<MatcherGroup> $wildcardGroups
     * @throws \UnexpectedValueException
     */
    private static function routePayload(array $hostGroups, array $wildcardGroups, int $id): mixed
    {
        foreach ($hostGroups as $group) {
            if (array_key_exists($id, $group['routes'])) {
                return $group['routes'][$id];
            }
        }
        foreach ($wildcardGroups as $group) {
            if (array_key_exists($id, $group['routes'])) {
                return $group['routes'][$id];
            }
        }

        throw new \UnexpectedValueException('Compact matcher route ID is missing from the central payload table.');
    }

    /**
     * @throws \UnexpectedValueException
     */
    private function materialize(mixed $value, int $id): CompiledRoute
    {
        if ($value instanceof CompiledRoute) {
            return $value;
        }
        if (!is_array($value) || ExecutableRoutePayload::routeIndex($value) !== $id) {
            throw new \UnexpectedValueException('Invalid compact matcher route payload.');
        }

        return $this->materialized[$id] ??= matcher_materialize_cached_route($value);
    }

    /**
     * @param int|array{0:int,1:array<string,string>} $result
     * @param list<MatcherGroup> $hostGroups
     * @param list<MatcherGroup> $wildcardGroups
     * @throws \UnexpectedValueException
     */
    private function richOutcome(int|array $result, array $hostGroups, array $wildcardGroups, string $method): MatchOutcome
    {
        $id = is_int($result) ? $result : $result[0];
        $params = is_int($result) ? [] : $result[1];
        $route = $this->materialize(self::routePayload($hostGroups, $wildcardGroups, $id), $id);
        $headFallback = $method === HttpMethodEnum::HEAD->value
            && HttpMethodEnum::normalize($route->getMethod()) === HttpMethodEnum::GET->value;

        return MatchOutcome::found($route, $params, $headFallback);
    }
}
