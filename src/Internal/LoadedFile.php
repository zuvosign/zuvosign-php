<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

use Psr\Http\Message\StreamInterface;

/**
 * One file ready to send: its name, its stream (never read before sending) and its size.
 *
 * @internal
 */
final class LoadedFile
{
    public function __construct(
        public readonly string $name,
        public readonly StreamInterface $stream,
        public readonly int $size,
        public readonly bool $owned,
    ) {
    }

    public function contentType(): string
    {
        return Files::TYPES[\strtolower(\pathinfo($this->name, \PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}
