<?php

/**
 * Checks one recorded webhook request with this library, for the ZuvoSign repository's API test:
 *
 *     php tests/bin/verify-webhook.php <body file> <signature header> <secret file>
 *
 * Prints {"ok":true,"type":"...","class":"..."} or {"ok":false,"code":"..."}; exits 0 either way, 2 on bad use.
 */

declare(strict_types=1);

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

use ZuvoSign\Exception\SignatureVerificationException;
use ZuvoSign\Webhooks;

/** @var list<string> $args */
$args = $_SERVER['argv'] ?? [];
if (\count($args) !== 4) {
    \fwrite(\STDERR, "usage: verify-webhook.php <body file> <signature header> <secret file>\n");
    exit(2);
}
$body = (string) \file_get_contents($args[1]);
$secret = \trim((string) \file_get_contents($args[3]));
try {
    $event = Webhooks::verify($body, $args[2], $secret);
    echo \json_encode(['ok' => true, 'type' => $event->getType(), 'class' => $event::class]), "\n";
} catch (SignatureVerificationException $e) {
    echo \json_encode(['ok' => false, 'code' => $e->errorCode]), "\n";
}
