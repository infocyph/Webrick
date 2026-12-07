<?php

declare(strict_types=1);

use Infocyph\Webrick\Router\Constraint\Registry as ConstraintRegistry;
use Infocyph\Webrick\Router\Matching\CanonicalMatcherIndex;
use Infocyph\Webrick\Router\Matching\CompactMatcherIndexValidator;
use Infocyph\Webrick\Router\Matching\CompiledMatcherConstraintOpcode;
use Infocyph\Webrick\Router\Matching\CompiledMatcherIndexCompiler;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\MatchOutcome;
use Infocyph\Webrick\Router\Matching\MatchOutcomeType;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Route\CompiledRoute;
use Infocyph\Webrick\Router\Route\Route;

function matcherRevisionRoute(string $method, string $path, string $handler = 'matcher-revision-handler'): CompiledRoute
{
    return CompiledRoute::fromRoute(new Route($method, $path, $handler));
}

/**
 * @param array<string,mixed> $source
 * @throws UnexpectedValueException
 */
function matcherRevisionRequiredMember(array $source, string $key): mixed
{
    if (!array_key_exists($key, $source)) {
        throw new UnexpectedValueException("Matcher IR is missing required {$key} metadata.");
    }

    return $source[$key];
}

/** @throws UnexpectedValueException For malformed iterator entries. */
function matcherRevisionRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (!is_dir($path)) {
        return;
    }

    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
        if (!$entry instanceof SplFileInfo) {
            throw new UnexpectedValueException('Matcher fixture must enumerate filesystem objects.');
        }
        $entryPath = $entry->getPathname();
        if ($entry->isLink() || $entry->isFile()) {
            unlink($entryPath);
        } elseif ($entry->isDir()) {
            matcherRevisionRemoveTree($entryPath);
        }
    }
    rmdir($path);
}

dataset('compiled pcre ir matchers', [
    'fused' => [static fn(): MatcherInterface => FusedMatcher::make()],
    'sharded' => [static fn(): MatcherInterface => ShardedMatcher::make()],
]);

it('compiles safe regex routes and specializes built-in callable fallback segments', function (): void {
    $index = new CanonicalMatcherIndex();
    $index->add('*', matcherRevisionRoute('GET', '/users/{name}'));
    $index->add('*', matcherRevisionRoute('GET', '/orders/{id:int}'));

    $compiled = new CompiledMatcherIndexCompiler()->compile($index->hosts());
    $userSteps = $compiled['*']['dynamic']['GET'][2]['users']['steps'];
    $orderSteps = $compiled['*']['dynamic']['GET'][2]['orders']['steps'];
    if (($orderSteps[0]['type'] ?? null) !== 'fallback') {
        throw new UnexpectedValueException('Built-in callable constraint must compile to fallback.');
    }
    $fallbackSegments = matcherRevisionRequiredMember($orderSteps[0], 'segments');
    $secondSegment = is_array($fallbackSegments) ? ($fallbackSegments[1] ?? null) : null;
    if (!is_array($secondSegment)) {
        throw new UnexpectedValueException('Fallback IR must contain a typed second segment.');
    }

    expect($userSteps)->toHaveCount(1)
        ->and($userSteps[0]['type'])->toBe('pcre')
        ->and($orderSteps)->toHaveCount(1)
        ->and($secondSegment['type'])->toBe('op')
        ->and($secondSegment['code'])->toBe(CompiledMatcherConstraintOpcode::DIGIT);
});

it('keeps slash-consuming built-in regex constraints out of whole-path pcre', function (): void {
    $index = new CanonicalMatcherIndex();
    $index->add('*', matcherRevisionRoute('GET', '/encoded/{value:base64}'));
    $index->add('*', matcherRevisionRoute('GET', '/network/{value:ipv4_cidr}'));

    $compiled = new CompiledMatcherIndexCompiler()->compile($index->hosts());

    expect($compiled['*']['dynamic']['GET'][2]['encoded']['steps'][0]['type'])->toBe('fallback')
        ->and($compiled['*']['dynamic']['GET'][2]['network']['steps'][0]['type'])->toBe('fallback');
});

it('keeps arbitrary registered regexes segment-local', function (): void {
    if (!ConstraintRegistry::frozen()) {
        try {
            ConstraintRegistry::register('matcher_revision_custom', '/^(?=foo)foo$/');
        } catch (InvalidArgumentException) {
            // The test process may already have registered the fixture.
        }

        $index = new CanonicalMatcherIndex();
        $index->add('*', matcherRevisionRoute('GET', '/custom/{value:matcher_revision_custom}'));
        $compiled = new CompiledMatcherIndexCompiler()->compile($index->hosts());

        expect($compiled['*']['dynamic']['GET'][2]['custom']['steps'][0]['type'])->toBe('fallback');
    }
});

it('preserves registration precedence across pcre and fallback barriers', function (Closure $factory): void {
    $first = matcherRevisionRoute('GET', '/pick/{value:int}', 'first-handler');
    $second = matcherRevisionRoute('GET', '/pick/{value}', 'second-handler');
    $matcher = makeTestMatcher($factory);
    $matcher->add($first);
    $matcher->add($second);
    $matcher->finalize();

    expect($matcher->matchCompiled('GET', '*', '/pick/42'))
        ->toBe([$first->getIndex(), ['value' => '42']]);
})->with('compiled pcre ir matchers');

