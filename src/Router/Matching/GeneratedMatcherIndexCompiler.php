<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Router\Matching;

use Infocyph\Webrick\Constants\HttpMethodEnum;

/** Converts canonical matcher indexes into compact generated-matcher tables. */
final class GeneratedMatcherIndexCompiler
{
    /**
     * @param array<string,array{static:array<string,array<string,mixed>>,dynamic:array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,mixed>}>>>}> $indexes
     * @return array{0:array<int,mixed>,1:array<string,array{static:array<string,array<string,int>>,dynamic:array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,int>}>>>}>}
     * @throws \UnexpectedValueException
     */
    public function compile(array $indexes): array
    {
        $routeIndexer = new GeneratedMatcherRouteIndexer();
        $hosts = [];
        foreach ($indexes as $host => $index) {
            $hosts[$host] = $this->compileHost($index, $routeIndexer);
        }

        return [$routeIndexer->payloads(), $hosts];
    }

    /**
     * @param array<string,array{static:array<string,array<string,int>>,dynamic:array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,int>}>>>}> $hosts
     * @throws \UnexpectedValueException
     */
    public function renderDynamicHosts(array $hosts): string
    {
        if (!array_any($hosts, static fn(array $index): bool => $index['dynamic'] !== [])) {
            return '';
        }

        $shape = "    \$trimmed = \\trim(\$path, '/');\n"
            . "    \$segments = \$trimmed === '' ? [] : \\explode('/', \$trimmed);\n"
            . "    \$segCount = \\count(\$segments);\n"
            . "    \$prefix = \$segments[0] ?? '';\n";
        $wildcard = $hosts['*']['dynamic'] ?? [];
        $dynamicSwitch = $wildcard === [] ? '' : $shape;
        $dynamicSwitch .= "    switch (\$host) {\n";
        foreach ($hosts as $host => $index) {
            if ($host === '*' || $index['dynamic'] === []) {
                continue;
            }
            $dynamicSwitch .= '        case ' . var_export($host, true) . ":\n";
            if ($wildcard === []) {
                $dynamicSwitch .= str_replace('    $', '            $', $shape);
            }
            $dynamicSwitch .= $this->renderDynamicIndex($index['dynamic'], '            ');
            $dynamicSwitch .= "            break;\n";
        }
        $dynamicSwitch .= "    }\n";
        $dynamicSwitch .= $this->renderDynamicIndex($wildcard, '    ');

        return $dynamicSwitch;
    }

    /**
     * @param array<string,array<string,int>> $static
     */
    public function renderStaticIndex(array $static, string $indent): string
    {
        if ($static === []) {
            return '';
        }

        $code = $indent . "switch (\$path) {\n";
        foreach ($static as $path => $verbs) {
            $code .= $indent . '    case ' . var_export($path, true) . ":\n";
            $code .= $this->renderVerbDispatch($verbs, $indent . '        ', null);
            $code .= $indent . "        break;\n";
        }

        return $code . $indent . "}\n";
    }

    /**
     * @param non-empty-list<array{segments:list<array<string,mixed>>,verbs:array<string,int>}> $routes
     * @param list<array<string,mixed>> $first
     * @param array<int,true> $literals
     * @return array<string,array<string,int>>|null
     */
    private function compileDenseTable(array $routes, array $first, array $literals): ?array
    {
        $table = [];
        foreach ($routes as $entry) {
            $key = $this->denseLiteralKey($entry['segments'], $first, $literals);
            if ($key === null || isset($table[$key])) {
                return null;
            }
            $table[$key] = $entry['verbs'];
        }

        return $table;
    }

    /**
     * @param array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,mixed>}>>> $routes
     * @return array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,int>}>>>
     * @throws \UnexpectedValueException
     */
    private function compileDynamic(array $routes, GeneratedMatcherRouteIndexer $routeIndexer): array
    {
        $compiled = [];
        foreach ($routes as $count => $prefixes) {
            foreach ($prefixes as $prefix => $entries) {
                foreach ($entries as $path => $entry) {
                    $compiled[$count][$prefix][$path] = [
                        'segments' => $entry['segments'],
                        'verbs' => $this->compileVerbs($entry['verbs'], $routeIndexer),
                    ];
                }
            }
        }

        return $compiled;
    }

