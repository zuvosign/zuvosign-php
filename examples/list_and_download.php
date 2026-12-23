<?php

/**
 * Walk every completed envelope and save its signed file into a folder.
 *
 *     export ZUVOSIGN_API_KEY=zs_test_...
 *     php examples/list_and_download.php ./signed
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZuvoSign\ZuvoSign;

$folder = $argv[1] ?? __DIR__;
$client = new ZuvoSign();

foreach ($client->envelopes->listAll(['status' => 'completed', 'limit' => 50]) as $envelope) {
    $file = $client->envelopes->download($envelope->id, ['file' => 'signed']);
    $path = $file->saveTo($folder, overwrite: true); // a folder gets the API's file name
    echo "{$envelope->title}: $path\n";
}
