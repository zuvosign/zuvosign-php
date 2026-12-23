<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use ZuvoSign\Tests\Support\TestCase;
use ZuvoSign\Version;

final class VersionTest extends TestCase
{
    public function testTheVersionIsTheChangelogsNewest(): void
    {
        $log = (string) \file_get_contents(\dirname(__DIR__, 2) . '/CHANGELOG.md');
        self::assertSame(1, \preg_match('/^## (\d+\.\d+\.\d+) /m', $log, $m));
        self::assertSame(Version::VERSION, $m[1] ?? '');
        self::assertSame('zuvosign-php/' . Version::VERSION, Version::USER_AGENT);
    }

    public function testComposerJsonHasNoVersionOfItsOwn(): void
    {
        $composer = \json_decode((string) \file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true);
        self::assertIsArray($composer);
        self::assertArrayNotHasKey('version', $composer, 'Packagist reads the version from the git tag');
        self::assertSame('zuvosign/zuvosign-php', $composer['name']);
    }
}
