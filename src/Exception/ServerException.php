<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * A failure on the API's side (5xx). Retrying with the same Idempotency-Key is safe.
 */
class ServerException extends ApiException
{
}
