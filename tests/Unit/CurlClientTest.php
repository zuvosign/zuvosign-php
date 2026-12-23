<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use ZuvoSign\Exception\ApiConnectionException;
use ZuvoSign\Exception\ApiTimeoutException;
use ZuvoSign\Http\CurlClient;
use ZuvoSign\Http\NetworkException;
use ZuvoSign\Http\Psr7\HttpFactory;
use ZuvoSign\Tests\Support\MockServer;
use ZuvoSign\Tests\Support\TestCase;
use ZuvoSign\ZuvoSign;

final class CurlClientTest extends TestCase
{
    public function testTimeoutIsAnApiTimeoutAndNotRetriedForever(): void
    {
        $base = $this->mock()->base;
        $c = new ZuvoSign(self::fakeKey(), $base, maxRetries: 0, timeout: 1.0, sleep: $this->sleeper());
        $start = \microtime(true);
        try {
            $c->request('GET', '/__mock/slow', ['seconds' => 3]);
            self::fail('no error');
        } catch (ApiTimeoutException $e) {
            self::assertSame('timeout', $e->errorCode);
            self::assertSame("No answer from $base within 1 seconds.", $e->getMessage());
            self::assertInstanceOf(NetworkException::class, $e->getPrevious());
        }
        self::assertLessThan(2.9, \microtime(true) - $start);
    }

    public function testConnectionRefused(): void
    {
        $sock = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($sock);
        $name = (string) \stream_socket_get_name($sock, false);
        \fclose($sock);
        $c = new ZuvoSign(self::fakeKey(), 'http://' . $name, maxRetries: 2, sleep: $this->sleeper());
        try {
            $c->usage->get();
            self::fail('no error');
        } catch (ApiConnectionException $e) {
            self::assertNotInstanceOf(ApiTimeoutException::class, $e);
            self::assertSame('connection_error', $e->errorCode);
            self::assertSame("Could not reach http://$name: NetworkException.", $e->getMessage());
        }
        self::assertCount(2, $this->sleeps);
    }

    public function testLargeFileIsStreamedNotLoaded(): void
    {
        $c = $this->client();
        $path = $this->tempFile('big-scan.pdf', '%PDF-1.7' . \str_repeat("\n% filler line of an invented scan", 600_000));
        $size = (int) \filesize($path);
        self::assertGreaterThan(20_000_000, $size);
        if (\function_exists('memory_reset_peak_usage')) {
            \memory_reset_peak_usage();
        }
        $before = \memory_get_usage();
        $c->envelopes->create(['title' => 'Big scan'], files: [$path]);
        $peak = \memory_get_peak_usage() - $before;
        $r = MockServer::get()->last();
        [, $files] = MockServer::parseMultipart($r['headers']['content-type'], $r['body']);
        self::assertSame($size, \strlen($files[0][2]));
        self::assertSame((string) \strlen($r['body']), $r['headers']['content-length']);
        if (\function_exists('memory_reset_peak_usage')) {
            self::assertLessThan(8_000_000, $peak, 'the file went through memory');
        }
    }

    public function testTheBuiltInClientIsUsedWithoutAnyOtherAndSendsPlainHttp11(): void
    {
        $c = $this->client();
        $c->usage->get();
        self::assertSame('zuvosign-php/' . \ZuvoSign\Version::VERSION, MockServer::get()->last()['headers']['user-agent']);
        self::assertArrayNotHasKey('expect', MockServer::get()->last()['headers']);
    }

    public function testOnlyHttpAndHttps(): void
    {
        $f = new HttpFactory();
        $this->expectException(\Psr\Http\Client\RequestExceptionInterface::class);
        (new CurlClient())->sendRequest($f->createRequest('GET', 'ftp://127.0.0.1/file'));
    }

    public function testTimeoutMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CurlClient(0.0);
    }
}
