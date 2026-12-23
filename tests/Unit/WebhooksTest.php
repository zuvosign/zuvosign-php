<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use ZuvoSign\Exception\SignatureVerificationException;
use ZuvoSign\Model\EnvelopeCompletedEvent;
use ZuvoSign\Model\Event;
use ZuvoSign\Model\TestPingEvent;
use ZuvoSign\Tests\Support\TestCase;
use ZuvoSign\Webhooks;

final class WebhooksTest extends TestCase
{
    private const EVENT = [
        'id' => 'evt_eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
        'object' => 'event',
        'sequence' => 9,
        'type' => 'envelope.completed',
        'created' => '2026-12-20T10:00:00.000Z',
        'mode' => 'test',
        'api_version' => '2026-12-17',
        'data' => ['envelope' => ['id' => 'env_11111111111111111111111111111111', 'status' => 'completed', 'external_id' => 'PO-1182']],
    ];

    private static function secret(): string
    {
        return 'whsec_' . \str_repeat('ab12', 8);
    }

    private static function other(): string
    {
        return 'whsec_' . \str_repeat('cd34', 8);
    }

    private static function body(): string
    {
        return (string) \json_encode(self::EVENT, \JSON_UNESCAPED_SLASHES);
    }

    public function testGoodSignatureGivesTheTypedEvent(): void
    {
        $header = Webhooks::sign(self::body(), self::secret(), \time());
        $event = Webhooks::verify(self::body(), $header, self::secret());
        self::assertInstanceOf(EnvelopeCompletedEvent::class, $event);
        self::assertSame('envelope.completed', $event->getType());
        self::assertSame(self::EVENT['id'], $event->getId());
        self::assertSame('env_11111111111111111111111111111111', $event->data->envelope->id);
        self::assertSame('PO-1182', $event->data->envelope->externalId);
        self::assertSame(9, $event->sequence);
        self::assertSame(self::EVENT, $event->toArray());
    }

    public function testHeaderMapInAnyCase(): void
    {
        $header = Webhooks::sign(self::body(), self::secret());
        self::assertSame('event', Webhooks::verify(self::body(), ['Content-Type' => 'application/json', 'zuvosign-signature' => $header], self::secret())->toArray()['object']);
        self::assertSame('event', Webhooks::verify(self::body(), ['ZuvoSign-Signature' => [$header]], self::secret())->toArray()['object']);
        try {
            Webhooks::verify(self::body(), ['Content-Type' => 'application/json'], self::secret());
            self::fail('no error');
        } catch (SignatureVerificationException $e) {
            self::assertSame('missing_signature', $e->errorCode);
        }
    }

    public function testSignatureMatchesTheApiFormula(): void
    {
        $t = 1766224800;
        $want = \hash_hmac('sha256', $t . '.' . self::body(), self::secret());
        self::assertSame("t=$t,v1=$want", Webhooks::sign(self::body(), self::secret(), $t));
    }

    public function testTamperedBody(): void
    {
        $header = Webhooks::sign(self::body(), self::secret());
        try {
            Webhooks::verify(\str_replace('completed', 'declined', self::body()), $header, self::secret());
            self::fail('no error');
        } catch (SignatureVerificationException $e) {
            self::assertSame('signature_mismatch', $e->errorCode);
        }
    }