    /**
     * @param array{static:array<string,array<string,mixed>>,dynamic:array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,mixed>}>>>} $index
     * @return array{static:array<string,array<string,int>>,dynamic:array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,int>}>>>}
     * @throws \UnexpectedValueException
     */
    private function compileHost(array $index, GeneratedMatcherRouteIndexer $routeIndexer): array
    {
        return [
            'static' => $this->compileStatic($index['static'], $routeIndexer),
            'dynamic' => $this->compileDynamic($index['dynamic'], $routeIndexer),
        ];
    }

    /**
     * @param array<string,array<string,mixed>> $routes
     * @return array<string,array<string,int>>
     * @throws \UnexpectedValueException
     */
    private function compileStatic(array $routes, GeneratedMatcherRouteIndexer $routeIndexer): array
    {
        $compiled = [];
        foreach ($routes as $path => $verbs) {
            foreach ($verbs as $verb => $route) {
                $compiled[$path][$verb] = $routeIndexer->index($route);
            }
        }

        return $compiled;
    }

    /**
     * @param array<string,mixed> $verbs
     * @return array<string,int>
     * @throws \UnexpectedValueException
     */
    private function compileVerbs(array $verbs, GeneratedMatcherRouteIndexer $routeIndexer): array
    {
        $compiled = [];
        foreach ($verbs as $verb => $route) {
            $compiled[$verb] = $routeIndexer->index($route);
        }

        return $compiled;
    }

    /**
     * @param list<array<string,mixed>> $segments
     * @param list<array<string,mixed>> $first
     * @param array<int,true> $literals
     */
    private function denseLiteralKey(array $segments, array $first, array $literals): ?string
    {
        $parts = [];
        foreach ($segments as $index => $segment) {
            if (!isset($literals[$index])) {
                if ($segment !== $first[$index]) {
                    return null;
                }

                continue;
            }
            $value = $segment['val'] ?? null;
            if (($segment['type'] ?? null) !== 'lit' || !is_string($value) || str_contains($value, '/')) {
                return null;
            }
            $parts[] = $value;
        }

        return '/' . implode('/', $parts);
    }

    /**
     * @param list<array<string,mixed>> $segments
     * @param array<int,true> $knownLiterals
     */
    private function renderCondition(array $segments, string $indent, array $knownLiterals): string
    {
        $checks = [];
        foreach ($segments as $index => $segment) {
            if (isset($knownLiterals[$index])) {
                continue;
            }
            if (($segment['type'] ?? null) === 'lit') {
                $checks[] = "(\$segments[{$index}] ?? null) === " . var_export($segment['val'], true);

                continue;
            }
            if (isset($segment['regex'])) {
                $checks[] = '\\preg_match(' . var_export($segment['regex'], true)
                    . ", (string)(\$segments[{$index}] ?? '')) === 1";

                continue;
            }
            /** @var callable-string $call */
            $call = $segment['call'];
            $checks[] = '(bool)(' . var_export($call, true) . ")((string)(\$segments[{$index}] ?? ''))";
        }

        return $checks === [] ? 'true' : implode(" &&\n" . $indent, $checks);
    }

