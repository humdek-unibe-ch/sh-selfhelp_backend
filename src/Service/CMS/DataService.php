<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Exception\ServiceException;
use App\Plugin\Event\Domain\RecordDeletedEvent;
use App\Repository\DataTableRepository;
use App\Service\Action\ActionPlanQueue;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\DataQuery\DataFilter;
use App\Service\CMS\DataQuery\DataFilterGroup;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataWrite\RecordChangeAnnouncer;
use App\Service\CMS\DataWrite\RecordRowMarks;
use App\Service\CMS\DataWrite\RecordRowWriter;
use App\Service\CMS\DataWrite\RecordWriteGuard;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\PropertyStore;
use App\Service\Versioning\VersionRef;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one door for writing a record of the generic data store: {@see saveData()}
 * and {@see deleteData()} run the write protocol (transaction, record lock, version
 * check, revision, notice), and the lookups of tables and records other services
 * use. The steps of a write are the classes of `App\Service\CMS\DataWrite`; the
 * reads are {@see DataReadService} (filter-fragment reads) and {@see FormRecordReader}
 * (form records).
 * ENTITY RULE - Uses association objects instead of primitive foreign keys
 */
class DataService extends BaseService
{
    /**
     * Key under which hydrated legacy rows (the prefill of a record form, the rows of an entry
     * table) carry the record's current version. Underscore-prefixed, so no input name (they
     * start with a letter) can collide with it, and never part of the form data a client sends back.
     */
    public const RECORD_VERSION_KEY = '_version';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly DataTableRepository $dataTableRepository,
        private readonly LookupService $lookupService,
        private readonly UserContextService $userContextService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly CacheService $cache,
        private readonly PropertyStore $properties,
        private readonly ActionPlanQueue $actionPlanQueue,
        private readonly DataColumnService $dataColumnService,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
        private readonly DataRevisionService $dataRevisionService,
        private readonly DataTableService $dataTableService,
        private readonly RecordWriteGuard $writeGuard,
        private readonly RecordRowMarks $rowMarks,
        private readonly RecordChangeAnnouncer $announcer,
        private readonly RecordRowWriter $rowWriter,
        private readonly DataReadService $dataRead,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Save form data to database with proper transaction handling
     * 
     * @param string $tableName The name of the data table
     * @param array<string, mixed> $data The form data to save
     * @param string $transactionBy Who initiated the transaction
     * @param array<string, mixed>|null $updateBasedOn Optional fields to update existing record
     * @param bool $ownEntriesOnly Whether to restrict updates to user's own entries
     * @param array<string, string|null>|null $fieldLabels Optional field_key => human label
     *   map. Used to auto-populate `data_cols.display_name` (never overwrites a
     *   manually curated label). Form fields and SurveyJS question titles flow in here.
     * @param RecordWriteContext|null $context How the write was reached (history source) and the
     *   record version the caller based an update on. A stale version is refused with 409 before
     *   anything is written. Null: a person's form save when `$transactionBy` is `by_user`, else the platform.
     *   Its content reference (C19) is stored on the record and on the revision.
     * @return int|false The record ID on success or false on failure
     * @throws ServiceException
     * @throws \InvalidArgumentException when the context names a `res:` content reference of a type no enabled plugin registered (nothing is written)
     *
     * After the database transaction commits successfully, this method triggers the
     * Symfony action runtime so jobs are scheduled from a stable post-commit state, and
     * tells the plugins that listen for `record.saved` (C24).
     */
    public function saveData(
        string $tableName,
        array $data,
        string $transactionBy = LookupService::TRANSACTION_BY_BY_USER,
        ?array $updateBasedOn = null,
        bool $ownEntriesOnly = true,
        ?array $fieldLabels = null,
        ?RecordWriteContext $context = null
    ): int|false {
        $context ??= RecordWriteContext::forTransactionBy($transactionBy);
        $this->writeGuard->assertContentRefAllowed($context);
        if ($context->interactive) {
            // A person's request is untrusted: it can neither set row metadata nor aim at a record by anything but its number.
            $this->writeGuard->assertInteractiveWrite($data, $updateBasedOn);
        } else {
            // Core CMS forms submit values keyed by the human input *name*. Remap
            // those to the immutable storage key (`section_<input section id>`) so a
            // later rename only updates the column's display_name instead of forking
            // a new column (issue #56). The human name travels along as the auto
            // display label. Non-form tables (SurveyJS `tpfwb_surveyjs_*`,
            // `user_validation_inputs`) are left untouched and keep their own keys.
            // An interactive caller resolved the names against the effective form already.
            [$data, $derivedLabels] = $this->mapFormFieldKeys($tableName, $data);
            if ($derivedLabels !== []) {
                // An explicit caller-supplied label wins over the auto-derived one.
                $fieldLabels = array_merge($derivedLabels, $fieldLabels ?? []);
            }
        }

        // Validate submitted field keys up-front (before opening a transaction)
        // so malformed/reserved keys surface as a clean 400 rather than a 500
        // wrapped by the catch block below.
        $this->dataColumnService->assertValidFieldData($data);

        $this->entityManager->beginTransaction();
        $currentUser = $this->userContextAwareService->getCurrentUser();
        // A person who writes for a participant (contract C6) works inside the participant's own records and nowhere
        // else: the participant owns what is created, and every "own record" check below is made for the participant.
        $scopeOwnerId = $this->writeGuard->ownerScopeOf($currentUser, $context);
        $ownEntriesOnly = $ownEntriesOnly || $context->onBehalfOfUserId !== null;

        try {
            // Ensure user ID is set. Anonymous submissions store NULL (the
            // column is nullable; its FK fk_data_rows_id_users allows NULL)
            // instead of the admin's id 1 — attributing guest data to the admin
            // was a security bug.
            // Remember whether the caller provided the owner explicitly: on
            // UPDATE the auto-seeded acting user must never reassign the row
            // owner (a foreign editor updating a shared record would silently
            // steal ownership) — only an explicit id_users (system/job flows
            // acting on behalf of a user) may.
            $reassignOwnerOnUpdate = !$context->interactive && isset($data['id_users']);
            if (!$reassignOwnerOnUpdate) {
                $data['id_users'] = $scopeOwnerId;
            }

            // Get or create data table
            $dataTable = $this->getOrCreateDataTable($tableName);

            $pinnedTrigger = $context->trigger();
            if ($pinnedTrigger !== null) {
                $data['trigger_type'] = $pinnedTrigger;
            } elseif ($updateBasedOn !== null && !isset($data['trigger_type'])) {
                $data['trigger_type'] = LookupService::ACTION_TRIGGER_TYPES_UPDATED;
            }

            $actionTriggerType = $this->asString($pinnedTrigger ?? $data['trigger_type'] ?? LookupService::ACTION_TRIGGER_TYPES_FINISHED);
            $savedTriggerCode = $this->rowMarks->triggerCodeOf($data);

            // Check for existing record to update
            if ($updateBasedOn !== null) {
                // Special handling for record_id - the row is looked up INSIDE the
                // table this save targets (F127): a record of another table, a
                // missing record and a deleted record are all "not found".
                if (isset($updateBasedOn['record_id'])) {
                    $recordId = $this->asInt($updateBasedOn['record_id']);
                    $dataRow = $this->findRecordInTable((int) $dataTable->getId(), $recordId);

                    if ($dataRow) {
                        // Check ownership if required
                        if ($ownEntriesOnly) {
                            if ($scopeOwnerId === null || $dataRow->getIdUsers() !== $scopeOwnerId) {
                                throw ServiceException::withText('access_denied', 'Access denied to this record', Response::HTTP_FORBIDDEN);
                            }
                        }

                        // Update the existing record
                        $updatedRecordId = $this->rowWriter->updateExistingRecord($dataRow, $data, $transactionBy, $fieldLabels, $reassignOwnerOnUpdate, $context, $ownEntriesOnly);
                        // Rule 6.2d: the planning job of the actions this save triggers is queued in the SAME transaction.
                        $recordRef = VersionRef::record($updatedRecordId, $dataRow->getVersion());
                        // The door `translation` hands nothing to the actions: translating a text is not a participant event.
                        $planJobId = $context->firesActions()
                            ? $this->actionPlanQueue->queueForRecord($dataTable, $dataRow, $actionTriggerType, $recordRef, $dataRow->getIdUsers(), $transactionBy)
                            : null;
                        $this->entityManager->commit();

                        // Invalidate data table cache after updating record
                        $this->announcer->invalidateDataTableCache($dataTable, $currentUser ? $currentUser->getId() : null, $dataRow->getIdUsers());
                        $this->announcer->announceRecordSaved($dataTable, $updatedRecordId, $dataRow->getIdUsers(), $savedTriggerCode, $context->contentRef, $recordRef);
                        $this->actionPlanQueue->runNow($planJobId, $transactionBy);

                        return $updatedRecordId;
                    } else {
                        // Record not found in this table
                        $this->rollbackQuietly();
                        return false;
                    }
                } else {
                    // Other update filters are read through the data query engine
                    $children = [];
                    foreach ($updateBasedOn as $key => $value) {
                        $column = $this->asString($key);
                        if ($column === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
                            $children = [];
                            break;
                        }
                        $children[] = new DataFilter($column, DataFilter::OP_EQ, $this->asString($value));
                    }

                    if ($children === [] && $context->interactive) {
                        // Never "the first record of the table": a selection the predicate builder refuses selects nothing.
                        throw ServiceException::withText('unsupported_target_selection', 'The entry cannot be selected that way.', Response::HTTP_BAD_REQUEST, ['reason' => 'unsupported_target_selection']);
                    }

                    $existingRows = $children === []
                        ? []
                        : $this->dataRead->rows(new DataQuery(
                            tableId: (int) $dataTable->getId(),
                            ownerScope: $ownEntriesOnly ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY,
                            userId: $ownEntriesOnly ? $scopeOwnerId : null,
                            filter: new DataFilterGroup(DataFilterGroup::MODE_AND, $children),
                            limit: 1,
                            excludeDeleted: true,
                        ));
                    $existingRecord = $existingRows[0] ?? [];
                    $existingRow = $existingRecord
                        ? $this->findRecordInTable((int) $dataTable->getId(), $this->asInt($existingRecord['record_id']))
                        : null;

                    if ($existingRow) {
                        $recordId = $this->rowWriter->updateExistingRecord($existingRow, $data, $transactionBy, $fieldLabels, $reassignOwnerOnUpdate, $context, $ownEntriesOnly);
                        $recordRef = VersionRef::record($recordId, $existingRow->getVersion());
                        $planJobId = $context->firesActions()
                            ? $this->actionPlanQueue->queueForRecord($dataTable, $existingRow, $actionTriggerType, $recordRef, $existingRow->getIdUsers(), $transactionBy)
                            : null;
                        $this->entityManager->commit();

                        // Invalidate data table cache after updating record
                        $this->announcer->invalidateDataTableCache($dataTable, $currentUser ? $currentUser->getId() : null, $existingRow->getIdUsers());
                        $this->announcer->announceRecordSaved($dataTable, $recordId, $existingRow->getIdUsers(), $savedTriggerCode, $context->contentRef, $recordRef);
                        $this->actionPlanQueue->runNow($planJobId, $transactionBy);

                        return $recordId;
                    } elseif (count($updateBasedOn) > 0) {
                        // Trying to update non-existent record
                        $this->rollbackQuietly();
                        return false;
                    }
                }
            }

            // Create new record
            $recordId = $this->rowWriter->createNewRecord($dataTable, $data, $transactionBy, $fieldLabels, $context);
            $createdRow = $this->entityManager->find(DataRow::class, $recordId);
            $recordRef = VersionRef::record($recordId, $createdRow instanceof DataRow ? $createdRow->getVersion() : 1);
            $planJobId = $createdRow instanceof DataRow && $context->firesActions()
                ? $this->actionPlanQueue->queueForRecord($dataTable, $createdRow, $actionTriggerType, $recordRef, $createdRow->getIdUsers(), $transactionBy)
                : null;

            $this->entityManager->commit();

            // Invalidate data table cache after creating new record
            $this->announcer->invalidateDataTableCache($dataTable, $currentUser ? $currentUser->getId() : null, $this->asIntOrNull($data['id_users'] ?? null));
            $this->announcer->announceRecordSaved($dataTable, $recordId, $this->asIntOrNull($data['id_users'] ?? null), $savedTriggerCode, $context->contentRef, $recordRef);
            $this->actionPlanQueue->runNow($planJobId, $transactionBy);

            return $recordId;

        } catch (ServiceException $e) {
            // A deliberate refusal (forbidden, not found, validation) keeps its own
            // status; it must not be re-labelled as a 500 save failure.
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText(
                'failed_save_form_data',
                'Failed to save form data: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName]
            );
        }
    }

