<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Support;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A PSR-18 client whose answers come from a closure, to test network errors, timeouts and a caller's own client.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];
    /** @var list<string> the body of each request, read as it was sent */
    public array $bodies = [];

    /** @param \Closure(RequestInterface, int): ResponseInterface $handler */
    public function __construct(private readonly \Closure $handler)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[] = (string) $request->getBody();
        return ($this->handler)($request, \count($this->requests));
    }
}