it('dispatches regex dynamic routes through the shared compiled matcher engine', function (Closure $factory): void {
    $route = matcherRevisionRoute('GET', '/users/{name}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($route);
    $matcher->finalize();

    expect($matcher->matchCompiled('GET', '*', '/users/hasan'))
        ->toBe([$route->getIndex(), ['name' => 'hasan']]);
})->with('compiled pcre ir matchers');

it('dispatches built-in callable constraints through the specialized fallback lane', function (Closure $factory): void {
    $route = matcherRevisionRoute('GET', '/orders/{id:int}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($route);
    $matcher->finalize();

    expect($matcher->matchCompiled('GET', '*', '/orders/42'))
        ->toBe([$route->getIndex(), ['id' => '42']]);

    $miss = $matcher->matchCompiled('GET', '*', '/orders/not-an-int');
    if (!$miss instanceof MatchOutcome) {
        throw new UnexpectedValueException('Constraint miss must produce a matcher control outcome.');
    }
    expect($miss->type)->toBe(MatchOutcomeType::NOT_FOUND);
})->with('compiled pcre ir matchers');

it('accepts numeric literal discriminator keys in compact matcher metadata', function (Closure $factory): void {
    $matcher = makeTestMatcher($factory);
    for ($index = 0; $index < 80; ++$index) {
        $matcher->add(matcherRevisionRoute('GET', "/numeric-key/{$index}/{id:hex}"));
    }
    $matcher->finalize();

    $hit = $matcher->matchCompiled('GET', '*', '/numeric-key/57/deadbeef');
    expect($hit)->toBeArray();
})->with('compiled pcre ir matchers');

it('preserves every built-in callable constraint semantic through matcher opcodes', function (Closure $factory): void {
    $cases = [
        ['int', '123456', '12x456'],
        ['digit', '123456', '12x456'],
        ['numeric', '-123.45e2', '12x'],
        ['float', '-123.45', '12x'],
        ['alpha', 'Benchmark', 'Bench42'],
        ['alnum', 'Bench42', 'Bench-42'],
        ['bool', 'FALSE', 'maybe'],
        ['json', '{"ok":true}', '{nope}'],
        ['ipv6', '2001:db8::1', 'not-ipv6'],
    ];

    foreach ($cases as [$constraint, $hitValue, $missValue]) {
        $route = matcherRevisionRoute('GET', "/typed/{$constraint}/{value:{$constraint}}");
        $matcher = makeTestMatcher($factory);
        $matcher->add($route);
        $matcher->finalize();

        expect($matcher->matchCompiled('GET', '*', "/typed/{$constraint}/{$hitValue}"))
            ->toBe([$route->getIndex(), ['value' => $hitValue]]);

        $miss = $matcher->matchCompiled('GET', '*', "/typed/{$constraint}/{$missValue}");
        if (!$miss instanceof MatchOutcome) {
            throw new UnexpectedValueException('Typed constraint miss must produce a matcher control outcome.');
        }
        expect($miss->type)->toBe(MatchOutcomeType::NOT_FOUND);
    }
})->with('compiled pcre ir matchers');

it('keeps unrecognized callable segments on the generic callable fallback representation', function (): void {
    $compiler = new CompiledMatcherIndexCompiler();
    $reflection = new ReflectionClass($compiler);
    $method = $reflection->getMethod('compileFallbackSegments');
    $segments = $method->invoke(null, [
        ['type' => 'lit', 'val' => 'custom'],
        ['type' => 'var', 'name' => 'value', 'call' => 'strrev'],
    ]);

    if (!is_array($segments) || !is_array($segments[1] ?? null)) {
        throw new UnexpectedValueException('Compiler fallback segments must contain a second segment object.');
    }
    expect($segments[1]['type'])->toBe('var')
        ->and($segments[1]['call'])->toBe('strrev')
        ->and($segments[1])->not->toHaveKey('code');
});

it('uses method-first dynamic pcre buckets for overlapping route patterns', function (Closure $factory): void {
    $get = matcherRevisionRoute('GET', '/lookup/{value:uuid}');
    $post = matcherRevisionRoute('POST', '/lookup/{value:slug}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($get);
    $matcher->add($post);
    $matcher->finalize();

    $uuid = '550e8400-e29b-41d4-a716-446655440000';

    expect($matcher->matchCompiled('GET', '*', '/lookup/' . $uuid))
        ->toBe([$get->getIndex(), ['value' => $uuid]])
        ->and($matcher->matchCompiled('POST', '*', '/lookup/' . $uuid))
        ->toBe([$post->getIndex(), ['value' => $uuid]]);
})->with('compiled pcre ir matchers');

it('maps parameters correctly when a constraint contains nested capture groups', function (Closure $factory): void {
    $route = matcherRevisionRoute('GET', '/packages/{version:semver}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($route);
    $matcher->finalize();

    expect($matcher->matchCompiled('GET', '*', '/packages/1.2.3-beta+build.7'))
        ->toBe([$route->getIndex(), ['version' => '1.2.3-beta+build.7']]);
})->with('compiled pcre ir matchers');

it('preserves dynamic leading and trailing slash matching behavior', function (Closure $factory): void {
    $route = matcherRevisionRoute('GET', '/users/{name}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($route);
    $matcher->finalize();

    expect($matcher->matchCompiled('GET', '*', '/users/hasan/'))
        ->toBe([$route->getIndex(), ['name' => 'hasan']])
        ->and($matcher->matchCompiled('GET', '*', '//users/hasan//'))
        ->toBe([$route->getIndex(), ['name' => 'hasan']]);
})->with('compiled pcre ir matchers');

it('dispatches across multiple combined pcre chunks', function (Closure $factory): void {
    $matcher = makeTestMatcher($factory);
    for ($i = 0; $i < 40; $i++) {
        $route = matcherRevisionRoute('GET', '/bulk/{group}/item-' . $i . '/{id}');
        $matcher->add($route);
    }
    $matcher->finalize();

    expect($matcher->matchCompiled('GET', '*', '/bulk/main/item-39/99'))
        ->toBe([$route->getIndex(), ['group' => 'main', 'id' => '99']]);
})->with('compiled pcre ir matchers');

it('keeps 405 and automatic options semantics on dynamic misses', function (Closure $factory): void {
    $get = matcherRevisionRoute('GET', '/resource/{id}');
    $post = matcherRevisionRoute('POST', '/resource/{id}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($get);
    $matcher->add($post);
    $matcher->finalize();

    $miss = $matcher->matchCompiled('DELETE', '*', '/resource/1');
    if (!$miss instanceof MatchOutcome) {
        throw new UnexpectedValueException('Unsupported method must return a matcher control outcome.');
    }
    expect($miss->type)->toBe(MatchOutcomeType::METHOD_NOT_ALLOWED)
        ->and($miss->allowed)->toContain('GET', 'HEAD', 'POST');

    $options = $matcher->matchCompiled('OPTIONS', '*', '/resource/1');
    if (!$options instanceof MatchOutcome) {
        throw new UnexpectedValueException('OPTIONS must return a matcher control outcome.');
    }
    expect($options->type)->toBe(MatchOutcomeType::AUTO_OPTIONS)
        ->and($options->allowed)->toContain('GET', 'HEAD', 'POST');
})->with('compiled pcre ir matchers');

it('boots fused version 15 cache directly into ordered compiled matcher ir', function (): void {
    $root = sys_get_temp_dir() . '/webrick-fused-ir-' . bin2hex(random_bytes(6));
    $cache = $root . '/routes.php';
    mkdir($root, 0775, true);

    try {
        $regex = matcherRevisionRoute('GET', '/users/{name}');
        $callable = matcherRevisionRoute('GET', '/orders/{id:int}');
        $builder = FusedMatcher::make()->enableCache($cache)->enableCacheWrite();
        $builder->add($regex);
        $builder->add($callable);
        $builder->finalize();

        $reader = FusedMatcher::make()->enableCache($cache);
        expect($reader->canBootFromCache())->toBeTrue();
        $reader->finalize();

        expect($reader->matchCompiled('GET', '*', '/users/hasan'))
            ->toBe([$regex->getIndex(), ['name' => 'hasan']])
            ->and($reader->matchCompiled('GET', '*', '//users/hasan//'))
            ->toBe([$regex->getIndex(), ['name' => 'hasan']])
            ->and($reader->matchCompiled('GET', '*', '///orders/42//'))
            ->toBe([$callable->getIndex(), ['id' => '42']])
            ->and($reader->matchCompiled('GET', '*', '/orders/42'))
            ->toBe([$callable->getIndex(), ['id' => '42']]);
    } finally {
        matcherRevisionRemoveTree($root);
    }
});

it('boots sharded cache directly into ordered compiled matcher shards', function (): void {
    $root = sys_get_temp_dir() . '/webrick-sharded-ir-' . bin2hex(random_bytes(6));
    mkdir($root, 0775, true);

    try {
        $regex = matcherRevisionRoute('GET', '/users/{name}');
        $callable = matcherRevisionRoute('GET', '/orders/{id:int}');
        $builder = ShardedMatcher::make()->enableCache($root)->enableCacheWrite();
        $builder->add($regex);
        $builder->add($callable);
        $builder->finalize();

        $reader = ShardedMatcher::make()->enableCache($root);
        expect($reader->canBootFromCache())->toBeTrue();
        $reader->finalize();

        expect($reader->matchCompiled('GET', '*', '/users/hasan'))
            ->toBe([$regex->getIndex(), ['name' => 'hasan']])
            ->and($reader->matchCompiled('GET', '*', '//users/hasan//'))
            ->toBe([$regex->getIndex(), ['name' => 'hasan']])
            ->and($reader->matchCompiled('GET', '*', '///orders/42//'))
            ->toBe([$callable->getIndex(), ['id' => '42']])
            ->and($reader->matchCompiled('GET', '*', '/orders/42'))
            ->toBe([$callable->getIndex(), ['id' => '42']]);
    } finally {
        matcherRevisionRemoveTree($root);
    }
});

it('keeps sharded cache memo bounded for unknown first segments and hosts', function (): void {
    $root = sys_get_temp_dir() . '/webrick-sharded-memo-' . bin2hex(random_bytes(6));
    mkdir($root, 0775, true);

    $memoSize = static function (ShardedMatcher $matcher): array {
        $sizes = [];
        foreach (['loadedCandidateGroups', 'loadedGroups', 'shardDirectory'] as $name) {
            $value = property_exists($matcher, $name) ? new ReflectionProperty($matcher, $name)->getValue($matcher) : [];
            $sizes[$name] = is_array($value) ? count($value) + array_sum(array_map(
                static fn(mixed $entry): int => is_array($entry) && $name === 'loadedCandidateGroups' ? count($entry) : 0,
                $value,
            )) : 0;
        }

        return $sizes;
    };

    try {
        $static = matcherRevisionRoute('GET', '/api/ping');
        $user = matcherRevisionRoute('GET', '/users/{name}');
        $slug = matcherRevisionRoute('GET', '/{slug}');
        $builder = ShardedMatcher::make()->enableCache($root)->enableCacheWrite();
        $builder->add($static);
        $builder->add($user);
        $builder->add($slug);
        $builder->finalize();

        $reader = ShardedMatcher::make()->enableCache($root);
        expect($reader->canBootFromCache())->toBeTrue();
        $reader->finalize();

        $ping = $reader->matchCompiled('GET', '*', '/api/ping');
        expect($reader->matchCompiled('GET', '*', '/users/hasan'))->toBe([$user->getIndex(), ['name' => 'hasan']]);
        $known = $memoSize($reader);

        for ($i = 0; $i < 3000; $i++) {
            $segment = 'unknown' . $i . str_repeat('x', 64);
            // Unknown first segments still reach the catch-all dynamic route.
            expect($reader->matchCompiled('GET', '*', '/' . $segment))
                ->toBe([$slug->getIndex(), ['slug' => $segment]]);
            // Unknown hosts still fall back to the wildcard host.
            expect($reader->matchCompiled('GET', 'h' . $i . '.example.test', '/api/ping'))->toBe($ping);
        }

        $after = $memoSize($reader);
        expect($after['loadedCandidateGroups'])->toBe($known['loadedCandidateGroups'])
            ->and($after['loadedGroups'])->toBe($known['loadedGroups'])
            ->and($after['shardDirectory'])->toBe($known['shardDirectory'])
            ->and($reader->matchCompiled('GET', '*', '/api/ping'))->toBe($ping)
            ->and($reader->matchCompiled('GET', '*', '/users/hasan'))->toBe([$user->getIndex(), ['name' => 'hasan']]);
    } finally {
        matcherRevisionRemoveTree($root);
    }
});

it('compiles one canonical dynamic shape into method-independent terminal metadata', function (): void {
    $index = new CanonicalMatcherIndex();
    foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $index->add('*', matcherRevisionRoute($method, '/terminal/users/{id:hex}'));
    }

    $compiled = new CompiledMatcherIndexCompiler()->compile($index->hosts());
    $terminal = $compiled['*']['dynamic_allowed'][3]['terminal'];
    if ($terminal['type'] !== 'single') {
        throw new UnexpectedValueException('Uniform dynamic terminal must use the single-route shape.');
    }
    $methods = matcherRevisionRequiredMember($terminal, 'methods');
    if (!is_array($methods)) {
        throw new UnexpectedValueException('Single-route terminal must declare allowed methods.');
    }

    expect($methods)->toContain('GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE');
});


it('keeps fallback segments request-local across head and allowed-method dispatch', function (Closure $factory): void {
    $get = matcherRevisionRoute('GET', '/shared/{id:int}');
    $post = matcherRevisionRoute('POST', '/shared/{name:alpha}');
    $matcher = makeTestMatcher($factory);
    $matcher->add($get);
    $matcher->add($post);
    $matcher->finalize();

    expect($matcher->matchCompiled('HEAD', '*', '/shared/42'))
        ->toBe([$get->getIndex(), ['id' => '42']]);
    $miss = $matcher->matchCompiled('GET', '*', '/shared/name');
    if (!$miss instanceof MatchOutcome) {
        throw new UnexpectedValueException('Expected a method control outcome.');
    }
    expect($miss->type)->toBe(MatchOutcomeType::METHOD_NOT_ALLOWED)
        ->and($miss->allowed)->toBe(['POST'])
        ->and($matcher->matchCompiled('POST', '*', '/shared/other'))
        ->toBe([$post->getIndex(), ['name' => 'other']]);
})->with('compiled pcre ir matchers');


it('keeps cache-backed sharded domains and reserved shard names independent', function (): void {
    $root = sys_get_temp_dir() . '/webrick-shard-identity-' . bin2hex(random_bytes(6));
    mkdir($root, 0775, true);
    try {
        $first = CompiledRoute::fromRoute(new Route('GET', '/b.c/{id}', 'matcher-revision-handler')->withDomain('a.example'));
        $second = CompiledRoute::fromRoute(new Route('GET', '/c/{id}', 'matcher-revision-handler')->withDomain('a.example.b'));
        $wildcard = matcherRevisionRoute('GET', '/a.example.b.c/{id}');
        $reserved = matcherRevisionRoute('GET', '/__metadata');
        $builder = ShardedMatcher::make()->enableCache($root)->enableCacheWrite();
        foreach ([$first, $second, $wildcard, $reserved] as $route) {
            $builder->add($route);
        }
        $builder->finalize();
        $reader = ShardedMatcher::make()->enableCache($root);
        $reader->finalize();
        expect($reader->matchCompiled('GET', 'a.example', '/b.c/1'))->toBe([$first->getIndex(), ['id' => '1']])
            ->and($reader->matchCompiled('GET', 'a.example.b', '/c/2'))->toBe([$second->getIndex(), ['id' => '2']])
            ->and($reader->matchCompiled('GET', 'other.example', '/a.example.b.c/3'))->toBe([$wildcard->getIndex(), ['id' => '3']])
            ->and($reader->matchCompiled('GET', '*', '/__metadata'))->toBe($reserved->getIndex());
        $miss = $reader->matchCompiled('GET', 'other.example', '/b.c/1');
        if (!$miss instanceof MatchOutcome) {
            throw new UnexpectedValueException('Unrelated host must not resolve the route.');
        }
        expect($miss->type)->toBe(MatchOutcomeType::NOT_FOUND);
    } finally {
        matcherRevisionRemoveTree($root);
    }
});


it('selects a literal discriminator by worst-case group size rather than cardinality', function (): void {
    $index = new CanonicalMatcherIndex();
    for ($i = 0; $i < 64; ++$i) {
        $left = $i < 40 ? 'dominant' : 'rare-' . $i;
        $middle = 'group-' . ($i % 10);
        $right = 'leaf-' . (intdiv($i, 10) % 4);
        $index->add('*', matcherRevisionRoute('GET', '/skew/{id}/' . $left . '/' . $middle . '/' . $right));
    }
    $compiled = new CompiledMatcherIndexCompiler()->compile($index->hosts());
    $dispatch = $compiled['*']['dynamic']['GET'][5]['skew']['fast_dispatch'] ?? null;
    if ($dispatch === null) {
        throw new UnexpectedValueException('Balanced literal discriminator is missing.');
    }
    expect($compiled['*']['dynamic']['GET'][5]['skew']['steps'])->toBe([])
        ->and($dispatch['nodes'][0])->toHaveKey('segment', 3);
    $root = $dispatch['nodes'][0];
    if (!isset($root['segment'])) {
        throw new UnexpectedValueException('Expected root discriminator.');
    }
    expect($root['groups'])->toHaveCount(10);
    foreach ($root['groups'] as $child) {
        $leaf = $dispatch['nodes'][$child];
        if (!isset($leaf['steps'])) {
            throw new UnexpectedValueException('Expected terminal leaf.');
        }
        expect($leaf['steps'])->toHaveCount(1);
        foreach ($leaf['steps'] as $step) {
            expect(count($step['routes']))->toBeLessThanOrEqual(7);
        }
    }
});


it('releases canonical build indexes after matcher finalization', function (): void {
    foreach ([FusedMatcher::make(), ShardedMatcher::make(), GeneratedMatcher::make()] as $matcher) {
        $route = matcherRevisionRoute('GET', '/retained/{id}');
        $matcher->add($route);
        $property = new ReflectionProperty($matcher, 'index');
        $before = $property->getValue($matcher);
        if (!$before instanceof CanonicalMatcherIndex) {
            throw new UnexpectedValueException('Matcher must own a canonical build index.');
        }
        expect($before->isEmpty())->toBeFalse();
        $reference = WeakReference::create($before);
        unset($before);
        $matcher->finalize();
        expect($reference->get())->toBeNull()
            ->and($matcher->matchCompiled('GET', '*', '/retained/42'))->toBe([$route->getIndex(), ['id' => '42']]);
    }
});


it('compiles compact route payloads and positional named arguments directly', function (): void {
    $index = new CanonicalMatcherIndex();
    $static = matcherRevisionRoute('GET', '/a/b');
    $dynamic = matcherRevisionRoute('GET', '/a/b/{c}/d/{e}');
    $index->add('*', $static);
    $index->add('*', $dynamic);
    $group = new CompiledMatcherIndexCompiler()->compile($index->hosts())['*'];
    $step = $group['dynamic']['GET'][5]['a']['steps'][0];
    if ($step['type'] !== 'pcre') {
        throw new UnexpectedValueException('Expected direct positional PCRE.');
    }
    expect(array_keys($group))->toBe(['routes', 'static', 'static_allowed', 'dynamic', 'dynamic_allowed'])
        ->and($group['routes'][$static->getIndex()])->toBe($static)
        ->and($group['routes'][$dynamic->getIndex()])->toBe($dynamic)
        ->and($group['static']['GET']['/a/b'])->toBe($static->getIndex())
        ->and(array_keys($step))->toBe(['type', 'regex', 'routes'])
        ->and($step['routes']['r0'])->toBe(['id' => $dynamic->getIndex(), 'params' => ['c', 'e']]);
});


it('rejects empty ordinary buckets and ambiguous adaptive representations', function (): void {
    $index = new CanonicalMatcherIndex();
    $index->add('*', matcherRevisionRoute('GET', '/exclusive/{id}'));
    $group = new CompiledMatcherIndexCompiler()->compile($index->hosts())['*'];
    $empty = $group;
    $empty['dynamic']['GET'][2]['exclusive']['steps'] = [];
    expect(static fn(): array => CompactMatcherIndexValidator::validateGroup($empty))
        ->toThrow(UnexpectedValueException::class);

    $ambiguous = $group;
    $ambiguous['dynamic']['GET'][2]['exclusive']['fast_dispatch'] = ['segment' => 0, 'groups' => []];
    expect(static fn(): array => CompactMatcherIndexValidator::validateGroup($ambiguous))
        ->toThrow(UnexpectedValueException::class, 'cannot contain ordinary steps');
});


it('partitions dense literal cross-products into variable-depth leaves', function (): void {
    $index = new CanonicalMatcherIndex();
    $routes = [];
    for ($i = 0; $i < 125; ++$i) {
        $a = intdiv($i, 25);
        $b = intdiv($i, 5) % 5;
        $c = $i % 5;
        $route = matcherRevisionRoute('GET', "/cross/{id}/{$a}/{$b}/{$c}/{name}");
        $index->add('*', $route);
        $routes[] = $route;
    }
    $compiled = new CompiledMatcherIndexCompiler(4)->compile($index->hosts());
    $dispatch = $compiled['*']['dynamic']['GET'][6]['cross']['fast_dispatch'] ?? null;
    if ($dispatch === null) {
        throw new UnexpectedValueException('Expected bounded adaptive dispatch.');
    }
    $depths = [0 => 0];
    $ids = [];
    foreach ($dispatch['nodes'] as $id => $node) {
        if (isset($node['segment'])) {
            foreach ($node['groups'] as $child) {
                $depths[$child] = $depths[$id] + 1;
            }

            continue;
        }
        expect($node['steps'])->toHaveCount(1);
        foreach ($node['steps'] as $step) {
            expect($step['routes'])->toHaveCount(1);
            foreach ($step['routes'] as $entry) {
                $ids[] = $entry['id'];
            }
        }
    }
    expect(max($depths))->toBe(3)
        ->and(array_unique($ids))->toHaveCount(125)
        ->and(count($dispatch['nodes']))->toBeLessThan(250);
    $engine = new \Infocyph\Webrick\Router\Matching\CompiledMatcherFastEngine();
    expect($engine->matchSingle($compiled['*'], null, 'GET', '/cross/42/3/2/4/alice'))
        ->toBe([$routes[89]->getIndex(), ['id' => '42', 'name' => 'alice']]);

    $malformed = $compiled['*'];
    $malformed['dynamic']['GET'][6]['cross']['fast_dispatch']['nodes'][0] = [
        'segment' => 2,
        'groups' => ['0' => 0, '1' => 1],
    ];
    expect(static fn(): array => CompactMatcherIndexValidator::validateGroup($malformed))
        ->toThrow(UnexpectedValueException::class, 'decision tree link');

    $outOfRange = $compiled['*'];
    $outOfRange['dynamic']['GET'][6]['cross']['fast_dispatch']['nodes'][0]['segment'] = 6;
    expect(static fn(): array => CompactMatcherIndexValidator::validateGroup($outOfRange))
        ->toThrow(UnexpectedValueException::class, 'decision branch is invalid');
});


it('discovers allowed methods across mixed pcre and fallback lanes without changing named matches', function (Closure $factory): void {
    $matcher = makeTestMatcher($factory);
    $get = matcherRevisionRoute('GET', '/exist/{id:int}/{name}');
    $post = matcherRevisionRoute('POST', '/exist/{id}/{name}');
    $put = matcherRevisionRoute('PUT', '/exist/{id:alpha}/{name}');
    $matcher->add($get);
    $matcher->add($post);
    $matcher->add($put);
    $matcher->finalize();

    $miss = $matcher->matchCompiled('DELETE', '*', '/exist/42/alice');
    if (!$miss instanceof MatchOutcome) {
        throw new UnexpectedValueException('Expected a method control outcome.');
    }
    expect($miss->type)->toBe(MatchOutcomeType::METHOD_NOT_ALLOWED)
        ->and($matcher->matchCompiled('GET', '*', '/exist/42/alice'))->toBe([$get->getIndex(), ['id' => '42', 'name' => 'alice']])
        ->and($matcher->matchCompiled('POST', '*', '/exist/42/alice'))->toBe([$post->getIndex(), ['id' => '42', 'name' => 'alice']]);
})->with('compiled pcre ir matchers');


it('rejects corrupt sharded directories and missing listed shards', function (): void {
    $root = sys_get_temp_dir() . '/webrick-sharded-directory-' . bin2hex(random_bytes(6));
    mkdir($root, 0775, true);

    try {
        $builder = ShardedMatcher::make()->enableCache($root)->enableCacheWrite();
        $builder->add(matcherRevisionRoute('GET', '/directory/{id}'));
        $builder->finalize();
        $active = new ReflectionProperty($builder, 'activeCacheDir')->getValue($builder);
        if (!is_string($active)) {
            throw new UnexpectedValueException('Expected published generation.');
        }
        $directory = $active . DIRECTORY_SEPARATOR . \Infocyph\Webrick\Router\Matching\ShardedCacheGeneration::DIRECTORY;
        $source = file_get_contents($directory);
        if (!is_string($source)) {
            throw new UnexpectedValueException('Expected directory artifact.');
        }
        $data = \Infocyph\Webrick\Router\Matching\ShardedCacheGeneration::readDirectory($active, 22);
        $blob = ['_version' => 22, '_data' => $data, '_hash' => hash('xxh128', serialize($data))];
        $corrupt = $blob;
        $corrupt['_hash'] = 'corrupt';
        file_put_contents($directory, '<?php return ' . var_export($corrupt, true) . ';');
        $reader = ShardedMatcher::make()->enableCache($root);
        expect(static fn(): bool => $reader->canBootFromCache())->toThrow(RuntimeException::class, 'directory hash mismatch');

        $corrupt = $blob;
        $corrupt['_data'] = ['*' => ['__root' => false]];
        $corrupt['_hash'] = hash('xxh128', serialize($corrupt['_data']));
        file_put_contents($directory, '<?php return ' . var_export($corrupt, true) . ';');
        $reader = ShardedMatcher::make()->enableCache($root);
        expect(static fn(): bool => $reader->canBootFromCache())->toThrow(RuntimeException::class, 'directory entry');

        unlink($directory);
        $reader = ShardedMatcher::make()->enableCache($root);
        expect(static fn(): bool => $reader->canBootFromCache())->toThrow(RuntimeException::class, 'directory is missing');
        file_put_contents($directory, $source);
        $reader = ShardedMatcher::make()->enableCache($root);
        $reader->finalize();
        $file = \Infocyph\Webrick\Router\Matching\sharded_matcher_shard_file_path($active, '*', 'directory');
        unlink($file);
        expect(static fn() => $reader->matchCompiled('GET', '*', '/directory/42'))
            ->toThrow(RuntimeException::class, 'missing');
    } finally {
        matcherRevisionRemoveTree($root);
    }
});


it('normalizes routing hosts directly with the URI validation contract', function (): void {
    foreach (['EXAMPLE.COM.', '127.0.0.1', '[2001:DB8::1]'] as $host) {
        $input = \Infocyph\Webrick\Router\Runtime\RoutingInput::fromServer([
            'HTTP_HOST' => $host,
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/api/../known?x=1',
        ], true);
        expect($input->host)->toBe(rtrim(\Infocyph\Webrick\Request\Core\Uri::fromComponents(host: $host)->getHost(), '.'))
            ->and($input->path)->toBe('/known');
    }
    expect(static fn() => \Infocyph\Webrick\Router\Runtime\RoutingInput::fromServer([
        'HTTP_HOST' => 'bad@host',
        'REQUEST_URI' => '/',
    ], true))->toThrow(\Infocyph\Webrick\Exceptions\HttpException::class);
});


it('emits generated path segmentation only in eligible host lanes', function (): void {
    $index = new CanonicalMatcherIndex();
    $index->add('example.test', matcherRevisionRoute('GET', '/only/{id}'));
    $compiler = new \Infocyph\Webrick\Router\Matching\GeneratedMatcherIndexCompiler();
    [, $hosts] = $compiler->compile($index->hosts());
    $source = $compiler->renderDynamicHosts($hosts);
    expect($source)->toStartWith('    switch ($host)')
        ->and(substr_count($source, '\explode('))->toBe(1);

    $index->add('*', matcherRevisionRoute('GET', '/wild/{id}'));
    [, $hosts] = $compiler->compile($index->hosts());
    $source = $compiler->renderDynamicHosts($hosts);
    expect($source)->toStartWith('    $trimmed = ')
        ->and(substr_count($source, '\explode('))->toBe(1);
});


it('compiles ordered named and integer handler arguments without changing execution kinds', function (): void {
    $compiler = new \Infocyph\Webrick\Router\Build\HandlerCompiler();
    $direct = CompiledRoute::fromRoute(new Route(
        'GET',
        '/handler/{name}/{id}',
        static fn(int $id, string $name): string => $name . $id,
    ));
    $plan = $compiler->compile($direct);
    expect($plan->routeArguments)->toBe(['id', 'name'])
        ->and($plan->integerRouteArguments)->toBe(['id'])
        ->and($plan->terminalKind)->toBe(\Infocyph\Webrick\Router\Build\ExecutionKind::DIRECT_ROUTE_ARGS);

    $mixed = CompiledRoute::fromRoute(new Route(
        'GET',
        '/handler/{id}',
        static fn(\Infocyph\Webrick\Request\Request $request, int $id, int $page = 1): string => $request->getMethod() . $id . $page,
    ));
    $plan = $compiler->compile($mixed);
    expect($plan->routeArguments)->toBe(['id'])
        ->and($plan->integerRouteArguments)->toBe(['id'])
        ->and($plan->requiresRequest())->toBeTrue()
        ->and($plan->requiresScope())->toBeTrue()
        ->and($plan->terminalKind)->toBe(\Infocyph\Webrick\Router\Build\ExecutionKind::COMPILED_INVOKE);
});


it('reuses canonical positional patterns across methods without changing method metadata', function (): void {
    $index = new CanonicalMatcherIndex();
    $get = matcherRevisionRoute('GET', '/reuse/{first}/{second}');
    $post = matcherRevisionRoute('POST', '/reuse/{first}/{second}');
    $index->add('*', $get);
    $index->add('*', $post);
    $group = new CompiledMatcherIndexCompiler()->compile($index->hosts())['*'];
    $getStep = $group['dynamic']['GET'][3]['reuse']['steps'][0];
    $postStep = $group['dynamic']['POST'][3]['reuse']['steps'][0];
    if ($getStep['type'] !== 'pcre' || $postStep['type'] !== 'pcre') {
        throw new UnexpectedValueException('Expected positional PCRE steps.');
    }
    expect($getStep['regex'])->toBe($postStep['regex'])
        ->and($getStep['routes']['r0'])->toBe(['id' => $get->getIndex(), 'params' => ['first', 'second']])
        ->and($postStep['routes']['r0'])->toBe(['id' => $post->getIndex(), 'params' => ['first', 'second']])
        ->and($group['dynamic_allowed'][3]['reuse']['methods'] ?? [])->toBe(['GET', 'HEAD', 'POST']);
});


it('shares normalized constraint fragments between positional and predicate patterns', function (): void {
    $segments = [
        ['type' => 'lit', 'val' => 'repeat'],
        ['type' => 'var', 'name' => 'first', 'regex' => '#\A[a-z]+\z#D'],
        ['type' => 'var', 'name' => 'second', 'regex' => '#\A[a-z]+\z#D'],
    ];
    $fragments = [];
    $positional = \Infocyph\Webrick\Router\Matching\CompiledMatcherPatternCompiler::positionalPattern($segments, $fragments);
    $predicate = \Infocyph\Webrick\Router\Matching\CompiledMatcherPatternCompiler::predicate($segments, $fragments);
    expect($fragments)->toBe(['#\A[a-z]+\z#D' => '[a-z]+'])
        ->and($positional)->toBe(['/*repeat/([a-z]+)/([a-z]+)/*', ['first', 'second']])
        ->and($predicate)->toBe('~\A/*repeat/(?:[a-z]+)/(?:[a-z]+)/*\z~D')
        ->and(preg_match($predicate, '/repeat/foo/bar'))->toBe(1)
        ->and(preg_match($predicate, '/repeat/foo/42'))->toBe(0);
});


it('omits literal comparisons already proven by generated decision branches', function (): void {
    $index = new CanonicalMatcherIndex();
    for ($i = 0; $i < 64; ++$i) {
        $index->add('*', matcherRevisionRoute('GET', "/proven/{id}/literal-{$i}/{name}"));
    }
    $compiler = new \Infocyph\Webrick\Router\Matching\GeneratedMatcherIndexCompiler();
    [, $hosts] = $compiler->compile($index->hosts());
    $source = $compiler->renderDynamicHosts($hosts);
    expect($source)->toContain('switch (\'/\' . ($segments[2] ?? \'\'))')
        ->not->toContain('($segments[2] ?? null) ===')
        ->toContain('(string)($segments[1] ?? \'\')')
        ->toContain('(string)($segments[3] ?? \'\')');
});


it('specializes large disjoint generated families without changing method or parameter semantics', function (): void {
    $matcher = GeneratedMatcher::make();
    $index = new CanonicalMatcherIndex();
    $target = null;
    for ($i = 0; $i < 256; ++$i) {
        $group = sprintf('%02d', intdiv($i, 16));
        $slot = sprintf('%02d', $i % 16);
        $route = matcherRevisionRoute('GET', "/dense/{$group}/{$slot}/{id:hex}");
        $matcher->add($route);
        $index->add('*', $route);
        if ($i === 119) {
            $target = $route;
        }
    }
    if ($target === null) {
        throw new UnexpectedValueException('Dense target route missing.');
    }
    $post = matcherRevisionRoute('POST', '/dense/07/07/{id:hex}');
    $head = matcherRevisionRoute('HEAD', '/dense/07/07/{id:hex}');
    foreach ([$post, $head] as $route) {
        $matcher->add($route);
        $index->add('*', $route);
    }
    $compiler = new \Infocyph\Webrick\Router\Matching\GeneratedMatcherIndexCompiler();
    [, $hosts] = $compiler->compile($index->hosts());
    $source = $compiler->renderDynamicHosts($hosts);
    expect($source)->toContain('$denseVerbs = (')
        ->and(substr_count($source, '\preg_match('))->toBe(1);

    $matcher->finalize();
    $path = '/dense/07/07/deadbeef';
    expect($matcher->matchCompiled('GET', '*', $path))->toBe([$target->getIndex(), ['id' => 'deadbeef']])
        ->and($matcher->matchCompiled('POST', '*', $path))->toBe([$post->getIndex(), ['id' => 'deadbeef']])
        ->and($matcher->matchCompiled('HEAD', '*', $path))->toBe([$head->getIndex(), ['id' => 'deadbeef']])
        ->and($matcher->matchOutcome('HEAD', '*', $path)->headFallback)->toBeFalse()
        ->and($matcher->matchOutcome('HEAD', '*', '/dense/07/08/deadbeef')->headFallback)->toBeTrue()
        ->and($matcher->matchOutcome('OPTIONS', '*', $path)->allowed)->toBe(['GET', 'POST', 'HEAD'])
        ->and($matcher->matchOutcome('DELETE', '*', $path)->type)->toBe(MatchOutcomeType::METHOD_NOT_ALLOWED)
        ->and($matcher->matchOutcome('GET', '*', '/dense/7/07/deadbeef')->type)->toBe(MatchOutcomeType::NOT_FOUND)
        ->and($matcher->matchOutcome('GET', '*', '/dense/07/07/not-hex')->type)->toBe(MatchOutcomeType::NOT_FOUND);
});

it('retains generated ordered branches when dense variable specifications overlap', function (): void {
    $index = new CanonicalMatcherIndex();
    for ($i = 0; $i < 192; ++$i) {
        $index->add('*', matcherRevisionRoute('GET', "/mixed/{$i}/{id:hex}"));
    }
    $index->add('*', matcherRevisionRoute('GET', '/mixed/7/{name}'));
    $compiler = new \Infocyph\Webrick\Router\Matching\GeneratedMatcherIndexCompiler();
    [, $hosts] = $compiler->compile($index->hosts());
    expect($compiler->renderDynamicHosts($hosts))->not->toContain('$denseVerbs = (');
});


it('rejects repeated shard filenames before overwriting a published group', function (): void {
    $root = sys_get_temp_dir() . '/webrick-sharded-collision-' . bin2hex(random_bytes(6));
    mkdir($root, 0775, true);
    try {
        $builder = ShardedMatcher::make()->enableCache($root)->enableCacheWrite();
        $builder->add(matcherRevisionRoute('GET', '/collision/{id}'));
        $builder->finalize();
        $active = new ReflectionProperty($builder, 'activeCacheDir')->getValue($builder);
        if (!is_string($active)) {
            throw new UnexpectedValueException('Expected published generation.');
        }
        $file = \Infocyph\Webrick\Router\Matching\sharded_matcher_shard_file_path($active, '*', 'collision');
        $before = file_get_contents($file);
        expect($before)->toBeString();
        $write = new ReflectionMethod($builder, 'writeGroup');
        expect(static fn(): mixed => $write->invoke($builder, '*', 'collision', ['static' => [], 'dynamic' => []], new CompiledMatcherIndexCompiler()))
            ->toThrow(RuntimeException::class, 'Duplicate sharded route-cache filename')
            ->and(file_get_contents($file))->toBe($before);
    } finally {
        matcherRevisionRemoveTree($root);
    }
});
