<?php

declare(strict_types=1);

use Infocyph\Webrick\Request\Core\ServerRequest;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Router\Runtime\RoutingInput;
use Infocyph\Webrick\Runtime\Http\RuntimeCapabilities;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestContext;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestExecution;

/**
 * @throws \InvalidArgumentException
 */
function runtime_test_context(string $id, object $native): RuntimeRequestContext
{
    return new RuntimeRequestContext(
        new RoutingInput('GET', '/' . $id),
        static fn(): Request => Request::fake(query: ['id' => $id], uri: '/' . $id),
        new RuntimeCapabilities('test', persistent: true, concurrent: true),
        nativeRequest: $native,
    );
}

test('runtime context materializes its request exactly once', function (): void {
    $calls = 0;
    $context = new RuntimeRequestContext(
        new RoutingInput('GET', '/once'),
        static function () use (&$calls): Request {
            $calls++;

            return Request::fake(uri: '/once');
        },
        new RuntimeCapabilities('test', persistent: true),
    );

    $first = $context->request();
    $second = $context->request();

    expect($first)->toBe($second)
        ->and($calls)->toBe(1);
});

test('runtime contexts keep native handles request local while sharing the semantic scope label', function (): void {
    $nativeA = (object) ['id' => 'a'];
    $nativeB = (object) ['id' => 'b'];
    $a = runtime_test_context('a', $nativeA);
    $b = runtime_test_context('b', $nativeB);

    expect($a->nativeRequest)->toBe($nativeA)
        ->and($b->nativeRequest)->toBe($nativeB)
        ->and($a->nativeRequest)->not->toBe($b->nativeRequest)
        ->and($a->scopeId())->toBe(RuntimeRequestContext::REQUEST_SCOPE)
        ->and($b->scopeId())->toBe(RuntimeRequestContext::REQUEST_SCOPE)
        ->and($a->scopeId())->toBe($b->scopeId())
        ->and($a->request()->query('id'))->toBe('a')
        ->and($b->request()->query('id'))->toBe('b');
});

test('interleaved fibers do not cross contaminate runtime requests', function (): void {
    $a = runtime_test_context('fiber-a', (object) ['id' => 'native-a']);
    $b = runtime_test_context('fiber-b', (object) ['id' => 'native-b']);

    $fiberA = new Fiber(static function () use ($a): string {
        $before = $a->request()->query('id');
        expect(Fiber::suspend())->toBeNull();

        $after = $a->request()->query('id');
        if (!is_string($before) || !is_string($after)) {
            throw new UnexpectedValueException('Expected string query values in fiber A.');
        }

        return $before . ':' . $after;
    });
    $fiberB = new Fiber(static function () use ($b): string {
        $before = $b->request()->query('id');
        expect(Fiber::suspend())->toBeNull();

        $after = $b->request()->query('id');
        if (!is_string($before) || !is_string($after)) {
            throw new UnexpectedValueException('Expected string query values in fiber B.');
        }

        return $before . ':' . $after;
    });

    $fiberA->start();
    $fiberB->start();
    $fiberB->resume();
    $fiberA->resume();

    expect($fiberA->getReturn())->toBe('fiber-a:fiber-a')
        ->and($fiberB->getReturn())->toBe('fiber-b:fiber-b');
});

