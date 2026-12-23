<?php

/**
 * What the exceptions carry, and the options for retries.
 *
 *     export ZUVOSIGN_API_KEY=zs_test_...
 *     php examples/errors_and_retries.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZuvoSign\Exception\ApiConnectionException;
use ZuvoSign\Exception\InvalidRequestException;
use ZuvoSign\Exception\RateLimitException;
use ZuvoSign\ZuvoSign;

// Up to 5 tries after the first, 30 seconds per try with the built-in client.
$client = new ZuvoSign(maxRetries: 5, timeout: 30.0);

try {
    $client->envelopes->get('env_00000000000000000000000000000000');
} catch (InvalidRequestException $e) {
    echo $e->getMessage(), "\n"; // [404] No envelope has that id.
    echo "status {$e->status}, code {$e->errorCode}, request {$e->requestId}\n";
} catch (RateLimitException $e) {
    echo "wait {$e->retryAfter} seconds\n";
} catch (ApiConnectionException $e) {
    echo "no answer: {$e->getMessage()}\n";
}

$last = $client->getLastResponse();
if ($last !== null) {
    echo "last call: {$last->status}, request id {$last->requestId}\n";
}
