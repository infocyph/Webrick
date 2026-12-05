<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Request\Core;

use Infocyph\Webrick\Interfaces\BodyStream;
use InvalidArgumentException;
use RuntimeException;

/**
 * Allocation-aware uploaded-file value object with caller-owned target paths.
 * @psalm-taint-specialize
 */
final class UploadedFile
{
    private readonly int $err;

    private bool $moved = false;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private string|BodyStream $src,
        private readonly ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        private readonly ?string $clientName = null,
        private readonly ?string $clientType = null,
    ) {
        if (is_string($src) && (str_contains($src, "\0") || str_starts_with($src, '//') || str_starts_with($src, '\\\\') || preg_match('~^[a-z][a-z0-9.+-]*://~i', $src) === 1)) {
            throw new InvalidArgumentException('Upload source must be a local filesystem path.');
        }
        if (!in_array($error, [
            UPLOAD_ERR_OK,
            UPLOAD_ERR_INI_SIZE,
            UPLOAD_ERR_FORM_SIZE,
            UPLOAD_ERR_PARTIAL,
            UPLOAD_ERR_NO_FILE,
            UPLOAD_ERR_NO_TMP_DIR,
            UPLOAD_ERR_CANT_WRITE,
            UPLOAD_ERR_EXTENSION,
        ], true)) {
            throw new InvalidArgumentException('Invalid upload error code');
        }
        if ($this->size !== null && $this->size < 0) {
            throw new InvalidArgumentException('Upload size must be zero or greater');
        }
        $this->err = $error;
    }

    /**
     * @param array{
     *   tmp_name?: string,
     *   size?: int|null,
     *   error?: int,
     *   name?: string|null,
     *   type?: string|null
     * } $spec
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    public static function fromSpec(array $spec): self
    {
        $source = $spec['tmp_name'] ?? null;
        $size = $spec['size'] ?? null;
        $error = $spec['error'] ?? null;
        $name = $spec['name'] ?? null;
        $type = $spec['type'] ?? null;

        return new self(
            is_string($source) ? $source : '',
            is_int($size) ? $size : null,
            is_int($error) ? $error : UPLOAD_ERR_NO_FILE,
            is_string($name) ? $name : null,
            is_string($type) ? $type : null,
        );
    }

    /**
     * Convert a native SAPI upload; only PHP-registered temporary paths may be read.
     * @param array{tmp_name?:string,size?:int|null,error?:int,name?:string|null,type?:string|null} $spec
     * @psalm-taint-specialize
     * @throws \InvalidArgumentException
     */
    public static function fromSapiSpec(array $spec): self
    {
        $source = $spec['tmp_name'] ?? '';
        $error = $spec['error'] ?? UPLOAD_ERR_NO_FILE;

        return new self(
            self::verifiedSapiSource($source, $error),
            $spec['size'] ?? null,
            $error,
            $spec['name'] ?? null,
            $spec['type'] ?? null,
        );
    }

    /**
     * PHP's upload registry, not a filename grammar, establishes source ownership.
     * Failed uploads have no readable source. Client names and media types remain untrusted.
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @throws \InvalidArgumentException
     */
    private static function verifiedSapiSource(string $source, int $error): string
    {
        if ($error !== UPLOAD_ERR_OK) {
            return '';
        }
        if (!is_uploaded_file($source)) {
            throw new InvalidArgumentException('Upload source was not registered by PHP.');
        }

        return $source;
    }

    public function getClientFilename(): ?string
    {
        return $this->clientName;
    }

    public function getClientMediaType(): ?string
    {
        return $this->clientType;
    }

    public function getError(): int
    {
        return $this->err;
    }

    public function getSize(): ?int
    {
        if ($this->size !== null) {
            return $this->size;
        }
        if (is_string($this->src) && is_file($this->src)) {
            $size = filesize($this->src);

            return $size === false ? null : $size;
        }

        return $this->src instanceof BodyStream ? $this->src->getSize() : null;
    }

    /**
     * @throws \RuntimeException
     */
    public function getStream(): BodyStream
    {
        $this->assertOkAndNotMoved();

        if (is_string($this->src)) {
            $handle = fopen($this->src, 'rb');
            if (!is_resource($handle)) {
                throw new RuntimeException("Cannot open uploaded file: {$this->src}");
            }
            $this->src = new Stream($handle);
        }

        return $this->src;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function moveTo(string $targetPath): void
    {
        $this->assertOkAndNotMoved();
        $this->assertTarget($targetPath);

        if (is_string($this->src)) {
            $this->movePathTo($this->src, $targetPath);
        } else {
            $this->copyStreamTo($targetPath);
        }

        $this->moved = true;
    }

    /** @param callable():bool $operation */
    private static function attemptFilesystemOperation(callable $operation): bool
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertOkAndNotMoved(): void
    {
        if ($this->err !== UPLOAD_ERR_OK) {
            throw new RuntimeException('File was not uploaded successfully');
        }
        if ($this->moved) {
            throw new RuntimeException('Uploaded file has been moved');
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function assertTarget(string $path): void
    {
        if ($path === '') {
            throw new InvalidArgumentException('Target path must be non-empty');
        }
        if (str_contains($path, "\0") || str_starts_with($path, '//') || str_starts_with($path, '\\\\') || preg_match('~^[a-z][a-z0-9.+-]*://~i', $path) === 1) {
            throw new InvalidArgumentException('Upload target must be a local filesystem path.');
        }

        $directory = dirname($path);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException("Upload target directory must exist and be writable: {$directory}");
        }
    }

    /** @phpstan-impure */
    private function atEnd(BodyStream $stream): bool
    {
        return $stream->eof();
    }

    /**
     * @throws \RuntimeException
     */
    private function copyStreamContents(BodyStream $source, string $temporaryPath, string $targetPath): void
    {
        $out = fopen($temporaryPath, 'wb');
        if (!is_resource($out)) {
            throw new RuntimeException("Cannot write to temporary upload target for {$targetPath}");
        }

        try {
            while (!$this->atEnd($source)) {
                $chunk = $source->read(65_536);
                if ($chunk === '') {
                    if ($this->atEnd($source)) {
                        break;
                    }

                    throw new RuntimeException('Uploaded stream made no progress before EOF.');
                }

                $this->writeStreamChunk($out, $chunk, $targetPath);
            }
        } finally {
            fclose($out);
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function copyStreamTo(string $targetPath): void
    {
        $source = $this->src;
        if (!$source instanceof BodyStream) {
            throw new RuntimeException('Uploaded stream is unavailable.');
        }
        if ($source->isSeekable()) {
            $source->rewind();
        }

        $temporaryPath = tempnam(dirname($targetPath), '.webrick-upload-');
        if (!is_string($temporaryPath)) {
            throw new RuntimeException("Cannot create temporary upload target for {$targetPath}");
        }

        $published = false;

        try {
            $this->copyStreamContents($source, $temporaryPath, $targetPath);
            if (!self::attemptFilesystemOperation(
                static fn(): bool => rename($temporaryPath, $targetPath),
            )) {
                throw new RuntimeException("Failed to publish uploaded file to {$targetPath}");
            }

            $published = true;
        } finally {
            if (!$published && is_file($temporaryPath)) {
                self::attemptFilesystemOperation(static fn(): bool => unlink($temporaryPath));
            }
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function movePathTo(string $sourcePath, string $targetPath): void
    {
        if (is_uploaded_file($sourcePath)) {
            if (!move_uploaded_file($sourcePath, $targetPath)) {
                throw new RuntimeException("Failed to move uploaded file to {$targetPath}");
            }

            return;
        }

        if (self::attemptFilesystemOperation(static fn(): bool => rename($sourcePath, $targetPath))) {
            return;
        }

        // A fallback copy must never truncate or delete a pre-existing target.
        // Publish a complete copy atomically from a temporary file in the same directory.
        $temporaryPath = tempnam(dirname($targetPath), '.webrick-upload-');
        if (!is_string($temporaryPath)) {
            throw new RuntimeException("Cannot create temporary upload target for {$targetPath}");
        }

        $published = false;

        try {
            if (!self::attemptFilesystemOperation(static fn(): bool => copy($sourcePath, $temporaryPath))) {
                throw new RuntimeException("Failed to copy uploaded file to {$targetPath}");
            }

            if (!self::attemptFilesystemOperation(static fn(): bool => rename($temporaryPath, $targetPath))) {
                throw new RuntimeException("Failed to publish uploaded file to {$targetPath}");
            }
            $published = true;
        } finally {
            if (!$published && is_file($temporaryPath)) {
                self::attemptFilesystemOperation(static fn(): bool => unlink($temporaryPath));
            }
        }

        // After publication, preserve the valid target even if source cleanup fails.
        if (!self::attemptFilesystemOperation(static fn(): bool => unlink($sourcePath))) {
            throw new RuntimeException("Failed to remove uploaded source after copying to {$targetPath}");
        }
    }

    /**
     * @param resource $out
     * @throws \RuntimeException
     */
    private function writeStreamChunk($out, string $chunk, string $targetPath): void
    {
        $offset = 0;
        $length = strlen($chunk);
        while ($offset < $length) {
            $written = fwrite($out, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException("Failed to write uploaded file to {$targetPath}");
            }
            $offset += $written;
        }
    }
}
