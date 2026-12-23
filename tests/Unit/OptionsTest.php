<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use ZuvoSign\Exception\ConfigurationException;
use ZuvoSign\Tests\Support\TestCase;
use ZuvoSign\ZuvoSign;

final class OptionsTest extends TestCase
{
    public function testKeyFromArgumentAndEnvironment(): void
    {
        $k = self::fakeKey();
        self::assertSame('test', (new ZuvoSign($k))->getMode());
        self::setEnv('ZUVOSIGN_KEY', self::fakeKey('live'));
        self::assertSame('live', (new ZuvoSign())->getMode());
        self::setEnv('ZUVOSIGN_API_KEY', $k);
        $c = new ZuvoSign();
        self::assertSame('test', $c->getMode()); // ZUVOSIGN_API_KEY comes first
        self::assertStringNotContainsString($k, \print_r($c, true));
        self::assertStringNotContainsString($k, \var_export($c, true));
        \ob_start();
        \var_dump($c);
        $dump = (string) \ob_get_clean();
        self::assertStringNotContainsString($k, $dump);
        $this->expectException(\LogicException::class);
        \serialize($c);
    }

    public function testKeyIsTrimmed(): void
    {
        self::assertSame('test', (new ZuvoSign('  ' . self::fakeKey() . "\n"))->getMode());
    }

    public function testMissingKeyIsRefusedBeforeAnyRequest(): void
    {
        try {
            new ZuvoSign();
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('missing_api_key', $e->errorCode);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'other prefix' => ['sk_test_123456789'];
        yield 'oauth prefix' => ['zs_oat_123456789012'];
        yield 'too short' => ['zs_test'];
        yield 'spaces' => ['zs_test_ab cd ef gh'];
        yield 'bearer' => ['Bearer zs_test_x'];
        yield 'cut' => ['zs_test_ab'];
        yield 'tab' => ["zs_test_ab\tcdefgh"];
    }

    #[DataProvider('badKeys')]
    public function testKeyPrefixAndShapeRefused(string $bad): void
    {
        try {
            new ZuvoSign($bad);
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('invalid_api_key', $e->errorCode);
        }
    }

    /** @return iterable<array{string}> */
    public static function badUrls(): iterable
    {
        yield ['http://api.zuvosign.com'];
        yield ['http://192.168.1.5:3000'];
        yield ['ftp://localhost'];
        yield ['https://'];
        yield ['https://u:p@api.zuvosign.com'];
        yield ['https://api.zuvosign.com/?a=1'];
        yield ['https://api.zuvosign.com/#top'];
        yield ['api.zuvosign.com'];
    }

    #[DataProvider('badUrls')]
    public function testBaseUrlMustBeHttps(string $url): void
    {
        try {
            new ZuvoSign(self::fakeKey(), $url);
            self::fail('no error');
        } catch (ConfigurationException $e) {
            self::assertSame('invalid_base_url', $e->errorCode);
        }
    }

    /** @return iterable<array{string}> */
    public static function goodUrls(): iterable
    {
        yield ['http://localhost:4000'];
        yield ['http://127.0.0.1:4000/'];
        yield ['http://[::1]:4000'];
        yield ['https://api.zuvosign.com'];
    }

    #[DataProvider('goodUrls')]
    public function testBaseUrlAllowed(string $url): void
    {
        self::assertSame(\rtrim($url, '/'), (new ZuvoSign(self::fakeKey(), $url))->getBaseUrl());
    }

    public function testBaseUrlFromEnvironmentAndDefault(): void
    {
        self::assertSame(ZuvoSign::DEFAULT_BASE_URL, (new ZuvoSign(self::fakeKey()))->getBaseUrl());
        self::setEnv('ZUVOSIGN_BASE_URL', 'http://localhost:9999');
        self::assertSame('http://localhost:9999', (new ZuvoSign(self::fakeKey()))->getBaseUrl());
    }

    public function testRetriesAndTimeoutChecked(): void
    {
        foreach ([[-1, 60.0], [3, 0.0], [3, -1.0]] as [$retries, $timeout]) {
            try {
                new ZuvoSign(self::fakeKey(), maxRetries: $retries, timeout: $timeout);
                self::fail('no error');
            } catch (ConfigurationException $e) {
                self::assertSame('invalid_option', $e->errorCode);
            }
        }
        self::assertSame('test', (new ZuvoSign(self::fakeKey(), maxRetries: 0))->getMode());
    }
}
