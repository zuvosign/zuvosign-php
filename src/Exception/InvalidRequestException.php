<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * The request is wrong (400, 404, 409, 413, 415, 422). $param names the field when there is one.
 */
class InvalidRequestException extends ApiException
{
}
