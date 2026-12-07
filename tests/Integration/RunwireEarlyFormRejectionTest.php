<?php

declare(strict_types=1);

namespace Tests\Integration;

use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Http\Enum\ProtocolVersion;
use Infocyph\Runwire\Http\Headers;
use Infocyph\Runwire\Http\HttpRequest;
use Infocyph\Runwire\Http\Internal\BufferedRequestBody;
use Infocyph\Runwire\Http\Internal\CallbackResponseWriter;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Webrick\Request\Core\ServerRequest;
use Infocyph\Webrick\Request\Core\UploadedFile;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Runtime\Http\RunwireRuntimeAdapter;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use UnexpectedValueException;

final class RunwireEarlyFormRejectionTest extends TestCase
{
    /** @throws \Throwable */
    public function testCancelledRoutingFormReadNeverConsumesBodyOrStartsResponse(): void
    {
        $configuration = new ReflectionProperty(ServerRequest::class, 'methodParamOverride');
        $previous = Request::getMethodParamOverride();
        $configuration->setValue(null, true);

        try {
            foreach ([CancellationReason::TRANSPORT_CANCELLED, CancellationReason::DEADLINE_EXCEEDED] as $reason) {
                $body = new BufferedRequestBody('_method=PUT');
                $request = new HttpRequest(
                    'POST',
                    '/forms',
                    ProtocolVersion::HTTP_1_1,
                    Headers::fromArray(['Content-Type' => 'application/x-www-form-urlencoded']),
                    $body,
                );
                $writer = new CallbackResponseWriter(
                    static function (int $status, Headers $headers): void {
                        unset($status, $headers);
                    },
                    static function (string $chunk): void {
                        unset($chunk);
                    },
                    static function (): void {},
                    maxBodyBytes: 4096,
                );
                $request->context->cancel($reason);

                try {
                    new RunwireRuntimeAdapter(maxRoutingFormBytes: 64)->context($request, $writer);
                    self::fail('Cancelled routing form unexpectedly created a runtime context.');
                } catch (CancelledException $exception) {
                    self::assertSame($reason, $exception->reason);
                }

                self::assertSame(strlen('_method=PUT'), $body->bufferedBytes());
                self::assertFalse($writer->isStarted());
                self::assertFalse($writer->isEnded());
            }
        } finally {
            $configuration->setValue(null, $previous);
        }
    }

    /** @throws \Throwable */
    public function testFormOverrideRejectsOversizeBeforeRoutingAndAcceptsBoundedForms(): void
    {
        $configuration = new ReflectionProperty(ServerRequest::class, 'methodParamOverride');
        $previous = Request::getMethodParamOverride();
        $configuration->setValue(null, true);

        try {
            $body = new BufferedRequestBody('_method=PUT&name=abc');
            $request = new HttpRequest(
                'POST',
                '/forms',
                ProtocolVersion::HTTP_1_1,
                Headers::fromArray(['Content-Type' => 'application/x-www-form-urlencoded']),
                $body,
            );
            $status = null;
            $header = null;
            $parts = [];
            $writer = new CallbackResponseWriter(
                static function (int $code, Headers $headers) use (&$status, &$header): void {
                    $status = $code;
                    $header = $headers->first('content-type');
                },
                static function (string $chunk) use (&$parts): void {
                    $parts[] = $chunk;
                },
                static function (): void {},
                maxBodyBytes: 4096,
            );

            $adapter = new RunwireRuntimeAdapter(maxRoutingFormBytes: 8);
            $rejected = $adapter->context($request, $writer);
            $rejection = $rejected->preRoutingResponse;
            if (!$rejection instanceof Response) {
                throw new UnexpectedValueException('Oversized routing form was not rejected.');
            }
            $adapter->write($rejection, $rejected);

            self::assertSame('POST', $rejected->routing->method);
            self::assertSame(413, $rejection->getStatusCode());
            self::assertSame(413, $status);
            self::assertStringContainsString('application/json', (string) $header);
            self::assertTrue($writer->isEnded());
            self::assertStringContainsString('payload_too_large', implode('', $parts));
            self::assertSame(strlen('_method=PUT&name=abc'), $body->bufferedBytes());

            $acceptedBody = new BufferedRequestBody('_method=PUT&labels[]=one&labels[]=two&0=discarded');
            $acceptedRequest = new HttpRequest(
                'POST',
                '/forms',
                ProtocolVersion::HTTP_1_1,
                Headers::fromArray(['Content-Type' => 'application/x-www-form-urlencoded']),
                $acceptedBody,
            );
            $unusedWriter = new CallbackResponseWriter(
                static function (int $code, Headers $headers): void {
                    unset($code, $headers);
                },
                static function (string $chunk): void {
                    unset($chunk);
                },
                static function (): void {},
                maxBodyBytes: 4096,
            );
            $accepted = new RunwireRuntimeAdapter(maxRoutingFormBytes: 64)
                ->context($acceptedRequest, $unusedWriter);

            self::assertNull($accepted->preRoutingResponse);
            self::assertSame('PUT', $accepted->routing->method);
            // The wire method stays POST; routing observes the effective PUT override.
            self::assertSame('POST', $accepted->request()->getMethod());
            self::assertSame('PUT', $accepted->request()->getEffectiveMethod());
            self::assertSame('PUT', $accepted->request()->post('_method'));
            self::assertSame(['one', 'two'], $accepted->request()->post('labels'));
            self::assertNull($accepted->request()->post('0'));
        } finally {
            $configuration->setValue(null, $previous);
        }
    }


