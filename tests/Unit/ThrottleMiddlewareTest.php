<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Counter\AtomicCounterStoreInterface;
use Infocyph\CacheLayer\Counter\AtomicCounterValue;
use Infocyph\Webrick\Exceptions\HttpException;
use Infocyph\Webrick\Interop\CacheLayer\AtomicCounterAdapter;
use Infocyph\Webrick\Middleware\ThrottleMiddleware;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

final class PcntlFileAtomicCounterStore implements AtomicCounterStoreInterface
{
    public string $lastKey = '';

    public function __construct(private readonly string $path) {}

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    #[\Override]
    public function decrement(string $key, int $by = 1, ?int $ttlSeconds = null): AtomicCounterValue
    {
        return $this->change($key, -$by, $ttlSeconds);
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    #[\Override]
    public function delete(string $key): bool
    {
        $this->mutate($key, static fn(): ?array => null);

        return true;
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    #[\Override]
    public function get(string $key): ?int
    {
        return $this->mutate($key, static fn(?array $entry): ?array => $entry)['value'] ?? null;
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    #[\Override]
    public function increment(string $key, int $by = 1, ?int $ttlSeconds = null): AtomicCounterValue
    {
        return $this->change($key, $by, $ttlSeconds);
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function change(string $key, int $by, ?int $ttlSeconds): AtomicCounterValue
    {
        $first = false;
        $entry = $this->mutate($key, static function (?array $current) use ($by, $ttlSeconds, &$first): array {
            $first = $current === null;
            $value = ($current['value'] ?? 0) + $by;

            return [
                'value' => $value,
                'expires' => $current['expires'] ?? ($ttlSeconds === null ? null : time() + $ttlSeconds),
            ];
        });

        if ($entry === null) {
            throw new RuntimeException('Atomic counter mutation returned no incremented value.');
        }

        return new AtomicCounterValue($entry['value'], $first);
    }

    /**
     * @return array{value:int,expires:?int}|null
     * @throws \UnexpectedValueException
     */
    private static function checkedEntry(mixed $entry): ?array
    {
        if ($entry === null) {
            return null;
        }
        if (!is_array($entry)) {
            throw new UnexpectedValueException('Atomic-counter fixture contains a malformed entry.');
        }
        $value = $entry['value'] ?? null;
        $expires = $entry['expires'] ?? null;
        if (!is_int($value) || !array_key_exists('expires', $entry) || ($expires !== null && !is_int($expires))) {
            throw new UnexpectedValueException('Atomic-counter fixture contains a malformed entry.');
        }

        return ['value' => $value, 'expires' => $expires];
    }

    /**
     * @param Closure(?array{value:int,expires:?int}):(?array{value:int,expires:?int}) $callback
     * @return array{value:int,expires:?int}|null
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function mutate(string $key, Closure $callback): ?array
    {
        $this->lastKey = $key;
        $handle = fopen($this->path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock atomic-counter fixture.');
        }

        try {
            rewind($handle);
            $raw = stream_get_contents($handle);
            $map = is_string($raw) && $raw !== '' ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : [];
            if (!is_array($map)) {
                throw new UnexpectedValueException('Atomic-counter fixture must contain a JSON object.');
            }
            $entry = self::checkedEntry($map[$key] ?? null);
            if ($entry !== null && $entry['expires'] !== null && $entry['expires'] <= time()) {
                $entry = null;
            }

            $entry = $callback($entry);
            if ($entry === null) {
                unset($map[$key]);
            } else {
                $map[$key] = $entry;
            }

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode($map, JSON_THROW_ON_ERROR));
            fflush($handle);

            return $entry;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

/**
 * @return array{value:int}
 * @throws \UnexpectedValueException
 */
function webrickThrottleCounterEntry(mixed $map): array
{
    if (!is_array($map)) {
        throw new UnexpectedValueException('Expected a JSON counter fixture.');
    }

    $entry = array_values($map)[0] ?? null;
    $value = is_array($entry) ? ($entry['value'] ?? null) : null;
    if (!is_int($value)) {
        throw new UnexpectedValueException('Expected a counter entry with an integer value.');
    }

    return ['value' => $value];
}

/** @throws \UnexpectedValueException */
function webrickThrottleExitStatus(mixed $value): int
{
    if (!is_int($value)) {
        throw new UnexpectedValueException('Throttle worker did not return an integer exit status.');
    }

    return $value;
}

describe('ThrottleMiddleware', function () {
    beforeEach(function () {
        $this->cacheNamespace = 'throttle-' . bin2hex(random_bytes(8));
        $this->cachePath = sys_get_temp_dir() . '/webrick-test-' . $this->cacheNamespace;
        $this->cache = testCache($this->cacheNamespace);
        $this->middleware = new ThrottleMiddleware(
            max: 3,
            window: 60,
            pool: $this->cache,
            allowApproximateFallback: true,
        );
    });

    afterEach(function () {
        $this->cache->clear();
        cleanTestCache($this->cachePath);
    });

    it('allows requests within limit', function () {
        $middleware = new ThrottleMiddleware(
            max: 3,
            window: 60,
            pool: $this->cache,
            allowApproximateFallback: true,
        );

        $request = mockRequest('GET', '/test');
        $called = false;

        $next = function () use (&$called): Response {
            $called = true;

            return Response::json(['ok' => true]);
        };

        $response = $middleware($request, $next);

        expect($called)
            ->toBeTrue()
            ->and($response->getStatusCode())->toBe(200)
            ->and($response->hasHeader('X-RateLimit-Limit'))->toBeTrue()
            ->and($response->hasHeader('X-RateLimit-Remaining'))->toBeTrue();
    });

    it('blocks requests over limit', function () {
        $request = mockRequest('GET', '/test');
        $next = fn (): Response => Response::json(['ok' => true]);

        for ($i = 0; $i < 3; $i++) {
            ($this->middleware)($request, $next);
        }

        try {
            ($this->middleware)($request, $next);
            $this->fail('Expected throttle middleware to throw an HttpException.');
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())
                ->toBe(429)
                ->and($exception->getHeaders())
                ->toMatchArray([
                    'X-RateLimit-Remaining' => '0',
                ])
                ->and($exception->getHeaders())
                ->toHaveKey('Retry-After');
        }
    });

    it('respects per-request cost', function () {
        $middleware = new ThrottleMiddleware(
            max: 5,
            window: 60,
            pool: $this->cache,
            allowApproximateFallback: true,
        );

        $request = mockRequest('GET', '/test');
        $next = fn (): Response => Response::json(['ok' => true]);

        $request1 = $request->withAttribute('rate_cost.thm', 2);
        $response1 = $middleware($request1, $next);
        expect($response1->getStatusCode())->toBe(200);

        $response2 = $middleware($request1, $next);
        expect($response2->getStatusCode())->toBe(200);

        expect(fn() => $middleware($request1, $next))
            ->toThrow(HttpException::class);
    });

    it('allows bypass via callback', function () {
        $middleware = new ThrottleMiddleware(
            max: 1,
            window: 60,
            pool: $this->cache,
            bypass: fn ($req) => $req->getHeaderLine('X-Admin-Key') === 'secret',
            allowApproximateFallback: true,
        );

        $request = mockRequest('GET', '/test', ['X-Admin-Key' => 'secret']);
        $next = fn (): Response => Response::json(['ok' => true]);

        for ($i = 0; $i < 5; $i++) {
            $response = $middleware($request, $next);
            expect($response->getStatusCode())->toBe(200);
        }
    });

    it('uses the atomic counter fast path when configured', function () {
        $counter = new class implements AtomicCounterStoreInterface {
            public string $key = '';

            public ?int $ttl = null;

            public int $value = 0;

            #[\Override]
            public function decrement(string $key, int $by = 1, ?int $ttlSeconds = null): AtomicCounterValue
            {
                $this->key = $key;
                $this->ttl = $ttlSeconds;
                $this->value -= $by;

                return new AtomicCounterValue($this->value, false);
            }

            #[\Override]
            public function delete(string $key): bool
            {
                $this->key = $key;
                $this->value = 0;

                return true;
            }

            #[\Override]
            public function get(string $key): ?int
            {
                return $key === $this->key ? $this->value : null;
            }

            #[\Override]
            public function increment(string $key, int $by = 1, ?int $ttlSeconds = null): AtomicCounterValue
            {
                $this->key = $key;
                $this->ttl = $ttlSeconds;
                $this->value += $by;

                return new AtomicCounterValue($this->value, $this->value === $by);
            }
        };
        $middleware = new ThrottleMiddleware(
            max: 2,
            window: 60,
            counterStore: new AtomicCounterAdapter($counter),
        );
        $request = mockRequest('GET', '/atomic');
        $next = static fn (): Response => Response::json(['ok' => true]);

        expect($middleware($request, $next)->hasHeader('X-RateLimit-Remaining'))->toBeTrue()
            ->and($middleware($request, $next)->hasHeader('X-RateLimit-Remaining'))->toBeTrue()
            ->and($counter->ttl)->toBeGreaterThanOrEqual(1)
            ->and(fn () => $middleware($request, $next))->toThrow(HttpException::class)
            ->and($counter->value)->toBe(3);
    });

    it('uses versioned bounded keys and isolates scopes clients and windows', function () {
        $path = tempnam(sys_get_temp_dir(), 'webrick-counter-');
        expect($path)->toBeString();
        $store = new PcntlFileAtomicCounterStore($path);
        $counter = new AtomicCounterAdapter($store);
        $next = static fn(): Response => Response::json(['ok' => true]);
        $global = new ThrottleMiddleware(max: 10, window: 60, counterStore: $counter, scope: 'global');
        $login = new ThrottleMiddleware(max: 10, window: 60, counterStore: $counter, scope: 'login');
        $firstWindow = time();
        $firstClient = (new Request('GET', 'http://localhost/scope', ['REQUEST_TIME' => $firstWindow]))
            ->withAttribute('client_ip', '192.0.2.1');
        $otherClient = (new Request('GET', 'http://localhost/scope', ['REQUEST_TIME' => $firstWindow]))
            ->withAttribute('client_ip', '192.0.2.2');
        $nextWindowClient = (new Request('GET', 'http://localhost/scope', ['REQUEST_TIME' => $firstWindow + 60]))
            ->withAttribute('client_ip', '192.0.2.1');

        try {
            $global($firstClient, $next);
            $globalKey = $store->lastKey;
            $login($firstClient, $next);
            $loginKey = $store->lastKey;
            $global($otherClient, $next);
            $otherClientKey = $store->lastKey;
            $global($nextWindowClient, $next);
            $nextWindowKey = $store->lastKey;

            $windowStart = intdiv($firstWindow, 60) * 60;
            $digest = hash('sha3-256', '6:global192.0.2.1|' . $windowStart, true);
            $expectedKey = 'webrick.th.v5.' . rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');

            expect($globalKey)->toBe($expectedKey)
                ->and(strlen($globalKey))->toBeLessThanOrEqual(64)
                ->and(array_unique([$globalKey, $loginKey, $otherClientKey, $nextWindowKey]))->toHaveCount(4);
        } finally {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException("Unable to remove atomic-counter fixture: {$path}");
            }
        }
    });

    it('isolates delimiter-containing scope and identity pairs', function () {
        $first = new ThrottleMiddleware(max: 1, window: 60, pool: $this->cache, scope: 'a|b', allowApproximateFallback: true);
        $second = new ThrottleMiddleware(max: 1, window: 60, pool: $this->cache, scope: 'a', allowApproximateFallback: true);
        $request = new Request('GET', 'http://localhost/scope', ['REQUEST_TIME' => time()]);
        $next = static fn(): Response => Response::json(['ok' => true]);
        $firstRequest = $request->withAttribute('client_ip', 'c');
        $secondRequest = $request->withAttribute('client_ip', 'b|c');

        expect($first($firstRequest, $next)->getStatusCode())->toBe(200)
            ->and($second($secondRequest, $next)->getStatusCode())->toBe(200)
            ->and(fn() => $first($firstRequest, $next))->toThrow(HttpException::class)
            ->and(fn() => $second($secondRequest, $next))->toThrow(HttpException::class);
    });

    it('reserves atomic capacity correctly across concurrent workers', function () {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $counterPath = tempnam(sys_get_temp_dir(), 'webrick-throttle-counter-');
            if (!is_string($counterPath)) {
                throw new RuntimeException('Unable to create sequential throttle fixture.');
            }

            $limit = 10;
            $attempts = 20;
            $allowed = 0;
            $rejected = 0;
            $middleware = new ThrottleMiddleware(
                max: $limit,
                window: 60,
                counterStore: new AtomicCounterAdapter(new PcntlFileAtomicCounterStore($counterPath)),
                scope: 'concurrency-fallback',
            );
            $request = (new Request('GET', 'http://localhost/concurrency-fallback', ['REQUEST_TIME' => 1]))
                ->withAttribute('client_ip', '198.51.100.10');
            $next = static fn(): Response => Response::json(['ok' => true]);

            try {
                for ($attempt = 0; $attempt < $attempts; $attempt++) {
                    try {
                        $middleware($request, $next);
                        ++$allowed;
                    } catch (HttpException $exception) {
                        if ($exception->getStatusCode() !== 429) {
                            throw $exception;
                        }
                        ++$rejected;
                    }
                }

                $counterMap = json_decode((string) file_get_contents($counterPath), true, flags: JSON_THROW_ON_ERROR);
                $counterEntry = webrickThrottleCounterEntry($counterMap);

                expect($allowed)->toBe($limit)
                    ->and($rejected)->toBe($attempts - $limit)
                    ->and($counterMap)->toHaveCount(1)
                    ->and($counterEntry['value'])->toBe($attempts);
            } finally {
                if (is_file($counterPath) && !unlink($counterPath)) {
                    throw new RuntimeException("Unable to remove sequential throttle fixture: {$counterPath}");
                }
            }

            return;
        }

        $directory = sys_get_temp_dir() . '/webrick-throttle-' . bin2hex(random_bytes(6));
        expect(mkdir($directory, 0700))->toBeTrue();
        $counterPath = $directory . '/counter.json';
        $workers = 4;
        $attemptsPerWorker = 50;
        $limit = 100;
        $children = [];

        try {
            for ($worker = 0; $worker < $workers; $worker++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork throttle test worker.');
                }
                if ($pid > 0) {
                    $children[] = $pid;

                    continue;
                }

                $allowed = 0;
                $rejected = 0;
                $middleware = new ThrottleMiddleware(
                    max: $limit,
                    window: 60,
                    counterStore: new AtomicCounterAdapter(new PcntlFileAtomicCounterStore($counterPath)),
                    scope: 'concurrency',
                );
                $request = (new Request('GET', 'http://localhost/concurrency', ['REQUEST_TIME' => 1]))
                    ->withAttribute('client_ip', '198.51.100.10');
                $next = static fn(): Response => Response::json(['ok' => true]);

                for ($attempt = 0; $attempt < $attemptsPerWorker; $attempt++) {
                    try {
                        $middleware($request, $next);
                        ++$allowed;
                    } catch (HttpException $exception) {
                        if ($exception->getStatusCode() !== 429) {
                            throw $exception;
                        }
                        ++$rejected;
                    }
                }

                $workerPid = getmypid();
                if ($workerPid === false) {
                    throw new RuntimeException('Unable to determine throttle worker process ID.');
                }
                file_put_contents($directory . '/result-' . $workerPid, $allowed . ',' . $rejected, LOCK_EX);
                pcntl_exec(PHP_BINARY, ['-r', '']);
                throw new RuntimeException('Unable to terminate throttle test worker.');
            }

            foreach ($children as $pid) {
                $status = -1;
                $waited = pcntl_waitpid($pid, $status);
                if ($waited < 0) {
                    throw new RuntimeException('Throttle worker wait did not return an exit status.');
                }
                $status = webrickThrottleExitStatus($status);
                expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue();
            }

            $allowed = 0;
            $rejected = 0;
            $results = glob($directory . '/result-*');
            foreach ($results === false ? [] : $results as $result) {
                [$childAllowed, $childRejected] = array_map('intval', explode(',', (string) file_get_contents($result)));
                $allowed += $childAllowed;
                $rejected += $childRejected;
            }

            $counterMap = json_decode((string) file_get_contents($counterPath), true, flags: JSON_THROW_ON_ERROR);
            $counterEntry = webrickThrottleCounterEntry($counterMap);

            expect($allowed)->toBe($limit)
                ->and($rejected)->toBe(($workers * $attemptsPerWorker) - $limit)
                ->and($counterMap)->toHaveCount(1)
                ->and($counterEntry['value'])->toBe($workers * $attemptsPerWorker);
        } finally {
            $entries = glob($directory . '/*');
            foreach ($entries === false ? [] : $entries as $file) {
                if (is_file($file) && !unlink($file)) {
                    throw new RuntimeException("Unable to remove throttle test fixture: {$file}");
                }
            }
            if (is_dir($directory) && !rmdir($directory)) {
                throw new RuntimeException("Unable to remove throttle test directory: {$directory}");
            }
        }
    });
});
