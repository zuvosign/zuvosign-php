<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The base of every exception from this library.
 *
 *     ZuvoSignException
 *       ApiException                    the API answered with an error
 *         InvalidRequestException       400, 404, 409 (not idempotency), 413, 415, 422
 *         AuthenticationException       401
 *         PermissionDeniedException     403
 *         PlanLimitException            403 for a plan limit, and 402
 *         RateLimitException            429
 *         IdempotencyException          an Idempotency-Key problem
 *         ServerException               5xx
 *       ApiConnectionException          no answer at all
 *         ApiTimeoutException           no answer in time
 *       SignatureVerificationException  a webhook signature did not match
 *       ConfigurationException          a wrong key, base URL or argument, found before any request
 *
 * getCode() is the HTTP status (0 when there was no answer). The API's error code is $errorCode.
 */
class ZuvoSignException extends \RuntimeException
{
    /** @var array<string, string> the answer's headers, names in lower case */
    public readonly array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $type = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $param = null,
        public readonly ?string $requestId = null,
        public readonly ?string $docUrl = null,
        public readonly ?float $retryAfter = null,
        public readonly mixed $body = null,
        array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[\strtolower($k)] = $v;
        }
        $this->headers = $lower;
    }
}
