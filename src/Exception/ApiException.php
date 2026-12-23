<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The API answered, and the answer is an error. $status and $errorCode say which.
 */
class ApiException extends ZuvoSignException
{
}
