<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The request got no answer in time.
 */
class ApiTimeoutException extends ApiConnectionException
{
}