    /**
     * Large disjoint families with identical variable specifications need only
     * one literal-tuple lookup and one shared constraint/method dispatch.
     * Other families retain the ordered generated branches.
     *
     * @param non-empty-list<array{segments:list<array<string,mixed>>,verbs:array<string,int>}> $routes
     */
    private function renderDenseFamily(array $routes, string $indent): ?string
    {
        $first = $routes[0]['segments'];
        if (!CompiledMatcherPatternCompiler::isCompilable($first)) {
            return null;
        }

        $literals = [];
        $keyParts = [];
        foreach ($first as $index => $segment) {
            if (($segment['type'] ?? null) === 'lit') {
                $literals[$index] = true;
                $keyParts[] = "\$segments[{$index}]";
            }
        }
        if ($literals === []) {
            return null;
        }

        $table = $this->compileDenseTable($routes, $first, $literals);
        if ($table === null) {
            return null;
        }

        $key = "'/' . " . implode(" . '/' . ", $keyParts);
        $condition = $this->renderCondition($first, $indent . '    ', $literals);
        $params = $this->renderParams($first);
        $outcome = '\\' . MatchOutcome::class;
        $materialize = '\\' . __NAMESPACE__ . '\\matcher_materialize_cached_route';

        return $indent . '$denseVerbs = (' . var_export($table, true) . ")[{$key}] ?? null;\n"
            . $indent . "if (\$denseVerbs !== null && ({$condition})) {\n"
            . $indent . "    \$denseMethod = \$verb === 'HEAD' && !isset(\$denseVerbs['HEAD']) ? 'GET' : \$verb;\n"
            . $indent . "    \$denseIndex = \$denseVerbs[\$denseMethod] ?? null;\n"
            . $indent . "    if (\$denseIndex !== null) {\n"
            . $indent . "        if (\$compact) {\n"
            . $indent . "            return [\$denseIndex, {$params}];\n"
            . $indent . "        }\n"
            . $indent . "        return {$outcome}::found((\$routes[\$denseIndex] ??= {$materialize}(\$routePayloads[\$denseIndex])), {$params}, \$denseMethod !== \$verb);\n"
            . $indent . "    }\n"
            . $indent . "    foreach (\$denseVerbs as \$denseAllowed => \$_denseRoute) {\n"
            . $indent . "        \$allowed[\$denseAllowed] = true;\n"
            . $indent . "    }\n"
            . $indent . "    if (isset(\$denseVerbs['GET'])) {\n"
            . $indent . "        \$allowed['HEAD'] = true;\n"
            . $indent . "    }\n"
            . $indent . "}\n";
    }

    /**
     * @param array<array-key,array{segments:list<array<string,mixed>>,verbs:array<string,int>}> $entries
     * @param array<int,true> $knownLiterals
     * @throws \UnexpectedValueException
     */
    private function renderDynamicEntries(array $entries, string $indent, int $depth = 0, array $knownLiterals = []): string
    {
        $routes = array_values($entries);
        if ($depth === 0 && $routes !== [] && count($routes) >= CompiledMatcherIndexCompiler::DEFAULT_CHUNK_SIZE * 4) {
            $dense = $this->renderDenseFamily($routes, $indent);
            if ($dense !== null) {
                return $dense;
            }
        }
        $segment = CompiledMatcherIndexCompiler::selectLiteralSplit($routes, $depth, CompiledMatcherIndexCompiler::DEFAULT_CHUNK_SIZE);
        if ($segment !== null && ($depth !== 0 || array_all($routes, static fn(array $entry): bool => CompiledMatcherPatternCompiler::isCompilable($entry['segments'])))) {
            return $this->renderLiteralDispatch($routes, $indent, $depth, $segment, $knownLiterals);
        }

        $code = '';
        foreach ($entries as $entry) {
            $condition = $this->renderCondition($entry['segments'], $indent . '        ', $knownLiterals);
            $code .= $indent . "if ({$condition}) {\n";
            $code .= $this->renderVerbDispatch($entry['verbs'], $indent . '    ', $this->renderParams($entry['segments']));
            $code .= $indent . "}\n";
        }

        return $code;
    }

    /**
     * @param array<int,array<array-key,array<string,array{segments:list<array<string,mixed>>,verbs:array<string,int>}>>> $dynamic
     * @throws \UnexpectedValueException
     */
    private function renderDynamicIndex(array $dynamic, string $indent): string
    {
        if ($dynamic === []) {
            return '';
        }

        $code = $indent . "switch (\$segCount) {\n";
        foreach ($dynamic as $count => $prefixes) {
            $code .= $indent . "    case {$count}:\n";
            $literal = array_filter($prefixes, static fn(int|string $key): bool => $key !== '*', ARRAY_FILTER_USE_KEY);
            if ($literal !== []) {
                $code .= $indent . "        switch ('/' . \$prefix) {\n";
                foreach ($literal as $prefix => $entries) {
                    $code .= $indent . '            case ' . var_export('/' . $prefix, true) . ":\n";
                    $code .= $this->renderDynamicEntries($entries, $indent . '                ');
                    $code .= $indent . "                break;\n";
                }
                $code .= $indent . "        }\n";
            }
            if (isset($prefixes['*'])) {
                $code .= $this->renderDynamicEntries($prefixes['*'], $indent . '        ');
            }
            $code .= $indent . "        break;\n";
        }

        return $code . $indent . "}\n";
    }

