<?php

declare(strict_types=1);

use Infocyph\Webrick\Interfaces\BodyStream;
use Infocyph\Webrick\Support\StreamUtil;

test('unknown stream length is counted in bounded chunks and restores the cursor', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $stream = $this->createMock(BodyStream::class);
    $stream->method('getSize')->willReturn(null);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(17);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(17);
    $stream->expects($this->never())->method('getContents');
    $stream->method('eof')->willReturnOnConsecutiveCalls(false, false, true);
    $stream->expects($this->exactly(2))->method('read')->with(65_536)
        ->willReturnOnConsecutiveCalls(str_repeat('x', 65_536), 'tail');

    expect(StreamUtil::byteLength($stream))->toBe(65_540);
});

test('stream length restores the cursor when reading fails', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $stream = $this->createMock(BodyStream::class);
    $stream->method('getSize')->willReturn(null);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(11);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(11);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->willThrowException(new RuntimeException('read failed'));

    expect(static fn(): int => StreamUtil::byteLength($stream))->toThrow(RuntimeException::class, 'read failed');
});

test('stream length uses existing metadata and nonseekable fallback without reading', function (?int $size, int $expected): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $stream = $this->createMock(BodyStream::class);
    $stream->method('getSize')->willReturn($size);
    $stream->method('isSeekable')->willReturn(false);
    $stream->expects($this->never())->method('read');
    $stream->expects($this->never())->method('getContents');

    expect(StreamUtil::byteLength($stream, 42))->toBe($expected);
})->with([[0, 0], [123, 123], [null, 42]]);

test('stream length does not spin when a read produces no bytes', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('PHPUnit mocks require the CLI test runner.');
    }

    $stream = $this->createMock(BodyStream::class);
    $stream->method('getSize')->willReturn(null);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(0);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->willReturn('');

    expect(StreamUtil::byteLength($stream))->toBe(0);
});
