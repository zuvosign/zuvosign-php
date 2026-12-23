<?php

/**
 * Send a PDF for signature, with a signature box and a date for one person.
 *
 *     export ZUVOSIGN_API_KEY=zs_test_...
 *     php examples/send_document.php supplier-agreement.pdf
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZuvoSign\ZuvoSign;

$file = $argv[1] ?? 'supplier-agreement.pdf';
$order = 'PO-1182';
$client = new ZuvoSign(); // reads ZUVOSIGN_API_KEY

$draft = $client->envelopes->create(
    [
        'title' => 'Supplier agreement',
        'message' => 'Please sign by Friday. Thank you!',
        'recipients' => [['name' => 'Lena Ortiz', 'email' => 'lena.ortiz+sign@example.com']],
        'external_id' => $order,
    ],
    files: [$file],
    idempotencyKey: "supplier-agreement-$order", // the same key twice never makes two envelopes
);

$signer = $draft->recipients[0];
$lastPage = (int) $draft->documents[0]->pageCount;
$client->envelopes->setFields($draft->id, [
    ['recipient_id' => $signer->id, 'type' => 'signature', 'page' => $lastPage, 'x' => 72, 'y' => 96, 'width' => 180, 'height' => 44],
    ['recipient_id' => $signer->id, 'type' => 'date', 'page' => $lastPage, 'x' => 270, 'y' => 96],
]);
$sent = $client->envelopes->send($draft->id);

echo "{$sent->id} is {$sent->status}\n";
