<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Response\Body;

use Infocyph\Webrick\Interfaces\BodyStream;
use Infocyph\Webrick\Request\Core\Stream;
use RuntimeException;
use Throwable;

/** Read-only file body preserving native path/range metadata for runtime adapters. */
final class FileBody implements BodyStream
{
    private readonly int $length;

    private readonly int $sourceSize;

    private int $position = 0;

    private ?Stream $stream = null;

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly string $path,
        private readonly int $offset = 0,
        ?int $length = null,
    ) {
        if (!self::isLocalPath($path) || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Unreadable response file: {$path}");
        }
        if ($offset < 0 || ($length !== null && $length < 0)) {
            throw new \InvalidArgumentException('File body offset/length must be non-negative.');
        }

        $size = filesize($path);
        if ($size === false || $offset > $size) {
            throw new RuntimeException("Unable to resolve response file size: {$path}");
        }
        $this->sourceSize = $size;

        $available = $size - $offset;
        if ($length !== null && $length > $available) {
            throw new \InvalidArgumentException('File body range exceeds file size.');
        }
        $this->length = $length ?? $available;
    }

    public function __toString(): string
    {
        $position = $this->position;

        try {
            $this->rewind();

            return $this->getContents();
        } catch (Throwable) {
            return '';
        } finally {
            try {
                $this->seek($position);
            } catch (Throwable) {
                // String conversion must not throw because position restoration failed.
            }
        }
    }

    /** @internal Check syntax before probing filesystem metadata. */
    public static function isLocalPath(string $path): bool
    {
        return !($path === '' || str_contains($path, "\0") || str_starts_with($path, '//') || str_starts_with($path, '\\\\') || preg_match('~^[a-z][a-z0-9.+-]*://~i', $path) === 1);
    }

    #[\Override]
    public function close(): void
    {
        $this->stream?->close();
        $this->stream = null;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function detach(): mixed
    {
        $stream = $this->stream();
        $stream->seek($this->offset + $this->position);

        return $stream->detach();
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->position >= $this->length;
    }

    #[\Override]
    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $chunk = $this->read(min(65_536, $this->length - $this->position));
            if ($chunk === '') {
                break;
            }
            $contents .= $chunk;
        }

        return $contents;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function getMetadata(?string $key = null): mixed
    {
        return $this->stream()->getMetadata($key);
    }

    #[\Override]
    public function getSize(): int
    {
        return $this->length;
    }

    #[\Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return true;
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    public function length(): int
    {
        return $this->length;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    public function path(): string
    {
        return $this->path;
    }

    #[\Override]
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new RuntimeException('Read length cannot be negative.');
        }
        if ($length === 0 || $this->eof()) {
            return '';
        }

        $stream = $this->stream();
        $stream->seek($this->offset + $this->position);
        $chunk = $stream->read(min($length, $this->length - $this->position));
        $this->position += strlen($chunk);

        return $chunk;
    }

    #[\Override]
    public function rewind(): void
    {
        $this->seek(0);
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->length + $offset,
            default => throw new RuntimeException('Invalid seek origin.'),
        };
        if ($target < 0 || $target > $this->length) {
            throw new RuntimeException('Cannot seek outside the file body range.');
        }

        $this->position = $target;
        if ($this->stream !== null) {
            $this->stream->seek($this->offset + $target);
        }
    }

    public function sourceSize(): int
    {
        return $this->sourceSize;
    }

    #[\Override]
    public function tell(): int
    {
        return $this->position;
    }

    #[\Override]
    public function write(string $string): int
    {
        throw new RuntimeException('FileBody is read-only.');
    }

    /**
     * @throws \RuntimeException
     */
    private function stream(): Stream
    {
        if ($this->stream !== null) {
            return $this->stream;
        }

        $handle = fopen($this->path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException("Unable to open response file: {$this->path}");
        }

        $this->stream = new Stream($handle);
        $this->stream->seek($this->offset + $this->position);

        return $this->stream;
    }
}
