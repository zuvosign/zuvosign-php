<?php

declare(strict_types=1);

namespace ZuvoSign\Http;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

/**
 * The built-in client got no answer: the network, DNS, a refused or reset connection, or no data in time.
 */
final class NetworkException extends \RuntimeException implements NetworkExceptionInterface
{
    public function __construct(
        string $message,
        private readonly RequestInterface $request,
        private readonly bool $timeout = false,
        int $code = 0,
    ) {
        parent::__construct($message, $code);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }

    /** True when the time ran out (no connection, or no data, within the timeout). */
    public function isTimeout(): bool
    {
        return $this->timeout;
    }
}
