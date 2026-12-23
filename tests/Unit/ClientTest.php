<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use ZuvoSign\Exception\ApiConnectionException;
use ZuvoSign\Exception\ApiException;
use ZuvoSign\Exception\ApiTimeoutException;
use ZuvoSign\Exception\AuthenticationException;
use ZuvoSign\Exception\ConfigurationException;
use ZuvoSign\Exception\IdempotencyException;
use ZuvoSign\Exception\InvalidRequestException;
use ZuvoSign\Exception\PermissionDeniedException;
use ZuvoSign\Exception\PlanLimitException;
use ZuvoSign\Exception\RateLimitException;
use ZuvoSign\Exception\ServerException;
use ZuvoSign\Exception\ZuvoSignException;
use ZuvoSign\Http\Psr7\HttpFactory;
use ZuvoSign\Http\Psr7\Response;
use ZuvoSign\Http\Psr7\Stream;
use ZuvoSign\Internal\Errors;
use ZuvoSign\Model\Envelope;
use ZuvoSign\Model\Event;
use ZuvoSign\Tests\Support\FakeHttpClient;
use ZuvoSign\Tests\Support\FakeNetworkException;
use ZuvoSign\Tests\Support\MockServer;
use ZuvoSign\Tests\Support\TestCase;
use ZuvoSign\Version;
use ZuvoSign\ZuvoSign;

final class ClientTest extends TestCase
{
    /** @return array{error: array{type: string, code: string, message: string, param: string|null, request_id: string, doc_url: string}} */
    private static function error(int $status, string $code, string $message, ?string $param = null, string $rid = 'req_mock'): array
    {
        $types = [401 => 'authentication_error', 403 => 'permission_error', 429 => 'rate_limit_error'];
        $t = \str_starts_with($code, 'idempotency_') ? 'idempotency_error' : ($types[$status] ?? ($status >= 500 ? 'api_error' : 'invalid_request_error'));
        return ['error' => ['type' => $t, 'code' => $code, 'message' => $message, 'param' => $param, 'request_id' => $rid, 'doc_url' => "https://zuvosign.com/developers/docs/errors#$code"]];
    }

    /**
     * @param \Closure(RequestInterface, int): \Psr\Http\Message\ResponseInterface $handler
     * @return array{0: ZuvoSign, 1: FakeHttpClient}
     */
    private function fake(\Closure $handler, int $maxRetries = 3): array
    {
        $http = new FakeHttpClient($handler);
        $f = new HttpFactory();
        $c = new ZuvoSign(self::fakeKey(), 'https://api.zuvosign.com', maxRetries: $maxRetries, httpClient: $http, requestFactory: $f, streamFactory: $f, sleep: $this->sleeper());
        return [$c, $http];
    }

    private static function envelopeJson(): Response
    {
        return new Response(201, ['Content-Type' => 'application/json', 'Request-Id' => 'req_x'], Stream::fromString('{"id":"env_' . \str_repeat('a', 32) . '","object":"envelope"}'));
    }

    // ------------------------------------------------------------------ headers

    public function testHeadersOnARead(): void
    {
        $c = $this->client();
        $c->usage->get();
        $h = MockServer::get()->last()['headers'];
        self::assertStringStartsWith('Bearer zs_test_', $h['authorization']);
        self::assertSame('application/json', $h['accept']);
        self::assertSame('zuvosign-php/' . Version::VERSION, $h['user-agent']);
        self::assertArrayNotHasKey('idempotency-key', $h);
        self::assertArrayNotHasKey('zuvosign-version', $h);
    }

    public function testApiVersionHeader(): void
    {
        $this->client(apiVersion: '2026-12-17')->usage->get();
        self::assertSame('2026-12-17', MockServer::get()->last()['headers']['zuvosign-version']);
    }

