<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * Too many requests (429). $retryAfter holds the seconds to wait.
 */
class RateLimitException extends ApiException
{
}
