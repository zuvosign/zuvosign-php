<?php

declare(strict_types=1);

namespace ZuvoSign\Http\Psr7;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A small PSR-7 response.
 *
 * @internal
 */
final class Response implements ResponseInterface
{
    use MessageTrait;

    private int $status;
    private string $reason;

    /** @param array<string, string|list<string>> $headers */
    public function __construct(int $status = 200, array $headers = [], ?StreamInterface $body = null, string $reason = '', string $protocol = '1.1')
    {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException('A status is between 100 and 599.');
        }
        $this->status = $status;
        $this->reason = $reason;
        $this->protocol = $protocol;
        $this->body = $body;
        $this->setHeaders($headers);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): ResponseInterface
    {
        if ($code < 100 || $code > 599) {
            throw new \InvalidArgumentException('A status is between 100 and 599.');
        }
        $c = clone $this;
        $c->status = $code;
        $c->reason = $reasonPhrase;
        return $c;
    }

    public function getReasonPhrase(): string
    {
        return $this->reason;
    }
}
