# ZuvoSign for PHP

The official PHP client for the [ZuvoSign](https://zuvosign.com/developers) e-signature API. Send documents for
signature, follow them, download the signed files and verify signed PDFs.

- Typed, read-only answers, and request shapes your IDE, PHPStan and Psalm understand
- Retries with backoff that honour `Retry-After`, and an `Idempotency-Key` on every write
- Files from a path, a stream or a resource, sent as a stream
- Every page of a list with one `foreach`
- Webhook signature checks
- Any PSR-18 HTTP client, or a small built-in one

PHP 8.1 or newer. Runtime dependencies: the PSR HTTP interfaces and `php-http/discovery`.

## Install

```bash
composer require zuvosign/zuvosign-php
```

Composer may ask whether to trust the `php-http/discovery` plugin. You can answer **no**. This library does not ask
the plugin to install anything: it finds an HTTP client that is already in your application, and when there is none it
uses its own small client on PHP's curl extension. To answer once for every machine, put this in your `composer.json`:

```json
{
    "config": {
        "allow-plugins": {
            "php-http/discovery": false
        }
    }
}
```

## Your first request

Make a test key (it starts with `zs_test_`) under Developers on zuvosign.com. Give the key the
Download files permission too if you want to get the signed PDF. Then:

```bash
export ZUVOSIGN_API_KEY=zs_test_...
```

```php
use ZuvoSign\ZuvoSign;

$client = new ZuvoSign(); // reads ZUVOSIGN_API_KEY

$envelope = $client->envelopes->create(
    [
        'title' => 'Supplier agreement',
        'recipients' => [['name' => 'Lena Ortiz', 'email' => 'lena.ortiz+sign@example.com']],
        'fields' => [['recipient' => 0, 'type' => 'signature', 'page' => 1, 'x' => 72, 'y' => 96, 'width' => 180, 'height' => 44]],
        'send' => true,
    ],
    files: ['supplier-agreement.pdf'],
);

echo $envelope->id, ' ', $envelope->status, "\n";
```

You can also pass the key yourself: `new ZuvoSign(apiKey: 'zs_test_...')`. Keep it on your server: never put it in a
browser or a mobile app.

Every option, with its default:

```php
$client = new ZuvoSign(
    apiKey: null,          // else ZUVOSIGN_API_KEY, else ZUVOSIGN_KEY
    baseUrl: null,         // else ZUVOSIGN_BASE_URL, else https://api.zuvosign.com (https only; http only for localhost)
    maxRetries: 3,
    timeout: 60.0,         // seconds, for the built-in HTTP client
    apiVersion: null,      // sent as ZuvoSign-Version, for example '2026-12-17'
    httpClient: null,      // any PSR-18 client
    requestFactory: null,  // any PSR-17 request factory
    streamFactory: null,   // any PSR-17 stream factory
);
```

### Test mode

A test key never emails anyone, and test keys are free with any account. People act by themselves when their address
has a tag before the @:

| Address | What happens |
|---|---|
| `lena.ortiz+sign@example.com` | signs |
| `lena.ortiz+decline@example.com` | declines |
| `lena.ortiz+bounce@example.com` | the email bounces |

Read the emails test mode would have sent, move the test clock, and clear your test data:

```php
foreach ($client->testMode->mail(['limit' => 10])->data as $mail) {
    echo $mail->to, ': ', $mail->subject, "\n";
}

$client->testMode->clock(['hours' => 72]); // reminders and expiry happen now
$client->testMode->deleteData();
```

## Envelopes step by step

```php
$draft = $client->envelopes->create(
    [
        'title' => 'Office lease',
        'recipients' => [
            ['name' => 'Omar Haddad', 'email' => 'omar.haddad@example.com'],
            ['name' => 'Mia Chen', 'email' => 'mia.chen@example.com', 'role' => 'cc'],
        ],
    ],
    files: ['office-lease.pdf'],
);

$signer = $draft->recipients[0];
$pages = (int) $draft->documents[0]->pageCount;
$client->envelopes->setFields($draft->id, [
    ['recipient_id' => $signer->id, 'type' => 'signature', 'page' => $pages, 'x' => 72, 'y' => 96, 'width' => 180, 'height' => 44],
    ['recipient_id' => $signer->id, 'type' => 'date', 'page' => $pages, 'x' => 72, 'y' => 72],
]);
$client->envelopes->send($draft->id);

$envelope = $client->envelopes->get($draft->id);
echo $envelope->status, "\n";
```

Methods take the API's own keys in an array (`'recipient_id'`), and give back objects with camelCase properties
(`$field->recipientId`). `toArray()` gives any answer back with the API's own keys, and keys a later API adds are
kept in `$extra`, so nothing is lost.

| Group | Methods |
|---|---|
| `$client->envelopes` | `create`, `list`, `listAll`, `get`, `update`, `delete`, `addDocument`, `removeDocument`, `setFields`, `useFormFields`, `send`, `schedule`, `void`, `remind`, `correct`, `events`, `download`, `embeddedSigning` |
| `$client->recipients` | `add`, `update`, `remove`, `replace` |
| `$client->templates` | `list`, `get`, `create`, `send`, `bulkSend`, `createShareLink` |
| `$client->events` | `list`, `listAll` |
| `$client->webhookEndpoints` | `create`, `list`, `get`, `update`, `delete`, `rollSecret`, `test`, `deliveries`, `deliveriesAll`, `resendDelivery` |
| `$client->testMode` | `mail`, `mailAll`, `clock`, `deleteData` |
| `$client->usage`, `$client->team`, `$client->contacts`, `$client->brand` | `get`; `get`, `activity`; `list`, `create`, `delete`; `get` |
| `$client` | `verify`, `request`, `paginate`, `getLastResponse` |

## Files

A file can be a path, an `SplFileInfo`, a PSR-7 stream, a stream resource from `fopen()`, or an array with a name and
the contents (bytes as a string, a stream or a resource):

```php
$client->envelopes->create(['title' => 'Two files'], files: [
    'contract.pdf',
    ['name' => 'annex-a.pdf', 'contents' => fopen('annex.pdf', 'rb')],
]);
$client->envelopes->addDocument($draft->id, ['name' => 'price-list.pdf', 'contents' => $pdfBytes]);
```

Files go as `multipart/form-data`: each file in a part named `file`, the rest of the request as JSON in a part named
`data`. At most 10 files of 50 MB each; the client refuses a bigger one before it sends anything, from its size alone
when the size is known.

A file is sent as a stream: it is read while it goes out, never loaded whole. A stream that cannot rewind is copied
once into a temporary stream (in memory up to 2 MB, then a temporary file), so a retry can send it again. A stream is
sent from its start. Streams and resources you pass stay open: closing them is yours.

### Downloads

A download is a stream with the file name the API gave and its content type. `saveTo()` does not replace a file
unless you ask:

```php
$signed = $client->envelopes->download($envelope->id, ['file' => 'signed']); // or original, audit_trail, zip
$signed->saveTo('office-lease-signed.pdf');
$signed->saveTo('office-lease-signed.pdf', overwrite: true);
$signed->saveTo('/var/contracts');          // a folder: the API's file name is used
$stream = $signed->getStream();             // a PSR-7 stream, for your own storage
echo $signed->getFileName(), ' ', $signed->getContentType(), "\n";
```

### Verify a signed PDF

```php
$result = $client->verify('signed.pdf');
echo $result->overall, "\n"; // the overall answer; $result->report has every detail
```

## Every page of a list

`list()` returns one page (`data`, `hasMore`, `nextCursor`). `listAll()` walks every page for you:

```php
foreach ($client->envelopes->listAll(['status' => 'completed']) as $envelope) {
    echo $envelope->id, ' ', $envelope->title, "\n";
}

foreach ($client->webhookEndpoints->deliveriesAll('whe_...', ['limit' => 50]) as $delivery) {
    echo $delivery->status, "\n";
}
```

Events use `after` and `nextAfter` the same way:

```php
foreach ($client->events->listAll(['after' => $lastSequenceSeen]) as $event) {
    handle($event);
}
```

Paging stops when `has_more` is false, when the next value is empty, or when it repeats. `$client->paginate()` does
the same for any list method, the path arguments last: `$client->paginate([$client->webhookEndpoints, 'deliveries'], ['limit' => 50], 'whe_...')`.

The events feed is opened account by account. Until it is open for yours, `$client->events->list()` throws an
`InvalidRequestException` with the code `events_feed_off`, and webhooks still deliver every event.

## Errors

Every exception is a `ZuvoSign\Exception\ZuvoSignException`. An answer from the API throws a subclass of
`ApiException`, picked by the error's type:

| Class | When |
|---|---|
| `InvalidRequestException` | 400, 404, 409, 413, 415, 422 |
| `AuthenticationException` | 401: the key is missing, wrong, revoked or expired |
| `PermissionDeniedException` | 403 |
| `PlanLimitException` | a plan limit (403), or a balance that cannot pay (402) |
| `RateLimitException` | 429 |
| `IdempotencyException` | an `Idempotency-Key` problem |
| `ServerException` | 5xx |
| `ApiConnectionException`, `ApiTimeoutException` | no answer |
| `ConfigurationException` | a wrong key, base URL or argument, found before sending |
| `SignatureVerificationException` | a webhook signature that does not match |

```php
use ZuvoSign\Exception\InvalidRequestException;
use ZuvoSign\Exception\RateLimitException;

try {
    $client->envelopes->get('env_00000000000000000000000000000000');
} catch (InvalidRequestException $e) {
    echo $e->getMessage(), "\n"; // [404] No envelope has that id.
    echo $e->status, ' ', $e->errorCode, ' ', $e->param, ' ', $e->requestId, ' ', $e->docUrl, "\n";
} catch (RateLimitException $e) {
    echo 'wait ', $e->retryAfter, " seconds\n";
}
```

Every exception has `status` (also `getCode()`), `type`, `errorCode`, `param`, `requestId`, `docUrl`, `retryAfter`,
`body` and `headers`. Give us the `requestId` when you write about a problem. An answer that is not the API's error
shape (a proxy's page, for example) still throws an `ApiException`, with the code `http_<status>`.

The raw answer of the last call is `$client->getLastResponse()` (`status`, `headers`, `requestId`,
`idempotentReplayed`, `getHeader()`).

## Retries and idempotency

The client retries network errors, 429, 500, 502, 503 and 504, up to 3 times (`maxRetries:`). It waits as long as
`Retry-After` says (seconds or a date); without it, 0.5 s doubling to at most 30 s, a little less at random. A wait
over 120 seconds is not slept: the exception is thrown with `retryAfter` set. Other 4xx answers are never retried.

Every write (POST, PUT, PATCH, DELETE) carries an `Idempotency-Key`, the same on every retry, so a retry never sends a
document twice. Pass your own to make a write safe across restarts of your program too:

```php
$client->envelopes->create(['title' => 'Invoice 1182'], files: ['invoice-1182.pdf'], idempotencyKey: 'invoice-1182');
$client->envelopes->create(['title' => 'Invoice 1182'], files: ['invoice-1182.pdf'], idempotencyKey: 'invoice-1182');
var_dump($client->getLastResponse()?->idempotentReplayed); // true: the first answer, not a second envelope
```

A key is 1 to 255 visible ASCII characters. A key on a read is refused.

## HTTP clients and timeouts

The client uses, in this order:

1. the PSR-18 client and PSR-17 factories you pass (`httpClient:`, `requestFactory:`, `streamFactory:`);
2. else the ones `php-http/discovery` finds in your application (Guzzle, Symfony HttpClient and others);
3. else its own small client on PHP's curl extension (`ZuvoSign\Http\CurlClient`).

`timeout` applies to the built-in client: the seconds to connect, and the seconds the transfer may go without any
data, so a large file that keeps moving is never cut. It never follows a redirect. **A client you pass, or one that
is found, keeps its own timeout and redirect rules.** Guzzle, for example, waits forever by default, so give it a
timeout:

```php
$client = new ZuvoSign(httpClient: new GuzzleHttp\Client(['timeout' => 60, 'connect_timeout' => 10]));
```

Guzzle's PSR-18 `sendRequest()` never follows redirects. To use the built-in client even when another is installed:

```php
$client = new ZuvoSign(httpClient: new ZuvoSign\Http\CurlClient(timeout: 30.0));
```

## Webhooks

Add an endpoint once and keep its secret (it is shown only in this answer):

```php
$endpoint = $client->webhookEndpoints->create([
    'url' => 'https://hooks.example.com/zuvosign',
    'events' => ['envelope.completed', 'envelope.declined'],
]);
echo $endpoint->secret, "\n"; // whsec_..., store it with your other secrets
```

Check every request with `ZuvoSign\Webhooks::verify()` before you trust it. Give it the raw body exactly as received,
and the `ZuvoSign-Signature` header (or all the headers). You get the event as the class of its type:

```php
use ZuvoSign\Exception\SignatureVerificationException;
use ZuvoSign\Model\EnvelopeCompletedEvent;
use ZuvoSign\Webhooks;

$rawBody = (string) file_get_contents('php://input');
try {
    $event = Webhooks::verify($rawBody, $_SERVER['HTTP_ZUVOSIGN_SIGNATURE'] ?? null, (string) getenv('ZUVOSIGN_WEBHOOK_SECRET'));
} catch (SignatureVerificationException $e) {
    http_response_code(400);
    exit;
}

if ($event instanceof EnvelopeCompletedEvent) {
    $envelopeId = $event->data->envelope->id;
}
http_response_code(204);
```

`verify()` refuses a signature more than 5 minutes from now (`tolerance:`). While you roll a secret the header holds
one signature per secret, and either matches; you can also pass both: `Webhooks::verify($body, $header, [$old, $new])`.
A type this version does not know yet comes as `ZuvoSign\Model\Event`. The same event can arrive more than once: skip
an id (`$event->getId()`) you have already handled. Missed some? Read them again with `$client->events->listAll()`.

For your tests, `Webhooks::sign($body, $secret)` makes a valid header.

### Laravel

`examples/laravel/` has the parts for a Laravel 11 or 12 app: a config file, a service provider that binds one
`ZuvoSign\ZuvoSign` (on Laravel's Guzzle, with a timeout), a webhook controller that checks the signature on the raw
body (`$request->getContent()`) and handles each event once, the route, and the CSRF exception.

```php
public function __invoke(Request $request): Response
{
    try {
        $event = Webhooks::verify($request->getContent(), $request->header('ZuvoSign-Signature'), (string) config('zuvosign.webhook_secret'));
    } catch (SignatureVerificationException) {
        abort(400);
    }
    // ...
    return response()->noContent();
}
```

## Any other route

```php
$page = $client->request('GET', '/v1/envelopes', query: ['limit' => 5]); // the decoded JSON, as arrays
```

## Types

Answers are `final` read-only classes in `ZuvoSign\Model`, generated from the API's OpenAPI document, for example
`Envelope`, `Recipient`, `WebhookEndpoint` and `EnvelopeCompletedEvent`. Request arrays are typed as array shapes in
`ZuvoSign\Generated\Params`, so PHPStan and Psalm check the keys you send.

## Development

```bash
composer install
composer check           # generator check, PSR-12, PHPStan at level max, unit tests
php scripts/generate.php # after the API document changes
```

The integration suite runs against a real API in test mode when `ZUVOSIGN_TEST_BASE_URL`, `ZUVOSIGN_TEST_KEY` and
`ZUVOSIGN_TEST_PDF` are set: `composer test:integration`.

## Support

Write to hello@zuvosign.com. API reference and guides: https://zuvosign.com/developers/docs. Security: see
SECURITY.md. Licence: MIT.
