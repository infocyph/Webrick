<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

use Infocyph\Webrick\Constants\HttpMethodEnum;

/**
 * Production executor for the compact central-route-table matcher IR.
 *
 * The request path touches scalar route IDs, positional parameter-name lists and
 * compiled method metadata only. Rich route payloads are resolved separately by
 * CompiledMatcherEngine when callers explicitly request a MatchOutcome.
 *
 * @phpstan-type PcreEntry array{id:int,params:list<string>}
 * @phpstan-type PcreStep array{type:'pcre',regex:string,routes:array<string,PcreEntry>}
 * @phpstan-type FastDispatchStep array{regex:string,routes:array<string,PcreEntry>}
 * @phpstan-type FastDispatch array{nodes:list<array{segment:int,groups:array<array-key,int>}|array{steps:list<FastDispatchStep>}>}
 * @phpstan-type AllowedLiteralEntry array{regex:string,methods:list<string>}
 * @phpstan-type AllowedBucket array{type:'single',regex:string,methods:list<string>}|array{type:'literal',segment:int,groups:array<array-key,AllowedLiteralEntry>}|array{type:'fallback'}
 * @phpstan-type FallbackStep array{type:'fallback',segments:list<array<string,mixed>>,id:int}
 * @phpstan-type DynamicBucket array{steps:list<PcreStep|FallbackStep>,fast_dispatch?:FastDispatch}
 * @phpstan-type MatcherGroup array{routes:array<int,mixed>,static:array<string,array<string,int>>,static_allowed:array<string,list<string>>,dynamic:array<string,array<int,array<array-key,DynamicBucket>>>,dynamic_allowed:array<int,array<array-key,AllowedBucket>>}
 * @phpstan-type CompiledMatch int|array{0:int,1:array<string,string>}|MatchOutcome
 */
