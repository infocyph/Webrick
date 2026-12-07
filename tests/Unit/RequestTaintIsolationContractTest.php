<?php

declare(strict_types=1);

use Infocyph\Webrick\Request\Core\ServerRequest;
use Infocyph\Webrick\Request\Core\Uri;
use Infocyph\Webrick\Request\Core\Stream;
use Infocyph\Webrick\Request\Core\UploadedFile;
use Infocyph\Webrick\Request\Core\UploadedFileCollection;
use Infocyph\Webrick\Request\NativeServerRequest;
use Infocyph\Webrick\Request\Request;

test('request fields are instance-owned even when cookies mimic URI attributes', function (): void {
    $first = new ServerRequest('GET', '/first', cookies: [
        'uri' => 'php://filter/resource=/etc/passwd',
        'path' => '../../outside',
    ]);
    $second = new ServerRequest('GET', '/second', cookies: ['path' => '/malicious']);

    expect($first->getUri()->getPath())->toBe('/first')
        ->and($second->getUri()->getPath())->toBe('/second')
        ->and($first->getCookieParams()['path'])->toBe('../../outside')
        ->and($second->getCookieParams()['path'])->toBe('/malicious');
});

test('inherited request upload storage remains separate from magic cookie fields', function (): void {
    $upload = new UploadedFile(new Stream('server-owned upload'));
    $request = new NativeServerRequest('POST', '/', files: ['document' => $upload], cookies: [
        'filesSpec' => ['document' => ['tmp_name' => '/untrusted-file']],
        'filesHydrated' => ['document' => ['tmp_name' => '/untrusted-file']],
    ]);

    expect($request->getUploadedFiles()['document'])->toBe($upload)
        ->and($request->getUploadedFiles()['document'])->toBe($upload)
        ->and((string) $upload->getStream())->toBe('server-owned upload');
});

test('URI cloning and public request reconstruction do not mix caller state', function (): void {
    $original = new Uri('/original');
    $modified = $original->withPath('/changed');
    $request = Request::fake(query: ['path' => '../../danger'], uri: '/request');

    expect($original->getPath())->toBe('/original')
        ->and($modified->getPath())->toBe('/changed')
        ->and($request->getUri()->getPath())->toBe('/request')
        ->and($request->query('path'))->toBe('../../danger');
});

test('native SAPI upload source must be registered by PHP', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'webrick-upload-authority-');
    if (!is_string($path)) {
        throw new RuntimeException('Could not allocate upload authority fixture.');
    }

    try {
        file_put_contents($path, 'application-owned data');
        expect(fn(): UploadedFile => UploadedFile::fromSapiSpec([
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'name' => 'client.txt',
        ]))->toThrow(InvalidArgumentException::class, 'Upload source was not registered by PHP.');

        $failed = UploadedFile::fromSapiSpec(['tmp_name' => $path, 'error' => UPLOAD_ERR_PARTIAL]);
        expect($failed->getError())->toBe(UPLOAD_ERR_PARTIAL)
            ->and(fn() => $failed->getStream())->toThrow(RuntimeException::class)
            ->and(file_get_contents($path))->toBe('application-owned data');
    } finally {
        unlink($path);
    }
});

test('already normalized host upload trees do not become raw SAPI path specifications', function (): void {
    $upload = new UploadedFile(new Stream('host-owned'));
    $files = new UploadedFileCollection(['nested' => ['tmp_name' => $upload]]);
    $request = new Request('POST', '/', files: $files);

    expect($request->getUploadedFiles())->toBe(['nested' => ['tmp_name' => $upload]])
        ->and($request->getUploadedFilesCollection())->toBe($files);
});
