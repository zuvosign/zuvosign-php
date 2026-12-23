<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Internal\Core;

/**
 * The base of the resource groups ($client->envelopes, $client->templates, ...).
 */
abstract class Resource
{
    /** @internal */
    public function __construct(protected readonly Core $core)
    {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [];
    }
}