    /** @throws \Throwable */
    public function testMultipartRoutingOverrideIsBoundedAndReusesDecodedUploads(): void
    {
        $configuration = new ReflectionProperty(ServerRequest::class, 'methodParamOverride');
        $previous = Request::getMethodParamOverride();
        $configuration->setValue(null, true);

        try {
            $payload = "--b\r\nContent-Disposition: form-data; name=\"_method\"\r\n\r\nPUT\r\n"
                . "--b\r\nContent-Disposition: form-data; name=\"document\"; filename=\"sample.bin\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n\x00data\r\n--b--\r\n";
            $headers = Headers::fromArray(['Content-Type' => 'multipart/form-data; boundary=b']);
            $writer = new CallbackResponseWriter(
                static function (int $status, Headers $headers): void {
                    unset($status, $headers);
                },
                static function (string $chunk): void {
                    unset($chunk);
                },
                static function (): void {},
                maxBodyBytes: 4096,
            );
            $body = new BufferedRequestBody($payload);
            $native = new HttpRequest('POST', '/forms', ProtocolVersion::HTTP_1_1, $headers, $body);
            $accepted = new RunwireRuntimeAdapter()->context($native, $writer);

            self::assertNull($accepted->preRoutingResponse);
            self::assertSame('PUT', $accepted->routing->method);
            self::assertSame(0, $body->bufferedBytes());
            $request = $accepted->request();
            self::assertSame('POST', $request->getMethod());
            self::assertSame('PUT', $request->getEffectiveMethod());
            self::assertSame($payload, $request->raw());
            $file = $request->file('document');
            self::assertInstanceOf(UploadedFile::class, $file);
            self::assertSame("\x00data", (string) $file->getStream());

            $oversizeBody = new BufferedRequestBody($payload);
            $oversize = new HttpRequest('POST', '/forms', ProtocolVersion::HTTP_1_1, $headers, $oversizeBody);
            $rejected = new RunwireRuntimeAdapter(maxRoutingFormBytes: 8)->context($oversize, $writer);
            self::assertSame(413, $rejected->preRoutingResponse?->getStatusCode());
            self::assertSame(strlen($payload), $oversizeBody->bufferedBytes());

            $malformed = new HttpRequest('POST', '/forms', ProtocolVersion::HTTP_1_1, $headers, new BufferedRequestBody('invalid'));
            $invalid = new RunwireRuntimeAdapter()->context($malformed, $writer);
            self::assertSame(400, $invalid->preRoutingResponse?->getStatusCode());

            $headerBody = new BufferedRequestBody($payload);
            $headerRequest = new HttpRequest(
                'POST',
                '/forms',
                ProtocolVersion::HTTP_1_1,
                Headers::fromArray(['Content-Type' => 'multipart/form-data; boundary=b', 'X-HTTP-Method-Override' => 'PATCH']),
                $headerBody,
            );
            $headerContext = new RunwireRuntimeAdapter(maxRoutingFormBytes: 8)->context($headerRequest, $writer);
            self::assertNull($headerContext->preRoutingResponse);
            self::assertSame('PATCH', $headerContext->routing->method);
            self::assertSame(strlen($payload), $headerBody->bufferedBytes());
            self::assertSame('PATCH', $headerContext->request()->getEffectiveMethod());
        } finally {
            $configuration->setValue(null, $previous);
        }
    }
}
