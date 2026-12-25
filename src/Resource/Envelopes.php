<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Download;
use ZuvoSign\Generated\Params;
use ZuvoSign\Internal\Pager;
use ZuvoSign\Model\Envelope;
use ZuvoSign\Model\EnvelopesDeleteResponse;
use ZuvoSign\Model\EnvelopesEmbeddedSigningResponse;
use ZuvoSign\Model\EnvelopesEventsResponse;
use ZuvoSign\Model\EnvelopesListResponse;

/**
 * Envelopes: documents, the people who sign them and their fields.
 *
 * Every write takes idempotencyKey; without it the library makes one and keeps it for every retry.
 *
 * @phpstan-import-type EnvelopesCreateParams from Params
 * @phpstan-import-type EnvelopesListParams from Params
 * @phpstan-import-type EnvelopesUpdateParams from Params
 * @phpstan-import-type EnvelopesAddDocumentParams from Params
 * @phpstan-import-type EnvelopesSetFieldsParamsField from Params
 * @phpstan-import-type EnvelopesUseFormFieldsParams from Params
 * @phpstan-import-type EnvelopesScheduleParams from Params
 * @phpstan-import-type EnvelopesVoidParams from Params
 * @phpstan-import-type EnvelopesRemindParams from Params
 * @phpstan-import-type EnvelopesDownloadParams from Params
 * @phpstan-import-type EnvelopesEmbeddedSigningParams from Params
 * @phpstan-import-type EnvelopesSetLabelsParams from Params
 */
final class Envelopes extends Resource
{
    /**
     * Makes an envelope as a draft, or sends it at once with 'send' => true.
     *
     * With $files the files go as multipart parts; without, give 'documents' => [['file_name' => ..., 'content_base64' => ...]].
     * A file is a path, an SplFileInfo, a PSR-7 stream, a resource, or ['name' => ..., 'contents' => ...].
     *
     * @param EnvelopesCreateParams $params
     * @param mixed $files one file or a list of at most 10
     */
    public function create(array $params = [], mixed $files = null, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopes', [], null, $params, $files, $idempotencyKey);
    }

    /**
     * One page of envelopes, newest first (data, hasMore, nextCursor).
     *
     * @param EnvelopesListParams $params
     */
    public function list(array $params = []): EnvelopesListResponse
    {
        return $this->core->model(EnvelopesListResponse::class, 'getEnvelopes', [], $params);
    }

    /**
     * Every envelope that matches, across all pages.
     *
     * @param EnvelopesListParams $params
     * @return \Generator<int, Envelope, mixed, void>
     */
    public function listAll(array $params = []): \Generator
    {
        return Pager::all($params, 'cursor', function (array $q): array {
            /** @var EnvelopesListParams $q */
            $page = $this->list($q);
            return [$page->data, $page->hasMore, $page->nextCursor];
        });
    }

    public function get(string $id): Envelope
    {
        return $this->core->model(Envelope::class, 'getEnvelopesById', ['id' => $id]);
    }

