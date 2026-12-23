<?php

declare(strict_types=1);

namespace ZuvoSign\Resource;

use ZuvoSign\Generated\Params;
use ZuvoSign\Internal\Pager;
use ZuvoSign\Model\TestModeClockResponse;
use ZuvoSign\Model\TestModeDeleteDataResponse;
use ZuvoSign\Model\TestModeMailResponse;
use ZuvoSign\Model\TestModeMailResponseDataItem;

/**
 * Calls for test keys only: the test inbox, the test clock and clearing test data.
 *
 * @phpstan-import-type TestModeMailParams from Params
 * @phpstan-import-type TestModeClockParams from Params
 */
final class TestMode extends Resource
{
    /**
     * The emails test mode would have sent (nobody real gets them).
     *
     * @param TestModeMailParams $params
     */
    public function mail(array $params = []): TestModeMailResponse
    {
        return $this->core->model(TestModeMailResponse::class, 'getTestMail', [], $params);
    }

    /**
     * Every test email, across all pages.
     *
     * @param TestModeMailParams $params
     * @return \Generator<int, TestModeMailResponseDataItem, mixed, void>
     */
    public function mailAll(array $params = []): \Generator
    {
        return Pager::all($params, 'cursor', function (array $q): array {
            /** @var TestModeMailParams $q */
            $page = $this->mail($q);
            return [$page->data, $page->hasMore, $page->nextCursor];
        });
    }

    /**
     * Moves test time forward by 'hours', so reminders and expiry happen now.
     *
     * @param TestModeClockParams $params
     */
    public function clock(array $params, ?string $idempotencyKey = null): TestModeClockResponse
    {
        return $this->core->model(TestModeClockResponse::class, 'postTestClock', [], null, $params, null, $idempotencyKey);
    }

    /** Deletes every test envelope, template and test mail of this application. */
    public function deleteData(?string $idempotencyKey = null): TestModeDeleteDataResponse
    {
        return $this->core->model(TestModeDeleteDataResponse::class, 'deleteTestData', [], null, null, null, $idempotencyKey);
    }
}
