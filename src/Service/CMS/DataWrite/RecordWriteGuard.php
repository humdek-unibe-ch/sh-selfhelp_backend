<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataWrite;

use App\Entity\DataRow;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Plugin\Resource\RegisteredResourceTypes;
use App\Service\Auth\UserContextService;
use App\Service\CMS\DataColumnService;
use App\Service\CMS\DataRevision\ContentRef;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\LockedRecord;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\Core\BaseService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The checks that run before a record is written, restored or marked: what an
 * interactive write may name, which content reference a write may store, whose
 * record the caller may change, and the record lock with the version it guards.
 * {@see \App\Service\CMS\DataService} calls them in its write protocol;
 * {@see RecordRowWriter}, {@see RecordRestoreService} and {@see RecordExclusionService}
 * take the same lock the same way.
 */
class RecordWriteGuard extends BaseService
{
    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly DataColumnService $dataColumnService,
        private readonly DataRevisionService $dataRevisionService,
        private readonly RegisteredResourceTypes $resourceTypes,
    ) {
    }

    /**
     * A person's request is untrusted: the owner of a record and the other row metadata are
     * derived by the server, and the record an update changes is named by its number, nothing else.
     * `trigger_type` may be present only as a server pin (the form endpoint sets `finished` on every
     * explicit Save); {@see \App\Service\CMS\Effective\FormInputValidator} already refuses a client value.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $updateBasedOn
     * @throws ServiceException 400 a protected field or a target that is not `record_id`
     */
    public function assertInteractiveWrite(array $data, ?array $updateBasedOn): void
    {
        foreach (array_keys($data) as $key) {
            $key = (string) $key;
            // The form controller may pin the derived trigger after the payload was accepted.
            if ($key === 'trigger_type') {
                continue;
            }
            if ($this->dataColumnService->isReservedKey($key) || in_array($key, ['timestamp', 'version'], true)) {
                throw ServiceException::withText(
                    'protected_field',
                    sprintf('The field "%s" is not a value a person can set.', $key),
                    Response::HTTP_BAD_REQUEST,
                    ['reason' => 'protected_field', 'fields' => [$key]],
                );
            }
        }

        if ($updateBasedOn === null) {
            return;
        }

        // The entry an update changes is named either by its number or by field values (the documented
        // alternative selection), never by both and never by an empty or malformed selection: an empty
        // selection must not fall back to "the first record of the table".
        $invalid = fn (string $message): ServiceException => ServiceException::withText(
            'unsupported_target_selection',
            $message,
            Response::HTTP_BAD_REQUEST,
            ['reason' => 'unsupported_target_selection'],
        );
        if ($updateBasedOn === []) {
            throw $invalid('An update names the entry it changes.');
        }
        if (array_key_exists('record_id', $updateBasedOn)) {
            $recordId = $updateBasedOn['record_id'];
            $number = is_int($recordId) ? $recordId : (is_string($recordId) && ctype_digit($recordId) ? (int) $recordId : 0);
            if (count($updateBasedOn) !== 1 || $number < 1) {
                throw $invalid('An update names the entry by its record_id alone, or by field values.');
            }

            return;
        }
        foreach ($updateBasedOn as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^[A-Za-z0-9_]{1,255}$/', $key) !== 1 || $this->dataColumnService->isReservedKey($key) || !is_scalar($value)) {
                throw $invalid(sprintf('The entry cannot be selected by "%s".', $key));
            }
        }
    }

    /**
     * Refuse, before anything is written, a content reference that cannot be stored (contract C19): a malformed one,
     * or a `res:` reference of a type no enabled plugin registered. Both are programming errors of the caller.
     *
     * @throws \InvalidArgumentException
     */
    public function assertContentRefAllowed(RecordWriteContext $context): void
    {
        if ($context->pageRef !== null && !ContentRef::isPageRef($context->pageRef)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a page reference: use page:<id>@v<n> or page:<id>@draft.', $context->pageRef));
        }
        if ($context->contentRef === null) {
            return;
        }

        ContentRef::assertWellFormed($context->contentRef);
        $resource = ContentRef::resource($context->contentRef);
        if ($resource !== null) {
            $this->resourceTypes->assertRegistered($resource['type']);
        }
    }

    /**
     * Take the record lock and run the checks that must see the record as it is under it.
     *
     * Everything that was decided before the transaction (the caller's right to the record, the
     * dataset of the list, the version the caller saw) is decided again here for an interactive write,
     * because the record may have changed while the request waited for the lock:
     *  1. a record that was deleted meanwhile is not found;
     *  2. a caller restricted to its own records still owns it;
     *  3. the version the caller saw is the version the record has (409 otherwise; an interactive write
     *     that names none is refused with 400, a trusted system write may name none);
     *  4. the guard of the context accepts the record (the dataset boundary of a list).
     *
     * @throws ServiceException 404, 403, 400, 409 as above
     */
    public function lockAndGuard(DataRow $dataRow, RecordWriteContext $context, bool $ownEntriesOnly): LockedRecord
    {
        $recordId = (int) $dataRow->getId();
        $locked = $this->dataRevisionService->lockRecord($recordId);

        if ($context->interactive) {
            if ($locked->tableId !== (int) $dataRow->getDataTable()?->getId() || $locked->deleted) {
                $this->throwNotFound('Record not found');
            }
            if ($ownEntriesOnly) {
                $scopeOwnerId = $this->ownerScopeOf($this->userContextService->getCurrentUser(), $context);
                if ($scopeOwnerId === null || $locked->ownerId !== $scopeOwnerId) {
                    $this->throwForbidden('Access denied to this record');
                }
            }
        }

        $this->dataRevisionService->assertExpectedVersion($recordId, $locked->version, $context->expectedVersion, $context->interactive);

        if ($context->targetGuard !== null) {
            ($context->targetGuard)($locked);
        }

        return $locked;
    }

    /**
     * The user whose records a write may touch when the access is own-entries-only, and the owner of what it creates:
     * the participant when the signed-in person writes for them (contract C6), otherwise the signed-in person.
     * Null for a visitor.
     */
    public function ownerScopeOf(?User $currentUser, RecordWriteContext $context): ?int
    {
        return $context->onBehalfOfUserId ?? $currentUser?->getId();
    }

    /**
     * The caller must be the record's owner when the access is own-entries-only.
     */
    public function assertMayWriteRecord(DataRow $dataRow, bool $ownEntriesOnly): void
    {
        if (!$ownEntriesOnly) {
            return;
        }
        $currentUser = $this->userContextService->getCurrentUser();
        if (!$currentUser || $dataRow->getIdUsers() !== $currentUser->getId()) {
            $this->throwForbidden('Access denied to this record');
        }
    }
}
