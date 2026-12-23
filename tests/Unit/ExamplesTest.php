<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use ZuvoSign\Tests\Support\TestCase;

final class ExamplesTest extends TestCase
{
    public function testExamplesAreValidPhp(): void
    {
        $files = \array_merge(
            \glob(\dirname(__DIR__, 2) . '/examples/*.php') ?: [],
            \glob(\dirname(__DIR__, 2) . '/examples/laravel/*/*.php') ?: [],
            \glob(\dirname(__DIR__, 2) . '/examples/laravel/*/*/*.php') ?: [],
            \glob(\dirname(__DIR__, 2) . '/examples/laravel/*/*/*/*.php') ?: [],
        );
        self::assertGreaterThanOrEqual(6, \count($files));
        foreach ($files as $f) {
            $out = [];
            \exec(\escapeshellarg(\PHP_BINARY) . ' -l ' . \escapeshellarg($f) . ' 2>&1', $out, $code);
            self::assertSame(0, $code, $f . "\n" . \implode("\n", $out));
        }
    }
}
