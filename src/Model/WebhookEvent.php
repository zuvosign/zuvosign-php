<?php

declare(strict_types=1);

namespace ZuvoSign\Model;

/**
 * An event as a webhook endpoint receives it. Webhooks::verify() gives the class of its type (for example
 * EnvelopeCompletedEvent), or Event for a type this version does not know yet.
 *
 *     if ($event instanceof EnvelopeCompletedEvent) {
 *         $envelopeId = $event->data->envelope->id;
 *     }
 */
interface WebhookEvent
{
    /** evt_..., the same in every delivery of this event. */
    public function getId(): string;

    /** For example envelope.completed. */
    public function getType(): string;

    /** @return array<string, mixed> */
    public function toArray(): array;
}
