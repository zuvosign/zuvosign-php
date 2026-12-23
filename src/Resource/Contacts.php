<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Model\ContactsCreateResponse;
use ZuvoSign\Model\ContactsDeleteResponse;
use ZuvoSign\Model\ContactsListResponse;

/**
 * @phpstan-import-type ContactsListParams from Params
 * @phpstan-import-type ContactsCreateParams from Params
 */
final class Contacts extends Resource
{
    /** @param ContactsListParams $params */
    public function list(array $params = []): ContactsListResponse
    {
        return $this->core->model(ContactsListResponse::class, 'getContacts', [], $params);
    }

    /** @param ContactsCreateParams $params */
    public function create(array $params, ?string $idempotencyKey = null): ContactsCreateResponse
    {
        return $this->core->model(ContactsCreateResponse::class, 'postContacts', [], null, $params, null, $idempotencyKey);
    }

    public function delete(string $id, ?string $idempotencyKey = null): ContactsDeleteResponse
    {
        return $this->core->model(ContactsDeleteResponse::class, 'deleteContactsById', ['id' => $id], null, null, null, $idempotencyKey);
    }
}
