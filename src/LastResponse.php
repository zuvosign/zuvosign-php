<?php

declare(strict_types=1);

namespace ZuvoSign;

/**
 * The raw answer of the last call: status, headers and request id.
 */
final class LastResponse
{
    /** @var array<string, string> names in lower case; several values joined with ", " */
    public readonly array $headers;
    public readonly ?string $requestId;
    /** True when the API gave back the stored answer of an earlier request with the same Idempotency-Key. */
    public readonly bool $idempotentReplayed;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        array $headers,
        public readonly string $method,
        public readonly string $url,
    ) {
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[\strtolower($k)] = $v;
        }
        $this->headers = $lower;
        $this->requestId = $lower['request-id'] ?? null;
        $this->idempotentReplayed = \strtolower($lower['idempotent-replayed'] ?? '') === 'true';
    }

    /** One header by name, in any case, or null. */
    public function getHeader(string $name): ?string
    {
        return $this->headers[\strtolower($name)] ?? null;
    }
}
