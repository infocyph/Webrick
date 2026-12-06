<?php

declare(strict_types=1);

use Infocyph\Webrick\Interfaces\BodyStream;
use Infocyph\Webrick\Request\Core\ServerRequest;
use Infocyph\Webrick\Request\Core\Stream;
use Infocyph\Webrick\Request\Core\UploadedFile;
use Infocyph\Webrick\Request\Core\Uri;
use Infocyph\Webrick\Request\Http\ArrayCsrfTokenStore;
use Infocyph\Webrick\Request\Http\Csrf;
use Infocyph\Webrick\Request\Request;

describe('Request', function () {
    it('preserves canonical paths and normalizes noncanonical segments', function () {
        expect(Uri::normalizePath('/articles/latest/'))->toBe('/articles/latest/')
            ->and(Uri::normalizePath('/articles/%2e%2e/next'))->toBe('/articles/%2e%2e/next')
            ->and(Uri::normalizePath('/articles//latest'))->toBe('/articles/latest')
            ->and(Uri::normalizePath('/articles/./latest/../'))->toBe('/articles/')
            ->and(Uri::normalizePath('/.well-known/key'))->toBe('/.well-known/key')
            ->and(Uri::normalizePath('../articles/../latest'))->toBe('../latest')
            ->and(Uri::normalizePath(''))->toBe('/');
    });

    it('creates from globals', function () {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/test',
            'HTTP_HOST' => 'example.com',
        ];

        $request = Request::fromGlobals();

        expect($request->getMethod())->toBe('GET')
            ->and($request->getUri()->getPath())->toBe('/test')
            ->and($request->getUri()->getHost())->toBe('example.com');
    });

    it('can be created with factory methods', function () {
        $request = mockRequest('GET', '/users', ['Accept' => 'application/json']);

        expect($request)
            ->getMethod()->toBe('GET')
            ->getUri()->getPath()->toBe('/users')
            ->getHeaderLine('Accept')->toBe('application/json');
    });

    it('keeps manual and fake construction independent from PHP globals', function () {
        $_COOKIE = ['leaked' => 'cookie'];
        $_FILES = ['leaked' => ['name' => 'file.txt']];
        $_SERVER = ['REMOTE_ADDR' => '203.0.113.9'];

        $manual = new ServerRequest('GET', '/manual');
        $fake = Request::fake(uri: '/fake');

        expect($manual->getCookieParams())->toBe([])
            ->and($manual->getUploadedFiles())->toBe([])
            ->and($manual->getServerParams())->toBe([])
            ->and($fake->getCookieParams())->toBe([])
            ->and($fake->getServerParams())->toBe([]);
    });

    it('issues SHA3 masked CSRF proofs and accepts existing SHA256 proofs', function (): void {
        $secret = str_repeat('a', 64);
        $csrf = new Csrf(new ArrayCsrfTokenStore($secret));
        $proof = $csrf->maskedToken();
        $mask = substr($proof, 0, 64);
        $legacy = $mask . hash_hmac('sha256', $mask, $secret);

        expect(strlen($proof))->toBe(128)
            ->and(substr($proof, 64))->toBe(hash_hmac('sha3-256', $mask, $secret))
            ->and($csrf->matchesValue($proof))->toBeTrue()
            ->and($csrf->matchesValue($legacy))->toBeTrue()
            ->and($csrf->matchesValue($mask . str_repeat('0', 64)))->toBeFalse()
            ->and($csrf->matchesValue($secret))->toBeTrue();
    });

    it('keeps CSRF proof separate from cookie and query transport', function (): void {
        $token = str_repeat('a', 64);
        $csrf = new Csrf(new ArrayCsrfTokenStore($token));
        $other = new Csrf(new ArrayCsrfTokenStore(str_repeat('b', 64)));
        $request = Request::fake(method: 'POST', uri: 'https://experiment.test/session')
            ->withCookieParams(['sid' => 'browser-one', '_token' => $token]);

        expect($csrf->matches($request))->toBeFalse()
            ->and($csrf->matches($request->withQueryParams(['_token' => $token])))->toBeFalse()
            ->and($csrf->matches(Request::fake(method: 'POST', uri: 'https://experiment.test/session?_token=' . $token)))->toBeFalse()
            ->and($csrf->matches($request->withParsedBody(['_token' => $token])))->toBeTrue()
            ->and($csrf->matches($request->withHeader('X-CSRF-Token', $token)))->toBeTrue()
            ->and($csrf->matches($request->withHeader('X-XSRF-Token', $csrf->maskedToken())))->toBeTrue()
            ->and($csrf->matches($request->withHeader('X-CSRF-Token', [$token, $token])))->toBeFalse()
            ->and($other->matches($request->withHeader('X-CSRF-Token', $token)))->toBeFalse()
            ->and($csrf->matches($request))->toBeFalse()
            ->and($request->getCookieParams())->toBe(['sid' => 'browser-one', '_token' => $token]);
    });

    it('is immutable', function () {
        $r1 = mockRequest('GET', '/test');
        $r2 = $r1->withMethod('POST');

        expect($r1->getMethod())
            ->toBe('GET')
            ->and($r2->getMethod())->toBe('POST')
            ->and($r1)->not->toBe($r2);
    });

    it('handles query parameters', function () {
        $request = mockRequest('GET', '/search?q=test&page=2');

        $params = $request->getQueryParams();
        expect($params)
            ->toBe(['q' => 'test', 'page' => '2'])
            ->and($params['q'])->toBe('test')
            ->and($params['missing'] ?? 'default')->toBe('default');

        expect($request->query('q'))->toBe('test');
    });

    it('lazily exposes variables through magic properties after immutable changes', function () {
        $request = Request::fake(query: ['query_key' => 'first'])
            ->withQueryParams(['query_key' => 'second']);

        /** @var Request&object{query_key:string} $request */
        expect($request->query_key)->toBe('second')
            ->and(isset($request->query_key))->toBeTrue()
            ->and($request->__isset('missing_key'))->toBeFalse();
    });

    it('preserves zero-like URI components and request targets', function () {
        $uri = new Uri('https://0@example.com/path?0');
        $request = new ServerRequest('GET', $uri);

        expect($uri->getAuthority())
            ->toBe('0@example.com')
            ->and($request->getRequestTarget())->toBe('/path?0');
    });

    it('preserves zero-byte upload sizes and rejects negative sizes', function () {
        $upload = new UploadedFile(new Stream(''), 0);

        expect($upload->getSize())
            ->toBe(0)
            ->and(fn() => new UploadedFile(new Stream(''), -1))
            ->toThrow(InvalidArgumentException::class);
    });

    it('rejects no-progress upload reads without destroying an existing target', function () {
        $body = new class implements BodyStream {
            public function __toString(): string
            {
                return '';
            }

            #[\Override]
            public function close(): void {}

            #[\Override]
            public function detach(): mixed
            {
                return null;
            }

            #[\Override]
            public function eof(): bool
            {
                return false;
            }

            #[\Override]
            public function getContents(): string
            {
                return '';
            }

            #[\Override]
            public function getMetadata(?string $key = null): mixed
            {
                return $key === null ? [] : null;
            }

            #[\Override]
            public function getSize(): ?int
            {
                return null;
            }

            #[\Override]
            public function isReadable(): bool
            {
                return true;
            }

            #[\Override]
            public function isSeekable(): bool
            {
                return false;
            }

            #[\Override]
            public function isWritable(): bool
            {
                return false;
            }

            #[\Override]
            public function read(int $length): string
            {
                unset($length);

                return '';
            }

            #[\Override]
            public function rewind(): void {}

            #[\Override]
            public function seek(int $offset, int $whence = SEEK_SET): void
            {
                unset($offset, $whence);
            }

            #[\Override]
            public function tell(): int
            {
                return 0;
            }

            #[\Override]
            public function write(string $string): int
            {
                unset($string);

                return 0;
            }
        };
        $target = tempnam(sys_get_temp_dir(), 'webrick-upload-target-');
        expect($target)->toBeString();
        file_put_contents($target, 'existing');
        $upload = new UploadedFile($body);

        try {
            expect(fn() => $upload->moveTo($target))
                ->toThrow(RuntimeException::class);

            expect(file_get_contents($target))->toBe('existing')
                ->and($upload->getStream())->toBe($body);

            $missingTarget = dirname($target) . '/webrick-upload-missing-' . bin2hex(random_bytes(6));
            expect(fn() => $upload->moveTo($missingTarget))
                ->toThrow(RuntimeException::class)
                ->and(is_file($missingTarget))->toBeFalse();
        } finally {
            if (is_file($target) && !unlink($target)) {
                throw new RuntimeException("Unable to remove upload target fixture: {$target}");
            }
            if (isset($missingTarget) && is_file($missingTarget) && !unlink($missingTarget)) {
                throw new RuntimeException("Unable to remove failed upload fixture: {$missingTarget}");
            }
        }
    });

    it('publishes a complete upload stream over an existing target at genuine eof', function () {
        $target = tempnam(sys_get_temp_dir(), 'webrick-upload-target-');
        expect($target)->toBeString();
        file_put_contents($target, 'existing');
        $upload = new UploadedFile(new Stream('replacement'));

        try {
            $upload->moveTo($target);

            expect(file_get_contents($target))->toBe('replacement')
                ->and(fn() => $upload->getStream())
                ->toThrow(RuntimeException::class, 'Uploaded file has been moved');
        } finally {
            if (is_file($target) && !unlink($target)) {
                throw new RuntimeException("Unable to remove upload target fixture: {$target}");
            }
        }
    });

    it('hydrates raw upload specifications only when uploads are requested', function () {
        $temporary = tempnam(sys_get_temp_dir(), 'webrick-upload-');
        expect($temporary)->toBeString();
        file_put_contents($temporary, 'upload');

        try {
            $request = new ServerRequest('POST', '/', files: [
                'document' => [
                    'name' => 'document.txt',
                    'type' => 'text/plain',
                    'tmp_name' => $temporary,
                    'error' => UPLOAD_ERR_OK,
                    'size' => 6,
                ],
            ]);
            $hydrated = new ReflectionProperty(ServerRequest::class, 'filesHydrated');

            expect($hydrated->getValue($request))->toBeNull()
                ->and($request->getUploadedFiles()['document'] ?? null)->toBeInstanceOf(UploadedFile::class)
                ->and($hydrated->getValue($request))->toBeArray();
        } finally {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException("Unable to remove temporary upload fixture: {$temporary}");
            }
        }
    });

    it('keeps data and all caches in sync after immutable mutations', function () {
        $request = Request::fake(query: ['q' => 'old'], post: ['name' => 'first']);

        expect($request->data('q'))->toBe('old')
            ->and($request->all()['name'])->toBe('first');

        $request2 = $request->withQueryParams(['q' => 'new']);
        expect($request2->data('q'))->toBe('new')
            ->and($request->data('q'))->toBe('old');

        $request3 = $request2->withParsedBody(['name' => 'second']);
        expect($request3->data('name'))->toBe('second')
            ->and($request3->all()['name'])->toBe('second');
    });

    it('handles POST data', function () {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['name' => 'John', 'age' => '30'];

        $request = Request::fromGlobals();

        expect($request->getParsedBody())
            ->toBe(['name' => 'John', 'age' => '30'])
            ->and($request->input('name'))->toBe('John')
            ->and($request->input('age'))->toBe('30');
    });

    it('handles JSON body', function () {
        $json = json_encode(['key' => 'value']);

        $request = mockRequest('POST', '/api', [
            'Content-Type' => 'application/json',
        ]);

        $stream = new Stream($json);
        $request = $request->withBody($stream);

        $body = json_decode((string) $request->getBody(), true);
        expect($body)->toBe(['key' => 'value']);
    });

    it('detects effective method', function () {
        $request = mockRequest('GET', '/');
        expect($request->getEffectiveMethod())->toBe('GET');

        $headRequest = $request->withMethod('HEAD');
        expect($headRequest->getEffectiveMethod())->toBe('GET');

        $postRequest = mockRequest('POST', '/', ['X-HTTP-Method-Override' => 'PUT']);
        expect($postRequest->getEffectiveMethod())->toBe('PUT');
    });

    it('handles cookies', function () {
        $_COOKIE = ['session' => 'abc123', 'theme' => 'dark'];

        $request = Request::fromGlobals();

        expect($request->getCookieParams())
            ->toBe(['session' => 'abc123', 'theme' => 'dark'])
            ->and($request->cookie('session'))->toBe('abc123')
            ->and($request->cookie('missing'))->toBeNull();
    });

    it('handles attributes', function () {
        $request = mockRequest('GET', '/');

        $request = $request
            ->withAttribute('user_id', 42)
            ->withAttribute('locale', 'en');

        expect($request->getAttribute('user_id'))
            ->toBe(42)
            ->and($request->getAttribute('locale'))->toBe('en')
            ->and($request->getAttribute('missing', 'default'))->toBe('default');
    });

    it('prefers content type', function () {
        $request = mockRequest('GET', '/', [
            'Accept' => 'application/json, text/html;q=0.9, */*;q=0.8',
        ]);

        expect($request->prefers(['text/html', 'application/json']))
            ->toBe('application/json');
    });

    it('detects locale', function () {
        $request = mockRequest('GET', '/', [
            'Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.8',
        ]);

        [$locale, $source] = $request->detectLocale(['en', 'fr'], 'en');

        expect($locale)
            ->toBe('fr')
            ->and($source)->toBe('header');
    });

    it('validates input', function () {
        $_POST = [
            'email' => 'user@example.com',
            'age' => '25',
        ];

        $request = Request::fromGlobals();

        expect($request->has('email'))
            ->toBeTrue()
            ->and($request->has('missing'))->toBeFalse()
            ->and($request->filled('email'))->toBeTrue();
    });
});
