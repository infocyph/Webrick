<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

use Infocyph\Webrick\Constants\HttpMethodEnum;

/**
 * Executes the dynamic branch of the compact matcher IR.
 *
 * Keeping this separate from the static fast path makes each execution mode
 * independently auditable while retaining the same immutable compiled table.
 *
 * @phpstan-type PcreEntry array{id:int,params:list<string>}
 * @phpstan-type PcreStep array{type:'pcre',regex:string,routes:array<string,PcreEntry>}
 * @phpstan-type FastDispatchStep array{regex:string,routes:array<string,PcreEntry>}
 * @phpstan-type FastDispatch array{nodes:list<array{segment:int,groups:array<array-key,int>}|array{steps:list<FastDispatchStep>}>}
 * @phpstan-type AllowedBucket array{type:'single',regex:string,methods:list<string>}|array{type:'literal',segment:int,groups:array<array-key,array{regex:string,methods:list<string>}>}|array{type:'fallback'}
 * @phpstan-type FallbackStep array{type:'fallback',segments:list<array<string,mixed>>,id:int}
 * @phpstan-type DynamicBucket array{steps:list<PcreStep|FallbackStep>,fast_dispatch?:FastDispatch}
 * @phpstan-type MatcherGroup array{routes:array<int,mixed>,static:array<string,array<string,int>>,static_allowed:array<string,list<string>>,dynamic:array<string,array<int,array<array-key,DynamicBucket>>>,dynamic_allowed:array<int,array<array-key,AllowedBucket>>}
 * @psalm-type PcreEntry array{id:int,params:list<string>}
 * @psalm-type PcreStep array{type:'pcre',regex:string,routes:array<string,PcreEntry>}
 * @psalm-type FastDispatchStep array{regex:string,routes:array<string,PcreEntry>}
 * @psalm-type FastDispatch array{nodes:list<array{segment:int,groups:array<array-key,int>}|array{steps:list<FastDispatchStep>}>}
 * @psalm-type AllowedBucket array{type:'single',regex:string,methods:list<string>}|array{type:'literal',segment:int,groups:array<array-key,array{regex:string,methods:list<string>}>}|array{type:'fallback'}
 * @psalm-type FallbackStep array{type:'fallback',segments:list<array<string,mixed>>,id:int}
 * @psalm-type DynamicBucket array{steps:list<PcreStep|FallbackStep>,fast_dispatch?:FastDispatch}
 * @psalm-type MatcherGroup array{routes:array<int,mixed>,static:array<string,array<string,int>>,static_allowed:array<string,list<string>>,dynamic:array<string,array<int,array<array-key,DynamicBucket>>>,dynamic_allowed:array<int,array<array-key,AllowedBucket>>}
 */
final class CompiledMatcherDynamicEngine
{
    /**
     * @param MatcherGroup $group
     * @param array<string,true> $skip
     * @param array<string,bool> $allowed
     * @param list<string>|null $segments
     * @throws \RuntimeException
     */
    public function collectAllowedGroup(
        array $group,
        string $path,
        int $count,
        string $prefix,
        array $skip,
        array &$allowed,
        ?array &$segments,
    ): void {
        $byCount = $group['dynamic_allowed'][$count] ?? null;
        if (!is_array($byCount)) {
            return;
        }

        $needsFallback = false;
        $bucket = $byCount[$prefix] ?? null;
        if (is_array($bucket)) {
            $needsFallback = $this->collectAllowedBucket($bucket, $path, $skip, $allowed, $segments);
        }

        $bucket = $prefix === '*' ? null : ($byCount['*'] ?? null);
        if (is_array($bucket)) {
            $needsFallback = $this->collectAllowedBucket($bucket, $path, $skip, $allowed, $segments)
                || $needsFallback;
        }

        if ($needsFallback) {
            $this->collectFallbackAllowed($group, $path, $count, $prefix, $skip, $allowed, $segments);
        }
    }

    /**
     * @param list<MatcherGroup> $groups
     * @param array<string,true> $skip
     * @param array<string,bool> $allowed
     * @param list<string>|null $segments
     * @throws \RuntimeException
     */
    public function collectAllowedGroups(
        array $groups,
        string $path,
        int $count,
        string $prefix,
        array $skip,
        array &$allowed,
        ?array &$segments,
    ): void {
        foreach ($groups as $group) {
            $this->collectAllowedGroup($group, $path, $count, $prefix, $skip, $allowed, $segments);
        }
    }

