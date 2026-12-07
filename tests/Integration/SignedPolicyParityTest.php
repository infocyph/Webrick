<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\Webrick\Middleware\CacheValidatorsMiddleware;
use Infocyph\Webrick\Middleware\CompressionMiddleware;
use Infocyph\Webrick\Middleware\CorsMiddleware;
use Infocyph\Webrick\Middleware\NegotiationMiddleware;
use Infocyph\Webrick\Middleware\VerifySignedUrlMiddleware;
use Infocyph\Webrick\Middleware\VaryAccumulatorMiddleware;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Build\RouteCompiler;
use Infocyph\Webrick\Router\Build\RouterArtifactCompiler;
use Infocyph\Webrick\Router\Definition\Attribute\Cors;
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
                    'middleware' => [VerifySignedUrlMiddleware::class, NegotiationMiddleware::class, CacheValidatorsMiddleware::class, CompressionMiddleware::class],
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
            self::assertNotSame('', $response->getHeaderLine('ETag'));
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

    /**
     * @param Closure():MatcherInterface $matcherFactory
     * @throws \Throwable
     */
    #[DataProvider('modes')]
    public function testRoutePolicyAndControlParity(string $mode, Closure $matcherFactory): void
    {
        $register = self::policyRoutes();
        $builder = ContainerBuilder::create('webrick.route-policy.' . bin2hex(random_bytes(6)))->input(Request::class);
        $directory = sys_get_temp_dir() . '/webrick-route-policy-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create route policy fixture.');
        }

        try {
            $errors = new ErrorHandler(debug: true);
            if ($mode === 'compiled') {
                $built = new RouteCompiler()->compile($register, 'test', 'route-policy-parity', preGlobalTags: [], postGlobalTags: []);
                $builder->compile($directory . '/intermix.php');
                $path = $directory . '/router.php';
                new RouterArtifactCompiler()->compile($built, $path);
                $kernel = CompiledRouterKernel::fromCompiledArtifact(new NullLogger(), $matcherFactory(), $builder->production($directory . '/intermix.php'), $path, 'test', 'route-policy-parity', errorHandler: $errors);
            } else {
                $kernel = RouterKernel::bootWithRegistrar(log: new NullLogger(), matcher: $matcherFactory(), register: $register, invoker: $builder->build(), errorHandler: $errors);
            }

            $target = 'https://api.example.test/v2/reports/42';
            $send = static function (string $method, string $uri, array $headers = []) use ($kernel): Response {
                $normalized = [];
                foreach ($headers as $name => $value) {
                    if (is_string($name) && is_string($value)) {
                        $normalized[$name] = $value;
                    }
                }

                return $kernel->handle(Request::fake(method: $method, uri: $uri, headers: $normalized));
            };
            $headers = ['Origin' => 'https://client.example.test', 'Accept' => 'text/plain', 'Accept-Charset' => 'utf-8'];
            $response = $send('GET', $target, $headers);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('report:42', $response->getStringBody());
            self::assertSame('outer,inner', $response->getHeaderLine('X-Trace'));
            self::assertSame('yes', $response->getHeaderLine('X-Outer'));
            self::assertSame('yes', $response->getHeaderLine('X-Inner'));
            self::assertSame('utf-8', $response->getHeaderLine('X-Charset'));
            self::assertSame('yes', $response->getHeaderLine('X-Capture-Parity'));
            self::assertSame('https://client.example.test', $response->getHeaderLine('Access-Control-Allow-Origin'));
            self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
            $vary = array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $response->getHeaderLine('Vary')));
            sort($vary);
            self::assertSame(['accept', 'accept-charset', 'accept-language', 'origin'], $vary);
            $foreign = $send('GET', $target, array_replace($headers, ['Origin' => 'https://foreign.example.test']));
            self::assertSame('', $foreign->getHeaderLine('Access-Control-Allow-Origin'));
            self::assertStringContainsString('origin', strtolower($foreign->getHeaderLine('Vary')));
            self::assertSame(406, $send('GET', $target, array_replace($headers, ['Accept' => 'image/png']))->getStatusCode());
            self::assertSame(406, $send('GET', $target, array_replace($headers, ['Accept-Charset' => 'utf-8;q=0']))->getStatusCode());
            $preflight = $headers + ['Access-Control-Request-Method' => 'GET', 'Access-Control-Request-Headers' => 'X-Client'];
            $options = $send('OPTIONS', $target, $preflight);
            self::assertSame(204, $options->getStatusCode(), (string) $options->getBody());
            self::assertSame('120', $options->getHeaderLine('Access-Control-Max-Age'));
            self::assertSame(403, $send('OPTIONS', $target, array_replace($preflight, ['Access-Control-Request-Method' => 'DELETE']))->getStatusCode());
            self::assertSame(403, $send('OPTIONS', $target, array_replace($preflight, ['Access-Control-Request-Headers' => 'X-Denied']))->getStatusCode());
            self::assertSame(404, $send('GET', 'https://wrong.example.test/v2/reports/42')->getStatusCode());
            self::assertSame(404, $send('GET', 'https://api.example.test/v2/reports/no')->getStatusCode());
            self::assertSame(405, $send('POST', $target)->getStatusCode());
            $head = $send('HEAD', $target, $headers);
            self::assertSame(200, $head->getStatusCode());
            self::assertSame('', (string) $head->getBody());
            $public = $send('GET', 'https://api.example.test/public', $headers);
            self::assertSame('public', $public->getStringBody());
            self::assertSame('', $public->getHeaderLine('X-Outer'));
            self::assertSame('', $public->getHeaderLine('Access-Control-Allow-Origin'));
            self::assertSame('42', $send('GET', 'https://api.example.test/integer/0042')->getStringBody());
            self::assertSame('report:42', $send('GET', $target, $headers)->getStringBody());
        } finally {
            \cleanTestCache($directory);
        }
    }

    /** @return Closure(Registrar):void */
    private static function policyRoutes(): Closure
    {
        return static function (Registrar $routes): void {
            $cors = new Cors(origins: ['https://client.example.test'], methods: 'GET, HEAD, OPTIONS', headers: ['X-Client'], maxAgeSeconds: 120, allowCredentials: true);
            $outer = self::outerPolicyMiddleware();
            $inner = self::innerPolicyMiddleware();
            $routes->group('/v2', 'api.example.test', [VaryAccumulatorMiddleware::class, $outer], 'v2.', static function (Registrar $group) use ($cors, $inner): void {
                $group->get('/reports/{id:int}', self::policyReport(), [
                    'middleware' => [$inner, CorsMiddleware::class, NegotiationMiddleware::class],
                    'attributes' => ['cors' => $cors, 'produces' => new Produces(['text/plain'], ['utf-8'])],
                ]);
                $group->options('/reports/{id:int}', static fn(): Response => Response::plaintext('unexpected options handler', 500), [
                    'middleware' => [CorsMiddleware::class],
                    'attributes' => ['cors' => $cors],
                ]);
            });
            $routes->get('/public', static fn(): Response => Response::plaintext('public', 200));
            $routes->get('/integer/{id:int}', static fn(int $id): Response => Response::plaintext((string) $id, 200));
        };
    }

    /** @return Closure(Request,Closure):Response */
    private static function outerPolicyMiddleware(): Closure
    {
        return static function (Request $request, Closure $next): Response {
            $response = $next($request->withAttribute('trace', 'outer'));
            if (!$response instanceof Response) {
                throw new RuntimeException('Expected outer response.');
            }

            return $response->withHeader('X-Outer', 'yes');
        };
    }

    /** @return Closure(Request,Closure):Response */
    private static function innerPolicyMiddleware(): Closure
    {
        return static function (Request $request, Closure $next): Response {
            $response = $next($request->withAttribute('trace', 'outer' === $request->getAttribute('trace') ? 'outer,inner' : 'wrong'));
            if (!$response instanceof Response) {
                throw new RuntimeException('Expected inner response.');
            }

            return $response->withHeader('X-Inner', 'yes');
        };
    }

    /** @return Closure(Request,int):Response */
    private static function policyReport(): Closure
    {
        return static function (Request $request, int $id): Response {
        $trace = $request->getAttribute('trace');
        $charset = $request->getAttribute('negotiated.charset');

        return Response::plaintext('report:' . $id, 200)
            ->withHeader('X-Trace', is_string($trace) ? $trace : 'missing')
            ->withHeader('X-Charset', is_string($charset) ? $charset : 'missing')
            ->withHeader('X-Capture-Parity', $request->getAttribute('route_params') === ['id' => '42'] && $request->getAttribute('route.params') === ['id' => '42'] && $request->getAttribute('params') === ['id' => '42'] ? 'yes' : 'no');
    };
    }
}
