<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ZuvoSign\Exception\AuthenticationException;
use ZuvoSign\Exception\InvalidRequestException;
use ZuvoSign\Exception\PermissionDeniedException;
use ZuvoSign\Model\WebhookEndpoint;
use ZuvoSign\Webhooks;
use ZuvoSign\ZuvoSign;

/**
 * Against a real ZuvoSign API in test mode. Runs only when these are set (the ZuvoSign repository's API tests start a
 * local API and set them):
 *
 *     ZUVOSIGN_TEST_BASE_URL   for example http://127.0.0.1:4000
 *     ZUVOSIGN_TEST_KEY        a test key (zs_test_...) with the read, files, write, send and webhooks scopes
 *     ZUVOSIGN_TEST_PDF        a path to a PDF (one page or more)
 *     ZUVOSIGN_TEST_OUT        optional: a folder; the webhook secret is written to php-secret.txt in it
 *
 * Invented people at example.com only.
 */
final class IntegrationTest extends TestCase
{
    private const SIGNER = ['name' => 'Lena Ortiz', 'email' => 'lena.ortiz@example.com'];

    private static function env(string $name): string
    {
        $v = \getenv($name);
        return \is_string($v) ? $v : '';
    }

    protected function setUp(): void
    {
        if (self::env('ZUVOSIGN_TEST_BASE_URL') === '' || self::env('ZUVOSIGN_TEST_KEY') === '' || self::env('ZUVOSIGN_TEST_PDF') === '') {
            self::markTestSkipped('set ZUVOSIGN_TEST_BASE_URL, ZUVOSIGN_TEST_KEY and ZUVOSIGN_TEST_PDF to run against a real API');
        }
    }

    private static function client(): ZuvoSign
    {
        return new ZuvoSign(self::env('ZUVOSIGN_TEST_KEY'), self::env('ZUVOSIGN_TEST_BASE_URL'), maxRetries: 1);
    }

    private static function pdf(): string
    {
        $p = self::env('ZUVOSIGN_TEST_PDF');
        self::assertFileExists($p);
        return $p;
    }

    public function testTheWholeLifeOfAnEnvelope(): void
    {
        $z = self::client();
        $usage = $z->usage->get();
        self::assertSame('usage', $usage->object);
        self::assertSame('test', $usage->mode);

        $externalId = 'sdk-php-' . \bin2hex(\random_bytes(6));
        $key = 'sdk-php-create-' . \bin2hex(\random_bytes(8));
        $params = [
            'title' => 'Lease for Unit 4B',
            'external_id' => $externalId,
            'metadata' => ['unit' => '4B'],
            'recipients' => [self::SIGNER],
            'fields' => [['recipient' => 0, 'type' => 'signature', 'page' => 1, 'x' => 72, 'y' => 120, 'width' => 180, 'height' => 44]],
            'send' => false,
        ];
        $made = $z->envelopes->create($params, files: [self::pdf()], idempotencyKey: $key);
        self::assertSame('envelope', $made->object);
        self::assertSame('draft', $made->status);
        self::assertSame('test', $made->mode);
        self::assertSame(\basename(self::pdf()), $made->documents[0]->fileName);
        self::assertGreaterThanOrEqual(1, $made->documents[0]->pageCount);
        self::assertCount(1, $made->fields);
        self::assertSame(['unit' => '4B'], $made->metadata);
        $first = $z->getLastResponse();
        self::assertNotNull($first);
        self::assertSame(201, $first->status);
        self::assertFalse($first->idempotentReplayed);

        // The same Idempotency-Key and body give the stored answer, not a second envelope.
        $again = $z->envelopes->create($params, files: [self::pdf()], idempotencyKey: $key);
        self::assertSame($made->id, $again->id);
        $replay = $z->getLastResponse();
        self::assertNotNull($replay);
        self::assertTrue($replay->idempotentReplayed);
        self::assertSame('true', $replay->getHeader('Idempotent-Replayed'));

        $got = $z->envelopes->get($made->id);
        self::assertSame($made->id, $got->id);
        self::assertSame(self::SIGNER['email'], $got->recipients[0]->email);

        $updated = $z->envelopes->update($made->id, ['title' => 'Lease for Unit 4B (2027)']);
        self::assertSame('Lease for Unit 4B (2027)', $updated->title);

        $found = [];
        foreach ($z->envelopes->listAll(['external_id' => $externalId, 'limit' => 1]) as $e) {
            $found[] = $e->id;
        }
        self::assertSame([$made->id], $found);
        $drafts = [];
        foreach ($z->envelopes->listAll(['status' => 'draft', 'limit' => 1]) as $e) {
            $drafts[] = $e->id;
        }
        self::assertContains($made->id, $drafts);

        $original = $z->envelopes->download($made->id, ['file' => 'original']);
        self::assertSame('%PDF-', \substr($original->getContents(), 0, 5));
        self::assertNotSame('', $original->getFileName());

        $sent = $z->envelopes->send($made->id);
        self::assertSame('sent', $sent->status);
        $history = $z->envelopes->events($made->id);
        self::assertSame('list', $history->object);
        $mail = $z->testMode->mail(['limit' => 5]);
        self::assertSame('list', $mail->object);

        $v = $z->verify(self::pdf());
        self::assertSame('verification', $v->object);

        // A sent envelope is voided before it can be deleted (the signer has no +sign, so it waits).
        self::assertSame('voided', $z->envelopes->void($made->id, ['reason' => 'Wrong unit number'])->status);
        $gone = $z->envelopes->delete($made->id);
        self::assertSame(['id' => $made->id, 'object' => 'envelope', 'deleted' => true], $gone->toArray());
    }