    /**
     * Delete form data record
     *
     * @param int $dataTableId The table the caller is authorized for; the record must belong to it (F127)
     * @param int $recordId The ID of the record to delete
     * @param bool $ownEntriesOnly Whether to restrict to user's own entries
     * @param RecordWriteContext|null $context History source and the record version the delete was based on (a stale version is refused with 409)
     * @return bool Success status
     * @throws ServiceException
     * @throws \InvalidArgumentException when the context names a `res:` content reference of a type no enabled plugin registered (nothing is written)
     *
     * Queued action jobs linked to the deleted record are cleaned up after commit
     * through the same action orchestration pipeline used for save/update events.
     * The record is only marked deleted and its history is kept, so the uploaded
     * files stay too; explicit user-data erasure removes both. The plugins that
     * listen for `record.deleted` are told after the commit (C24).
     */
    public function deleteData(int $dataTableId, int $recordId, bool $ownEntriesOnly = true, ?RecordWriteContext $context = null): bool
    {
        $context ??= RecordWriteContext::forTransactionBy(LookupService::TRANSACTION_BY_BY_USER);
        $this->writeGuard->assertContentRefAllowed($context);
        $this->entityManager->beginTransaction();
        $currentUser = $this->userContextService->getCurrentUser();
        // Writing for a participant (contract C6) reaches the participant's own records only.
        $scopeOwnerId = $this->writeGuard->ownerScopeOf($currentUser, $context);
        $ownEntriesOnly = $ownEntriesOnly || $context->onBehalfOfUserId !== null;

        try {
            $dataRow = $this->findRecordInTable($dataTableId, $recordId);
            if (!$dataRow) {
                $this->throwNotFound('Record not found');
            }

            // Check ownership if required
            if ($ownEntriesOnly) {
                if ($scopeOwnerId === null || $dataRow->getIdUsers() !== $scopeOwnerId) {
                    $this->throwForbidden('Access denied to this record');
                }
            }

            $dataTable = $dataRow->getDataTable();
            if (!$dataTable) {
                $this->throwNotFound('Data table not found for record');
            }

            // Take the record lock and refuse a delete based on an older version or of a record that left the caller's dataset.
            $currentVersion = $this->writeGuard->lockAndGuard($dataRow, $context, $ownEntriesOnly)->version;
            $stateBefore = $this->dataRevisionService->liveState($recordId);

            // Mark as deleted instead of physical deletion (contract C3: `deleted_at` is THE marker every
            // reader checks, `id_deleted_by_users` names who). The history and the uploaded files stay: they
            // are removed only by explicit erasure. The row also keeps recording the event in its trigger
            // type (`deleted`), as it always did; nothing reads that to decide whether the row is gone.
            $dataRow->markDeleted(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), $this->rowMarks->userReference($currentUser));
            $deletedTriggerType = $this->lookupService->getLookupIdByValue('actionTriggerTypes', LookupService::ACTION_TRIGGER_TYPES_DELETED);
            $dataRow->setIdActionTriggerTypes($deletedTriggerType);
            $this->rowMarks->stampContentRef($dataRow, $context->contentRef);
            $this->rowMarks->stampPageRef($dataRow, $context->pageRef);
            $this->rowMarks->stampPromptRef($dataRow, $context->promptRef);

            // Log transaction
            $transaction = $this->transactionService->logTransaction(
                'delete',
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $dataTable->getId()
            );

            $this->entityManager->flush();
            $newVersion = $this->dataRevisionService->recordChange(
                $recordId,
                $currentVersion,
                $stateBefore,
                $stateBefore,
                $context,
                $transaction->getId(),
                LookupService::DATA_REVISION_OPERATIONS_DELETE,
                $dataRow->getIdUsers(),
            );
            $dataRow->setVersion($newVersion ?? $currentVersion);
            // Rule 6.2d: the planning job of the actions of the `deleted` trigger is queued in the same transaction; the
            // queued jobs of earlier triggers of this record go in it too (F335).
            $recordRef = VersionRef::record((int) $dataRow->getId(), $dataRow->getVersion());
            $planJobId = $this->actionPlanQueue->queueForRecord(
                $dataTable,
                $dataRow,
                LookupService::ACTION_TRIGGER_TYPES_DELETED,
                $recordRef,
                $dataRow->getIdUsers(),
                LookupService::TRANSACTION_BY_BY_USER,
            );
            $this->entityManager->commit();

            // Invalidate data table cache after deleting record
            $this->announcer->invalidateDataTableCache($dataTable, $currentUser ? $currentUser->getId() : null, $dataRow->getIdUsers());
            $this->announcer->announce(new RecordDeletedEvent((int) $dataTable->getId(), (int) $dataRow->getId(), $dataRow->getIdUsers(), $recordRef));
            $this->actionPlanQueue->runNow($planJobId, LookupService::TRANSACTION_BY_BY_USER);

            return true;

        } catch (ServiceException $e) {
            // A deliberate refusal (not found, forbidden) keeps its own status.
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText(
                'failed_delete_record',
                'Failed to delete record: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'recordId' => $recordId]
            );
        }
    }

    /**
     * Find a record INSIDE one data table (F127). A record that does not exist,
     * that belongs to another table, or that is soft-deleted all come back as
     * null, so callers can answer them identically ("not found") and never touch
     * a row through a section that is bound to a different table.
     *
     * @param bool $includeDeleted true only for flows that restore or inspect deleted rows
     */
    public function findRecordInTable(int $dataTableId, int $recordId, bool $includeDeleted = false): ?DataRow
    {
        if ($dataTableId <= 0 || $recordId <= 0) {
            return null;
        }

        $dataRow = $this->entityManager->getRepository(DataRow::class)->find($recordId);
        if (!$dataRow instanceof DataRow || $dataRow->getDataTable()?->getId() !== $dataTableId) {
            return null;
        }

        if (!$includeDeleted && $this->isDeletedRow($dataRow)) {
            return null;
        }

        return $dataRow;
    }

    /**
     * Whether a row carries the deletion marker (contract C3: `deleted_at`, soft delete).
     */
    private function isDeletedRow(DataRow $dataRow): bool
    {
        return $dataRow->isDeleted();
    }

    /**
     * Owner of a record of the given table; null when the record is not in that
     * table (see {@see findRecordInTable()}) or has no owner.
     */
    public function getRecordOwnerId(int $dataTableId, int $recordId): ?int
    {
        $dataRow = $this->findRecordInTable($dataTableId, $recordId);

        return $dataRow ? $dataRow->getIdUsers() : null;
    }

    /**
     * The record's current version (1 when created, +1 for every persisted change).
     * Clients send it back as `expected_version` so a stale save is refused.
     */
    public function getRecordVersion(int $recordId): int
    {
        return $this->dataRevisionService->currentVersion($recordId);
    }

    /**
     * Add the record's current version to every row that names a record (`record_id`), under
     * {@see self::RECORD_VERSION_KEY}. The version is read live, in one query, after the cached
     * rows were read, so the client sends back exactly the version it was shown: a record changed in
     * between is refused with 409 and the person's draft is kept.
     *
     * @param array<array-key, mixed> $rows
     * @return array<array-key, mixed>
     */
    public function withRecordVersions(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_numeric($row['record_id'] ?? null)) {
                $ids[] = (int) $row['record_id'];
            }
        }
        if ($ids === []) {
            return $rows;
        }

        $versions = $this->dataRevisionService->currentVersions($ids);
        foreach ($rows as $key => $row) {
            if (is_array($row) && is_numeric($row['record_id'] ?? null) && isset($versions[(int) $row['record_id']])) {
                $row[self::RECORD_VERSION_KEY] = $versions[(int) $row['record_id']];
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    /**
     * Get or create a data table by name
     * 
     * @param string $tableName The name of the table
     * @return DataTable
     */
    private function getOrCreateDataTable(string $tableName): DataTable
    {
        // A table marked deleted takes no writes: a submission to its name creates a new table (names are unique
        // among live tables). Under REPEATABLE READ a plain SELECT after losing a creation race would miss the
        // winner; insertLiveIfAbsent + a locking read see the committed row (F652).
        // Under REPEATABLE READ a plain find can still see a row another session hard-deleted
        // (or miss one it committed). Confirm with a locking read; otherwise insertLiveIfAbsent.
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $tableName, 'deletedAt' => null]);
        if ($dataTable instanceof DataTable) {
            $visible = $this->entityManager->getConnection()->fetchOne(
                'SELECT id FROM data_tables WHERE id = :id AND deleted_at IS NULL FOR SHARE',
                ['id' => $dataTable->getId()],
            );
            if ($visible === false || $visible === null) {
                $this->entityManager->detach($dataTable);
                $dataTable = null;
            }
        }

        if (!$dataTable instanceof DataTable) {
            ['id' => $id, 'created' => $created] = $this->dataTableRepository->insertLiveIfAbsent($tableName, null);
            $dataTable = $this->entityManager->find(DataTable::class, $id, LockMode::PESSIMISTIC_READ);
            if (!$dataTable instanceof DataTable) {
                throw new \RuntimeException(sprintf('No data table id for "%s"', $tableName));
            }
            if ($created) {
                // Raw INSERT bypasses DataTableAdminAccessListener::onFlush (F652 / F15).
                $this->dataTableService->grantAccessAfterRawCreate($dataTable);
            }
        }

        $this->dataTableService->backfillAutoDisplayNameFromOwningSection($dataTable);

        return $dataTable;
    }

    /**
     * Remap a core form submission from human input names to immutable
     * `section_<id>` storage keys (issue #56). Reserved/metadata keys
     * (`id_users`, `trigger_type`, ...) are never remapped. A submitted name with
     * no matching input section is kept as-is so data is never dropped. Returns
     * the remapped data plus the auto display labels (field key => human name) to
     * merge into `fieldLabels`.
     *
     * @param array<string, mixed> $data
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function mapFormFieldKeys(string $tableName, array $data): array
    {
        $nameToFieldKey = $this->formFieldKeyResolver->getNameToFieldKey($tableName);
        if ($nameToFieldKey === []) {
            return [$data, []];
        }

        $remapped = [];
        $labels = [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if ($this->dataColumnService->isReservedKey($key)) {
                $remapped[$key] = $value;
                continue;
            }
            if (isset($nameToFieldKey[$key])) {
                $fieldKey = $nameToFieldKey[$key];
                $remapped[$fieldKey] = $value;
                $labels[$fieldKey] = $key;
            } else {
                $remapped[$key] = $value;
            }
        }

        return [$remapped, $labels];
    }

    /**
     * Roll the open transaction back, tolerating the case where it is already
     * closed (a refusal thrown after an explicit rollback must not mask itself
     * with a "no active transaction" error).
     */
    private function rollbackQuietly(): void
    {
        if ($this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->rollback();
        }
    }

    /**
     * Get data table by name
     * 
     * @param string $tableName Table name
     * @return DataTable|null
     */
    public function getDataTableByName(string $tableName): ?DataTable
    {
        return $this->dataTableRepository->findOneBy(['name' => $tableName, 'deletedAt' => null]);
    }

    /**
     * The table with this name for reading its history: the live table, else the newest one marked deleted of that
     * name (a marked table is read only through the admin history).
     *
     * @param string $tableName Table name
     * @return DataTable|null
     */
    public function getDataTableByNameForHistory(string $tableName): ?DataTable
    {
        return $this->getDataTableByName($tableName)
            ?? $this->dataTableRepository->findOneBy(['name' => $tableName], ['id' => 'DESC']);
    }

    /**
     * Get data table by numeric id
     */
    public function getDataTableById(int $dataTableId): ?DataTable
    {
        return $this->dataTableRepository->find($dataTableId);
    }

    /**
     * Get data table by display name
     * 
     * @param string $displayName Display name
     * @return DataTable|null
     */
    public function getDataTableByDisplayName(string $displayName): ?DataTable
    {
        return $this->dataTableRepository->findOneBy(['displayName' => $displayName, 'deletedAt' => null]);
    }

    /**
     * Check if a data table has current_user configurations
     *
     * @param int $dataTableId The data table ID to check
     * @return array{has_current_user_config: bool, has_global_config: bool} Array with 'has_current_user_config' and 'has_global_config' boolean flags
     */
    public function getDataTableCurrentUserConfig(int $dataTableId): array
    {
        $cacheKey = "data_table_current_user_config_{$dataTableId}";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId)
            ->getList($cacheKey, function () use ($dataTableId) {
                $hasCurrentUserConfig = false;
                $hasGlobalConfig = false;

                // Find all sections that reference this data table
                // We need to search through all sections to find data_config that references this table
                foreach ($this->properties->ofFieldInAllSections(SectionSettings::DATA_CONFIG) as $dataConfig) {
                    if ($dataConfig === '') {
                        continue;
                    }

                    // Parse data_config as JSON string to array
                    $dataConfigArray = json_decode($dataConfig, true);

                    if (is_array($dataConfigArray)) {
                        foreach ($dataConfigArray as $config) {
                            if (is_array($config) && isset($config['table'])) {
                                $tableName = $this->asString($config['table']);

                                // Get data table by name to compare with our target
                                try {
                                    $dataTable = $this->getDataTableByName($tableName);
                                    if ($dataTable && $dataTable->getId() === $dataTableId) {
                                        $currentUser = $config['current_user'] ?? true; // Default to true

                                        if ($currentUser) {
                                            $hasCurrentUserConfig = true;
                                        } else {
                                            $hasGlobalConfig = true;
                                        }

                                        // If we found both types, we can stop early
                                        if ($hasCurrentUserConfig && $hasGlobalConfig) {
                                            break 2;
                                        }
                                    }
                                } catch (\Exception $e) {
                                    // Continue if there's an error getting the data table
                                }
                            }
                        }
                    }
                }

                return [
                    'has_current_user_config' => $hasCurrentUserConfig,
                    'has_global_config' => $hasGlobalConfig
                ];
            });
    }
}
