<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Support;

use ZuvoSign\ZuvoSign;

/**
 * Shared helpers: invented keys (made from parts, so secret scanners stay quiet), a clean environment, the mock API.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    private const ENV = ['ZUVOSIGN_API_KEY', 'ZUVOSIGN_KEY', 'ZUVOSIGN_BASE_URL'];

    /** @var list<float> */
    protected array $sleeps = [];
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $k) {
            self::unsetEnv($k);
        }
        $this->sleeps = [];
    }

    protected function tearDown(): void
    {
        foreach (self::ENV as $k) {
            self::unsetEnv($k);
        }
        foreach ($this->tmp as $p) {
            if (\is_dir($p)) {
                foreach (\glob($p . '/*') ?: [] as $f) {
                    @\unlink($f);
                }
                @\rmdir($p);
            } else {
                @\unlink($p);
            }
        }
    }

    protected static function setEnv(string $name, string $value): void
    {
        \putenv("$name=$value");
        $_ENV[$name] = $value;
    }

    protected static function unsetEnv(string $name): void
    {
        \putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    protected static function fakeKey(string $mode = 'test'): string
    {
        return 'zs_' . $mode . '_' . \bin2hex(\random_bytes(16));
    }

    protected function mock(): MockServer
    {
        $m = MockServer::get();
        $m->reset();
        return $m;
    }

    protected function sleeper(): \Closure
    {
        return function (float $s): void {
            $this->sleeps[] = $s;
        };
    }

    protected function client(int $maxRetries = 3, ?string $apiVersion = null): ZuvoSign
    {
        return new ZuvoSign(self::fakeKey(), $this->mock()->base, maxRetries: $maxRetries, apiVersion: $apiVersion, sleep: $this->sleeper());
    }

    protected function tempFile(string $name, string $contents): string
    {
        $dir = \sys_get_temp_dir() . '/zs-php-' . \bin2hex(\random_bytes(6));
        \mkdir($dir);
        $this->tmp[] = $dir;
        $path = "$dir/$name";
        \file_put_contents($path, $contents);
        return $path;
    }

    protected function tempDir(): string
    {
        $dir = \sys_get_temp_dir() . '/zs-php-' . \bin2hex(\random_bytes(6));
        \mkdir($dir);
        $this->tmp[] = $dir;
        return $dir;
    }
}
