<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use ZuvoSign\Download;
use ZuvoSign\Generated\Api;
use ZuvoSign\Generated\Operations;
use ZuvoSign\Tests\Support\TestCase;
use ZuvoSign\ZuvoSign;

final class GeneratedTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function testGeneratedFilesAreFresh(): void
    {
        $out = [];
        \exec(\escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg(self::root() . '/scripts/generate.php') . ' --check 2>&1', $out, $code);
        self::assertSame(0, $code, \implode("\n", $out));
    }

    public function testTheGeneratorRefusesAnOperationWithoutAName(): void
    {
        $doc = \json_decode((string) \file_get_contents(self::root() . '/openapi.json'), true);
        self::assertIsArray($doc);
        $paths = $doc['paths'];
        self::assertIsArray($paths);
        $paths['/v1/brand-new'] = ['get' => ['operationId' => 'getBrandNew', 'responses' => []]];
        unset($paths['/v1/brand']);
        $doc['paths'] = $paths;
        $spec = \tempnam(\sys_get_temp_dir(), 'zs-spec-');
        \file_put_contents($spec, (string) \json_encode($doc));
        $out = [];
        \exec(\escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg(self::root() . '/scripts/generate.php') . ' --check --spec=' . \escapeshellarg($spec) . ' 2>&1', $out, $code);
        \unlink($spec);
        self::assertSame(1, $code);
        self::assertStringContainsString('no SDK name yet', \implode("\n", $out));
        self::assertStringContainsString('getBrandNew', \implode("\n", $out));

        unset($paths['/v1/brand-new']);
        $doc['paths'] = $paths;
        $spec = \tempnam(\sys_get_temp_dir(), 'zs-spec-');
        \file_put_contents($spec, (string) \json_encode($doc));
        $out = [];
        \exec(\escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg(self::root() . '/scripts/generate.php') . ' --check --spec=' . \escapeshellarg($spec) . ' 2>&1', $out, $code);
        \unlink($spec);
        self::assertSame(1, $code);
        self::assertStringContainsString('NAMES lists operations the document no longer has: getBrand', \implode("\n", $out));
    }

    public function testTheCopyIsTheUpstreamDocument(): void
    {
        $upstream = \dirname(self::root(), 2) . '/web/lib/devdocs/openapi.json';
        if (!\is_file($upstream)) {
            self::markTestSkipped('outside the ZuvoSign repository there is no upstream document');
        }
        self::assertSame(\file_get_contents($upstream), \file_get_contents(self::root() . '/openapi.json'));
    }

    public function testFiftyThreeOperationsEachWithATypedMethod(): void
    {
        self::assertCount(53, Operations::ALL);
        $client = new ZuvoSign(self::fakeKey());
        foreach (Operations::ALL as $id => $op) {
            $target = $op['resource'] === 'client' ? $client : $client->{$op['resource']};
            self::assertTrue(\method_exists($target, $op['name']), "$id: {$op['resource']}->{$op['name']}() is missing");
            $type = (new \ReflectionMethod($target, $op['name']))->getReturnType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type, $id);
            $want = $op['response'] ?? Download::class;
            self::assertSame($want, $type->getName(), "$id returns the generated type");
            // The method calls this very operation.
            $src = (string) \file_get_contents((string) (new \ReflectionMethod($target, $op['name']))->getFileName());
            self::assertStringContainsString("'$id'", $src, "$id is called by its method");
        }
    }

    public function testTheNamesAreThoseOfThePythonLibrary(): void
    {
        $py = \dirname(self::root()) . '/sdk-python/scripts/generate.py';
        if (!\is_file($py)) {
            self::markTestSkipped('outside the ZuvoSign repository there is no Python library to compare with');
        }
        \preg_match_all('/"(\w+)": \("(\w+)", "(\w+)"\),/', (string) \file_get_contents($py), $m, \PREG_SET_ORDER);
        self::assertCount(53, $m); // 48 + the five label operations of the documents organiser (zs-join-dec23)
        $camel = static fn (string $s): string => \lcfirst(\str_replace(' ', '', \ucwords(\str_replace('_', ' ', $s))));
        foreach ($m as [, $id, $res, $name]) {
            self::assertArrayHasKey($id, Operations::ALL);
            self::assertSame($camel($res), Operations::ALL[$id]['resource'], $id);
            self::assertSame($camel($name), Operations::ALL[$id]['name'], $id);
        }
    }

    public function testOperationTableShape(): void
    {
        self::assertSame('cursor', Operations::ALL['getEnvelopes']['cursorParam']);
        self::assertSame('next_after', Operations::ALL['getEvents']['nextField']);
        self::assertSame(true, Operations::ALL['postEnvelopes']['multipart']);
        self::assertSame(true, Operations::ALL['postVerify']['multipart']);
        self::assertSame(true, Operations::ALL['getEnvelopesByIdDownload']['binary']);
        foreach (Operations::ALL as $op) {
            self::assertStringStartsWith('/v1/', $op['path']);
        }
        $paged = \array_keys(\array_filter(Operations::ALL, static fn ($o) => $o['cursorParam'] !== null));
        \sort($paged);
        self::assertSame(['getEnvelopes', 'getEvents', 'getTestMail', 'getWebhookEndpointsByIdDeliveries'], $paged);
    }

    public function testApiFacts(): void
    {
        self::assertCount(15, Api::WEBHOOK_EVENT_TYPES);
        self::assertContains('envelope.completed', Api::WEBHOOK_EVENT_TYPES);
        self::assertContains('resource_missing', Api::ERROR_CODES);
        self::assertSame(Api::WEBHOOK_EVENT_TYPES, \array_keys(Api::WEBHOOK_EVENT_CLASSES));
        self::assertSame(Operations::API_VERSION, Api::VERSION);
    }

    public function testEveryGeneratedFileSaysSo(): void
    {
        foreach (\array_merge(\glob(self::root() . '/src/Model/*.php') ?: [], \glob(self::root() . '/src/Generated/*.php') ?: []) as $f) {
            if (\in_array(\basename($f), ['Model.php', 'WebhookEvent.php'], true)) {
                continue;
            }
            self::assertStringContainsString('GENERATED by scripts/generate.php', (string) \file_get_contents($f), $f);
            self::assertStringContainsString('Do not edit by hand.', (string) \file_get_contents($f), $f);
        }
    }
}
