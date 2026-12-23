<?php

/**
 * Check a signed PDF and print the overall answer.
 *
 *     export ZUVOSIGN_API_KEY=zs_test_...
 *     php examples/verify_file.php signed.pdf
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZuvoSign\ZuvoSign;

$client = new ZuvoSign();
$result = $client->verify($argv[1] ?? 'signed.pdf');

echo $result->overall, "\n"; // $result->report holds every detail
