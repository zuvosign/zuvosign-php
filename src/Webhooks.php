<?php

declare(strict_types=1);

namespace ZuvoSign;

use ZuvoSign\Exception\SignatureVerificationException;
use ZuvoSign\Generated\Api;
use ZuvoSign\Model\Event;
use ZuvoSign\Model\WebhookEvent;

/**
 * Checks the ZuvoSign-Signature header of a webhook request before you trust its body.
 *
 *     $event = Webhooks::verify($rawBody, $request->getHeaderLine('ZuvoSign-Signature'), $secret);
 *
 * The header is t=<unix seconds>,v1=<hex HMAC-SHA256 of "t.body" with the endpoint's secret>. While a secret rolls
 * it carries one v1 per secret; any one that matches is enough.
 */
final class Webhooks
{
    public const SIGNATURE_HEADER = 'ZuvoSign-Signature';
    public const DEFAULT_TOLERANCE = 300;

    /**
     * The event, typed by its type, when the header matches the body and is fresh. Throws
     * SignatureVerificationException otherwise.
     *
     * @param string $rawBody the body exactly as received, before any JSON parsing
     * @param string|array<string, string|list<string>>|null $header the header's value, or every header of the request
     * @param string|list<string> $secret one secret (whsec_...), or the old and the new one while you switch
     * @param int $tolerance seconds the signature may be away from now; 0 turns the time check off (not advised)
     * @param int|null $now unix seconds, for tests
     */
    public static function verify(
        string $rawBody,
        string|array|null $header,
        #[\SensitiveParameter] string|array $secret,
        int $tolerance = self::DEFAULT_TOLERANCE,
        ?int $now = null,
    ): WebhookEvent {
        $secrets = \array_values(\array_filter(\is_array($secret) ? $secret : [$secret], static fn ($s) => \is_string($s) && $s !== ''));
        if ($secrets === []) {
            throw new SignatureVerificationException('No webhook secret given (it starts with whsec_).', errorCode: 'missing_secret');
        }
        [$t, $given] = self::parseHeader(\is_array($header) ? self::fromMap($header) : $header);
        $current = $now ?? \time();
        if ($tolerance !== 0 && \abs($current - $t) > $tolerance) {
            throw new SignatureVerificationException(
                'The signature is ' . \abs($current - $t) . " seconds away from now; at most $tolerance is accepted.",
                errorCode: 'signature_too_old',
            );
        }
        $matched = false;
        foreach ($secrets as $s) {
            $want = self::mac($s, $t, $rawBody);
            foreach ($given as $v) {
                // Every comparison runs, in constant time, so timing tells nothing.
                if (\hash_equals($want, $v)) {
                    $matched = true;
                }
            }
        }
        if (!$matched) {
            throw new SignatureVerificationException('No signature in the header matches the body.', errorCode: 'signature_mismatch');
        }
        try {
            $data = \json_decode($rawBody, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new SignatureVerificationException('The signed body is not JSON.', errorCode: 'invalid_body');
        }
        if (!\is_array($data) || ($data !== [] && \array_is_list($data))) {
            throw new SignatureVerificationException('The signed body is not a JSON object.', errorCode: 'invalid_body');
        }
        $type = $data['type'] ?? null;
        $class = \is_string($type) && isset(Api::WEBHOOK_EVENT_CLASSES[$type]) ? Api::WEBHOOK_EVENT_CLASSES[$type] : Event::class;
        return $class::fromArray($data);
    }

    /** A ZuvoSign-Signature header for a body, for your tests. */
    public static function sign(string $body, #[\SensitiveParameter] string $secret, ?int $t = null): string
    {
        $ts = $t ?? \time();
        return "t=$ts,v1=" . self::mac($secret, $ts, $body);
    }

    /**
     * [t, [every v1]] from a ZuvoSign-Signature header.
     *
     * @return array{0: int, 1: list<string>}
     */
    public static function parseHeader(?string $header): array
    {
        if ($header === null || $header === '') {
            throw new SignatureVerificationException('The ZuvoSign-Signature header is missing.', errorCode: 'missing_signature');
        }
        $t = null;
        $v1 = [];
        foreach (\explode(',', $header) as $part) {
            $kv = \explode('=', \trim($part), 2);
            if (\count($kv) !== 2) {
                continue;
            }
            $k = \trim($kv[0]);
            $v = \trim($kv[1]);
            if ($k === 't') {
                if (\preg_match('/^[+-]?\d+$/', $v) !== 1) {
                    throw new SignatureVerificationException("The signature's time is not a number.", errorCode: 'invalid_signature');
                }
                $t = (int) $v;
            } elseif ($k === 'v1' && $v !== '' && \preg_match('/^[\x00-\x7F]+$/', $v) === 1) {
                $v1[] = \strtolower($v);
            }
        }
        if ($t === null || $v1 === []) {
            throw new SignatureVerificationException('The ZuvoSign-Signature header has no t=... or no v1=... part.', errorCode: 'invalid_signature');
        }
        return [$t, $v1];
    }

    /** @param array<string, string|list<string>> $headers */
    private static function fromMap(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (\strtolower((string) $name) === 'zuvosign-signature') {
                if (\is_array($value)) {
                    $value = \implode(',', $value);
                }
                return $value;
            }
        }
        return null;
    }

    private static function mac(string $secret, int $t, string $body): string
    {
        return \hash_hmac('sha256', $t . '.' . $body, $secret);
    }
}