    public function testEveryWriteGetsAnIdempotencyKey(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Lease renewal']);
        $c->envelopes->update($e->id, ['title' => 'Lease renewal 2027']);
        $c->envelopes->delete($e->id);
        $keys = \array_map(static fn ($r) => $r['headers']['idempotency-key'] ?? '', MockServer::get()->requests());
        self::assertCount(3, $keys);
        foreach ($keys as $k) {
            self::assertMatchesRegularExpression('/^zs-sdk-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $k);
        }
        self::assertCount(3, \array_unique($keys));
    }

    public function testCallersOwnIdempotencyKeyAndReplay(): void
    {
        $c = $this->client();
        $a = $c->envelopes->create(['title' => 'Office lease'], idempotencyKey: 'lease-2026-0001');
        $first = $c->getLastResponse();
        self::assertNotNull($first);
        self::assertFalse($first->idempotentReplayed);
        $b = $c->envelopes->create(['title' => 'Office lease'], idempotencyKey: 'lease-2026-0001');
        self::assertSame($a->id, $b->id);
        $second = $c->getLastResponse();
        self::assertNotNull($second);
        self::assertSame('true', $second->getHeader('Idempotent-Replayed'));
        self::assertTrue($second->idempotentReplayed);
        self::assertSame(['lease-2026-0001', 'lease-2026-0001'], \array_map(static fn ($r) => $r['headers']['idempotency-key'], MockServer::get()->requests()));
    }

    public function testIdempotencyKeyChecked(): void
    {
        $c = $this->client();
        foreach (['has space', \str_repeat('k', 256), '', "caf\u{e9}"] as $bad) {
            try {
                $c->envelopes->create(['title' => 'x'], idempotencyKey: $bad);
                self::fail('no error for ' . $bad);
            } catch (ConfigurationException $e) {
                self::assertSame('idempotency_key_invalid', $e->errorCode);
            }
        }
        $c->envelopes->create(['title' => 'x'], idempotencyKey: \str_repeat('k', 255));
        self::assertSame([], \array_slice(MockServer::get()->requests(), 1));
    }

    public function testIdempotencyKeyOnAReadIsRefused(): void
    {
        $c = $this->client();
        try {
            $c->request('GET', '/v1/usage', idempotencyKey: 'read-1');
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('invalid_option', $e->errorCode);
        }
        self::assertSame([], MockServer::get()->requests());
    }

    public function testLastResponse(): void
    {
        $c = $this->client();
        self::assertNull($c->getLastResponse());
        $c->usage->get();
        $lr = $c->getLastResponse();
        self::assertNotNull($lr);
        self::assertSame(200, $lr->status);
        self::assertSame('GET', $lr->method);
        self::assertStringEndsWith('/v1/usage', $lr->url);
        self::assertMatchesRegularExpression('/^req_[0-9a-f]{20}$/', (string) $lr->requestId);
        self::assertSame($lr->requestId, $lr->getHeader('REQUEST-ID'));
    }

    // ------------------------------------------------------------------ retries

    public function testRetry429HonoursRetryAfterSeconds(): void
    {
        $c = $this->client();
        $m = MockServer::get();
        $m->force('POST /v1/envelopes', 429, self::error(429, 'rate_limited', 'Too many requests.'), ['Retry-After' => '7'], 2);
        $e = $c->envelopes->create(['title' => 'Retry check']);
        self::assertSame('envelope', $e->object);
        self::assertSame([7.0, 7.0], $this->sleeps);
        $reqs = $m->requests();
        self::assertCount(3, $reqs);
        self::assertCount(1, \array_unique(\array_map(static fn ($r) => $r['headers']['idempotency-key'], $reqs)));
        self::assertCount(1, \array_unique(\array_map(static fn ($r) => $r['body'], $reqs)));
    }

    public function testRetry503HonoursRetryAfterHttpDate(): void
    {
        $c = $this->client();
        $when = \gmdate('D, d M Y H:i:s', \time() + 20) . ' GMT';
        MockServer::get()->force('GET /v1/usage', 503, self::error(503, 'sending_paused', 'Paused.'), ['Retry-After' => $when]);
        $c->usage->get();
        self::assertCount(1, $this->sleeps);
        self::assertGreaterThanOrEqual(15, $this->sleeps[0]);
        self::assertLessThanOrEqual(21, $this->sleeps[0]);
    }

    public function testRetryAfterInThePastIsZero(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 503, self::error(503, 'sending_paused', 'Paused.'), ['Retry-After' => 'Sun, 06 Nov 1994 08:49:37 GMT']);
        $c->usage->get();
        self::assertSame([0.0], $this->sleeps);
    }