    /**
     * @param list<array{segments:list<array<string,mixed>>,verbs:array<string,int>}> $entries
     * @param array<int,true> $knownLiterals
     * @throws \UnexpectedValueException
     */
    private function renderLiteralDispatch(array $entries, string $indent, int $depth, int $segment, array $knownLiterals): string
    {
        $knownLiterals[$segment] = true;
        $code = $indent . "switch ('/' . (\$segments[{$segment}] ?? '')) {\n";
        foreach (CompiledMatcherIndexCompiler::partitionLiteralRoutes($entries, $segment) as $literal => $group) {
            $code .= $indent . '    case ' . var_export('/' . $literal, true) . ":\n";
            $code .= $this->renderDynamicEntries($group, $indent . '        ', $depth + 1, $knownLiterals);
            $code .= $indent . "        break;\n";
        }

        return $code . $indent . "}\n";
    }

    /** @param list<array<string,mixed>> $segments */
    private function renderParams(array $segments): string
    {
        $pairs = [];
        foreach ($segments as $index => $segment) {
            if (($segment['type'] ?? null) === 'var') {
                $pairs[] = var_export($segment['name'], true) . " => (string)\$segments[{$index}]";
            }
        }

        return '[' . implode(', ', $pairs) . ']';
    }

    /**
     * @param array<string,int> $verbs
     */
    private function renderVerbDispatch(array $verbs, string $indent, ?string $paramsExpression): string
    {
        $materialize = '\\' . __NAMESPACE__ . '\\matcher_materialize_cached_route';
        $outcome = '\\' . MatchOutcome::class;
        $params = $paramsExpression ?? '[]';
        $hasParams = $paramsExpression !== null;
        $code = $indent . "switch (\$verb) {\n";
        foreach ($verbs as $method => $index) {
            $code .= $indent . '    case ' . var_export($method, true) . ":\n";
            $code .= $indent . "        if (\$compact) {\n";
            $code .= $indent . '            return ' . ($hasParams ? '[' . $index . ', ' . $params . ']' : (string) $index) . ";\n";
            $code .= $indent . "        }\n";
            $code .= $indent . '        return ' . $outcome . '::found(($routes[' . $index
                . '] ??= ' . $materialize . '($routePayloads[' . $index . '])), ' . $params . ");\n";
        }
        if (!isset($verbs[HttpMethodEnum::HEAD->value]) && isset($verbs[HttpMethodEnum::GET->value])) {
            $index = $verbs[HttpMethodEnum::GET->value];
            $code .= $indent . '    case ' . var_export(HttpMethodEnum::HEAD->value, true) . ":\n";
            $code .= $indent . "        if (\$compact) {\n";
            $code .= $indent . '            return ' . ($hasParams ? '[' . $index . ', ' . $params . ']' : (string) $index) . ";\n";
            $code .= $indent . "        }\n";
            $code .= $indent . '        return ' . $outcome . '::found(($routes[' . $index
                . '] ??= ' . $materialize . '($routePayloads[' . $index . '])), ' . $params . ", true);\n";
        }
        $code .= $indent . "    default:\n";
        foreach ($verbs as $method => $_index) {
            $code .= $indent . '        $allowed[' . var_export($method, true) . "] = true;\n";
        }
        if (isset($verbs[HttpMethodEnum::GET->value])) {
            $code .= $indent . '        $allowed[' . var_export(HttpMethodEnum::HEAD->value, true) . "] = true;\n";
        }

        return $code . $indent . "}\n";
    }
}
