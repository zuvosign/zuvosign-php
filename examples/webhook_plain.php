<?php

/**
 * Receive ZuvoSign webhooks with plain PHP and trust only signed requests.
 *
 *     export ZUVOSIGN_WEBHOOK_SECRET=whsec_...
 *     php -S 127.0.0.1:8000 examples/webhook_plain.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZuvoSign\Exception\SignatureVerificationException;
use ZuvoSign\Model\EnvelopeCompletedEvent;
use ZuvoSign\Model\EnvelopeDeclinedEvent;
use ZuvoSign\Webhooks;

$secret = (string) getenv('ZUVOSIGN_WEBHOOK_SECRET');
$rawBody = (string) file_get_contents('php://input'); // the raw body, exactly as received
$header = $_SERVER['HTTP_ZUVOSIGN_SIGNATURE'] ?? null;

try {
    $event = Webhooks::verify($rawBody, is_string($header) ? $header : null, $secret);
} catch (SignatureVerificationException $e) {
    http_response_code(400);
    exit;
}

// The same event can arrive more than once: in a real app, skip an id you have already handled.
if ($event instanceof EnvelopeCompletedEvent) {
    error_log("{$event->data->envelope->id} is signed by everyone: download the signed file now.");
} elseif ($event instanceof EnvelopeDeclinedEvent) {
    error_log("{$event->data->envelope->id} was declined.");
}

http_response_code(204);
