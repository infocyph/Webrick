<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Router\Build\RouteCompiler;
use Infocyph\Webrick\Router\Build\RouterArtifactCompiler;
use Infocyph\Webrick\Router\Definition\Attribute\AttributeRouteLoader;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Kernel\CompiledRouterKernel;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Tests\Fixture\TestController;
use Infocyph\Webrick\Tests\Fixture\TestMiddleware;
use Opis\Closure\CodeStream;
use PHPUnit\Framework\Attributes\BackupStaticProperties;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\ExcludeStaticPropertyFromBackup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

#[BackupStaticProperties(true)]
#[ExcludeStaticPropertyFromBackup(CodeStream::class, 'isRegistered')]
#[ExcludeStaticPropertyFromBackup(CodeStream::class, 'handlers')]
final class AttributeMiddlewareParityTest extends TestCase
{
    /** @return iterable<string,array{string,Closure():MatcherInterface}> */
    public static function modes(): iterable
    {
        yield 'dynamic fused' => ['dynamic', static fn(): MatcherInterface => FusedMatcher::make()];
        yield 'dynamic sharded' => ['dynamic', static fn(): MatcherInterface => ShardedMatcher::make()];
        yield 'dynamic generated' => ['dynamic', static fn(): MatcherInterface => GeneratedMatcher::make()];
        yield 'compiled fused' => ['compiled', static fn(): MatcherInterface => FusedMatcher::make()];
        yield 'compiled sharded' => ['compiled', static fn(): MatcherInterface => ShardedMatcher::make()];
    }

    /**
     * @param Closure():MatcherInterface $matcherFactory
     * @throws \Throwable
     */
    #[DataProvider('modes')]
    public function testRouteMiddlewareParity(string $mode, Closure $matcherFactory): void
    {
        $matcher = $matcherFactory();
        $register = static function (Registrar $registrar): void {
            AttributeRouteLoader::register($registrar, [TestController::class]);
        };
        $builder = ContainerBuilder::create('webrick.attributes.' . bin2hex(random_bytes(6)))
            ->input(Request::class);
        $directory = sys_get_temp_dir() . '/webrick-attributes-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create attribute fixture.');
        }

        try {
            if ($mode === 'compiled') {
                $build = new RouteCompiler()->compile($register, 'test', 'attribute-parity', preGlobalTags: [], postGlobalTags: []);
                $builder->autowire(TestController::class, TestController::class);
                $builder->autowire(TestMiddleware::class, TestMiddleware::class);
                $builder->compile($directory . '/intermix.php');
                $path = $directory . '/router.php';
                new RouterArtifactCompiler()->compile($build, $path);
                $kernel = CompiledRouterKernel::fromCompiledArtifact(new NullLogger(), $matcher, $builder->production($directory . '/intermix.php'), $path, 'test', 'attribute-parity');
            } else {
                $kernel = RouterKernel::bootWithRegistrar(log: new NullLogger(), matcher: $matcher, register: $register, invoker: $builder->build());
            }

            foreach (['/test/info', '/test/info-public', '/test/info'] as $path) {
                $response = $kernel->handle(Request::fake(uri: 'https://example.test' . $path));
                self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
                self::assertSame($path === '/test/info' ? 'passed' : '', $response->getHeaderLine('X-Test-Middleware'));
            }
        } finally {
            \cleanTestCache($directory);
        }
    }
}
