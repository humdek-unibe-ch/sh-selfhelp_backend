<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\DataCol;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Section;
use App\Entity\SectionProperty;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Plugin\Event\Domain\PluginDomainEventDispatcher;
use App\Plugin\Event\Domain\RecordDeletedEvent;
use App\EventListener\DataTableAdminAccessListener;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataRevision\DataRevisionErasureService;
use App\Repository\DataTableRepository;
use App\Repository\RoleDataAccessRepository;
use App\Util\DeletedFilter;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobEraser;
use App\Service\Core\TransactionService;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Service\Revision\Kind\DataTableRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for managing data tables: creation, display names, the delete,
 * restore and erase lifecycle, listing and access. The columns of a table are
 * managed by {@see DataColumnAdminService}.
 *
 * Doctrine persist paths grant via {@see DataTableAdminAccessListener}'s flush
 * hooks. Race-safe raw inserts ({@see DataTableRepository::insertLiveIfAbsent()})
 * call {@see DataTableAdminAccessListener::grantAccessFor()} when a row was created.
 */
class DataTableService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly DataTableRepository $dataTableRepository,
        private readonly CacheService $cache,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly LookupService $lookupService,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly DataRevisionErasureService $historyErasure,
        private readonly FormFileUploadService $formFileUploadService,
        private readonly ScheduledJobEraser $scheduledJobs,
        private readonly DeletedMarker $deletedMarker,
        private readonly UserContextService $userContext,
        private readonly PluginDomainEventDispatcher $domainEvents,
        private readonly DataTableAdminAccessListener $dataTableAdminAccess,
        private readonly ClockInterface $clock,
        private readonly RevisionRecorder $recorder,
        private readonly DataTableRevisionAdapter $dataTableAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * Grant admin/editor CRUD after a race-safe raw create (no Doctrine persist / onFlush).
     */
    public function grantAccessAfterRawCreate(DataTable $dataTable): void
    {
        $this->dataTableAdminAccess->grantAccessFor($dataTable);
    }

    /**
     * Create dataTable for form section if it's a form type
     * 
     * @param Section $section The section to check and create dataTable for
     * @return DataTable|null The created dataTable or null if not a form section
     * @throws ServiceException
     */
    public function createDataTableForFormSection(Section $section): ?DataTable
    {
        $formName = $section->getId();


        // Check if a live dataTable already exists (a deleted one of the name does not count)
        $existingDataTable = $this->findLiveByName((string) $formName);
        if ($existingDataTable) {
            return $existingDataTable;
        }

        $this->entityManager->beginTransaction();

        try {
            $displayName = $this->getNameFieldContentFromSection($section);
            ['id' => $id, 'created' => $created] = $this->dataTableRepository->insertLiveIfAbsent(
                (string) $formName,
                $displayName
            );
            $dataTable = $this->entityManager->find(DataTable::class, $id, LockMode::PESSIMISTIC_READ);
            if (!$dataTable instanceof DataTable) {
                throw new \RuntimeException(sprintf('No data table id for "%s"', (string) $formName));
            }

            if ($created) {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_INSERT,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $dataTable->getId()
                );
            }

            $this->entityManager->commit();

            if ($created) {
                // Raw INSERT bypasses onFlush; grant admin/editor access explicitly (F652 / F15).
                $this->grantAccessAfterRawCreate($dataTable);
                $this->cache
                    ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                    ->invalidateAllListsInCategory();
            }

            return $dataTable;

        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_create_datatable_form_section',
                'Failed to create dataTable for form section: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'sectionId' => $section->getId()]
            );
        }
    }

    /**
     * Update dataTable displayName when section field is updated
     * 
     * @param Section $section The form section
     * @param string $newDisplayName The new display name
     * @return bool Success status
     * @throws ServiceException
     */
    public function updateDataTableDisplayName(Section $section, string $newDisplayName): bool
    {

        $formName = $section->getId();
        if (!$formName) {
            return false;
        }

        $dataTable = $this->findLiveByName((string) $formName);
        if (!$dataTable) {
            // Create dataTable for form section if it doesn't exist
            $this->createDataTableForFormSection($section);
            $dataTable = $this->findLiveByName((string) $formName);
        }

        if (!$dataTable) {
            throw ServiceException::withText('data_table_not_found', 'Data table not found', Response::HTTP_NOT_FOUND);
        }

        // Respect a manual lock: once an admin renames the table in the Data
        // browser its provenance becomes `manual`, so the form section's
        // `name` field must not overwrite it on save (issue #56).
        if ($dataTable->isDisplayNameManual()) {
            return false;
        }

        $this->entityManager->beginTransaction();
        
        try {
            $this->recorder->around($this->dataTableAdapter, (int) $dataTable->getId(), new RevisionWrite(), function () use ($dataTable, $newDisplayName): void {
                $dataTable->setDisplayName($newDisplayName);
                
                // Log transaction
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_SYSTEM,
                    'data_tables',
                    $dataTable->getId()
                );

                $this->entityManager->flush();
            });
            $this->entityManager->commit();
            
            // Invalidate cache after updating data table
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();

            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId());

            return true;
            
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_update_datatable_displayname',
                'Failed to update dataTable displayName: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'sectionId' => $section->getId()]
            );
        }
    }

    /**
     * Check if a section is a form section
     * 
     * @param Section $section The section to check
     * @return bool True if it's a form section
     */
    public function isFormSection(Section $section): bool
    {
        $style = $section->getStyle();
        if (!$style) {
            return false;
        }
        
        return in_array($style->getName(), StyleNames::FORM_STYLE_NAMES);
    }    

    /**
     * When a form-section table is created at runtime (first submit) or still
     * lacks a display_name, copy the label from the owning section's `name`
     * field. Respects a manual lock (issue #56).
     */
    public function backfillAutoDisplayNameFromOwningSection(DataTable $dataTable): void
    {
        if ($dataTable->isDisplayNameManual()) {
            return;
        }

        $current = $dataTable->getDisplayName();
        if (is_string($current) && $current !== '') {
            return;
        }

        $tableName = (string) $dataTable->getName();
        if (!ctype_digit($tableName) || (int) $tableName <= 0) {
            return;
        }

        $section = $this->entityManager->getRepository(Section::class)->find((int) $tableName);
        if ($section === null || !$this->isFormSection($section)) {
            return;
        }

        $label = $this->getNameFieldContentFromSection($section);
        if ($label === null) {
            return;
        }

        $dataTable->setDisplayName($label);
        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            'data_tables',
            $dataTable->getId(),
            false,
            'Data table display name set from the form section name field'
        );
    }

    /**
     * Content of a section's style field named `name` — the human label that
     * drives the AUTO display name of the form's data table and of its input
     * columns (the same field the Save path reads). Null when the section has no
     * such field/translation or it is empty (issue #56).
     */
    public function getNameFieldContentFromSection(Section $section): ?string
    {
        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('sft')
           ->from(SectionProperty::class, 'sft')
           ->join('sft.field', 'f')
           ->where('sft.section = :section')
           ->andWhere('f.name = :fieldName')
           ->setParameter('section', $section)
           ->setParameter('fieldName', 'name')
           ->setMaxResults(1);

        /** @var SectionProperty|null $translation */
        $translation = $qb->getQuery()->getOneOrNullResult();

        $content = $translation?->getContent();

        return is_string($content) && $content !== '' ? $content : null;
    }

    /**
     * Get all form data tables
     *
     * @return DataTable[] Array of data tables that correspond to forms
     */
    public function getFormDataTables(): array
    {
        // For now, return all live data tables
        // In the future, we could add a flag or naming convention to identify form data tables
        return $this->dataTableRepository->findBy(['deletedAt' => null]);
    }

    /**
     * Delete a data table: it is marked deleted, nothing is removed (rule 5.6c, contract C3, F293).
     *
     * Its records, columns, history, files, jobs, actions and grants all stay. A marked table is hidden from the lists,
     * accepts no writes and is read only through the admin history; a submission to its name creates a new table
     * (names are unique among live tables). {@see restoreDataTable()} brings it back, {@see eraseDataTable()} removes
     * its content for good.
     *
     * @param string $tableName The name of the live table to delete
     * @return bool false when no live table has that name
     * @throws ServiceException
     */
    public function deleteDataTable(string $tableName): bool
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $tableId = (int) $dataTable->getId();

        $this->entityManager->beginTransaction();

        try {
            $this->recorder->around($this->dataTableAdapter, $tableId, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                force: true,
            ), function () use ($tableId, $tableName): void {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_DELETE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $tableId,
                    false,
                    'Data table marked deleted: ' . $tableName
                );
                $this->deletedMarker->mark('data_tables', $tableId, $this->userContext->getCurrentUser()?->getId());
            });

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_delete_datatable',
                'Failed to delete dataTable: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName]
            );
        }
        $this->entityManager->refresh($dataTable);
        $this->invalidateTable($tableId, true);

        return true;
    }

    /**
     * Bring a data table marked deleted back, with its records, columns, history and grants. A live table that
     * holds the name blocks it (`409 name_taken`).
     *
     * @throws ServiceException 404 when the table does not exist or is not deleted
     * @throws NameTakenException when a live table holds the name
     */
    public function restoreDataTable(int $tableId): void
    {
        $dataTable = $this->dataTableRepository->find($tableId);
        if (!$dataTable instanceof DataTable || !$dataTable->isDeleted()) {
            throw ServiceException::withText('data_table_not_found', 'Data table not found', Response::HTTP_NOT_FOUND);
        }

        $name = (string) $dataTable->getName();
        $namesake = $this->findLiveByName($name);
        if ($namesake instanceof DataTable) {
            throw new NameTakenException('data table', $name);
        }

        $this->entityManager->beginTransaction();

        try {
            $this->recorder->around($this->dataTableAdapter, $tableId, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                force: true,
            ), function () use ($tableId, $name): void {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $tableId,
                    false,
                    'Data table restored: ' . $name
                );
                $this->deletedMarker->restore('data_tables', $tableId);
            });

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_restore_datatable',
                'Failed to restore dataTable: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableId' => $tableId]
            );
        }
        $this->entityManager->refresh($dataTable);
        $this->invalidateTable($tableId, true);
    }

    /**
     * Erase the content of a data table for good (contract C4): its records and their cells, the history of those
     * records, the files they hold. The jobs that point at one of the records are redacted first, whoever their
     * recipient is (they keep recipient, type, status, dates and action version, lose texts, values, attachments and
     * the record reference; a queued one is cancelled), and the trigger logs of those records lose the record
     * reference and the values their conditions were judged on. The table row, its columns, its actions and its
     * grants stay, and the table stays (or becomes) marked deleted. The only way to remove table content besides
     * erasing a user's data and a plugin purge.
     *
     * Needs the exact name the table is shown under (its display name, else its name) as `$confirmName`, and writes
     * an audit row naming what went. The stored files go once the data is gone for good (a file cannot roll back).
     * The enabled plugins that listen to `record.deleted` hear it for each erased record that was still live
     * (F249); marking a table deleted sends nothing.
     *
     * @return array{erased: true, records: int, history_revisions: int, jobs: int, files: int}
     * @throws ServiceException 404 when the table does not exist, 400 `confirm_name_mismatch` when the name differs
     */
    public function eraseDataTable(int $tableId, string $confirmName): array
    {
        $dataTable = $this->dataTableRepository->find($tableId);
        if (!$dataTable instanceof DataTable) {
            throw ServiceException::withText('data_table_not_found', 'Data table not found', Response::HTTP_NOT_FOUND);
        }

        $shownName = $dataTable->getDisplayName();
        $shownName = is_string($shownName) && $shownName !== '' ? $shownName : (string) $dataTable->getName();
        if ($confirmName === '' || $confirmName !== $shownName) {
            throw new ServiceException('confirm_name_mismatch', Response::HTTP_BAD_REQUEST, ['code' => 'confirm_name_mismatch']);
        }

        $connection = $this->entityManager->getConnection();
        $liveIds = $connection->fetchFirstColumn(
            'SELECT id FROM data_rows WHERE id_data_tables = :t AND deleted_at IS NULL',
            ['t' => $tableId],
        );
        $ownerById = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id, id_users FROM data_rows WHERE id_data_tables = :t AND deleted_at IS NULL',
            ['t' => $tableId],
        ) as $row) {
            if (is_numeric($row['id'] ?? null)) {
                $ownerById[(int) $row['id']] = is_numeric($row['id_users'] ?? null) ? (int) $row['id_users'] : null;
            }
        }
        $counted = $connection->fetchOne('SELECT COUNT(*) FROM data_rows WHERE id_data_tables = :tbl', ['tbl' => $tableId]);
        $recordCount = is_numeric($counted) ? (int) $counted : 0;

        $this->entityManager->beginTransaction();

        try {
            if (!$dataTable->isDeleted()) {
                $this->deletedMarker->mark('data_tables', $tableId, $this->userContext->getCurrentUser()?->getId());
            }

            // The jobs that point at a record are redacted first, whoever their recipient is: a job holds a
            // restricting reference to its record, and its texts and values quote the record. The fact that the job
            // existed stays; a queued one is cancelled. The trigger logs of those records lose the record reference
            // and the values their conditions were judged on (C4).
            $redaction = $this->scheduledJobs->redactForRecordsOfTable($tableId, \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            $jobs = $redaction['redacted'];
            $this->scheduledJobs->redactTriggerLogsOfTable($tableId);
            $history = $this->historyErasure->eraseTable($tableId);

            $connection->executeStatement(
                'DELETE c FROM data_cells c JOIN data_rows r ON r.id = c.id_data_rows WHERE r.id_data_tables = :tbl',
                ['tbl' => $tableId],
            );
            $connection->executeStatement('DELETE FROM data_rows WHERE id_data_tables = :tbl', ['tbl' => $tableId]);

            // The audit row: who erased what, and how much went.
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $tableId,
                false,
                sprintf(
                    'Data table content erased: %s (%d records, %d history revisions, %d jobs redacted, %d of them cancelled, %d files)',
                    $shownName,
                    $recordCount,
                    $history->revisions,
                    $jobs,
                    $redaction['cancelled'],
                    count($history->fileKeys),
                )
            );

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_erase_datatable',
                'Failed to erase dataTable: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableId' => $tableId]
            );
        }
        // The rows are gone behind the entity manager's back.
        $this->entityManager->clear();

        // A file cannot roll back, so it goes only once the data is gone for good.
        $this->formFileUploadService->deleteUnreferencedFiles($history->fileKeys);

        // The plugins that listen hear of the records that went (F249). Events are built
        // after the commit, 500 ids at a time, so a large table does not hold every event
        // in memory at once (F369).
        foreach (array_chunk($liveIds, 500) as $batch) {
            foreach ($batch as $recordId) {
                if (!is_numeric($recordId)) {
                    continue;
                }
                $id = (int) $recordId;
                $this->domainEvents->dispatchAfterCommit(new RecordDeletedEvent($tableId, $id, $ownerById[$id] ?? null));
            }
        }

        $this->invalidateTable($tableId, true);
        // Redacted and cancelled jobs show in the cached job lists, details and transactions (rule 3, C4).
        $this->cache->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)->invalidateCategory();

        return [
            'erased' => true,
            'records' => $recordCount,
            'history_revisions' => $history->revisions,
            'jobs' => $jobs,
            'files' => count($history->fileKeys),
        ];
    }

    private function deletedAtText(mixed $deletedAt): ?string
    {
        return $deletedAt instanceof \DateTimeInterface ? $deletedAt->format(\DateTimeInterface::ATOM) : null;
    }

    /**
     * The live table with this name (names are unique among live tables), null when none.
     */
    private function findLiveByName(string $tableName): ?DataTable
    {
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $tableName, 'deletedAt' => null]);

        return $dataTable instanceof DataTable ? $dataTable : null;
    }

    /**
     * Cached reads of a table and of the tables list, and of the actions that hang on it, are stale after a mark,
     * a restore or an erase.
     */
    public function invalidateTable(int $tableId, bool $withActions): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $tableId);

        if ($withActions) {
            $this->cache
                ->withCategory(CacheService::CATEGORY_ACTIONS)
                ->invalidateAllListsInCategory();
        }
    }

    /**
     * Get dataTable statistics
     * 
     * @param string $tableName The table name
     * @return array<string, mixed> Statistics array
     */
    public function getDataTableStats(string $tableName): array
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        
        // Count total rows (a deleted record is not a row of the table any more, contract C3)
        $qb->select('COUNT(dr.id)')
            ->from(DataRow::class, 'dr')
            ->where('dr.dataTable = :dataTable')
            ->setParameter('dataTable', $dataTable);
        DeletedFilter::Exclude->applyTo($qb, 'dr');
        $totalRows = $qb->getQuery()->getSingleScalarResult();

        // Count the live columns
        $totalColumns = count($dataTable->getDataCols()->filter(static fn (DataCol $col): bool => !$col->isDeleted()));

        return [
            'tableName' => $tableName,
            'displayName' => $dataTable->getDisplayName(),
            'locked' => $dataTable->isDisplayNameManual(),
            'totalRows' => $totalRows,
            'totalColumns' => $totalColumns,
            'created' => $dataTable->getTimestamp()
        ];
    }

    /**
     * Compact table info for the CMS form section inspector: the underlying data
     * table id, its storage name (== form section id, used for the Data browser
     * deep link), the current display label and whether it is manually locked.
     * Returns null when the form section has no data table yet (issue #56).
     *
     * @return array{id: int, name: string, display_name: string|null, locked: bool}|null
     */
    public function getFormSectionTableInfo(int $sectionId): ?array
    {
        $dataTable = $this->findLiveByName((string) $sectionId);
        if (!$dataTable) {
            return null;
        }

        return [
            'id' => (int) $dataTable->getId(),
            'name' => (string) $dataTable->getName(),
            'display_name' => $dataTable->getDisplayName(),
            'locked' => $dataTable->isDisplayNameManual(),
        ];
    }

    /**
     * Manually curate a data table's human label from the Data browser. Sets
     * display_name and marks provenance `manual` so the form section's
     * `name` field never overwrites it again. Clearing the label
     * (null/empty) reverts to `auto` and re-derives the label from the owning
     * form section so the table is not left blank (issue #56).
     *
     * Returns true on success, false when the table is unknown.
     *
     * @throws ServiceException
     */
    public function setDataTableDisplayNameCurated(string $tableName, ?string $displayName): bool
    {
        $dataTable = $this->findLiveByName($tableName);
        if (!$dataTable) {
            return false;
        }

        $this->entityManager->beginTransaction();

        try {
            $this->recorder->around($this->dataTableAdapter, (int) $dataTable->getId(), new RevisionWrite(), function () use ($dataTable, $displayName): void {
                $normalized = is_string($displayName) && $displayName !== '' ? $displayName : null;

                if ($normalized === null) {
                    // Reset to auto: re-derive from the owning form section's `name`
                    // field (the table name is the form section id), matching the live
                    // Save path so the label stays readable and consistent.
                    $section = $this->entityManager->getRepository(Section::class)
                        ->find((int) $dataTable->getName());
                    $dataTable->setDisplayName($section !== null ? $this->getNameFieldContentFromSection($section) : null);
                    $dataTable->setDisplayNameSource(null);
                } else {
                    $dataTable->setDisplayName($normalized);
                    $dataTable->setDisplayNameSource(
                        $this->lookupService->findByTypeAndCode(
                            LookupService::DATA_COL_DISPLAY_NAME_SOURCE,
                            LookupService::DATA_COL_DISPLAY_NAME_SOURCE_MANUAL
                        )
                    );
                }

                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'data_tables',
                    $dataTable->getId()
                );

                $this->entityManager->flush();
            });
            $this->entityManager->commit();

            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId());
            // The form section inspector embeds this table's name + lock state.
            // Only form-section tables are named after a numeric section id, so
            // bust the SECTION scope only for those (standalone/SurveyJS tables
            // have no owning section and a 0 id would be rejected by the cache).
            $tableNameStr = (string) $dataTable->getName();
            if (ctype_digit($tableNameStr) && (int) $tableNameStr > 0) {
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $tableNameStr);
                $this->cache
                    ->withCategory(CacheService::CATEGORY_SECTIONS)
                    ->invalidateAllListsInCategory();
            }

            return true;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw ServiceException::withText(
                'failed_update_data_table_display',
                'Failed to update data table display name: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'tableName' => $tableName]
            );
        }
    }

    /**
     * Get filtered data tables with permission-based access control
     * Includes proper caching with user scope
     * Uses RoleDataAccessRepository optimized methods
     *
     * @param array<string, mixed> $filters
     * @param DeletedFilter $deleted live tables (default), only the marked ones, or both (C3)
     * @return list<array<string, mixed>>
     */
    public function getFilteredDataTables(int $userId, array $filters = [], DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Create cache key based on user and filters
        $cacheKey = "filtered_data_tables_{$userId}_" . md5(serialize($filters)) . '_' . $deleted->value;

        return $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList(
                $cacheKey,
                fn() => $this->fetchFilteredDataTablesFromRepository($userId, $filters, $deleted)
            );
    }

    /**
     * History of one data table, including a table marked deleted. The caller needs READ on the table.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getHistory(int $tableId, int $page = 1, int $pageSize = 20): array
    {
        $table = $this->dataTableRepository->find($tableId);
        if (!$table instanceof DataTable) {
            throw ServiceException::withText('data_table_not_found', 'Data table not found', Response::HTTP_NOT_FOUND);
        }

        $userId = $this->userContext->getCurrentUser()?->getId();
        if ($userId === null) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->canAccessDataTable($userId, $tableId, DataAccessSecurityService::PERMISSION_READ)) {
            throw ServiceException::withText('access_denied', 'Access denied', Response::HTTP_FORBIDDEN);
        }

        return $this->revisionHistory->page(DataTableRevisionAdapter::KIND, $tableId, $page, $pageSize);
    }

    /**
     * Check if user can access a specific data table for a given permission
     */
    public function canAccessDataTable(int $userId, int $dataTableId, int $permission): bool
    {
        return $this->dataAccessSecurityService->hasStoredPermission(
            $userId,
            LookupService::RESOURCE_TYPES_DATA_TABLE,
            $dataTableId,
            $permission
        );
    }

    /**
     * Fetch filtered data tables from repository with permission checking
     * Uses RoleDataAccessRepository optimized SQL queries
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function fetchFilteredDataTablesFromRepository(int $userId, array $filters, DeletedFilter $deleted): array
    {
        // Get resource type ID
        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_DATA_TABLE
        );

        if (!$resourceTypeId) {
            return [];
        }

        $dataTables = $this->roleDataAccessRepository->getAccessibleDataTablesForUser($userId, $resourceTypeId, $deleted);

        // Apply additional filters if provided (name)
        if (!empty($filters) && isset($filters['name']) && $filters['name']) {
            $filterName = $this->asString($filters['name']);
            $dataTables = array_filter($dataTables, function (array $dataTable) use ($filterName) {
                return stripos($this->asString($dataTable['name'] ?? ''), $filterName) !== false;
            });
        }

        // Convert timezone and format the timestamp for consistency
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $dataTables = array_map(function ($table) use ($cmsTimezone) {
            $created = $table['created'];
            if ($created instanceof \DateTime) {
                $created = $created->setTimezone($cmsTimezone)->format('Y-m-d H:i:s');
            }
            return [
                'id' => $table['id'],
                'name' => $table['name'],
                'displayName' => $table['displayName'] ?? null,
                // NULL provenance FK == auto; any non-null value is the `manual`
                // lock (issue #56).
                'locked' => ($table['displayNameSourceId'] ?? null) !== null,
                'created' => $created,
                'crud' => $table['crud']
            ] + (array_key_exists('deleted_at', $table) ? ['deleted_at' => $this->deletedAtText($table['deleted_at'])] : []);
        }, $dataTables);

        return array_values($dataTables);
    }
}
