<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\Webrick\Middleware\CompressionMiddleware;
use Infocyph\Webrick\Middleware\NegotiationMiddleware;
use Infocyph\Webrick\Middleware\VerifySignedUrlMiddleware;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Build\RouteCompiler;
use Infocyph\Webrick\Router\Build\RouterArtifactCompiler;
use Infocyph\Webrick\Router\Definition\Attribute\Produces;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Kernel\CompiledRouterKernel;
use Infocyph\Webrick\Router\Kernel\ErrorHandler;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Url\SignedUrlConfig;
use Infocyph\Webrick\Router\Url\UrlGenerator;
use Infocyph\Webrick\Tests\Fixture\SignedPolicyController;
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
final class SignedPolicyParityTest extends TestCase
{
    /** @return iterable<string,array{string,Closure():MatcherInterface}> */
    public static function modes(): iterable
    {
        yield 'dynamic fused' => ['dynamic', static fn(): MatcherInterface => FusedMatcher::make()];
        yield 'dynamic sharded' => ['dynamic', static fn(): MatcherInterface => ShardedMatcher::make()];
        yield 'compiled fused' => ['compiled', static fn(): MatcherInterface => FusedMatcher::make()];
        yield 'compiled sharded' => ['compiled', static fn(): MatcherInterface => ShardedMatcher::make()];
    }

    /**
     * @param Closure():MatcherInterface $matcherFactory
     * @throws \Throwable
     */
    #[DataProvider('modes')]
    public function testSignedPolicyHonorsConfiguredMiddlewareAndCurrentRequest(string $mode, Closure $matcherFactory): void
    {
        $key = str_repeat('n', 32);
        $old = str_repeat('o', 32);
        $profile = [
            'generationKey' => $key, 'verificationKeys' => [$old], 'defaultTtl' => 90,
            'signatureParam' => 'proof', 'expiryParam' => 'until', 'algorithm' => 'sha256',
            'payloadMode' => SignedUrlConfig::MODE_ABSOLUTE, 'ignoredQueryParams' => ['tracking'],
        ];
        $config = SignedUrlConfig::fromArray($profile);
        $register = static function (Registrar $routes): void {
            $routes->group('/v1', 'api.example.test', [], 'v1.', static function (Registrar $group): void {
                $group->get('/receipt/{id:int}', [SignedPolicyController::class, 'report'], [
                    'as' => 'receipt',
                    'middleware' => [VerifySignedUrlMiddleware::class, NegotiationMiddleware::class, CompressionMiddleware::class],
                    'attributes' => ['produces' => new Produces(['text/plain'], ['utf-8'])],
                ]);
            });
        };
        $builder = ContainerBuilder::create('webrick.signed-policy.' . bin2hex(random_bytes(6)))->input(Request::class);
        $builder->factory(VerifySignedUrlMiddleware::class, FactoryDefinition::construct(VerifySignedUrlMiddleware::class, [$profile]));
        $builder->autowire(SignedPolicyController::class, SignedPolicyController::class);
        $directory = sys_get_temp_dir() . '/webrick-signed-policy-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create signed policy fixture.');
        }

        try {
            $errors = new ErrorHandler(debug: true);
            if ($mode === 'compiled') {
                $built = new RouteCompiler()->compile($register, 'test', 'signed-policy-parity', preGlobalTags: [], postGlobalTags: []);
                $builder->compile($directory . '/intermix.php');
                $path = $directory . '/router.php';
                new RouterArtifactCompiler()->compile($built, $path);
                $kernel = CompiledRouterKernel::fromCompiledArtifact(new NullLogger(), $matcherFactory(), $builder->production($directory . '/intermix.php'), $path, 'test', 'signed-policy-parity', errorHandler: $errors);
            } else {
                $kernel = RouterKernel::bootWithRegistrar(log: new NullLogger(), matcher: $matcherFactory(), register: $register, invoker: $builder->build(), errorHandler: $errors);
            }

            $generator = new UrlGenerator('https://origin.example.test', ['v1.receipt' => ['/v1/receipt/{id:int}', 'api.example.test']], signedConfig: $config);
            $url = $generator->signed('v1.receipt', ['id' => 42], ['tenant' => 'alpha']);
            $target = 'https://api.example.test/v1/receipt/42';
            $parameters = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);
            self::assertSame(hash_hmac('sha256', $target . '?tenant=alpha', $key), $parameters['proof'] ?? null);
            $dispatch = static function (string $uri, string $accept = 'text/plain', string $encoding = '') use ($kernel): Response {
                $query = [];
                parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

                return $kernel->handle(Request::fake(uri: $uri, headers: ['Accept' => $accept, 'Accept-Encoding' => $encoding])->withQueryParams($query));
            };
            $response = $dispatch($url);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame(str_repeat('report:42;', 512), $response->getStringBody());
            self::assertSame('text/plain', $response->getHeaderLine('X-Policy'));
            self::assertSame(400, $dispatch($target, 'image/png')->getStatusCode());
            self::assertSame(403, $dispatch(str_replace('tenant=alpha', 'tenant=foreign', $url))->getStatusCode());
            self::assertSame(406, $dispatch($url, 'image/png')->getStatusCode());
            self::assertSame(200, $dispatch($url . '&tracking=ignored')->getStatusCode());
            self::assertSame(410, $dispatch($generator->temporaryUntil('v1.receipt', time() - 60, ['id' => 42]))->getStatusCode());
            $oldGenerator = new UrlGenerator('https://origin.example.test', ['v1.receipt' => ['/v1/receipt/{id:int}', 'api.example.test']], signedConfig: SignedUrlConfig::fromArray(array_replace($profile, ['generationKey' => $old])));
            self::assertSame(200, $dispatch($oldGenerator->signed('v1.receipt', ['id' => 42]))->getStatusCode());
            self::assertSame(200, $dispatch($url)->getStatusCode());
            $padded = $generator->signed('v1.receipt', ['id' => '0042']);
            self::assertSame(str_repeat('report:42;', 512), $dispatch($padded)->getStringBody());
        } finally {
            \cleanTestCache($directory);
        }
    }
}
