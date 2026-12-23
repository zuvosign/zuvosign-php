<?php

declare(strict_types=1);

namespace ZuvoSign\Http\Psr7;

use Psr\Http\Message\UriInterface;

/**
 * A small PSR-7 URI.
 *
 * @internal
 */
final class Uri implements UriInterface
{
    private const PORTS = ['http' => 80, 'https' => 443];

    private string $scheme = '';
    private string $userInfo = '';
    private string $host = '';
    private ?int $port = null;
    private string $path = '';
    private string $query = '';
    private string $fragment = '';

    public function __construct(string $uri = '')
    {
        if ($uri === '') {
            return;
        }
        $p = \parse_url($uri);
        if ($p === false) {
            throw new \InvalidArgumentException('Cannot read the URL.');
        }
        $this->scheme = \strtolower($p['scheme'] ?? '');
        $this->userInfo = ($p['user'] ?? '') . (isset($p['pass']) ? ':' . $p['pass'] : '');
        $this->host = \strtolower($p['host'] ?? '');
        $this->port = $this->filterPort($p['port'] ?? null);
        $this->path = $p['path'] ?? '';
        $this->query = $p['query'] ?? '';
        $this->fragment = $p['fragment'] ?? '';
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }
        $a = $this->host;
        if ($this->userInfo !== '') {
            $a = $this->userInfo . '@' . $a;
        }
        if ($this->port !== null) {
            $a .= ':' . $this->port;
        }
        return $a;
    }

    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getFragment(): string
    {
        return $this->fragment;
    }

    public function withScheme(string $scheme): UriInterface
    {
        $c = clone $this;
        $c->scheme = \strtolower($scheme);
        $c->port = $c->filterPort($c->port);
        return $c;
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        $c = clone $this;
        $c->userInfo = $user . ($user !== '' && $password !== null && $password !== '' ? ':' . $password : '');
        return $c;
    }

    public function withHost(string $host): UriInterface
    {
        $c = clone $this;
        $c->host = \strtolower($host);
        return $c;
    }

    public function withPort(?int $port): UriInterface
    {
        if ($port !== null && ($port < 0 || $port > 65535)) {
            throw new \InvalidArgumentException('A port is between 0 and 65535.');
        }
        $c = clone $this;
        $c->port = $c->filterPort($port);
        return $c;
    }

    public function withPath(string $path): UriInterface
    {
        $c = clone $this;
        $c->path = $path;
        return $c;
    }

    public function withQuery(string $query): UriInterface
    {
        $c = clone $this;
        $c->query = \ltrim($query, '?');
        return $c;
    }

    public function withFragment(string $fragment): UriInterface
    {
        $c = clone $this;
        $c->fragment = \ltrim($fragment, '#');
        return $c;
    }

    public function __toString(): string
    {
        $s = '';
        if ($this->scheme !== '') {
            $s .= $this->scheme . ':';
        }
        $authority = $this->getAuthority();
        if ($authority !== '') {
            $s .= '//' . $authority;
        }
        $path = $this->path;
        if ($authority !== '' && $path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        }
        $s .= $path;
        if ($this->query !== '') {
            $s .= '?' . $this->query;
        }
        if ($this->fragment !== '') {
            $s .= '#' . $this->fragment;
        }
        return $s;
    }

    private function filterPort(?int $port): ?int
    {
        if ($port === null) {
            return null;
        }
        return (self::PORTS[$this->scheme] ?? null) === $port ? null : $port;
    }
}
