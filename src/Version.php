<?php

declare(strict_types=1);

namespace ZuvoSign;

/**
 * The version of this library: the one place it is written. The User-Agent header carries it.
 */
final class Version
{
    public const VERSION = '0.1.0';

    public const USER_AGENT = 'zuvosign-php/' . self::VERSION;
}
