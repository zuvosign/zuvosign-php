<?php

declare(strict_types=1);

namespace ZuvoSign\Http\Psr7;

use Psr\Http\Message\StreamInterface;

/**
 * A PSR-7 stream over a PHP stream resource. Part of the small built-in HTTP stack used when the application has
 * no PSR-7 implementation of its own.
 *
 * @internal
 */
final class Stream implements StreamInterface
{
    /** @var resource|null */
    private $resource;
    private ?int $size;
    private bool $seekable;
    private bool $readable;
    private bool $writable;
    private ?string $uri;

    /** @param resource $resource */
    public function __construct($resource, ?int $size = null)
    {
        if (!\is_resource($resource) || \get_resource_type($resource) !== 'stream') {
            throw new \InvalidArgumentException('A stream needs a PHP stream resource.');
        }
        $this->resource = $resource;
        $this->size = $size;
        $meta = \stream_get_meta_data($resource);
        $this->seekable = $meta['seekable'];
        $mode = $meta['mode'];
        $this->readable = \strpbrk($mode, 'r+') !== false;
        $this->writable = \strpbrk($mode, 'waxc+') !== false;
        $this->uri = $meta['uri'] ?? null;
    }

    public static function fromString(string $content = ''): self
    {
        $r = \fopen('php://temp', 'r+b');
        if ($r === false) {
            throw new \RuntimeException('Cannot open a temporary stream.');
        }
        if ($content !== '') {
            \fwrite($r, $content);
            \rewind($r);
        }
        return new self($r);
    }

    public function __toString(): string
    {
        try {
            if ($this->seekable) {
                $this->rewind();
            }
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        if ($this->resource !== null) {
            $r = $this->detach();
            if (\is_resource($r)) {
                \fclose($r);
            }
        }
    }

    public function detach()
    {
        $r = $this->resource;
        $this->resource = null;
        $this->size = null;
        $this->uri = null;
        $this->seekable = $this->readable = $this->writable = false;
        return $r;
    }

    public function getSize(): ?int
    {
        if ($this->size !== null) {
            return $this->size;
        }
        if ($this->resource === null) {
            return null;
        }
        if ($this->uri !== null) {
            \clearstatcache(true, $this->uri);
        }
        $stats = \fstat($this->resource);
        if (\is_array($stats) && isset($stats['size']) && ($stats['mode'] & 0170000) === 0100000) {
            return $this->size = $stats['size'];
        }
        if (\is_array($stats) && isset($stats['size']) && $this->uri !== null && \str_starts_with($this->uri, 'php://')) {
            return $stats['size'];
        }
        return null;
    }

    public function tell(): int
    {
        $r = $this->open();
        $pos = \ftell($r);
        if ($pos === false) {
            throw new \RuntimeException('Cannot tell the position of the stream.');
        }
        return $pos;
    }

    public function eof(): bool
    {
        return $this->resource === null || \feof($this->resource);
    }

    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        $r = $this->open();
        if (!$this->seekable || \fseek($r, $offset, $whence) === -1) {
            throw new \RuntimeException('Cannot seek in the stream.');
        }
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return $this->writable;
    }

    public function write(string $string): int
    {
        $r = $this->open();
        if (!$this->writable) {
            throw new \RuntimeException('The stream is not writable.');
        }
        $this->size = null;
        $n = \fwrite($r, $string);
        if ($n === false) {
            throw new \RuntimeException('Cannot write to the stream.');
        }
        return $n;
    }

    public function isReadable(): bool
    {
        return $this->readable;
    }

    public function read(int $length): string
    {
        $r = $this->open();
        if (!$this->readable) {
            throw new \RuntimeException('The stream is not readable.');
        }
        if ($length < 1) {
            return '';
        }
        $s = \fread($r, $length);
        if ($s === false) {
            throw new \RuntimeException('Cannot read from the stream.');
        }
        return $s;
    }

    public function getContents(): string
    {
        $r = $this->open();
        if (!$this->readable) {
            throw new \RuntimeException('The stream is not readable.');
        }
        $s = \stream_get_contents($r);
        if ($s === false) {
            throw new \RuntimeException('Cannot read from the stream.');
        }
        return $s;
    }

    public function getMetadata(?string $key = null)
    {
        if ($this->resource === null) {
            return $key === null ? [] : null;
        }
        $meta = \stream_get_meta_data($this->resource);
        return $key === null ? $meta : ($meta[$key] ?? null);
    }

    /** @return resource */
    private function open()
    {
        if ($this->resource === null) {
            throw new \RuntimeException('The stream is closed or detached.');
        }
        return $this->resource;
    }
}
