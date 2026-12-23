<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use ZuvoSign\Exception\ConfigurationException;
use ZuvoSign\Http\Psr7\Stream;

/**
 * Files given to the library: a path, an SplFileInfo, a PSR-7 stream, a stream resource, or
 * ['name' => ..., 'contents' => ...] where contents is the bytes as a string, a stream, a resource or an SplFileInfo.
 *
 * A file is checked against the limits before anything is sent, from its size alone when the size is known. A stream
 * that cannot seek, or whose size is unknown, is copied once into a temporary stream (in memory up to 2 MB, then a
 * temporary file), so a retry can send it again.
 *
 * @internal
 */
final class Files
{
    public const MAX_FILE_BYTES = 50 * 1024 * 1024;
    public const MAX_FILES = 10;
    public const DEFAULT_NAME = 'document.pdf';

    public const TYPES = [
        'pdf' => 'application/pdf',
        'p7m' => 'application/pkcs7-mime',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ];

    public function __construct(private readonly StreamFactoryInterface $streams)
    {
    }

    /**
     * One file alone, or a list of files.
     *
     * @return list<LoadedFile>
     */
    public function loadAll(mixed $files): array
    {
        if ($files === null) {
            return [];
        }
        $items = \is_array($files) && \array_is_list($files) ? $files : [$files];
        if (\count($items) > self::MAX_FILES) {
            throw new ConfigurationException(
                'At most ' . self::MAX_FILES . ' files go in one request; ' . \count($items) . ' were given.',
                errorCode: 'too_many_files',
                param: 'file',
            );
        }
        $out = [];
        try {
            foreach ($items as $item) {
                $out[] = $this->load($item);
            }
        } catch (\Throwable $e) {
            self::close($out);
            throw $e;
        }
        return $out;
    }

    /** @param list<LoadedFile> $files */
    public static function close(array $files): void
    {
        foreach ($files as $f) {
            if ($f->owned) {
                $f->stream->close();
            }
        }
    }

    public function load(mixed $value, ?string $name = null): LoadedFile
    {
        if (\is_string($value)) {
            return $this->fromPath($value, $name);
        }
        if ($value instanceof \SplFileInfo) {
            return $this->fromPath($value->getPathname(), $name ?? $value->getFilename());
        }
        if ($value instanceof StreamInterface) {
            return $this->fromStream($value, $name ?? self::nameOfUri($value->getMetadata('uri')), false);
        }
        if (\is_resource($value)) {
            if (\get_resource_type($value) !== 'stream') {
                throw new ConfigurationException('A resource given as a file must be a stream (from fopen).', errorCode: 'invalid_file');
            }
            $meta = \stream_get_meta_data($value);
            return $this->fromStream(new Stream($value), $name ?? self::nameOfUri($meta['uri'] ?? null), false);
        }
        if (\is_array($value) && \array_key_exists('contents', $value)) {
            $given = $value['name'] ?? null;
            if ($given !== null && !\is_string($given)) {
                throw new ConfigurationException("A file's name is text.", errorCode: 'invalid_file');
            }
            $given = $given === '' ? null : $given;
            $contents = $value['contents'];
            if (\is_string($contents)) {
                $final = $given ?? self::DEFAULT_NAME;
                self::checkSize(\strlen($contents), $final);
                return new LoadedFile($final, $this->streams->createStream($contents), \strlen($contents), true);
            }
            if (\is_array($contents)) {
                throw new ConfigurationException('A file\'s contents are bytes, a stream, a resource or an SplFileInfo.', errorCode: 'invalid_file');
            }
            return $this->load($contents, $given);
        }
        throw new ConfigurationException(
            "A file must be a path, an SplFileInfo, a stream, a resource, or ['name' => ..., 'contents' => ...].",
            errorCode: 'invalid_file',
        );
    }

    private function fromPath(string $path, ?string $name): LoadedFile
    {
        if ($path === '' || \str_contains($path, "\0") || !\is_file($path)) {
            $shown = \preg_match('//u', $path) === 1 && \strlen($path) <= 300 ? $path : '(text that is not a path)';
            throw new ConfigurationException(
                "No file at '$shown'. To send bytes, pass ['name' => 'file.pdf', 'contents' => \$bytes].",
                errorCode: 'invalid_file',
            );
        }
        $final = $name ?? (\basename($path) !== '' ? \basename($path) : self::DEFAULT_NAME);
        $size = \filesize($path);
        if ($size === false) {
            throw new ConfigurationException("Cannot read the size of '$path'.", errorCode: 'invalid_file');
        }
        self::checkSize($size, $final);
        try {
            $stream = $this->streams->createStreamFromFile($path, 'rb');
        } catch (\Throwable $e) {
            throw new ConfigurationException("Cannot open '$path' for reading.", errorCode: 'invalid_file', previous: $e);
        }
        return new LoadedFile($final, $stream, $size, true);
    }

    private function fromStream(StreamInterface $stream, ?string $name, bool $owned): LoadedFile
    {
        $final = $name ?? self::DEFAULT_NAME;
        if (!$stream->isReadable()) {
            throw new ConfigurationException("$final cannot be read: open it for reading (mode rb).", errorCode: 'invalid_file');
        }
        $size = $stream->getSize();
        if ($size !== null) {
            self::checkSize($size, $final);
        }
        if ($size !== null && $stream->isSeekable()) {
            return new LoadedFile($final, $stream, $size, $owned);
        }
        // One copy, counted as it goes, so a stream without a size cannot grow past the limit.
        $tmp = \fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($tmp === false) {
            throw new ConfigurationException('Cannot open a temporary stream for the file.', errorCode: 'invalid_file');
        }
        $copied = 0;
        $empty = 0;
        while (true) {
            $chunk = $stream->read(65536);
            if ($chunk === '') {
                if ($stream->eof() || ++$empty > 1000) {
                    break;
                }
                continue;
            }
            $empty = 0;
            $copied += \strlen($chunk);
            if ($copied > self::MAX_FILE_BYTES) {
                \fclose($tmp);
                self::checkSize($copied, $final);
            }
            \fwrite($tmp, $chunk);
        }
        \rewind($tmp);
        return new LoadedFile($final, new Stream($tmp, $copied), $copied, true);
    }

    private static function nameOfUri(mixed $uri): ?string
    {
        if (!\is_string($uri) || $uri === '' || \str_starts_with($uri, 'php://') || \str_starts_with($uri, 'data:')) {
            return null;
        }
        if (\str_contains($uri, '://') && !\str_starts_with($uri, 'file://')) {
            return null;
        }
        $base = \basename($uri);
        return $base !== '' ? $base : null;
    }

    public static function checkSize(int $size, string $name): void
    {
        if ($size > self::MAX_FILE_BYTES) {
            throw new ConfigurationException(
                \sprintf('%s is %.1f MB; the API takes files of at most 50 MB.', $name, $size / 1024 / 1024),
                errorCode: 'file_too_large',
                param: 'file',
            );
        }
    }

    /** The file name as it goes in the multipart header: no quote, line break or backslash. */
    public static function safeName(string $name): string
    {
        $s = \str_replace(['"', "\r", "\n", '\\'], '', $name);
        return $s !== '' ? $s : self::DEFAULT_NAME;
    }
}
