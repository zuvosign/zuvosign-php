<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

use ZuvoSign\Exception\ApiException;
use ZuvoSign\Exception\AuthenticationException;
use ZuvoSign\Exception\IdempotencyException;
use ZuvoSign\Exception\InvalidRequestException;
use ZuvoSign\Exception\PermissionDeniedException;
use ZuvoSign\Exception\PlanLimitException;
use ZuvoSign\Exception\RateLimitException;
use ZuvoSign\Exception\ServerException;

/**
 * Turns an error answer into the right exception, with the same rules as the other ZuvoSign libraries.
 *
 * @internal
 */
final class Errors
{
    public const EVENTS_FEED_OFF = 'The events feed is not open for your account yet. Webhooks still deliver every event. '
        . 'Write to ZuvoSign to have the feed opened.';

    /** @var array<string, class-string<ApiException>> */
    private const BY_TYPE = [
        'invalid_request_error' => InvalidRequestException::class,
        'authentication_error' => AuthenticationException::class,
        'permission_error' => PermissionDeniedException::class,
        'plan_limit_error' => PlanLimitException::class,
        'rate_limit_error' => RateLimitException::class,
        'idempotency_error' => IdempotencyException::class,
    ];

    /** @var array<int, string> */
    private const TYPE_BY_STATUS = [
        400 => 'invalid_request_error',
        401 => 'authentication_error',
        402 => 'plan_limit_error',
        403 => 'permission_error',
        404 => 'invalid_request_error',
        409 => 'invalid_request_error',
        413 => 'invalid_request_error',
        415 => 'invalid_request_error',
        422 => 'invalid_request_error',
        429 => 'rate_limit_error',
    ];

    /** @return class-string<ApiException> */
    public static function classFor(int $status, ?string $type, ?string $code): string
    {
        if ($status === 402) {
            return PlanLimitException::class;
        }
        if ($code !== null && \str_starts_with($code, 'idempotency_')) {
            return IdempotencyException::class;
        }
        if ($type !== null && isset(self::BY_TYPE[$type])) {
            return self::BY_TYPE[$type];
        }
        if ($status >= 500) {
            return ServerException::class;
        }
        if (isset(self::TYPE_BY_STATUS[$status])) {
            return self::BY_TYPE[self::TYPE_BY_STATUS[$status]];
        }
        if ($status >= 400) {
            return InvalidRequestException::class;
        }
        return ApiException::class;
    }

    /**
     * One exception from an answer: the API's error shape when it is there, else a plain error with code
     * http_<status>.
     *
     * @param array<string, string> $headers names in lower case
     */
    public static function fromResponse(int $status, string $content, array $headers, ?float $retryAfter): ApiException
    {
        $body = null;
        if ($content !== '') {
            try {
                $body = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $body = null;
            }
        }
        $err = \is_array($body) && isset($body['error']) && \is_array($body['error']) ? $body['error'] : null;
        $requestId = null;
        $docUrl = null;
        $param = null;
        if ($err !== null && \is_string($err['code'] ?? null) && \is_string($err['message'] ?? null)) {
            $code = $err['code'];
            $type = \is_string($err['type'] ?? null) ? $err['type'] : null;
            $message = $err['message'];
            $param = \is_string($err['param'] ?? null) ? $err['param'] : null;
            $requestId = \is_string($err['request_id'] ?? null) ? $err['request_id'] : null;
            $docUrl = \is_string($err['doc_url'] ?? null) ? $err['doc_url'] : null;
        } else {
            $code = 'http_' . $status;
            $type = self::TYPE_BY_STATUS[$status] ?? 'api_error';
            $kind = \trim(\explode(';', $headers['content-type'] ?? '')[0]);
            $message = "The API answered with HTTP $status and a body that is not its error shape (" . ($kind !== '' ? $kind : 'no content type') . ').';
            if ($body === null && $content !== '') {
                $body = self::text($content);
            }
        }
        $requestId ??= $headers['request-id'] ?? null;
        $class = self::classFor($status, $type, $code);
        return new $class("[$status] $message", $status, $type, $code, $param, $requestId, $docUrl, $retryAfter, $body, $headers);
    }

    /**
     * While the events feed is not open for an account the API answers 404 as if the path did not exist. That bare
     * 404 becomes an InvalidRequestException with the code events_feed_off and a message that says what it means.
     */
    public static function eventsFeed(ApiException $e): ApiException
    {
        if ($e->status === 404 && \in_array($e->errorCode, ['not_found', 'resource_missing', 'route_not_found'], true)) {
            return new InvalidRequestException(
                '[404] ' . self::EVENTS_FEED_OFF,
                404,
                'invalid_request_error',
                'events_feed_off',
                null,
                $e->requestId,
                $e->docUrl,
                null,
                $e->body,
                $e->headers,
                $e,
            );
        }
        return $e;
    }

    /** The first 2000 characters of a body, as valid UTF-8 (a bad byte becomes U+FFFD). */
    public static function text(string $content): string
    {
        $s = \substr($content, 0, 8000);
        if (\preg_match('//u', $s) !== 1) {
            $s = \htmlspecialchars_decode(\htmlspecialchars($s, \ENT_SUBSTITUTE | \ENT_NOQUOTES, 'UTF-8'), \ENT_NOQUOTES);
        }
        return \preg_match('/^.{0,2000}/us', $s, $m) === 1 ? $m[0] : '';
    }
}
