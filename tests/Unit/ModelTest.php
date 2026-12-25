<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use ZuvoSign\Model\Envelope;
use ZuvoSign\Model\Recipient;
use ZuvoSign\Model\Usage;
use ZuvoSign\Model\WebhookEndpoint;
use ZuvoSign\Tests\Support\TestCase;

final class ModelTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function envelope(): array
    {
        return [
            'id' => 'env_1', 'object' => 'envelope', 'mode' => 'test', 'title' => 'Office lease', 'status' => 'draft', 'held' => false,
            'scheduled_at' => null, 'sequential' => true, 'expires_in_days' => 30, 'reminder_days' => [2, 5], 'created_at' => '2026-12-20T10:00:00.000Z',
            'sent_at' => null, 'expires_at' => null, 'completed_at' => null, 'void_reason' => null, 'sealed' => false, 'external_id' => 'PO-7',
            'metadata' => ['unit' => '4B'],
            'documents' => [['index' => 0, 'file_name' => 'lease.pdf', 'page_count' => 2, 'page_sizes' => [[612, 792], [595.28, 841.89]], 'sha256' => 'ab', 'signed_sha256' => null, 'signed_available' => false, 'certificate_number' => null]],
            'signed_with_signers' => false,
            'recipients' => [['id' => 'rcp_1', 'object' => 'recipient', 'name' => 'Mia Chen', 'email' => 'mia.chen@example.com', 'role' => 'signer', 'order' => 1, 'status' => 'waiting', 'delivery' => 'email', 'language' => null, 'is_turn' => true, 'sent_at' => null, 'viewed_at' => null, 'signed_at' => null, 'declined_at' => null, 'decline_reason' => null, 'delivery_problem' => null]],
            'fields' => [],
        ];
    }

    public function testFromArrayAndBack(): void
    {
        $e = Envelope::fromArray(self::envelope());
        self::assertSame('Office lease', $e->title);
        self::assertSame([2, 5], $e->reminderDays);
        self::assertSame(['unit' => '4B'], $e->metadata);
        self::assertSame([[612, 792], [595.28, 841.89]], $e->documents[0]->pageSizes);
        self::assertInstanceOf(Recipient::class, $e->recipients[0]);
        self::assertTrue($e->recipients[0]->isTurn);
        self::assertSame(self::envelope(), $e->toArray());
        self::assertSame(\json_encode(self::envelope()), \json_encode($e));
    }

    public function testUnknownKeysAreKept(): void
    {
        $data = self::envelope() + ['brand_new' => ['a' => 1]];
        $recipients = $data['recipients'];
        self::assertIsArray($recipients);
        self::assertIsArray($recipients[0]);
        $recipients[0]['nickname'] = 'Mimi';
        $data['recipients'] = $recipients;
        $e = Envelope::fromArray($data);
        self::assertSame(['brand_new' => ['a' => 1]], $e->extra);
        self::assertSame(['nickname' => 'Mimi'], $e->recipients[0]->extra);
        self::assertSame($data, $e->toArray());
    }

    public function testAValueOfAnotherKindIsKeptNotLost(): void
    {
        $data = self::envelope();
        $data['expires_in_days'] = 'thirty';
        $data['reminder_days'] = [2, 'five'];
        $data['documents'] = 'none';
        $e = Envelope::fromArray($data);
        self::assertSame(0, $e->expiresInDays);
        self::assertSame([], $e->reminderDays);
        self::assertSame([], $e->documents);
        self::assertSame('thirty', $e->extra['expires_in_days']);
        self::assertSame($data, $e->toArray());
    }

    public function testMissingKeysGetEmptyValues(): void
    {
        $u = Usage::fromArray([]);
        self::assertSame('', $u->object);
        self::assertSame(0, $u->documents);
        self::assertSame(0, $u->limits->documentsPerMonth);
        self::assertFalse($u->limits->embedded);
    }

    public function testOptionalKeysStayAbsent(): void
    {
        $w = ['id' => 'whe_1', 'object' => 'webhook_endpoint', 'mode' => 'test', 'url' => 'https://hooks.example.com/zuvosign', 'description' => null, 'events' => ['envelope.completed'], 'enabled' => true, 'disabled_reason' => null, 'secret_rolling_until' => null, 'last_success_at' => null, 'created_at' => '2026-12-20T10:00:00.000Z'];
        $m = WebhookEndpoint::fromArray($w);
        self::assertNull($m->secret);
        self::assertSame($w, $m->toArray());
        $m2 = WebhookEndpoint::fromArray($w + ['secret' => 'whsec_x']);
        self::assertSame('whsec_x', $m2->secret);
    }

    public function testModelsAreReadOnly(): void
    {
        $e = Envelope::fromArray(self::envelope());
        $this->expectException(\Error::class);
        (new \ReflectionProperty($e, 'title'))->setValue($e, 'Changed');
    }

    public function testNamedConstructor(): void
    {
        $u = new \ZuvoSign\Model\UsageLimits(documentsPerMonth: 100, requestsPerMinute: 60, concurrent: 4, fileMb: 50, webhookEndpoints: 3, logDays: 30, embedded: true);
        self::assertSame(['documents_per_month' => 100, 'requests_per_minute' => 60, 'concurrent' => 4, 'file_mb' => 50, 'webhook_endpoints' => 3, 'log_days' => 30, 'embedded' => true], $u->toArray());
    }
}