    /**
     * @param list<MatcherGroup> $groups
     * @param list<string>|null $segments Lazy segments for this path only.
     * @return int|array{0:int,1:array<string,string>}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function matchGroups(array $groups, string $method, string $path, int $count, string $prefix, ?array &$segments = null): int|array|null
    {
        foreach ($groups as $group) {
            $hit = $this->matchRequested($group, $method, $path, $count, $prefix, $segments);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * @param MatcherGroup $group
     * @param list<string>|null $segments Lazy segments for this path only.
     * @return int|array{0:int,1:array<string,string>}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function matchRequested(array $group, string $method, string $path, int $count, string $prefix, ?array &$segments = null): int|array|null
    {
        $entry = $this->findMethod($group, $method, $path, $count, $prefix, $segments);
        if ($entry === null && $method === HttpMethodEnum::HEAD->value) {
            $entry = $this->findMethod($group, HttpMethodEnum::GET->value, $path, $count, $prefix, $segments);
        }
        if ($entry === null) {
            return null;
        }

        return is_array($entry) && $entry[1] === [] ? $entry[0] : $entry;
    }

    /** @param array<string,bool> $allowed */
    private static function addAllowedMethod(array &$allowed, string $method): void
    {
        if ($method === '') {
            return;
        }
        $allowed[$method] = true;
        if ($method === HttpMethodEnum::GET->value) {
            $allowed[HttpMethodEnum::HEAD->value] = true;
        }
    }

    /**
     * @param array<string,bool> $allowed
     * @param list<string> $methods
     * @param array<string,true> $skip
     */
    private static function addAllowedMethods(array &$allowed, array $methods, array $skip): void
    {
        foreach ($methods as $method) {
            if (!isset($skip[$method])) {
                $allowed[$method] = true;
            }
        }
    }

    /**
     * @param PcreEntry $entry
     * @param array<array-key,mixed> $matches
     * @return array{0:int,1:array<string,string>}
     * @throws \UnexpectedValueException
     */
    private static function captureParams(array $entry, array $matches): array
    {
        $params = [];
        foreach ($entry['params'] as $offset => $name) {
            $piece = $matches[$offset + 1] ?? null;
            if (!is_string($piece)) {
                throw new \UnexpectedValueException('Compiled matcher positional parameter capture is unavailable.');
            }
            $params[$name] = $piece;
        }

        return [$entry['id'], $params];
    }

    /**
     * @param PcreStep|FastDispatchStep $step
     * @return int|array{0:int,1:array<string,string>}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private static function findPcreStep(array $step, string $path, bool $capture): int|array|null
    {
        $matches = [];
        /** @var non-empty-string $regex */
        $regex = $step['regex'];
        $status = preg_match($regex, $path, $matches);
        if ($status === false) {
            throw new \RuntimeException('Compiled matcher PCRE failed during dispatch.');
        }
        if ($status !== 1) {
            return null;
        }

        $mark = $matches['MARK'] ?? null;
        if (!is_string($mark) || !isset($step['routes'][$mark])) {
            throw new \UnexpectedValueException('Compiled matcher PCRE returned an unknown route mark.');
        }

        $entry = $step['routes'][$mark];

