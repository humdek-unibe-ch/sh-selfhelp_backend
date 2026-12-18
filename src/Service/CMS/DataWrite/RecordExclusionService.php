<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataWrite;

use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a record as excluded from, or included in, the analysis of its table through
 * the write protocol (lock, version, revision): the record and its history stay.
 */
class RecordExclusionService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly UserContextService $userContextService,
        private readonly DataRevisionService $dataRevisionService,
        private readonly RecordWriteGuard $writeGuard,
        private readonly RecordChangeAnnouncer $announcer,
        private readonly DataService $dataService,
    ) {
    }

    /**
     * Mark a record as excluded from analysis, or include it again (contract C12).
     *
     * The mark is an analysis mark, not a deletion: the record stays visible to its owner and on pages; the data
     * browser and the exports leave it out unless asked for it. It changes no value, but it is a change of the
     * record: it moves the version by one and writes a record revision (operation `exclude` or `include`, the reason
     * as the label of the revision), inside one transaction with the audit row.
     *
     * @param string|null $reason required for an exclusion (the caller validates it); for an inclusion an optional note
     * @return array{version: int, excluded: bool, excluded_at: ?string, excluded_reason: ?string}
     * @throws ServiceException 404 unknown record, 409 `already_excluded` / `not_excluded` when the record is already in that state
     */
    public function setRecordExcluded(int $dataTableId, int $recordId, bool $excluded, ?string $reason, ?RecordWriteContext $context = null): array
    {
        $context ??= new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_ADMIN);
        $this->entityManager->beginTransaction();
        $currentUser = $this->userContextService->getCurrentUser();

        try {
            $dataRow = $this->dataService->findRecordInTable($dataTableId, $recordId);
            if (!$dataRow) {
                $this->throwNotFound('Record not found');
            }
            $dataTable = $dataRow->getDataTable();
            if (!$dataTable) {
                $this->throwNotFound('Data table not found for record');
            }

            // The record lock first, then the decision on what the record is under it.
            $locked = $this->writeGuard->lockAndGuard($dataRow, $context, false);
            $isExcluded = (bool) $this->entityManager->getConnection()->fetchOne('SELECT excluded_at IS NOT NULL FROM data_rows WHERE id = :id', ['id' => $recordId]);
            if ($excluded === $isExcluded) {
                throw ServiceException::withText(
                    $excluded ? 'already_excluded' : 'not_excluded',
                    $excluded ? 'Record is already excluded' : 'Record is not excluded',
                    Response::HTTP_CONFLICT,
                    ['code' => $excluded ? 'already_excluded' : 'not_excluded', 'record_id' => $dataRow->getPublicId()],
                );
            }

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'data_rows',
                $recordId,
                false,
                json_encode(['excluded' => $excluded, 'reason' => $reason], JSON_THROW_ON_ERROR),
            );

            $newVersion = $this->dataRevisionService->recordExclusion(
                $recordId,
                $locked->version,
                $excluded,
                $reason,
                $currentUser?->getId(),
                $this->dataRevisionService->liveState($recordId),
                $context,
                $transaction->getId(),
                $dataRow->getIdUsers(),
            );
            $this->entityManager->commit();

            // The row was written by statement: bring the entity in step and clear what showed the record.
            $this->entityManager->refresh($dataRow);
            $this->announcer->invalidateDataTableCache($dataTable, $currentUser?->getId(), $dataRow->getIdUsers());

            return [
                'version' => $newVersion,
                'excluded' => $dataRow->isExcluded(),
                'excluded_at' => $dataRow->getExcludedAt()?->format(\DateTimeInterface::ATOM),
                'excluded_reason' => $dataRow->getExcludedReason(),
            ];
        } catch (ServiceException $e) {
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText(
                'record_exclusion_failed',
                'Failed to ' . ($excluded ? 'exclude' : 'include') . ' record: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'recordId' => $recordId]
            );
        }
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
}
