<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Model\Envelope;

/**
 * The people on an envelope.
 *
 * @phpstan-import-type RecipientsAddParams from Params
 * @phpstan-import-type RecipientsUpdateParams from Params
 * @phpstan-import-type RecipientsReplaceParams from Params
 */
final class Recipients extends Resource
{
    /** @param RecipientsAddParams $params */
    public function add(string $envelopeId, array $params, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdRecipients', ['id' => $envelopeId], null, $params, null, $idempotencyKey);
    }

    /** @param RecipientsUpdateParams $params */
    public function update(string $envelopeId, string $recipientId, array $params = [], ?string $idempotencyKey = null): Envelope
    {
        $path = ['id' => $envelopeId, 'recipient_id' => $recipientId];
        return $this->core->model(Envelope::class, 'patchEnvelopesByIdRecipientsByRecipientId', $path, null, $params, null, $idempotencyKey);
    }

    public function remove(string $envelopeId, string $recipientId, ?string $idempotencyKey = null): Envelope
    {
        $path = ['id' => $envelopeId, 'recipient_id' => $recipientId];
        return $this->core->model(Envelope::class, 'deleteEnvelopesByIdRecipientsByRecipientId', $path, null, null, null, $idempotencyKey);
    }

    /**
     * Puts someone else in a person's place after sending (their old link stops working).
     *
     * @param RecipientsReplaceParams $params
     */
    public function replace(string $envelopeId, string $recipientId, array $params, ?string $idempotencyKey = null): Envelope
    {
        $path = ['id' => $envelopeId, 'recipient_id' => $recipientId];
        return $this->core->model(Envelope::class, 'postEnvelopesByIdRecipientsByRecipientIdReplace', $path, null, $params, null, $idempotencyKey);
    }
}
