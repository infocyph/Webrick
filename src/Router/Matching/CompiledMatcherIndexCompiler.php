<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

use Infocyph\Webrick\Router\Build\Artifact\ExecutableRoutePayload;
use Infocyph\Webrick\Router\Route\CompiledRoute;

/**
 * Converts the canonical route index into the request-time matcher IR.
 *
 * Static routes become method-first exact-path maps. Dynamic routes retain
 * registration precedence as ordered steps: consecutive safe regex routes are
 * combined into MARK-based PCRE chunks, while callable/arbitrary-regex routes
 * remain individual fallback steps that act as precedence barriers.
 *
 * Emit compact IR directly: a central payload table, deterministic scalar
 * route IDs and positional PCRE with ordered user-visible parameter names.
 * Rich results resolve the same winning ID from the central table.
 * Large all-PCRE families may additionally receive a build-time-selected
 * literal-segment discriminator when it sharply reduces the candidate set.
 *
 * Miss handling receives its own build-time metadata. Exact static paths carry
 * their complete allowed-method set. Dynamic buckets receive a method-
 * independent literal discriminator only when one literal segment uniquely
 * identifies every canonical route shape; ambiguous families retain the
 * general cross-method fallback so 405/OPTIONS semantics stay exact.
 *
 * @phpstan-type RouteValue CompiledRoute|array<array-key,mixed>|string
 * @psalm-type RouteValue = CompiledRoute|array<array-key,mixed>|string
 * @phpstan-type SegmentSpec array<string,mixed>
 * @phpstan-type CanonicalDynamicEntry array{segments:list<SegmentSpec>,verbs:array<string,RouteValue>}
 * @phpstan-type PreparedDynamicEntry array{segments:list<SegmentSpec>,verbs:array<string,RouteValue>,pattern:array{0:string,1:list<string>}|null}
 * @phpstan-type PreparedRoute array{segments:list<SegmentSpec>,id:int,pattern:array{0:string,1:list<string>}|null}
 * @phpstan-import-type MatcherGroup from CompiledMatcherFastEngine
 * @phpstan-type PcreStep array{type:'pcre',regex:string,routes:array<string,FastDispatchEntry>}
 * @phpstan-type FastDispatchEntry array{id:int,params:list<string>}
 * @phpstan-type FastDispatchStep array{regex:string,routes:array<string,FastDispatchEntry>}
 * @phpstan-type FastDispatch array{nodes:list<array{segment:int,groups:array<array-key,int>}|array{steps:list<FastDispatchStep>}>}
 * @phpstan-type AllowedLiteralEntry array{regex:string,methods:list<string>}
 * @phpstan-type AllowedBucket array{type:'single',regex:string,methods:list<string>}|array{type:'literal',segment:int,groups:array<array-key,AllowedLiteralEntry>}|array{type:'fallback'}
 * @phpstan-type FallbackStep array{type:'fallback',segments:list<SegmentSpec>,id:int}
 * @phpstan-type DynamicStep PcreStep|FallbackStep
 * @phpstan-type DynamicBucket array{steps:list<DynamicStep>,fast_dispatch?:FastDispatch}
 */