    public function testBackoffWithoutRetryAfter(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 500, self::error(500, 'server_error', 'On our side.'), [], 3);
        $c->usage->get();
        self::assertCount(3, $this->sleeps);
        foreach ($this->sleeps as $i => $s) {
            $base = 0.5 * 2 ** $i;
            self::assertGreaterThanOrEqual($base * 0.75, $s);
            self::assertLessThanOrEqual($base, $s);
        }
    }

    public function testBackoffIsCappedAt30Seconds(): void
    {
        [$c] = $this->fake(static fn () => new Response(500), 9);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ServerException) {
        }
        self::assertCount(9, $this->sleeps);
        self::assertLessThanOrEqual(30.0, \max([0.0, ...$this->sleeps]));
        self::assertGreaterThanOrEqual(22.5, $this->sleeps[8]);
    }

    public function testRetriesRunOut(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 502, null, [], 10, '<html>Bad gateway</html>');
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ServerException $e) {
            self::assertSame('http_502', $e->errorCode);
        }
        self::assertCount(3, $this->sleeps);
        self::assertCount(4, MockServer::get()->requests());
    }

    public function testMaxRetriesZero(): void
    {
        $c = $this->client(maxRetries: 0);
        MockServer::get()->force('GET /v1/usage', 429, self::error(429, 'rate_limited', 'Slow down.'), ['Retry-After' => '1']);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (RateLimitException $e) {
            self::assertSame(1.0, $e->retryAfter);
        }
        self::assertSame([], $this->sleeps);
    }

    public function testWaitOver120SecondsIsNotSlept(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 429, self::error(429, 'too_many_failed_keys', 'Wait 15 minutes.'), ['Retry-After' => '900']);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (RateLimitException $e) {
            self::assertSame(900.0, $e->retryAfter);
            self::assertSame('too_many_failed_keys', $e->errorCode);
        }
        self::assertSame([], $this->sleeps);
        self::assertCount(1, MockServer::get()->requests());
    }

    public function testRetryAfterOf120SecondsIsStillSlept(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 503, self::error(503, 'sending_paused', 'Paused.'), ['Retry-After' => '120']);
        $c->usage->get();
        self::assertSame([120.0], $this->sleeps);
    }

    public function testPolledTooOftenWaitsForRetryAfter(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Poll check']);
        MockServer::get()->force('GET /v1/envelopes/', 429, self::error(429, 'envelope_polled_too_often', 'Use webhooks.'), ['Retry-After' => '12']);
        self::assertSame($e->id, $c->envelopes->get($e->id)->id);
        self::assertSame([12.0], $this->sleeps);
    }

    /** @return iterable<array{int}> */
    public static function noRetryStatuses(): iterable
    {
        foreach ([400, 401, 403, 404, 409, 413, 415, 422, 501] as $s) {
            yield [$s];
        }
    }

    #[DataProvider('noRetryStatuses')]
    public function testNoRetryOn4xxAnd501(int $status): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', $status, self::error($status, 'parameter_invalid', 'Wrong.'), ['Retry-After' => '1'], 5);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ApiException) {
        }
        self::assertSame([], $this->sleeps);
        self::assertCount(1, MockServer::get()->requests());
    }

    public function testNetworkErrorsRetryWithTheSameKey(): void
    {
        [$c, $http] = $this->fake(static function (RequestInterface $r, int $n) {
            if ($n <= 2) {
                throw new FakeNetworkException('Connection refused', $r);
            }
            return self::envelopeJson();
        });
        self::assertSame('envelope', $c->envelopes->create(['title' => 'Network check'])->object);
        self::assertCount(3, $http->requests);
        self::assertCount(2, $this->sleeps);
        self::assertCount(1, \array_unique(\array_map(static fn (RequestInterface $r) => $r->getHeaderLine('Idempotency-Key'), $http->requests)));
        self::assertSame(['{"title":"Network check"}'], \array_values(\array_unique($http->bodies)));
    }

    public function testNetworkErrorFinal(): void
    {
        [$c] = $this->fake(static fn (RequestInterface $r) => throw new FakeNetworkException('Connection refused', $r), 1);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ApiConnectionException $e) {
            self::assertNotInstanceOf(ApiTimeoutException::class, $e);
            self::assertSame('connection_error', $e->errorCode);
            self::assertSame('Could not reach https://api.zuvosign.com: FakeNetworkException.', $e->getMessage());
            self::assertInstanceOf(FakeNetworkException::class, $e->getPrevious());
        }
        self::assertCount(1, $this->sleeps);
    }

    public function testTimeoutError(): void
    {
        [$c] = $this->fake(static fn (RequestInterface $r) => throw new FakeNetworkException('cURL error 28: Operation timed out after 60001 milliseconds', $r), 2);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ApiTimeoutException $e) {
            self::assertSame('timeout', $e->errorCode);
            self::assertSame('No answer from https://api.zuvosign.com within 60 seconds.', $e->getMessage());
        }
        self::assertCount(2, $this->sleeps);
    }

    public function testRedirectsAreNotFollowed(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 302, null, ['Location' => 'https://elsewhere.example.com/steal'], 1, '');
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame(302, $e->status);
            self::assertSame('http_302', $e->errorCode);
        }
        self::assertCount(1, MockServer::get()->requests());
    }

    // ------------------------------------------------------------------ errors

    /** @return iterable<array{int, string, class-string<ApiException>}> */
    public static function errorCases(): iterable
    {
        yield [400, 'parameter_invalid', InvalidRequestException::class];
        yield [404, 'resource_missing', InvalidRequestException::class];
        yield [409, 'not_open', InvalidRequestException::class];
        yield [413, 'file_too_large', InvalidRequestException::class];
        yield [415, 'unsupported_content_type', InvalidRequestException::class];
        yield [422, 'pdf_unreadable', InvalidRequestException::class];
        yield [401, 'invalid_api_key', AuthenticationException::class];
        yield [403, 'missing_scope', PermissionDeniedException::class];
        yield [403, 'monthly_document_limit', PlanLimitException::class];
        yield [402, 'balance_empty', PlanLimitException::class];
        yield [429, 'rate_limited', RateLimitException::class];
        yield [409, 'idempotency_key_reused', IdempotencyException::class];
        yield [400, 'idempotency_key_invalid', IdempotencyException::class];
        yield [500, 'server_error', ServerException::class];
        yield [503, 'webhooks_paused', ServerException::class];
    }

    /** @param class-string<ApiException> $class */
    #[DataProvider('errorCases')]
    public function testErrorClasses(int $status, string $code, string $class): void
    {
        $body = self::error($status, $code, 'Something is off.', 'title', 'req_abc123');
        if ($code === 'monthly_document_limit') {
            $body['error']['type'] = 'plan_limit_error';
        }
        if ($code === 'balance_empty') {
            $body['error']['type'] = 'invalid_request_error'; // what the API sends today for 402
        }
        $c = $this->client(maxRetries: 0);
        MockServer::get()->force('GET /v1/usage', $status, $body);
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ZuvoSignException $e) {
            self::assertInstanceOf($class, $e);
            self::assertInstanceOf(ApiException::class, $e);
            self::assertSame($status, $e->status);
            self::assertSame($status, $e->getCode());
            self::assertSame($code, $e->errorCode);
            self::assertSame("[$status] Something is off.", $e->getMessage());
            self::assertSame('title', $e->param);
            self::assertSame('req_abc123', $e->requestId);
            self::assertStringEndsWith('#' . $code, (string) $e->docUrl);
            self::assertSame($body, $e->body);
            self::assertSame($body['error']['type'], $e->type);
            self::assertArrayHasKey('request-id', $e->headers);
        }
    }

    public function testMissingObject(): void
    {
        $c = $this->client();
        try {
            $c->envelopes->get('env_' . \str_repeat('0', 32));
            self::fail('no error');
        } catch (InvalidRequestException $e) {
            self::assertSame('resource_missing', $e->errorCode);
            self::assertSame(404, $e->status);
            self::assertSame('[404] No envelope has that id.', $e->getMessage());
        }
    }

    public function testNonJsonErrorPage(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 403, null, [], 1, '<html><body>Blocked by a proxy</body></html>');
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (PermissionDeniedException $e) {
            self::assertSame('http_403', $e->errorCode);
            self::assertSame('[403] The API answered with HTTP 403 and a body that is not its error shape (text/html).', $e->getMessage());
            self::assertMatchesRegularExpression('/^req_/', (string) $e->requestId); // from the Request-Id header
            self::assertIsString($e->body);
            self::assertStringContainsString('Blocked', $e->body);
        }
    }

    public function testUnknownErrorTypeFallsBackOnStatus(): void
    {
        $c = $this->client();
        MockServer::get()->force('GET /v1/usage', 418, ['error' => ['type' => 'teapot_error', 'code' => 'teapot', 'message' => 'Short and stout.']]);
        $this->expectException(InvalidRequestException::class);
        $c->usage->get();
    }

    public function testErrorClassRules(): void
    {
        self::assertSame(ServerException::class, Errors::classFor(502, null, 'http_502'));
        self::assertSame(ServerException::class, Errors::classFor(500, 'api_error', 'server_error'));
        self::assertSame(ApiException::class, Errors::classFor(302, null, 'http_302'));
        self::assertSame(PlanLimitException::class, Errors::classFor(402, 'invalid_request_error', 'balance_empty'));
        self::assertSame(IdempotencyException::class, Errors::classFor(409, 'invalid_request_error', 'idempotency_key_in_use'));
        self::assertSame(InvalidRequestException::class, Errors::classFor(451, null, 'http_451'));
    }

    public function testSuccessThatIsNotJson(): void
    {
        [$c] = $this->fake(static fn () => new Response(200, ['Content-Type' => 'text/html', 'Request-Id' => 'req_html'], Stream::fromString('<html>hi</html>')));
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame('[200] The API answered with something that is not JSON.', $e->getMessage());
            self::assertSame('http_200', $e->errorCode);
            self::assertSame('req_html', $e->requestId);
        }
    }

    // ------------------------------------------------------------------ files

    public function testMultipartShape(): void
    {
        $c = $this->client();
        $pdf = $this->tempFile('supplier-agreement.pdf', "%PDF-1.7\n% invented test file\n%%EOF\n");
        $annex = \fopen('php://memory', 'r+b');
        self::assertIsResource($annex);
        \fwrite($annex, '%PDF annex');
        \rewind($annex);
        $c->envelopes->create(
            ['title' => 'Supplier agreement', 'recipients' => [['name' => 'Lena Ortiz', 'email' => 'lena.ortiz+sign@example.com']]],
            files: [
                $pdf,
                ['contents' => '%PDF-1.4 bytes'],
                ['name' => 'annex.pdf', 'contents' => $annex],
                Stream::fromString('%PDF stream'),
                new \SplFileInfo($pdf),
                ['name' => "we\"ird\r\nna\\me.pdf", 'contents' => 'x'],
            ],
        );
        $r = MockServer::get()->last();
        self::assertMatchesRegularExpression('/^multipart\/form-data; boundary=zuvosign-[0-9a-f]{32}$/', $r['headers']['content-type']);
        self::assertSame((string) \strlen($r['body']), $r['headers']['content-length']);
        [$data, $files] = MockServer::parseMultipart($r['headers']['content-type'], $r['body']);
        self::assertSame('{"title":"Supplier agreement","recipients":[{"name":"Lena Ortiz","email":"lena.ortiz+sign@example.com"}]}', $data);
        self::assertSame(\array_fill(0, 6, 'file'), \array_column($files, 0));
        self::assertSame(['supplier-agreement.pdf', 'document.pdf', 'annex.pdf', 'document.pdf', 'supplier-agreement.pdf', 'weirdname.pdf'], \array_column($files, 1));
        self::assertSame('%PDF annex', $files[2][2]);
        self::assertSame("%PDF-1.7\n% invented test file\n%%EOF\n", $files[0][2]);
        self::assertStringContainsString('Content-Type: application/pdf', $files[0][3]);
        // The part order and bytes are exactly those of the other libraries.
        $b = \substr($r['headers']['content-type'], \strlen('multipart/form-data; boundary='));
        self::assertStringStartsWith("--$b\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n{", $r['body']);
        self::assertStringContainsString("}\r\n--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"supplier-agreement.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7", $r['body']);
        self::assertStringEndsWith("\r\n--$b--\r\n", $r['body']);
        self::assertTrue(\is_resource($annex), 'a caller\'s resource stays open');
    }

    public function testContentTypesByExtension(): void
    {
        $c = $this->client();
        $c->envelopes->create(['title' => 'Types'], files: [
            ['name' => 'a.p7m', 'contents' => 'x'],
            ['name' => 'b.DOCX', 'contents' => 'x'],
            ['name' => 'c.jpeg', 'contents' => 'x'],
            ['name' => 'd.bin', 'contents' => 'x'],
        ]);
        $r = MockServer::get()->last();
        [, $files] = MockServer::parseMultipart($r['headers']['content-type'], $r['body']);
        $types = \array_map(static fn ($f) => \preg_match('/Content-Type: (\S+)/', $f[3], $m) === 1 ? $m[1] : '', $files);
        self::assertSame(['application/pkcs7-mime', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'image/jpeg', 'application/octet-stream'], $types);
    }

    public function testOneFileAloneIsAList(): void
    {
        $c = $this->client();
        $c->envelopes->create(['title' => 'One'], files: ['name' => 'one.pdf', 'contents' => '%PDF one']);
        $r = MockServer::get()->last();
        [, $files] = MockServer::parseMultipart($r['headers']['content-type'], $r['body']);
        self::assertSame(['one.pdf'], \array_column($files, 1));
    }

    public function testFilesWithoutBodyHaveNoDataPart(): void
    {
        $c = $this->client();
        $c->verify(['name' => 'signed.pdf', 'contents' => '%PDF signed']);
        $r = MockServer::get()->last();
        [$data, $files] = MockServer::parseMultipart($r['headers']['content-type'], $r['body']);
        self::assertNull($data);
        self::assertCount(1, $files);
        self::assertSame('file', $files[0][0]);
    }

    public function testNonSeekableStreamIsCopiedOnceAndRetried(): void
    {
        [$c, $http] = $this->fake(static function (RequestInterface $r, int $n) {
            if ($n === 1) {
                return new Response(503, ['Retry-After' => '0']);
            }
            return self::envelopeJson();
        });
        $pipe = \popen('printf "%%PDF piped"', 'r');
        self::assertIsResource($pipe);
        $c->envelopes->create(['title' => 'Piped'], files: [['name' => 'piped.pdf', 'contents' => $pipe]]);
        \pclose($pipe);
        self::assertCount(2, $http->bodies);
        self::assertSame($http->bodies[0], $http->bodies[1]);
        self::assertStringContainsString("filename=\"piped.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF piped\r\n", $http->bodies[0]);
    }

    public function testMoreThanTenFilesRefused(): void
    {
        $c = $this->client();
        try {
            $c->envelopes->create(['title' => 'x'], files: \array_fill(0, 11, ['contents' => '%PDF']));
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('too_many_files', $e->errorCode);
            self::assertSame('file', $e->param);
        }
        self::assertSame([], MockServer::get()->requests());
    }

    public function testFileOver50MbRefusedFromItsSizeAlone(): void
    {
        $c = $this->client();
        $big = new class () implements \Psr\Http\Message\StreamInterface {
            public int $reads = 0;

            public function __toString(): string
            {
                throw new \LogicException('never read');
            }

            public function close(): void
            {
            }

            public function detach()
            {
                return null;
            }

            public function getSize(): int
            {
                return 50 * 1024 * 1024 + 1;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                return false;
            }

            public function isSeekable(): bool
            {
                return true;
            }

            public function seek(int $offset, int $whence = \SEEK_SET): void
            {
            }

            public function rewind(): void
            {
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read(int $length): string
            {
                $this->reads++;
                return '';
            }

            public function getContents(): string
            {
                throw new \LogicException('never read');
            }

            public function getMetadata(?string $key = null)
            {
                return null;
            }
        };
        try {
            $c->envelopes->create(['title' => 'x'], files: [['name' => 'huge.pdf', 'contents' => $big]]);
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('file_too_large', $e->errorCode);
            self::assertSame('huge.pdf is 50.0 MB; the API takes files of at most 50 MB.', $e->getMessage());
        }
        self::assertSame(0, $big->reads);
        self::assertSame([], MockServer::get()->requests());
    }

    public function testStringContentsOver50MbRefused(): void
    {
        $c = $this->client();
        try {
            $c->verify(['name' => 'big.pdf', 'contents' => \str_repeat('x', 50 * 1024 * 1024 + 1)]);
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('file_too_large', $e->errorCode);
        }
        self::assertSame([], MockServer::get()->requests());
    }

    public function testMissingPathRefused(): void
    {
        $c = $this->client();
        try {
            $c->verify('no/such/file.pdf');
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('invalid_file', $e->errorCode);
            self::assertStringContainsString("No file at 'no/such/file.pdf'", $e->getMessage());
        }
        foreach ([42, ['no contents'], "%PDF\0bytes"] as $bad) {
            try {
                $c->verify($bad);
                self::fail('no error');
            } catch (ConfigurationException $e) {
                self::assertSame('invalid_file', $e->errorCode);
            }
        }
        self::assertSame([], MockServer::get()->requests());
    }

    public function testVerifySendsOneFile(): void
    {
        $c = $this->client();
        $out = $c->verify($this->tempFile('signed.pdf', '%PDF signed'));
        self::assertSame('verification', $out->object);
        self::assertSame('not_signed', $out->overall);
        self::assertSame(['signatures' => []], $out->report);
        $r = MockServer::get()->last();
        [, $files] = MockServer::parseMultipart($r['headers']['content-type'], $r['body']);
        self::assertCount(1, $files);
        self::assertSame('file', $files[0][0]);
    }

    public function testJsonDocumentsWithoutFiles(): void
    {
        $c = $this->client();
        $c->envelopes->create(['title' => 'Base64 route', 'documents' => [['file_name' => 'a.pdf', 'content_base64' => 'JVBERi0=']]]);
        $r = MockServer::get()->last();
        self::assertSame('application/json', $r['headers']['content-type']);
        self::assertSame('{"title":"Base64 route","documents":[{"file_name":"a.pdf","content_base64":"JVBERi0="}]}', $r['body']);
    }

    public function testEmptyWriteBodiesAreTheEmptyObjectOrNothing(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Bodies']);
        $c->envelopes->send($e->id);
        self::assertSame('', MockServer::get()->last()['body']);
        self::assertArrayNotHasKey('content-type', MockServer::get()->last()['headers']);
        try {
            $c->envelopes->void($e->id); // the mock has no void route: only the body sent matters here
        } catch (InvalidRequestException) {
        }
        self::assertSame('{}', MockServer::get()->last()['body']);
        self::assertSame('application/json', MockServer::get()->last()['headers']['content-type']);
    }

    public function testUnicodeAndSlashesAreSentAsTheyAre(): void
    {
        $c = $this->client();
        $c->envelopes->create(['title' => "Mietvertrag f\u{fc}r M\u{fc}ller / 2027", 'metadata' => ['ratio' => '1/2']]);
        self::assertSame("{\"title\":\"Mietvertrag f\u{fc}r M\u{fc}ller / 2027\",\"metadata\":{\"ratio\":\"1/2\"}}", MockServer::get()->last()['body']);
    }

    // ------------------------------------------------------------------ pages and downloads

    public function testListAllFollowsCursors(): void
    {
        $c = $this->client();
        $made = [];
        for ($i = 0; $i < 7; $i++) {
            $made[] = $c->envelopes->create(['title' => "Order $i"])->id;
        }
        $before = \count(MockServer::get()->requests());
        $seen = [];
        foreach ($c->envelopes->listAll(['limit' => 3]) as $e) {
            self::assertInstanceOf(Envelope::class, $e);
            $seen[] = $e->id;
        }
        self::assertSame(\array_reverse($made), $seen);
        $reqs = \array_slice(MockServer::get()->requests(), $before);
        self::assertSame([false, true, true], \array_map(static fn ($r) => isset($r['query']['cursor']), $reqs));
        self::assertSame($made[4], $reqs[1]['query']['cursor']);
    }

    public function testListAllWithStatusFilter(): void
    {
        $c = $this->client();
        $c->envelopes->create(['title' => 'Draft one']);
        $c->envelopes->create(['title' => 'Sent one', 'send' => true]);
        $titles = [];
        foreach ($c->envelopes->listAll(['status' => 'sent']) as $e) {
            $titles[] = $e->title;
        }
        self::assertSame(['Sent one'], $titles);
    }

    public function testGenericPaginate(): void
    {
        $c = $this->client();
        for ($i = 0; $i < 4; $i++) {
            $c->envelopes->create(['title' => "P$i"]);
        }
        self::assertCount(4, \iterator_to_array($c->paginate([$c->envelopes, 'list'], ['limit' => 1]), false));
        $raw = \iterator_to_array($c->paginate(
            static fn (array $q): mixed => $c->request('GET', '/v1/envelopes', ['limit' => $q['limit'] ?? null, 'cursor' => $q['cursor'] ?? null]),
            ['limit' => 3],
        ), false);
        self::assertCount(4, $raw);
        self::assertIsArray($raw[0]);
        $deliveries = \iterator_to_array($c->paginate([$c->webhookEndpoints, 'deliveries'], ['limit' => 2], 'whe_' . \str_repeat('1', 32)), false);
        self::assertCount(5, $deliveries);
    }

    public function testDeliveriesAllFollowsCursors(): void
    {
        $c = $this->client();
        $ids = [];
        foreach ($c->webhookEndpoints->deliveriesAll('whe_' . \str_repeat('1', 32), ['limit' => 2]) as $d) {
            $ids[] = $d->id;
        }
        self::assertSame(['whd_1', 'whd_2', 'whd_3', 'whd_4', 'whd_5'], $ids);
        self::assertSame(['', 'whd_2', 'whd_4'], \array_map(static fn ($r) => $r['query']['cursor'] ?? '', MockServer::get()->requests()));
    }

    public function testPagingStopsWhenTheNextValueRepeats(): void
    {
        $n = 0;
        [$c, $http] = $this->fake(static function () use (&$n) {
            $n++;
            return new Response(200, ['Content-Type' => 'application/json'], Stream::fromString('{"object":"list","data":[{"id":"env_' . $n . '"}],"has_more":true,"next_cursor":"same"}'));
        });
        self::assertCount(2, \iterator_to_array($c->envelopes->listAll(), false));
        self::assertCount(2, $http->requests);
    }

    public function testPagingStopsWhenTheNextValueIsNull(): void
    {
        [$c, $http] = $this->fake(static fn () => new Response(200, ['Content-Type' => 'application/json'], Stream::fromString('{"object":"list","data":[{"id":"env_1"}],"has_more":true,"next_cursor":null}')));
        self::assertCount(1, \iterator_to_array($c->envelopes->listAll(), false));
        self::assertCount(1, $http->requests);
    }

    public function testEventsAfterAndNextAfter(): void
    {
        $c = $this->client();
        $seqs = [];
        foreach ($c->events->listAll(['after' => 1, 'limit' => 2]) as $e) {
            self::assertInstanceOf(Event::class, $e);
            $seqs[] = $e->sequence;
        }
        self::assertSame([2, 3, 4, 5], $seqs);
        self::assertSame(['1', '3'], \array_map(static fn ($r) => $r['query']['after'], MockServer::get()->requests()));
        $page = $c->events->list(['after' => 5]);
        self::assertSame([], $page->data);
        self::assertSame(5, $page->nextAfter);
    }

    public function testEventsFeedNotOpenIsAClearError(): void
    {
        $c = $this->client();
        $m = MockServer::get();
        $cases = [['not_found', 'There is nothing at this path.'], ['resource_missing', 'There is nothing at this path.'], ['route_not_found', 'There is no GET /v1/events. See the reference.']];
        foreach ($cases as [$code, $message]) {
            $m->force('GET /v1/events', 404, self::error(404, $code, $message), [], 2);
            try {
                $c->events->list(['after' => 0]);
                self::fail('no error');
            } catch (InvalidRequestException $e) {
                self::assertSame(404, $e->status);
                self::assertSame('events_feed_off', $e->errorCode);
                self::assertSame('[404] ' . Errors::EVENTS_FEED_OFF, $e->getMessage());
                self::assertSame('[404] The events feed is not open for your account yet. Webhooks still deliver every event. Write to ZuvoSign to have the feed opened.', $e->getMessage());
                self::assertSame('req_mock', $e->requestId);
            }
            try {
                \iterator_to_array($c->events->listAll());
                self::fail('no error');
            } catch (InvalidRequestException $e) {
                self::assertSame('events_feed_off', $e->errorCode);
            }
        }
        // Any other error on the feed is passed on unchanged.
        $m->force('GET /v1/events', 401, self::error(401, 'api_key_revoked', 'The key was revoked.'));
        try {
            $c->events->list();
            self::fail('no error');
        } catch (AuthenticationException $e) {
            self::assertSame('api_key_revoked', $e->errorCode);
        }
    }

    public function testDownloadAndSave(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Download check']);
        $data = $c->envelopes->download($e->id, ['file' => 'original']);
        self::assertStringStartsWith('%PDF', $data->getContents());
        self::assertSame('original.pdf', $data->getFileName());
        self::assertSame('application/pdf', $data->getContentType());
        self::assertSame("%PDF-1.7\n% a tiny test file\n%%EOF\n", (string) $data->getStream());
        $dir = $this->tempDir();
        $target = "$dir/out.pdf";
        self::assertSame($target, $data->saveTo($target));
        self::assertSame($data->getContents(), \file_get_contents($target));
        try {
            $data->saveTo($target);
            self::fail('no error');
        } catch (ConfigurationException $ex) {
            self::assertSame('file_exists', $ex->errorCode);
        }
        \file_put_contents($target, 'old');
        $data->saveTo($target, overwrite: true);
        self::assertSame($data->getContents(), \file_get_contents($target));
        self::assertSame("$dir/original.pdf", $data->saveTo($dir));
        self::assertFileExists("$dir/original.pdf");
    }

    public function testDownloadFileNameIsABaseName(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Name check']);
        self::assertSame('audit trail.pdf', $c->envelopes->download($e->id, ['file' => 'audit_trail'])->getFileName());
    }

    public function testDownloadWithoutFileNameIsDownload(): void
    {
        [$c] = $this->fake(static fn () => new Response(200, ['Content-Type' => 'application/pdf; charset=binary'], Stream::fromString('%PDF')));
        $d = $c->envelopes->download('env_1');
        self::assertSame('download', $d->getFileName());
        self::assertSame('application/pdf', $d->getContentType());
    }

    public function testDownloadSendsAnyAccept(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Zip']);
        $z = $c->envelopes->download($e->id, ['file' => 'zip']);
        $r = MockServer::get()->last();
        self::assertSame('*/*', $r['headers']['accept']);
        self::assertSame(['file' => 'zip'], $r['query']);
        self::assertSame('application/zip', $z->getContentType());
        self::assertSame('envelope.zip', $z->getFileName());
    }

    public function testSetFieldsAndSend(): void
    {
        $c = $this->client();
        $e = $c->envelopes->create(['title' => 'Fields', 'recipients' => [['name' => 'Omar Haddad', 'email' => 'omar.haddad@example.com']]]);
        $rid = $e->recipients[0]->id;
        $e2 = $c->envelopes->setFields($e->id, [['recipient_id' => $rid, 'type' => 'signature', 'page' => 1, 'x' => 72, 'y' => 72]]);
        self::assertSame('PUT', MockServer::get()->last()['method']);
        self::assertSame($rid, $e2->fields[0]->recipientId);
        self::assertSame(72, $e2->fields[0]->x);
        self::assertSame('sent', $c->envelopes->send($e->id)->status);
        self::assertSame('', MockServer::get()->last()['body']);
    }

    public function testPathIdsAreEscaped(): void
    {
        $c = $this->client();
        try {
            $c->envelopes->get('../usage');
            self::fail('no error');
        } catch (InvalidRequestException) {
        }
        self::assertSame('/v1/envelopes/..%2Fusage', MockServer::get()->last()['path']);
    }

    public function testEmptyIdRefused(): void
    {
        $c = $this->client();
        try {
            $c->envelopes->get('');
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('parameter_missing', $e->errorCode);
            self::assertSame('id', $e->param);
        }
        self::assertSame([], MockServer::get()->requests());
    }

    public function testGenericRequest(): void
    {
        $c = $this->client();
        $out = $c->request('POST', '/v1/webhook-endpoints', body: ['url' => 'https://hooks.example.com/zuvosign', 'events' => ['envelope.completed']]);
        self::assertIsArray($out);
        self::assertIsString($out['secret']);
        self::assertStringStartsWith('whsec_', $out['secret']);
        self::assertStringStartsWith('zs-sdk-', MockServer::get()->last()['headers']['idempotency-key']);
        $page = $c->request('GET', '/v1/envelopes', ['limit' => 5, 'status' => null, 'flag' => true]);
        self::assertIsArray($page);
        self::assertSame('list', $page['object']);
        self::assertSame(['limit' => '5', 'flag' => 'true'], MockServer::get()->last()['query']);
        try {
            $c->request('GET', 'v1/envelopes');
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('invalid_path', $e->errorCode);
        }
        $d = $c->request('GET', '/v1/envelopes/' . $c->envelopes->create(['title' => 'Raw'])->id . '/download', binary: true);
        self::assertInstanceOf(\ZuvoSign\Download::class, $d);
    }

    public function testCallersOwnClientAndFactoriesAreUsed(): void
    {
        [$c, $http] = $this->fake(static fn () => self::envelopeJson());
        $c->envelopes->get('env_1');
        self::assertCount(1, $http->requests);
        self::assertSame('https://api.zuvosign.com/v1/envelopes/env_1', (string) $http->requests[0]->getUri());
    }

    public function testUnknownKeysOfAnAnswerAreKept(): void
    {
        $u = $this->client()->usage->get();
        self::assertSame(['brand_new_key' => 'kept'], $u->extra);
        self::assertSame('kept', $u->toArray()['brand_new_key']);
        self::assertSame(100, $u->limits->documentsPerMonth);
        self::assertNull($u->planEndsAt);
    }
}
