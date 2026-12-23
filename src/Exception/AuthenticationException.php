<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The key is missing, unknown, revoked or expired (401).
 */
class AuthenticationException extends ApiException
{
}