test('runtime execution metadata stays request local and observes authoritative cancellation live', function (): void {
    $state = new class {
        public bool $cancelled = false;

        public ?string $reason = null;
    };
    $execution = new RuntimeRequestExecution(
        requestId: 'runtime-request-42',
        startMonotonicNanoseconds: 1_000,
        deadlineMonotonicNanoseconds: 5_000,
        cancelled: static fn(): bool => $state->cancelled,
        cancellationReason: static fn(): ?string => $state->reason,
    );
    $original = Request::fake(uri: '/execution')->withAttribute('existing', 'preserved');
    $context = new RuntimeRequestContext(
        new RoutingInput('GET', '/execution'),
        static fn(): Request => $original,
        new RuntimeCapabilities(
            'test-runtime',
            persistent: true,
            concurrent: true,
            nativeRequestStreaming: true,
            cancellationVisibility: true,
            transportDrainVisibility: true,
        ),
        execution: $execution,
    );

    expect($execution->requestId)->toBe('runtime-request-42')
        ->and($execution->startMonotonicNanoseconds)->toBe(1_000)
        ->and($execution->deadlineMonotonicNanoseconds)->toBe(5_000)
        ->and($execution->cancellationVisible())->toBeTrue()
        ->and($execution->cancelled())->toBeFalse()
        ->and($execution->cancellationReason())->toBeNull();

    $request = $context->request();
    expect($request)->not->toBe($original)
        ->and($request->getAttribute('existing'))->toBe('preserved')
        ->and($original->getAttribute(RuntimeCapabilities::ATTRIBUTE))->toBeNull()
        ->and($original->getAttribute(RuntimeRequestExecution::ATTRIBUTE))->toBeNull()
        ->and($request->getAttribute(RuntimeRequestExecution::ATTRIBUTE))->toBe($execution)
        ->and($request->getAttribute(RuntimeCapabilities::ATTRIBUTE))->toBe($context->capabilities)
        ->and($context->capabilities->nativeRequestStreaming)->toBeTrue()
        ->and($context->capabilities->cancellationVisibility)->toBeTrue()
        ->and($context->capabilities->transportDrainVisibility)->toBeTrue();

    $state->cancelled = true;
    $state->reason = 'client-disconnected';

    expect($execution->cancelled())->toBeTrue()
        ->and($execution->cancellationReason())->toBe('client-disconnected');
});

test('runtime execution bridge is absent by default and legacy capability defaults stay conservative', function (): void {
    $context = runtime_test_context('plain', (object) []);

    expect($context->execution)->toBeNull()
        ->and($context->request()->getAttribute(RuntimeRequestExecution::ATTRIBUTE))->toBeNull()
        ->and($context->capabilities->nativeRequestStreaming)->toBeFalse()
        ->and($context->capabilities->cancellationVisibility)->toBeFalse()
        ->and($context->capabilities->transportDrainVisibility)->toBeFalse();
});

test('runtime execution metadata rejects invalid identity and monotonic bounds', function (): void {
    expect(fn(): RuntimeRequestExecution => new RuntimeRequestExecution(requestId: "bad\nrequest"))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn(): RuntimeRequestExecution => new RuntimeRequestExecution(startMonotonicNanoseconds: -1))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn(): RuntimeRequestExecution => new RuntimeRequestExecution(
            startMonotonicNanoseconds: 10,
            deadlineMonotonicNanoseconds: 9,
        ))->toThrow(InvalidArgumentException::class);
});

test('completed runtime contexts do not retain materialized requests globally', function (): void {
    $context = runtime_test_context('collect', (object) []);
    $request = $context->request();
    $reference = WeakReference::create($request);

    unset($request, $context);
    gc_collect_cycles();

    expect($reference->get())->toBeNull();
});


test('routing preflight and materialized request honor method override header precedence', function (string $primary, string $alias, string $expected): void {
    $configuration = new ReflectionProperty(ServerRequest::class, 'methodParamOverride');
    $previous = Request::getMethodParamOverride();
    $configuration->setValue(null, true);

    try {
        $form = ['_method' => 'DELETE'];
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-HTTP-Method-Override' => $primary,
            'HTTP-Method-Override' => $alias,
        ];
        $server = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/override',
            'CONTENT_TYPE' => $headers['Content-Type'],
            'HTTP_X_HTTP_METHOD_OVERRIDE' => $primary,
            'HTTP_HTTP_METHOD_OVERRIDE' => $alias,
        ];
        $request = Request::fake(post: $form, headers: $headers, method: 'POST', uri: '/override');
        expect(RoutingInput::fromServer($server, false, $form)->method)->toBe($expected)
            ->and(RoutingInput::fromRequest($request, false)->method)->toBe($expected);
    } finally {
        $configuration->setValue(null, $previous);
    }
})->with([
    ['PATCH', 'PUT', 'PATCH'],
    ['', 'PUT', 'PUT'],
    ['', '', 'DELETE'],
    ['UNKNOWN', 'PUT', 'POST'],
    ['', 'UNKNOWN', 'POST'],
    ['0', 'PUT', 'POST'],
]);
