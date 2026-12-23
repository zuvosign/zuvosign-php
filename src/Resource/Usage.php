<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Model\Usage as UsageModel;

final class Usage extends Resource
{
    /** This month's documents and calls, and the plan's limits. */
    public function get(): UsageModel
    {
        return $this->core->model(UsageModel::class, 'getUsage');
    }
}