    public function testWrongSecret(): void
    {
        $this->expectException(SignatureVerificationException::class);
        Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::other()), self::secret());
    }

    public function testOldAndFutureTimes(): void
    {
        $now = \time();
        $old = Webhooks::sign(self::body(), self::secret(), $now - 301);
        try {
            Webhooks::verify(self::body(), $old, self::secret(), now: $now);
            self::fail('no error');
        } catch (SignatureVerificationException $e) {
            self::assertSame('signature_too_old', $e->errorCode);
            self::assertSame('The signature is 301 seconds away from now; at most 300 is accepted.', $e->getMessage());
        }
        try {
            Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::secret(), $now + 400), self::secret(), now: $now);
            self::fail('no error');
        } catch (SignatureVerificationException $e) {
            self::assertSame('signature_too_old', $e->errorCode);
        }
        self::assertSame('event', Webhooks::verify(self::body(), $old, self::secret(), 600, $now)->toArray()['object']);
        self::assertSame('event', Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::secret(), $now - 300), self::secret(), now: $now)->toArray()['object']);
        self::assertSame('event', Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::secret(), 1), self::secret(), 0, $now)->toArray()['object']);
        try {
            Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::secret(), $now), self::secret(), -1, $now);
            self::fail('no error');
        } catch (SignatureVerificationException $e) {
            self::assertSame('signature_too_old', $e->errorCode); // as the other libraries: only 0 turns the check off
        }
    }

    public function testRolledSecretTwoV1(): void
    {
        $t = \time();
        $oldV1 = \explode('v1=', Webhooks::sign(self::body(), self::other(), $t))[1];
        $newV1 = \explode('v1=', Webhooks::sign(self::body(), self::secret(), $t))[1];
        $header = "t=$t,v1=$oldV1,v1=$newV1";
        self::assertSame('envelope.completed', Webhooks::verify(self::body(), $header, self::secret())->getType());
        self::assertSame('envelope.completed', Webhooks::verify(self::body(), $header, self::other())->getType());
        self::assertSame('envelope.completed', Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::other(), $t), [self::secret(), self::other()])->getType());
        $this->expectException(SignatureVerificationException::class);
        Webhooks::verify(self::body(), $header, 'whsec_' . \str_repeat('00', 16));
    }

    /** @return iterable<array{?string, string}> */
    public static function badHeaders(): iterable
    {
        yield [null, 'missing_signature'];
        yield ['', 'missing_signature'];
        yield ['garbage', 'invalid_signature'];
        yield ['t=abc,v1=00', 'invalid_signature'];
        yield ['t=123', 'invalid_signature'];
        yield ['v1=00', 'invalid_signature'];
        yield ["t=1,v1=\u{e9}", 'invalid_signature'];
    }

    #[DataProvider('badHeaders')]
    public function testBadHeaders(?string $header, string $code): void
    {
        try {
            Webhooks::verify(self::body(), $header, self::secret());
            self::fail('no error');
        } catch (SignatureVerificationException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    public function testNoSecret(): void
    {
        foreach (['', [], ['', '']] as $s) {
            try {
                Webhooks::verify(self::body(), Webhooks::sign(self::body(), self::secret()), $s);
                self::fail('no error');
            } catch (SignatureVerificationException $e) {
                self::assertSame('missing_secret', $e->errorCode);
            }
        }
    }

    public function testSignedBodyThatIsNotAJsonObject(): void
    {
        foreach (['not json', '[1,2]', '"text"'] as $body) {
            try {
                Webhooks::verify($body, Webhooks::sign($body, self::secret()), self::secret());
                self::fail('no error');
            } catch (SignatureVerificationException $e) {
                self::assertSame('invalid_body', $e->errorCode);
            }
        }
    }

    public function testParseHeaderSpaces(): void
    {
        self::assertSame([5, ['ab', 'cd']], Webhooks::parseHeader(' t=5 , v1=AB ,v1=cd'));
    }

    public function testUnknownTypeGivesTheGeneralEvent(): void
    {
        $body = (string) \json_encode(['type' => 'envelope.teleported'] + self::EVENT);
        $e = Webhooks::verify($body, Webhooks::sign($body, self::secret()), self::secret());
        self::assertInstanceOf(Event::class, $e);
        self::assertSame('envelope.teleported', $e->getType());
        $envelope = $e->data['envelope'] ?? null;
        self::assertIsArray($envelope);
        self::assertSame('PO-1182', $envelope['external_id'] ?? null);
    }

    public function testTestPing(): void
    {
        $body = '{"id":"evt_1","object":"event","sequence":1,"type":"test.ping","created":"2026-12-20T10:00:00.000Z","mode":"test","api_version":"2026-12-17","data":{"message":"Hello from ZuvoSign"}}';
        $e = Webhooks::verify($body, Webhooks::sign($body, self::secret()), self::secret());
        self::assertInstanceOf(TestPingEvent::class, $e);
        self::assertSame('Hello from ZuvoSign', $e->data->message);
    }
}
