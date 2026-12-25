<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Model\LabelsCreateResponse;
use ZuvoSign\Model\LabelsDeleteResponse;
use ZuvoSign\Model\LabelsListResponse;
use ZuvoSign\Model\LabelsUpdateResponse;

/**
 * The documents organiser's labels (23 Dec 2026), private to your account or team. The API answers 404 with
 * organiser_off while labels are not turned on for your account.
 *
 * @phpstan-import-type LabelsCreateParams from Params
 * @phpstan-import-type LabelsUpdateParams from Params
 */
final class Labels extends Resource
{
    public function list(): LabelsListResponse
    {
        return $this->core->model(LabelsListResponse::class, 'getLabels');
    }

    /** @param LabelsCreateParams $params */
    public function create(array $params, ?string $idempotencyKey = null): LabelsCreateResponse
    {
        return $this->core->model(LabelsCreateResponse::class, 'postLabels', [], null, $params, null, $idempotencyKey);
    }

    /** @param LabelsUpdateParams $params */
    public function update(string $id, array $params, ?string $idempotencyKey = null): LabelsUpdateResponse
    {
        return $this->core->model(LabelsUpdateResponse::class, 'patchLabelsById', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    public function delete(string $id, ?string $idempotencyKey = null): LabelsDeleteResponse
    {
        return $this->core->model(LabelsDeleteResponse::class, 'deleteLabelsById', ['id' => $id], null, null, null, $idempotencyKey);
    }
}
