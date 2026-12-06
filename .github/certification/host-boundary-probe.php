<?php

declare(strict_types=1);

use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\ResponseWriterInterface;
use Infocyph\Runwire\Runtime;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeOptions;
use Infocyph\Runwire\SwooleOptions;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;
use Infocyph\Webrick\Runtime\Http\RunwireRuntimeApplicationFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$adapter = new RunwireRuntimeAdapter();
$factory = new RunwireRuntimeApplicationFactory(
    static function (HttpRequest $native, ResponseWriterInterface $writer) use ($adapter): void {
        $nativeEvidence = [
            'method' => $native->method,
            'proof' => $native->headers->first('x-lab-proof') === 'synthetic',
            'cookie' => $native->headers->first('cookie') === 'lab=synthetic',
            'origin' => $native->headers->first('origin') === 'http://127.0.0.1:18111',
        ];
        $cookies = ['lab_a=one; Path=/; HttpOnly', 'lab_b=two; Path=/; HttpOnly'];
        if ($native->target === '/native-control') {
            $headers = Headers::fromArray(['Content-Type' => 'application/json', 'Set-Cookie' => $cookies]);
            $body = json_encode(['native' => $nativeEvidence, 'writer_cookie_count' => count($headers->all('set-cookie'))], JSON_THROW_ON_ERROR);
            if (!$writer->start(200, $headers)->accepted() || !$writer->end($body)->accepted()) {
                throw new RuntimeException('Native control writer rejected response.');
            }

            return;
        }
        $context = $adapter->context($native, $writer);
        $request = $context->request();
        $response = Response::json([
            'native' => $nativeEvidence,
            'webrick' => [
                'method' => $request->getMethod(),
                'proof' => $request->getHeaderLine('X-Lab-Proof') === 'synthetic',
                'cookie' => $request->cookie('lab') === 'synthetic',
                'origin' => $request->getHeaderLine('Origin') === 'http://127.0.0.1:18111',
            ],
        ])->withHeader('Set-Cookie', $cookies);
        if ($response->getHeader('Set-Cookie') !== $cookies) {
            throw new RuntimeException('Webrick response lost cookie fields before writing.');
        }
        $adapter->write($response, $context);
    },
);

Runtime::create(new RuntimeOptions(
    driver: RuntimeDriver::SWOOLE,
    swoole: new SwooleOptions(host: '127.0.0.1', port: 18111, workerCount: 2),
))->serveApplication($factory);
