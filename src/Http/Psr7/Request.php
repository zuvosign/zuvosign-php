<?php

declare(strict_types=1);

namespace ZuvoSign\Http\Psr7;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * A small PSR-7 request.
 *
 * @internal
 */
final class Request implements RequestInterface
{
    use MessageTrait;

    private string $method;
    private UriInterface $uri;
    private ?string $target = null;

    /** @param array<string, string|list<string>> $headers */
    public function __construct(string $method, UriInterface|string $uri, array $headers = [])
    {
        $this->method = $method;
        $this->uri = \is_string($uri) ? new Uri($uri) : $uri;
        $this->setHeaders($headers);
        if (!$this->hasHeader('Host') && $this->uri->getHost() !== '') {
            $this->setHostFromUri();
        }
    }

    public function getRequestTarget(): string
    {
        if ($this->target !== null) {
            return $this->target;
        }
        $t = $this->uri->getPath();
        if ($t === '') {
            $t = '/';
        }
        if ($this->uri->getQuery() !== '') {
            $t .= '?' . $this->uri->getQuery();
        }
        return $t;
    }

    public function withRequestTarget(string $requestTarget): RequestInterface
    {
        $c = clone $this;
        $c->target = $requestTarget;
        return $c;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): RequestInterface
    {
        $c = clone $this;
        $c->method = $method;
        return $c;
    }

    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface
    {
        $c = clone $this;
        $c->uri = $uri;
        if (!$preserveHost || !$c->hasHeader('Host')) {
            if ($uri->getHost() !== '') {
                $c->setHostFromUri();
            }
        }
        return $c;
    }

    private function setHostFromUri(): void
    {
        $host = $this->uri->getHost();
        if ($this->uri->getPort() !== null) {
            $host .= ':' . $this->uri->getPort();
        }
        foreach ($this->names as $lower => $name) {
            if ($lower === 'host') {
                unset($this->headers[$name], $this->names[$lower]);
            }
        }
        // Host goes first, as RFC 9110 advises.
        $this->names = ['host' => 'Host'] + $this->names;
        $this->headers = ['Host' => [$host]] + $this->headers;
    }
}