final readonly class CompiledMatcherFastEngine
{
    private CompiledMatcherDynamicEngine $dynamic;

    public function __construct()
    {
        $this->dynamic = new CompiledMatcherDynamicEngine();
    }

    /**
     * @param list<MatcherGroup> $hostGroups
     * @param list<MatcherGroup> $wildcardGroups
     * @return CompiledMatch
     * @throws \RuntimeException
     */
    public function match(array $hostGroups, array $wildcardGroups, string $method, string $path): int|array|MatchOutcome
    {
        $hit = self::matchStaticGroups($hostGroups, $method, $path);
        if ($hit !== null) {
            return $hit;
        }
        $hit = self::matchStaticGroups($wildcardGroups, $method, $path);
        if ($hit !== null) {
            return $hit;
        }

        if ($hostGroups === [] && $wildcardGroups === []) {
            return MatchOutcome::notFound();
        }

        [$count, $prefix] = self::pathShape($path);
        $segments = null;
        $hit = $this->dynamic->matchGroups($hostGroups, $method, $path, $count, $prefix, $segments);
        if ($hit !== null) {
            return $hit;
        }
        $hit = $this->dynamic->matchGroups($wildcardGroups, $method, $path, $count, $prefix, $segments);
        if ($hit !== null) {
            return $hit;
        }

        $allowed = [];
        $skip = self::alreadyTestedMethods($method);
        self::collectCompiledStaticAllowed($hostGroups, $path, $skip, $allowed);
        self::collectCompiledStaticAllowed($wildcardGroups, $path, $skip, $allowed);
        $this->dynamic->collectAllowedGroups($hostGroups, $path, $count, $prefix, $skip, $allowed, $segments);
        $this->dynamic->collectAllowedGroups($wildcardGroups, $path, $count, $prefix, $skip, $allowed, $segments);

        return self::missOutcome($method, $allowed);
    }

    /**
     * @param MatcherGroup|null $hostGroup
     * @param MatcherGroup|null $wildcardGroup
     * @return CompiledMatch
     * @throws \RuntimeException
     */
    public function matchSingle(
        ?array $hostGroup,
        ?array $wildcardGroup,
        string $method,
        string $path,
    ): int|array|MatchOutcome {
        if ($hostGroup !== null) {
            $hit = self::matchStaticRequested($hostGroup, $method, $path);
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($wildcardGroup !== null) {
            $hit = self::matchStaticRequested($wildcardGroup, $method, $path);
            if ($hit !== null) {
                return $hit;
            }
        }

        if ($hostGroup === null && $wildcardGroup === null) {
            return MatchOutcome::notFound();
        }

        [$count, $prefix] = self::pathShape($path);
        $segments = null;
        $hit = $this->matchSingleDynamic($hostGroup, $wildcardGroup, $method, $path, $count, $prefix, $segments);
        if ($hit !== null) {
            return $hit;
        }

        $allowed = [];
        $skip = self::alreadyTestedMethods($method);
        if ($hostGroup !== null) {
            self::collectCompiledStaticAllowedGroup($hostGroup, $path, $skip, $allowed);
        }
        if ($wildcardGroup !== null) {
            self::collectCompiledStaticAllowedGroup($wildcardGroup, $path, $skip, $allowed);
        }
        if ($hostGroup !== null) {
            $this->dynamic->collectAllowedGroup($hostGroup, $path, $count, $prefix, $skip, $allowed, $segments);
        }
        if ($wildcardGroup !== null) {
            $this->dynamic->collectAllowedGroup($wildcardGroup, $path, $count, $prefix, $skip, $allowed, $segments);
        }

        return self::missOutcome($method, $allowed);
    }

    /**
     * @param array<string,bool> $allowed
     * @param list<string> $methods
     * @param array<string,true> $skip
     */
    private static function addCompiledAllowedMethods(array &$allowed, array $methods, array $skip): void
    {
        foreach ($methods as $method) {
            if (!isset($skip[$method])) {
                $allowed[$method] = true;
            }
        }
    }

    /** @return array<string,true> */
    private static function alreadyTestedMethods(string $method): array
    {
        $tested = [$method => true];
        if ($method === HttpMethodEnum::HEAD->value) {
            $tested[HttpMethodEnum::GET->value] = true;
        }

        return $tested;
    }

    /**
     * @param list<MatcherGroup> $groups
     * @param array<string,true> $skip
     * @param array<string,bool> $allowed
     */
    private static function collectCompiledStaticAllowed(array $groups, string $path, array $skip, array &$allowed): void
    {
        foreach ($groups as $group) {
            self::collectCompiledStaticAllowedGroup($group, $path, $skip, $allowed);
        }
    }

    /**
     * @param MatcherGroup $group
     * @param array<string,true> $skip
     * @param array<string,bool> $allowed
     */
    private static function collectCompiledStaticAllowedGroup(array $group, string $path, array $skip, array &$allowed): void
    {
        $methods = $group['static_allowed'][$path] ?? null;
        if (is_array($methods)) {
            self::addCompiledAllowedMethods($allowed, $methods, $skip);
        }
    }

    /** @param list<MatcherGroup> $groups */
    private static function matchStaticGroups(array $groups, string $method, string $path): ?int
    {
        foreach ($groups as $group) {
            $hit = self::matchStaticRequested($group, $method, $path);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /** @param MatcherGroup $group */
    private static function matchStaticRequested(array $group, string $method, string $path): ?int
    {
        $hit = $group['static'][$method][$path] ?? null;
        if ($hit !== null || $method !== HttpMethodEnum::HEAD->value) {
            return $hit;
        }

        return $group['static'][HttpMethodEnum::GET->value][$path] ?? null;
    }

    /** @param array<string,bool> $allowed */
    private static function missOutcome(string $method, array $allowed): MatchOutcome
    {
        if ($allowed === []) {
            return MatchOutcome::notFound();
        }

        $methods = array_keys($allowed);

        return $method === HttpMethodEnum::OPTIONS->value
            ? MatchOutcome::autoOptions($methods)
            : MatchOutcome::methodNotAllowed($methods);
    }

    /** @return array{0:int,1:string} */
    private static function pathShape(string $path): array
    {
        $trimmed = trim($path, '/');
        if ($trimmed === '') {
            return [0, ''];
        }

        $slash = strpos($trimmed, '/');
        $prefix = $slash === false ? $trimmed : substr($trimmed, 0, $slash);

        return [substr_count($trimmed, '/') + 1, $prefix];
    }

    /**
     * @param MatcherGroup|null $hostGroup
     * @param MatcherGroup|null $wildcardGroup
     * @param list<string>|null $segments
     * @return int|array{0:int,1:array<string,string>}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function matchSingleDynamic(
        ?array $hostGroup,
        ?array $wildcardGroup,
        string $method,
        string $path,
        int $count,
        string $prefix,
        ?array &$segments,
    ): int|array|null {
        if ($hostGroup !== null) {
            $hit = $this->dynamic->matchRequested($hostGroup, $method, $path, $count, $prefix, $segments);
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($wildcardGroup !== null) {
            $hit = $this->dynamic->matchRequested($wildcardGroup, $method, $path, $count, $prefix, $segments);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }
}
