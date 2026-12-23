<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The request got no answer (network down, DNS, connection refused or reset).
 */
class ApiConnectionException extends ZuvoSignException
{
}
