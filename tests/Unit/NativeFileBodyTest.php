<?php

declare(strict_types=1);

use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Body\FileBody;
use Infocyph\Webrick\Response\Response;

test('file responses preserve native file identity', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'webrick-file-');
    expect($path)->toBeString();
    file_put_contents($path, 'abcdef');

    try {
        $response = Response::download($path);
        $file = $response->getFileBody();

        if (!$file instanceof FileBody) {
            throw new RuntimeException('Expected a native download file body.');
        }

        expect($file->path())->toBe($path)
            ->and($file->offset())->toBe(0)
            ->and($file->length())->toBe(6)
            ->and((string) $file)->toBe('abcdef');
    } finally {
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException("Unable to remove temporary test file: {$path}");
        }
    }
});

test('range responses preserve native offset and length', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'webrick-range-');
    expect($path)->toBeString();
    file_put_contents($path, 'abcdef');

    try {
        $request = Request::fake(headers: ['Range' => 'bytes=2-4']);
        $response = Response::rangedFile($request, $path, 'text/plain');
        $file = $response->getFileBody();

        if (!$file instanceof FileBody) {
            throw new RuntimeException('Expected a native range file body.');
        }

        expect($response->getStatusCode())->toBe(206)
            ->and($response->getHeaderLine('Content-Range'))->toBe('bytes 2-4/6')
            ->and($file->offset())->toBe(2)
            ->and($file->length())->toBe(3)
            ->and((string) $file)->toBe('cde');
    } finally {
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException("Unable to remove temporary test file: {$path}");
        }
    }
});

test('native range reads preserve cursor across chunks seeks and string conversion', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'webrick-cursor-');
    if ($path === false) {
        throw new RuntimeException('Unable to create temporary file.');
    }

    file_put_contents($path, '0123456789');

    try {
        $file = new FileBody($path, 2, 6);

        try {
            expect($file->read(2))->toBe('23')
                ->and($file->tell())->toBe(2)
                ->and((string) $file)->toBe('234567')
                ->and($file->tell())->toBe(2)
                ->and($file->read(2))->toBe('45');
            $file->seek(-1, SEEK_END);
            expect($file->read(8))->toBe('7')
                ->and($file->eof())->toBeTrue()
                ->and($file->read(1))->toBe('');
            $file->rewind();
            expect($file->read(1))->toBe('2');
            $file->close();
            expect($file->read(2))->toBe('34');
        } finally {
            $file->close();
        }
    } finally {
        unlink($path);
    }
});
