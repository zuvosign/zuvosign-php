<?php

declare(strict_types=1);

namespace ZuvoSign;

use Psr\Http\Message\StreamInterface;
use ZuvoSign\Exception\ConfigurationException;

/**
 * A downloaded file: its stream, the file name the API gave and its content type.
 *
 *     $file = $client->envelopes->download('env_...', ['file' => 'signed']);
 *     $file->saveTo('signed.pdf');
 */
final class Download
{
    public function __construct(
        private readonly StreamInterface $stream,
        private readonly string $fileName = 'download',
        private readonly string $contentType = 'application/octet-stream',
    ) {
    }

    public function getStream(): StreamInterface
    {
        return $this->stream;
    }

    /** The name from the answer's Content-Disposition (its base name only), or "download". */
    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function getContentType(): string
    {
        return $this->contentType;
    }

    /** The whole file as a string. For large files prefer saveTo() or getStream(). */
    public function getContents(): string
    {
        if ($this->stream->isSeekable()) {
            $this->stream->rewind();
        }
        return $this->stream->getContents();
    }

    /**
     * Writes the file and gives back the path written. A path that is a folder gets the API's file name. Refuses
     * to replace a file unless $overwrite is true.
     */
    public function saveTo(string $path, bool $overwrite = false): string
    {
        $target = \is_dir($path) ? \rtrim($path, '/\\') . \DIRECTORY_SEPARATOR . $this->fileName : $path;
        if (!$overwrite && \file_exists($target)) {
            throw new ConfigurationException("$target already exists. Pass overwrite: true to replace it.", errorCode: 'file_exists');
        }
        // x refuses a file that appeared in the meantime; w replaces.
        $out = @\fopen($target, $overwrite ? 'wb' : 'xb');
        if ($out === false) {
            if (!$overwrite && \is_file($target)) {
                throw new ConfigurationException("$target already exists. Pass overwrite: true to replace it.", errorCode: 'file_exists');
            }
            throw new ConfigurationException("Cannot write $target.", errorCode: 'file_not_written');
        }
        try {
            if ($this->stream->isSeekable()) {
                $this->stream->rewind();
            }
            $empty = 0;
            while (true) {
                $chunk = $this->stream->read(1048576);
                if ($chunk === '') {
                    if ($this->stream->eof() || ++$empty > 1000) {
                        break;
                    }
                    continue;
                }
                $empty = 0;
                if (\fwrite($out, $chunk) !== \strlen($chunk)) {
                    throw new ConfigurationException("Cannot write $target.", errorCode: 'file_not_written');
                }
            }
        } finally {
            \fclose($out);
        }
        return $target;
    }

    /**
     * The base name of the filename in a Content-Disposition header, or null.
     *
     * @internal
     */
    public static function fileNameOf(?string $disposition): ?string
    {
        if ($disposition === null || $disposition === '') {
            return null;
        }
        foreach (\explode(';', $disposition) as $part) {
            $kv = \explode('=', \trim($part), 2);
            if (\count($kv) === 2 && \strtolower(\trim($kv[0])) === 'filename' && $kv[1] !== '') {
                $v = \trim(\trim($kv[1]), '"');
                $v = \str_replace('\\', '/', $v);
                $name = \basename($v);
                return $name !== '' && $name !== '.' && $name !== '..' ? $name : null;
            }
        }
        return null;
    }
}
