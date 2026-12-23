<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * A plan limit is reached, or the balance cannot pay (403 or 402).
 */
class PlanLimitException extends ApiException
{
}
