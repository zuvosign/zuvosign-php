<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Model\Envelope;
use ZuvoSign\Model\TemplatesBulkSendResponse;
use ZuvoSign\Model\TemplatesCreateResponse;
use ZuvoSign\Model\TemplatesCreateShareLinkResponse;
use ZuvoSign\Model\TemplatesGetResponse;
use ZuvoSign\Model\TemplatesListResponse;

/**
 * Templates: documents with roles and fields, sent again and again.
 *
 * @phpstan-import-type TemplatesCreateParams from Params
 * @phpstan-import-type TemplatesSendParams from Params
 * @phpstan-import-type TemplatesBulkSendParams from Params
 * @phpstan-import-type TemplatesCreateShareLinkParams from Params
 */
final class Templates extends Resource
{
    public function list(): TemplatesListResponse
    {
        return $this->core->model(TemplatesListResponse::class, 'getTemplates');
    }

    public function get(string $id): TemplatesGetResponse
    {
        return $this->core->model(TemplatesGetResponse::class, 'getTemplatesById', ['id' => $id]);
    }

    /**
     * Makes a template from an envelope (envelope_id, name, roles).
     *
     * @param TemplatesCreateParams $params
     */
    public function create(array $params, ?string $idempotencyKey = null): TemplatesCreateResponse
    {
        return $this->core->model(TemplatesCreateResponse::class, 'postTemplates', [], null, $params, null, $idempotencyKey);
    }

    /** @param TemplatesSendParams $params */
    public function send(string $id, array $params, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postTemplatesByIdSend', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    /** @param TemplatesBulkSendParams $params */
    public function bulkSend(string $id, array $params, ?string $idempotencyKey = null): TemplatesBulkSendResponse
    {
        return $this->core->model(TemplatesBulkSendResponse::class, 'postTemplatesByIdBulkSend', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    /**
     * A public link for a template (live keys only).
     *
     * @param TemplatesCreateShareLinkParams $params
     */
    public function createShareLink(string $id, array $params = [], ?string $idempotencyKey = null): TemplatesCreateShareLinkResponse
    {
        return $this->core->model(TemplatesCreateShareLinkResponse::class, 'postTemplatesByIdShareLinks', ['id' => $id], null, $params, null, $idempotencyKey);
    }
}
