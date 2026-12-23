<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Internal\Pager;
use ZuvoSign\Model\WebhookDelivery;
use ZuvoSign\Model\WebhookEndpoint;
use ZuvoSign\Model\WebhookEndpointsDeleteResponse;
use ZuvoSign\Model\WebhookEndpointsDeliveriesResponse;
use ZuvoSign\Model\WebhookEndpointsListResponse;

/**
 * Webhook endpoints and their deliveries.
 *
 * @phpstan-import-type WebhookEndpointsCreateParams from Params
 * @phpstan-import-type WebhookEndpointsUpdateParams from Params
 * @phpstan-import-type WebhookEndpointsRollSecretParams from Params
 * @phpstan-import-type WebhookEndpointsDeliveriesParams from Params
 */
final class WebhookEndpoints extends Resource
{
    /**
     * Adds an endpoint (url, events). The signing secret is in this answer only: keep it.
     *
     * @param WebhookEndpointsCreateParams $params
     */
    public function create(array $params, ?string $idempotencyKey = null): WebhookEndpoint
    {
        return $this->core->model(WebhookEndpoint::class, 'postWebhookEndpoints', [], null, $params, null, $idempotencyKey);
    }

    public function list(): WebhookEndpointsListResponse
    {
        return $this->core->model(WebhookEndpointsListResponse::class, 'getWebhookEndpoints');
    }

    public function get(string $id): WebhookEndpoint
    {
        return $this->core->model(WebhookEndpoint::class, 'getWebhookEndpointsById', ['id' => $id]);
    }

    /** @param WebhookEndpointsUpdateParams $params */
    public function update(string $id, array $params = [], ?string $idempotencyKey = null): WebhookEndpoint
    {
        return $this->core->model(WebhookEndpoint::class, 'patchWebhookEndpointsById', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    public function delete(string $id, ?string $idempotencyKey = null): WebhookEndpointsDeleteResponse
    {
        return $this->core->model(WebhookEndpointsDeleteResponse::class, 'deleteWebhookEndpointsById', ['id' => $id], null, null, null, $idempotencyKey);
    }

    /**
     * A new secret; the old one keeps working for overlap_hours, so both sign while you switch.
     *
     * @param WebhookEndpointsRollSecretParams $params
     */
    public function rollSecret(string $id, array $params = [], ?string $idempotencyKey = null): WebhookEndpoint
    {
        return $this->core->model(WebhookEndpoint::class, 'postWebhookEndpointsByIdRollSecret', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    /** Sends a test.ping event to the endpoint now. */
    public function test(string $id, ?string $idempotencyKey = null): WebhookDelivery
    {
        return $this->core->model(WebhookDelivery::class, 'postWebhookEndpointsByIdTest', ['id' => $id], null, null, null, $idempotencyKey);
    }

    /**
     * One page of an endpoint's deliveries, newest first.
     *
     * @param WebhookEndpointsDeliveriesParams $params
     */
    public function deliveries(string $id, array $params = []): WebhookEndpointsDeliveriesResponse
    {
        return $this->core->model(WebhookEndpointsDeliveriesResponse::class, 'getWebhookEndpointsByIdDeliveries', ['id' => $id], $params);
    }

    /**
     * Every delivery of an endpoint, across all pages.
     *
     * @param WebhookEndpointsDeliveriesParams $params
     * @return \Generator<int, WebhookDelivery, mixed, void>
     */
    public function deliveriesAll(string $id, array $params = []): \Generator
    {
        return Pager::all($params, 'cursor', function (array $q) use ($id): array {
            /** @var WebhookEndpointsDeliveriesParams $q */
            $page = $this->deliveries($id, $q);
            return [$page->data, $page->hasMore, $page->nextCursor];
        });
    }

    public function resendDelivery(string $deliveryId, ?string $idempotencyKey = null): WebhookDelivery
    {
        return $this->core->model(WebhookDelivery::class, 'postWebhookDeliveriesByIdResend', ['id' => $deliveryId], null, null, null, $idempotencyKey);
    }
}