    /**
     * Changes a draft's settings (title, message, order, expiry, reminders, external_id, metadata).
     *
     * @param EnvelopesUpdateParams $params
     */
    public function update(string $id, array $params = [], ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'patchEnvelopesById', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    public function delete(string $id, ?string $idempotencyKey = null): EnvelopesDeleteResponse
    {
        return $this->core->model(EnvelopesDeleteResponse::class, 'deleteEnvelopesById', ['id' => $id], null, null, null, $idempotencyKey);
    }

    /**
     * Adds one document to a draft: a file, or 'file_name' and 'content_base64' in $params.
     *
     * @param EnvelopesAddDocumentParams|array{} $params
     */
    public function addDocument(string $id, mixed $file = null, array $params = [], ?string $idempotencyKey = null): Envelope
    {
        if ($file !== null) {
            return $this->core->model(Envelope::class, 'postEnvelopesByIdDocuments', ['id' => $id], null, null, [$file], $idempotencyKey);
        }
        return $this->core->model(Envelope::class, 'postEnvelopesByIdDocuments', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    public function removeDocument(string $id, int $index, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'deleteEnvelopesByIdDocumentsByIndex', ['id' => $id, 'index' => $index], null, null, null, $idempotencyKey);
    }

    /**
     * Replaces every field of a draft.
     *
     * @param list<EnvelopesSetFieldsParamsField> $fields
     */
    public function setFields(string $id, array $fields, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'putEnvelopesByIdFields', ['id' => $id], null, ['fields' => \array_values($fields)], null, $idempotencyKey);
    }

    /**
     * Turns the PDF's own form fields of document $index into fields for one person (recipient_id).
     *
     * @param EnvelopesUseFormFieldsParams $params
     */
    public function useFormFields(string $id, int $index, array $params, ?string $idempotencyKey = null): Envelope
    {
        $path = ['id' => $id, 'index' => $index];
        return $this->core->model(Envelope::class, 'postEnvelopesByIdDocumentsByIndexUseFormFields', $path, null, $params, null, $idempotencyKey);
    }

    public function send(string $id, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdSend', ['id' => $id], null, null, null, $idempotencyKey);
    }

    /**
     * Sends later: send_at (and send_zone).
     *
     * @param EnvelopesScheduleParams $params
     */
    public function schedule(string $id, array $params, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdSchedule', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    /**
     * Stops a sent envelope (reason is optional).
     *
     * @param EnvelopesVoidParams $params
     */
    public function void(string $id, array $params = [], ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdVoid', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    /**
     * Reminds everyone whose turn it is, or one person (recipient_id).
     *
     * @param EnvelopesRemindParams $params
     */
    public function remind(string $id, array $params = [], ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdRemind', ['id' => $id], null, $params, null, $idempotencyKey);
    }

    /** A new draft copied from this envelope, to fix and send again. */
    public function correct(string $id, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdCorrect', ['id' => $id], null, null, null, $idempotencyKey);
    }

    /** The envelope's history. */
    public function events(string $id): EnvelopesEventsResponse
    {
        return $this->core->model(EnvelopesEventsResponse::class, 'getEnvelopesByIdEvents', ['id' => $id]);
    }

    /**
     * The file as a stream: 'file' => 'signed' (the default), 'original', 'audit_trail' or 'zip'; 'document' => index.
     *
     *     $client->envelopes->download('env_...', ['file' => 'signed'])->saveTo('signed.pdf');
     *
     * @param EnvelopesDownloadParams $params
     */
    public function download(string $id, array $params = []): Download
    {
        $out = $this->core->call('getEnvelopesByIdDownload', ['id' => $id], $params);
        if (!$out instanceof Download) {
            throw new \LogicException('A download answers a file.');
        }
        return $out;
    }

    /**
     * A one-time URL (5 minutes) that shows an embedded person the signing page inside your own site.
     *
     * @param EnvelopesEmbeddedSigningParams $params
     */
    public function embeddedSigning(string $id, string $recipientId, array $params, ?string $idempotencyKey = null): EnvelopesEmbeddedSigningResponse
    {
        return $this->core->model(
            EnvelopesEmbeddedSigningResponse::class,
            'postEnvelopesByIdRecipientsByRecipientIdEmbeddedSigning',
            ['id' => $id, 'recipient_id' => $recipientId],
            null,
            $params,
            null,
            $idempotencyKey,
        );
    }

    /**
     * Sets an envelope's labels (the documents organiser; turned on per account). Give 'add' => [label ids] and or 'remove' => [label ids].
     *
     * @param EnvelopesSetLabelsParams $params
     */
    public function setLabels(string $id, array $params, ?string $idempotencyKey = null): Envelope
    {
        return $this->core->model(Envelope::class, 'postEnvelopesByIdLabels', ['id' => $id], null, $params, null, $idempotencyKey);
    }
}
