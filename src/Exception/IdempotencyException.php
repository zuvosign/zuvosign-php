<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The Idempotency-Key is not valid, still in use, or was used with another request.
 */
class IdempotencyException extends ApiException
{
}
