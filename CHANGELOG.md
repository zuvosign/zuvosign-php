# Changelog

## Not released yet

- `$client->labels` (list, create, update, delete) and `$client->envelopes->setLabels()`: the documents organiser's labels, open
  while labels are turned on for your account. Recipients carry the new phone and text fields of the API.

## 0.1.0 (23 Dec 2026)

- First version: the `ZuvoSign\ZuvoSign` client, built from the API's OpenAPI document, for PHP 8.1 and newer.
- Every `/v1` route as a method: envelopes, recipients, templates, verify, events, webhook endpoints, test mode,
  usage, team, contacts and brand, plus `$client->request()` for any route.
- Typed, read-only answers (`ZuvoSign\Model\...`) that keep keys a later API adds in `$extra`; request shapes for
  PHPStan and Psalm.
- Any PSR-18 client and PSR-17 factories: the ones you pass, else the ones php-http/discovery finds, else a small
  built-in cURL client.
- Retries on network errors, 429 and 5xx with Retry-After (seconds or a date), backoff and jitter; one
  Idempotency-Key per write, kept for every retry.
- Files from a path, an `SplFileInfo`, a PSR-7 stream, a resource or `['name' => ..., 'contents' => ...]`, streamed
  as multipart; downloads as a stream with `saveTo()`.
- `listAll()`, `deliveriesAll()`, `mailAll()` and `$client->paginate()` for every page.
- Exceptions by type: `InvalidRequestException`, `AuthenticationException`, `PermissionDeniedException`,
  `PlanLimitException`, `RateLimitException`, `IdempotencyException`, `ServerException`, `ApiConnectionException`,
  `ApiTimeoutException`. While the events feed is not open for an account, `events->list()` throws an
  `InvalidRequestException` with the code `events_feed_off`.
- `ZuvoSign\Webhooks::verify()` and `sign()`, with more than one secret while a secret rolls.
