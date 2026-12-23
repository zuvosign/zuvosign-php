<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Model\TeamActivityResponse;
use ZuvoSign\Model\TeamGetResponse;

/**
 * @phpstan-import-type TeamActivityParams from Params
 */
final class Team extends Resource
{
    public function get(): TeamGetResponse
    {
        return $this->core->model(TeamGetResponse::class, 'getTeam');
    }

    /**
     * The team activity log.
     *
     * @param TeamActivityParams $params
     */
    public function activity(array $params = []): TeamActivityResponse
    {
        return $this->core->model(TeamActivityResponse::class, 'getTeamActivity', [], $params);
    }
}
