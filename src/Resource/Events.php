<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Exception\ApiException;
use ZuvoSign\Generated\Params;
use ZuvoSign\Internal\Errors;
use ZuvoSign\Internal\Pager;
use ZuvoSign\Model\Event;
use ZuvoSign\Model\EventsListResponse;

/**
 * Events in sequence order, to catch up on missed webhook deliveries.
 *
 * The feed is opened account by account. Until it is open for yours, list() throws an InvalidRequestException with
 * the code events_feed_off, and webhooks still deliver every event.
 *
 * @phpstan-import-type EventsListParams from Params
 */
final class Events extends Resource
{
    /**
     * Events after the sequence number 'after', oldest first (data, hasMore, nextAfter).
     *
     * @param EventsListParams $params
     */
    public function list(array $params = []): EventsListResponse
    {
        try {
            return $this->core->model(EventsListResponse::class, 'getEvents', [], $params);
        } catch (ApiException $e) {
            throw Errors::eventsFeed($e);
        }
    }

    /**
     * Every event after 'after', across all pages.
     *
     * @param EventsListParams $params
     * @return \Generator<int, Event, mixed, void>
     */
    public function listAll(array $params = []): \Generator
    {
        return Pager::all($params, 'after', function (array $q): array {
            /** @var EventsListParams $q */
            $page = $this->list($q);
            return [$page->data, $page->hasMore, $page->nextAfter];
        });
    }
}