final readonly class CompiledMatcherIndexCompiler
{
    /**
     * Approximate PCRE routes per chunk. Contiguous PCRE runs are redistributed
     * evenly around this target so the final tail is not disproportionately
     * small. Benchmarking on PHP 8.4 selected 48 as the best balanced target.
     */
    public const int DEFAULT_CHUNK_SIZE = 48;

    public const int MAX_DECISION_DEPTH = 8;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(private int $chunkSize = self::DEFAULT_CHUNK_SIZE)
    {
        if ($this->chunkSize < 1) {
            throw new \InvalidArgumentException('Matcher PCRE chunk size must be at least 1.');
        }
    }

    /**
     * @param list<array{segments:list<SegmentSpec>, ...}> $routes
     * @return array{segment:int,distinct:int,largest:int}|null
     */
    public static function bestLiteralSegment(array $routes): ?array
    {
        if ($routes === []) {
            return null;
        }

        $best = null;
        $bestScore = [PHP_INT_MAX, 0];
        foreach ($routes[0]['segments'] as $segment => $_spec) {
            $values = [];
            $largest = 0;
            foreach ($routes as $route) {
                $literal = self::literalSegment($route['segments'], $segment);
                if ($literal === null) {
                    continue 2;
                }
                $count = $values[$literal] = ($values[$literal] ?? 0) + 1;
                $largest = max($largest, $count);
            }

            $distinct = count($values);
            $score = [$largest, -$distinct];
            if ($score < $bestScore) {
                $best = ['segment' => $segment, 'distinct' => $distinct, 'largest' => $largest];
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * @template T of array{segments:list<SegmentSpec>, ...}
     * @param list<T> $routes
     * @return array<array-key,non-empty-list<T>>
     * @throws \UnexpectedValueException
     */
    public static function partitionLiteralRoutes(array $routes, int $segment): array
    {
        $groups = [];
        foreach ($routes as $entry) {
            $key = self::literalSegment($entry['segments'], $segment)
                ?? throw new \UnexpectedValueException('Compiled matcher literal segment is invalid.');
            $groups[$key][] = $entry;
        }

        return $groups;
    }

    /**
     * Select a beneficial, disjoint split; stop on small or heavily skewed families.
     *
     * @param list<array{segments:list<SegmentSpec>, ...}> $routes
     */
    public static function selectLiteralSplit(array $routes, int $depth, int $chunkSize): ?int
    {
        $count = count($routes);
        $threshold = $depth === 0 ? $chunkSize : max(1, intdiv($chunkSize, 2));
        if ($depth >= self::MAX_DECISION_DEPTH || $count <= $threshold) {
            return null;
        }

        $selection = self::bestLiteralSegment($routes);
        if ($selection === null || $selection['distinct'] < 2 || $selection['largest'] > $count - intdiv($count + 3, 4)) {
            return null;
        }

        return $selection['segment'];
    }

    /**
     * @param array<string,array{static:array<string,array<string,RouteValue>>,dynamic:array<int,array<array-key,array<string,CanonicalDynamicEntry>>>}> $indexes
     * @return array<string,MatcherGroup>
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    public function compile(array $indexes): array
    {
        $compiled = [];
        foreach ($indexes as $host => $index) {
            $routes = [];
            [$static, $staticAllowed] = $this->compileStatic($index['static'], $routes);
            [$dynamic, $dynamicAllowed] = $this->compileDynamic($index['dynamic'], $routes);
            ksort($routes, SORT_NUMERIC);
            $compiled[$host] = [
                'routes' => $routes,
                'static' => $static,
                'static_allowed' => $staticAllowed,
                'dynamic' => $dynamic,
                'dynamic_allowed' => $dynamicAllowed,
            ];
        }

        return CompactMatcherIndexValidator::validateHosts($compiled);
    }

    /**
     * @param array<string,RouteValue> $verbs
     * @return list<string>
     */
    private static function allowedMethods(array $verbs): array
    {
        $allowed = [];
        foreach ($verbs as $method => $_route) {
            if ($method === '') {
                continue;
            }

            $allowed[$method] = true;
            if ($method === 'GET') {
                $allowed['HEAD'] = true;
            }
        }

        return array_keys($allowed);
    }

    /** @return int<1,max> */
    private static function balancedChunkSize(int $count, int $parts): int
    {
        return max(1, (int) ceil($count / $parts));
    }

    /**
     * @param list<SegmentSpec> $segments
     * @return list<SegmentSpec>
     * @throws \UnexpectedValueException
     */
    private static function compileFallbackSegments(array $segments): array
    {
        $compiled = [];
        foreach ($segments as $segment) {
            $call = $segment['call'] ?? null;
            if (($segment['type'] ?? null) !== 'var' || !is_string($call)) {
                $compiled[] = $segment;

                continue;
            }

            $name = $segment['name'] ?? null;
            if (!is_string($name) || $name === '') {
                throw new \UnexpectedValueException('Compiled matcher callable segment is invalid.');
            }

            $opcode = CompiledMatcherConstraintOpcode::fromCallable($call);
            $compiled[] = $opcode === null
                ? $segment
                : ['type' => 'op', 'name' => $name, 'code' => $opcode];
        }

        return $compiled;
    }

    /** @param list<SegmentSpec> $segments */
    private static function literalSegment(array $segments, int $segment): ?string
    {
        $spec = $segments[$segment] ?? null;

        return is_array($spec) && ($spec['type'] ?? null) === 'lit' && is_string($spec['val'] ?? null)
            ? $spec['val']
            : null;
    }

    /**
     * @param array<string,CanonicalDynamicEntry> $entries
     * @param array<string,string> $fragments
     * @return array<string,PreparedDynamicEntry>
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private static function prepareDynamicEntries(array $entries, array &$fragments): array
    {
        $prepared = [];
        foreach ($entries as $path => $entry) {
            $segments = $entry['segments'];
            $prepared[$path] = [
                ...$entry,
                'pattern' => CompiledMatcherPatternCompiler::isCompilable($segments)
                    ? CompiledMatcherPatternCompiler::positionalPattern($segments, $fragments)
                    : null,
            ];
        }

        return $prepared;
    }

    /**
     * @throws \UnexpectedValueException
     */
    private static function routeIndex(mixed $route): int
    {
        $index = $route instanceof CompiledRoute
            ? $route->getIndex()
            : ExecutableRoutePayload::routeIndex($route);

        if (!is_int($index) || $index < 0) {
            throw new \UnexpectedValueException('Compiled matcher route is missing a valid deterministic route index.');
        }

        return $index;
    }

    /**
     * A method-independent dynamic miss accelerator is emitted only when every
     * canonical route in the bucket is PCRE-safe and one literal segment has a
     * unique value per route shape. A selected literal therefore identifies at
     * most one canonical shape, so its complete method set can be returned
     * without losing overlapping-route Allow semantics.
     *
     * @param array<string,PreparedDynamicEntry> $entries
     * @param array<string,string> $fragments
     * @return AllowedBucket
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileAllowedBucket(array $entries, array &$fragments): array
    {
        $routeCount = count($entries);
        $routes = array_values($entries);
        if ($routeCount === 1) {
            $entry = $routes[0];
            if ($entry['pattern'] === null) {
                return ['type' => 'fallback'];
            }

            return [
                'type' => 'single',
                'regex' => CompiledMatcherPatternCompiler::predicate($entry['segments'], $fragments),
                'methods' => self::allowedMethods($entry['verbs']),
            ];
        }
        if ($routeCount < 4) {
            return ['type' => 'fallback'];
        }

        foreach ($routes as $entry) {
            if ($entry['pattern'] === null) {
                return ['type' => 'fallback'];
            }
        }

        $selection = self::bestLiteralSegment($routes);
        if ($selection === null || $selection['distinct'] !== $routeCount) {
            return ['type' => 'fallback'];
        }

        $groups = [];
        foreach ($routes as $entry) {
            $literal = self::literalSegment($entry['segments'], $selection['segment'])
                ?? throw new \UnexpectedValueException('Compiled matcher literal segment is invalid.');
            $groups[$literal] = [
                'regex' => CompiledMatcherPatternCompiler::predicate($entry['segments'], $fragments),
                'methods' => self::allowedMethods($entry['verbs']),
            ];
        }

        return ['type' => 'literal', 'segment' => $selection['segment'], 'groups' => $groups];
    }

    /**
     * @param non-empty-list<PreparedRoute> $routes
     * @return non-empty-list<PcreStep>
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileBalancedPcreSteps(array $routes): array
    {
        $count = count($routes);
        $parts = max(1, (int) round($count / $this->chunkSize));
        $size = self::balancedChunkSize($count, $parts);
        $steps = [];

        foreach (array_chunk($routes, $size) as $chunk) {
            $steps[] = ['type' => 'pcre', ...$this->compileFastDispatchStep($chunk)];
        }

        // Non-empty routes and a positive chunk size produce at least one step.
        /** @var non-empty-list<PcreStep> $steps */
        return $steps;
    }

    /**
     * @param list<PreparedRoute> $routes
     * @return DynamicBucket
     * @throws \UnexpectedValueException
     * @throws \LogicException
     */
    private function compileBucket(array $routes): array
    {
        $dispatch = $this->compileFastLiteralDispatch($routes);

        return $dispatch === null
            ? ['steps' => $this->compileSteps($routes)]
            : ['steps' => [], 'fast_dispatch' => $dispatch];
    }

    /**
     * @param array<int,array<array-key,array<string,CanonicalDynamicEntry>>> $dynamic
     * @param array<int,RouteValue> $payloads
     * @return array{0:array<string,array<int,array<array-key,DynamicBucket>>>,1:array<int,array<array-key,AllowedBucket>>}
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileDynamic(array $dynamic, array &$payloads): array
    {
        $methods = [];
        $allowed = [];

        foreach ($dynamic as $count => $prefixes) {
            foreach ($prefixes as $prefix => $entries) {
                $fragments = [];
                $prepared = self::prepareDynamicEntries($entries, $fragments);
                $allowed[$count][$prefix] = $this->compileAllowedBucket($prepared, $fragments);

                $ordered = $this->orderDynamicRoutes($prepared, $payloads);

                foreach ($ordered as $method => $routes) {
                    $methods[$method][$count][$prefix] = $this->compileBucket($routes);
                }
            }
        }

        return [$methods, $allowed];
    }

    /**
     * @param non-empty-list<PreparedRoute> $routes
     * @return FastDispatchStep
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileFastDispatchStep(array $routes): array
    {
        $alternatives = [];
        $routeMap = [];
        foreach ($routes as $index => $entry) {
            $mark = 'r' . $index;
            [$pattern, $params] = $entry['pattern'] ?? throw new \LogicException('Non-PCRE route cannot enter a PCRE chunk.');
            $alternatives[] = '(?:' . $pattern . ')(*MARK:' . $mark . ')';
            $routeMap[$mark] = ['id' => $entry['id'], 'params' => $params];
        }

        $regex = '~\\A(?|' . implode('|', $alternatives) . ')\\z~D';
        if (preg_match($regex, '') === false) {
            throw new \UnexpectedValueException('Failed to compile matcher PCRE chunk.');
        }

        return ['regex' => $regex, 'routes' => $routeMap];
    }

    /**
     * Select an adaptive index only for safe PCRE families. Every split is
     * disjoint, so order is preserved within the selected leaf.
     *
     * @param list<PreparedRoute> $routes
     * @return FastDispatch|null
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileFastLiteralDispatch(array $routes): ?array
    {
        $segment = self::selectLiteralSplit($routes, 0, $this->chunkSize);
        if ($segment === null || array_any($routes, static fn(array $entry): bool => $entry['pattern'] === null)) {
            return null;
        }

        $nodes = [];
        $this->compileLiteralNode($routes, $segment, 0, $nodes);

        return ['nodes' => array_values($nodes)];
    }

    /**
     * @param list<PreparedRoute> $routes
     * @return list<FastDispatchStep>
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileLiteralLeaf(array $routes): array
    {
        $steps = [];
        foreach (array_chunk($routes, $this->chunkSize) as $chunk) {
            $steps[] = $this->compileFastDispatchStep($chunk);
        }

        return $steps;
    }

    /**
     * @param list<PreparedRoute> $routes
     * @param array<int,array{segment:int,groups:array<array-key,int>}|array{steps:list<FastDispatchStep>}> $nodes
     * @throws \LogicException
     * @throws \UnexpectedValueException
     */
    private function compileLiteralNode(array $routes, ?int $segment, int $depth, array &$nodes): int
    {
        $id = count($nodes);
        $nodes[] = ['steps' => []];
        if ($segment === null) {
            $nodes[$id] = ['steps' => $this->compileLiteralLeaf($routes)];

            return $id;
        }

        $groups = [];
        foreach (self::partitionLiteralRoutes($routes, $segment) as $literal => $group) {
            $next = self::selectLiteralSplit($group, $depth + 1, $this->chunkSize);
            $groups[$literal] = $this->compileLiteralNode($group, $next, $depth + 1, $nodes);
        }
        $nodes[$id] = ['segment' => $segment, 'groups' => $groups];

        return $id;
    }

    /**
     * @param array<string,array<string,RouteValue>> $static
     * @param array<int,RouteValue> $payloads
     * @return array{0:array<string,array<string,int>>,1:array<string,list<string>>}
     * @throws \UnexpectedValueException
     */
    private function compileStatic(array $static, array &$payloads): array
    {
        $ids = [];
        $allowed = [];
        foreach ($static as $path => $verbs) {
            $allowed[$path] = self::allowedMethods($verbs);
            foreach ($verbs as $method => $route) {
                $id = self::routeIndex($route);
                $payloads[$id] ??= $route;
                $ids[$method][$path] = $id;
            }
        }

        return [$ids, $allowed];
    }

    /**
     * @param list<PreparedRoute> $routes
     * @return list<DynamicStep>
     * @throws \UnexpectedValueException
     * @throws \LogicException
     */
    private function compileSteps(array $routes): array
    {
        $steps = [];
        $pcreBuffer = [];

        foreach ($routes as $entry) {
            if ($entry['pattern'] !== null) {
                $pcreBuffer[] = $entry;

                continue;
            }

            if ($pcreBuffer !== []) {
                array_push($steps, ...$this->compileBalancedPcreSteps($pcreBuffer));
                $pcreBuffer = [];
            }
            $steps[] = [
                'type' => 'fallback',
                'segments' => self::compileFallbackSegments($entry['segments']),
                'id' => $entry['id'],
            ];
        }

        if ($pcreBuffer !== []) {
            array_push($steps, ...$this->compileBalancedPcreSteps($pcreBuffer));
        }

        return $steps;
    }

    /**
     * @param array<string,PreparedDynamicEntry> $entries
     * @param array<int,RouteValue> $payloads
     * @return array<string,list<PreparedRoute>>
     * @throws \UnexpectedValueException
     */
    private function orderDynamicRoutes(array $entries, array &$payloads): array
    {
        /** @var array<string,list<PreparedRoute>> $ordered */
        $ordered = [];
        foreach ($entries as $entry) {
            $segments = $entry['segments'];
            foreach ($entry['verbs'] as $method => $route) {
                $id = self::routeIndex($route);
                $payloads[$id] ??= $route;
                $ordered[$method][] = [
                    'segments' => $segments,
                    'id' => $id,
                    'pattern' => $entry['pattern'],
                ];
            }
        }

        return $ordered;
    }
}
