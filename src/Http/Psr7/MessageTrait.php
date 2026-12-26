<?php

declare(strict_types=1);

namespace ZuvoSign\Http\Psr7;

use Psr\Http\Message\StreamInterface;

/**
 * Headers, protocol version and body for the built-in request and response.
 *
 * @internal
 */
trait MessageTrait
{
    /** @var array<string, list<string>> */
    private array $headers = [];
    /** @var array<string, string> lower case name => name as given */
    private array $names = [];
    private string $protocol = '1.1';
    private ?StreamInterface $body = null;

    public function getProtocolVersion(): string
    {
        return $this->protocol;
    }

    public function withProtocolVersion(string $version): static
    {
        $c = clone $this;
        $c->protocol = $version;
        return $c;
    }

    /** @return array<string, list<string>> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->names[\strtolower($name)]);
    }

    /** @return list<string> */
    public function getHeader(string $name): array
    {
        $n = $this->names[\strtolower($name)] ?? null;
        return $n === null ? [] : $this->headers[$n];
    }

    public function getHeaderLine(string $name): string
    {
        return \implode(', ', $this->getHeader($name));
    }

    public function withHeader(string $name, $value): static
    {
        $values = self::headerValues($name, $value);
        $c = clone $this;
        $lower = \strtolower($name);
        if (isset($c->names[$lower])) {
            unset($c->headers[$c->names[$lower]]);
        }
        $c->names[$lower] = $name;
        $c->headers[$name] = $values;
        return $c;
    }

    public function withAddedHeader(string $name, $value): static
    {
        $values = self::headerValues($name, $value);
        $lower = \strtolower($name);
        if (!isset($this->names[$lower])) {
            return $this->withHeader($name, $values);
        }
        $c = clone $this;
        $n = $c->names[$lower];
        $c->headers[$n] = \array_merge($c->headers[$n], $values);
        return $c;
    }

    public function withoutHeader(string $name): static
    {
        $lower = \strtolower($name);
        if (!isset($this->names[$lower])) {
            return $this;
        }
        $c = clone $this;
        unset($c->headers[$c->names[$lower]], $c->names[$lower]);
        return $c;
    }

    public function getBody(): StreamInterface
    {
        return $this->body ??= Stream::fromString('');
    }

    public function withBody(StreamInterface $body): static
    {
        $c = clone $this;
        $c->body = $body;
        return $c;
    }

    /** @param array<string, string|list<string>> $headers */
    private function setHeaders(array $headers): void
    {
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $values = self::headerValues($name, $value);
            $lower = \strtolower($name);
            if (isset($this->names[$lower])) {
                $n = $this->names[$lower];
                $this->headers[$n] = \array_merge($this->headers[$n], $values);
            } else {
                $this->names[$lower] = $name;
                $this->headers[$name] = $values;
            }
        }
    }

    /** @return list<string> */
    private static function headerValues(string $name, mixed $value): array
    {
        if (\preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('A header name is a token.');
        }
        $list = \is_array($value) ? \array_values($value) : [$value];
        if ($list === []) {
            throw new \InvalidArgumentException('A header needs a value.');
        }
        $out = [];
        foreach ($list as $v) {
            if (!\is_string($v) && !\is_int($v) && !\is_float($v)) {
                throw new \InvalidArgumentException('A header value is text.');
            }
            $v = \trim((string) $v, " \t");
            if (\preg_match('/[\r\n\x00]/', $v) === 1) {
                throw new \InvalidArgumentException('A header value has no line breaks.');
            }
            $out[] = $v;
        }
        return $out;
    }
}