        return $capture ? self::captureParams($entry, $matches) : $entry['id'];
    }

    /** @param array<string,mixed> $spec */
    private static function matchesFallbackVariable(array $spec, string $piece): bool
    {
        if (($spec['type'] ?? null) === 'op') {
            $code = $spec['code'] ?? null;

            return is_int($code) && CompiledMatcherConstraintOpcode::matches($code, $piece);
        }
        if (($spec['type'] ?? null) !== 'var') {
            return false;
        }

        $regex = $spec['regex'] ?? null;
        if (is_string($regex) && $regex !== '') {
            return preg_match($regex, $piece) === 1;
        }

        $call = $spec['call'] ?? null;

        return is_callable($call) && $call($piece);
    }

    /**
     * @param list<array<string,mixed>> $specs
     * @param list<string> $segments
     * @return array<string,string>|null
     */
    private static function matchFallbackSegments(array $specs, array $segments, bool $capture): ?array
    {
        $params = [];
        foreach ($specs as $index => $spec) {
            $piece = $segments[$index] ?? null;
            if (!is_string($piece)) {
                return null;
            }
            if (($spec['type'] ?? null) === 'lit') {
                if (($spec['val'] ?? null) !== $piece) {
                    return null;
                }

                continue;
            }

            $name = $spec['name'] ?? null;
            if (!is_string($name) || !self::matchesFallbackVariable($spec, $piece)) {
                return null;
            }
            if ($capture) {
                $params[$name] = $piece;
            }
        }

        return $params;
    }

    /** @return list<string> */
    private static function pathSegments(string $path): array
    {
        if ($path === '/' || $path === '') {
            return [];
        }

        $trimmed = trim($path, '/');

        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    /**
     * @param FastDispatch $dispatch
     * @param list<string> $segments
     * @return list<FastDispatchStep>
     */
    private static function resolveDecisionSteps(array $dispatch, array $segments): array
    {
        $nodes = $dispatch['nodes'];
        $node = $nodes[0] ?? [];
        while (isset($node['segment'], $segments[$node['segment']])) {
            $node = $nodes[$node['groups'][$segments[$node['segment']]] ?? -1] ?? [];
        }

        return $node['steps'] ?? [];
    }

    /**
     * @param AllowedBucket $bucket
     * @param array<string,true> $skip
     * @param array<string,bool> $allowed
     * @param list<string>|null $segments
     * @throws \RuntimeException
     */
    private function collectAllowedBucket(
        array $bucket,
        string $path,
        array $skip,
        array &$allowed,
        ?array &$segments,
    ): bool {
        if ($bucket['type'] === 'fallback') {
            return true;
        }
        $entry = $bucket;
        if ($bucket['type'] === 'literal') {
            $segments ??= self::pathSegments($path);
            $value = $segments[$bucket['segment']] ?? null;
            $entry = $value === null ? null : ($bucket['groups'][$value] ?? null);
        }
        if ($entry === null) {
            return false;
        }

        /** @var non-empty-string $regex */
        $regex = $entry['regex'];
        $status = preg_match($regex, $path);
        if ($status === false) {
            throw new \RuntimeException('Compiled matcher allowed-method PCRE failed during dispatch.');
        }
        if ($status === 1) {
            self::addAllowedMethods($allowed, $entry['methods'], $skip);
        }

        return false;
    }

    /**
     * @param MatcherGroup $group
     * @param array<string,true> $skip
     * @param array<string,bool> $allowed
     * @param list<string>|null $segments
     */
    private function collectFallbackAllowed(
        array $group,
        string $path,
        int $count,
        string $prefix,
        array $skip,
        array &$allowed,
        ?array &$segments,
    ): void {
        foreach ($group['dynamic'] as $method => $_buckets) {
            if (!isset($skip[$method]) && !isset($allowed[$method])
                && $this->findMethod($group, $method, $path, $count, $prefix, $segments, false) !== null) {
                self::addAllowedMethod($allowed, $method);
            }
        }
    }

    /**
     * @param DynamicBucket $bucket
     * @param list<string>|null $segments
     * @return int|array{0:int,1:array<string,string>}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function findBucket(array $bucket, string $path, ?array &$segments, bool $capture): int|array|null
    {
        $steps = $bucket['steps'];
        if (isset($bucket['fast_dispatch'])) {
            $segments ??= self::pathSegments($path);
            $steps = self::resolveDecisionSteps($bucket['fast_dispatch'], $segments);
        }

        foreach ($steps as $step) {
            if (isset($step['segments'])) {
                $segments ??= self::pathSegments($path);
                $hit = $this->findFallbackStep($step, $segments, $capture);
            } else {
                $hit = self::findPcreStep($step, $path, $capture);
            }
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * @param FallbackStep $step
     * @param list<string> $segments
     * @return array{0:int,1:array<string,string>}|null
     */
    private function findFallbackStep(array $step, array &$segments, bool $capture): ?array
    {
        $params = self::matchFallbackSegments($step['segments'], $segments, $capture);

        return $params === null ? null : [$step['id'], $params];
    }

    /**
     * @param MatcherGroup $group
     * @param list<string>|null $segments
     * @return int|array{0:int,1:array<string,string>}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function findMethod(
        array $group,
        string $method,
        string $path,
        int $count,
        string $prefix,
        ?array &$segments,
        bool $capture = true,
    ): int|array|null {
        $byCount = $group['dynamic'][$method][$count] ?? [];
        $bucket = $byCount[$prefix] ?? null;
        $hit = $bucket === null ? null : $this->findBucket($bucket, $path, $segments, $capture);
        if ($hit !== null || $prefix === '*') {
            return $hit;
        }

        $bucket = $byCount['*'] ?? null;

        return $bucket === null ? null : $this->findBucket($bucket, $path, $segments, $capture);
    }
}
