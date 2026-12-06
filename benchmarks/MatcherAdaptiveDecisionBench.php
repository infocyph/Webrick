<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Benchmarks;

use Infocyph\Webrick\Constants\MatcherModeEnum;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Route\CompiledRoute;
use Infocyph\Webrick\Router\Route\Route;
use PhpBench\Attributes as Bench;

#[Bench\Groups(['matcher', 'matcher-adaptive-decision'])]
#[Bench\Iterations(7)]
#[Bench\Revs(3000)]
#[Bench\Warmup(2)]
final class MatcherAdaptiveDecisionBench
{
    /** @var array<string,MatcherInterface> */
    private static array $matchers = [];

    /**
     * @param array{matcher:string,path:non-empty-string} $params
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    #[Bench\ParamProviders('provideCases')]
    public function benchAdaptiveDecision(array $params): void
    {
        self::matcher($params['matcher'])
            ->matchCompiled('GET', '*', $params['path']);
    }

    /** @return iterable<string,array{matcher:string,path:non-empty-string}> */
    public function provideCases(): iterable
    {
        foreach ([MatcherModeEnum::FUSED->value, MatcherModeEnum::GENERATED->value, MatcherModeEnum::SHARDED->value] as $matcher) {
            yield $matcher . '-hit' => [
                'matcher' => $matcher,
                'path' => '/adaptive/g7/r7/s7/t7/deadbeef',
            ];
            yield $matcher . '-miss' => [
                'matcher' => $matcher,
                'path' => '/adaptive/g7/r7/s7/t7/not-hex',
            ];
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private static function matcher(string $mode): MatcherInterface
    {
        if (isset(self::$matchers[$mode])) {
            return self::$matchers[$mode];
        }

        $matcher = match ($mode) {
            MatcherModeEnum::FUSED->value => FusedMatcher::make(),
            MatcherModeEnum::GENERATED->value => GeneratedMatcher::make(),
            MatcherModeEnum::SHARDED->value => ShardedMatcher::make(),
            default => throw new \LogicException('Unsupported matcher mode.'),
        };

        for ($index = 0; $index < 4096; ++$index) {
            $group = intdiv($index, 512);
            $route = intdiv($index, 64) % 8;
            $section = intdiv($index, 8) % 8;
            $terminal = $index % 8;
            $matcher->add(CompiledRoute::fromRoute(
                new Route('GET', "/adaptive/g{$group}/r{$route}/s{$section}/t{$terminal}/{id:hex}", 'adaptive-handler'),
                $index,
            ));
        }
        $matcher->finalize();

        return self::$matchers[$mode] = $matcher;
    }
}
