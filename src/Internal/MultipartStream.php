<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

use Psr\Http\Message\StreamInterface;
use ZuvoSign\Http\Psr7\Stream;

/**
 * A multipart/form-data body read from its parts as it is sent: the JSON in a part named "data", each file in a part
 * named "file". The files are never copied into the body.
 *
 * @internal
 */
final class MultipartStream implements StreamInterface
{
    /** @var list<StreamInterface> */
    private array $parts = [];
    /** @var list<StreamInterface> the text parts this body made (file streams belong to their caller) */
    private array $own = [];
    private int $index = 0;
    private int $position = 0;
    private int $size = 0;
    public readonly string $boundary;

    /** @param list<LoadedFile> $files */
    public function __construct(?string $dataJson, array $files, ?string $boundary = null)
    {
        $this->boundary = $boundary ?? 'zuvosign-' . \bin2hex(\random_bytes(16));
        $b = $this->boundary;
        if ($dataJson !== null) {
            $this->text("--$b\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n" . $dataJson . "\r\n");
        }
        foreach ($files as $f) {
            $this->text(
                "--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"" . Files::safeName($f->name) . "\"\r\n"
                . 'Content-Type: ' . $f->contentType() . "\r\n\r\n",
            );
            $this->parts[] = $f->stream;
            $this->size += $f->size;
            $this->text("\r\n");
        }
        $this->text("--$b--\r\n");
    }

    public function contentType(): string
    {
        return 'multipart/form-data; boundary=' . $this->boundary;
    }

    private function text(string $s): void
    {
        $part = Stream::fromString($s);
        $this->parts[] = $part;
        $this->own[] = $part;
        $this->size += \strlen($s);
    }

    public function __toString(): string
    {
        try {
            $this->rewind();
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    /** Closes the parts this body made. The file streams are closed by whoever opened them. */
    public function close(): void
    {
        foreach ($this->own as $p) {
            $p->close();
        }
        $this->own = [];
        $this->parts = [];
    }

    public function detach()
    {
        $this->close();
        return null;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->index >= \count($this->parts);
    }

    public function isSeekable(): bool
    {
        foreach ($this->parts as $p) {
            if (!$p->isSeekable()) {
                return false;
            }
        }
        return true;
    }

    /** Only back to the start: a retry sends the whole body again. */
    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        if ($offset !== 0 || $whence !== \SEEK_SET) {
            throw new \RuntimeException('A multipart body can only be rewound to its start.');
        }
        foreach ($this->parts as $p) {
            $p->rewind();
        }
        $this->index = 0;
        $this->position = 0;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('A multipart body cannot be written to.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $out = '';
        while ($length > 0 && $this->index < \count($this->parts)) {
            $part = $this->parts[$this->index];
            $chunk = $part->eof() ? '' : $part->read($length);
            if ($chunk === '') {
                if ($part->eof()) {
                    $this->index++;
                    continue;
                }
                break;
            }
            $out .= $chunk;
            $length -= \strlen($chunk);
        }
        $this->position += \strlen($out);
        return $out;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $chunk = $this->read(65536);
            if ($chunk === '' && !$this->eof()) {
                break;
            }
            $out .= $chunk;
        }
        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
