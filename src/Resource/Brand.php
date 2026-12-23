<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Model\BrandGetResponse;

final class Brand extends Resource
{
    /** The team's brand as signers see it (Pro). */
    public function get(): BrandGetResponse
    {
        return $this->core->model(BrandGetResponse::class, 'getBrand');
    }
}