    public function testErrorsFromTheRealApiComeAsTheRightClasses(): void
    {
        $z = self::client();
        try {
            $z->envelopes->get('env_' . \str_repeat('0', 32));
            self::fail('no error');
        } catch (InvalidRequestException $e) {
            self::assertSame(404, $e->status);
            self::assertSame('resource_missing', $e->errorCode);
            self::assertMatchesRegularExpression('/^req_/', (string) $e->requestId);
            self::assertStringStartsWith('[404] ', $e->getMessage());
        }
        try {
            $z->request('POST', '/v1/envelopes', body: ['title' => 'Typo', 'recipents' => []]);
            self::fail('no error');
        } catch (InvalidRequestException $e) {
            self::assertSame('parameter_invalid', $e->errorCode);
        }
        try {
            (new ZuvoSign('zs_test_' . \str_repeat('x', 40), self::env('ZUVOSIGN_TEST_BASE_URL'), maxRetries: 0))->usage->get();
            self::fail('no error');
        } catch (AuthenticationException $e) {
            self::assertSame('invalid_api_key', $e->errorCode);
        }
        try {
            $z->team->activity(['after' => 1, 'before' => 2]);
            self::fail('no error');
        } catch (InvalidRequestException | PermissionDeniedException $e) {
            self::assertNotNull($e->errorCode);
        }
    }

    public function testTheEventsFeedGivesAPageOrEventsFeedOff(): void
    {
        try {
            $page = self::client()->events->list(['after' => 0, 'limit' => 1]);
            self::assertSame('list', $page->object);
        } catch (InvalidRequestException $e) {
            self::assertSame('events_feed_off', $e->errorCode);
            self::assertSame(404, $e->status);
            self::assertStringStartsWith('[404] The events feed is not open', $e->getMessage());
            self::assertMatchesRegularExpression('/^req_/', (string) $e->requestId);
        }
    }

    public function testWebhookEndpoints(): void
    {
        $z = self::client();
        $events = ['envelope.completed', 'envelope.declined'];
        try {
            $ep = $z->webhookEndpoints->create(['url' => 'https://hooks.example.com/zuvosign', 'events' => $events, 'description' => 'Northwind leases']);
        } catch (InvalidRequestException $e) {
            // The API resolves the host before it accepts an address; where hooks.example.com has no DNS record,
            // fall back to example.com itself.
            self::assertSame('webhook_url_refused', $e->errorCode);
            self::assertSame('url', $e->param);
            $ep = $z->webhookEndpoints->create(['url' => 'https://example.com/zuvosign', 'events' => $events]);
        }
        self::assertInstanceOf(WebhookEndpoint::class, $ep);
        $secret = (string) $ep->secret;
        self::assertStringStartsWith('whsec_', $secret);
        try {
            $listed = \array_values(\array_filter($z->webhookEndpoints->list()->data, static fn (WebhookEndpoint $x) => $x->id === $ep->id));
            self::assertCount(1, $listed);
            self::assertNull($listed[0]->secret, 'the secret is shown once');

            $body = '{"id":"evt_x","object":"event","type":"test.ping","data":{"message":"hi"}}';
            self::assertSame('test.ping', Webhooks::verify($body, Webhooks::sign($body, $secret), $secret)->getType());

            // A real delivery: the API sends test.ping now and reports the receiver's answer.
            $ping = $z->webhookEndpoints->test($ep->id);
            self::assertSame('webhook_delivery', $ping->object);
            self::assertSame('succeeded', $ping->status, (string) \json_encode($ping));
            $log = $z->webhookEndpoints->deliveries($ep->id);
            self::assertContains($ping->id, \array_map(static fn ($d) => $d->id, $log->data));

            // The test harness checks the signed request it recorded with this secret.
            $out = self::env('ZUVOSIGN_TEST_OUT');
            if ($out !== '') {
                \file_put_contents($out . '/php-secret.txt', $secret);
            }
        } finally {
            $del = $z->webhookEndpoints->delete($ep->id);
            self::assertSame($ep->id, $del->id);
            self::assertTrue($del->deleted);
        }
    }

    public function testTestMail(): void
    {
        $mail = self::client()->testMode->mail(['limit' => 5]);
        self::assertSame('list', $mail->object);
        foreach (self::client()->testMode->mailAll(['limit' => 2]) as $m) {
            self::assertNotSame('', $m->id);
            break;
        }
    }
}
