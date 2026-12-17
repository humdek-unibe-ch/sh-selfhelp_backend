<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataWrite;

use App\Exception\ServiceException;
use App\Service\Action\ActionPlanQueue;
use App\Service\Auth\UserContextService;
use App\Service\CMS\DataRevision\DataRestoreService;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataRevision\RestorePlan;
use App\Service\CMS\DataService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Versioning\VersionRef;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restores a record to an earlier version through the write protocol: previews the
 * restore, then locks the record, refuses a stale `expected_version`, lets
 * {@see \App\Service\CMS\DataRevision\DataRestoreService} write the planned cells and
 * appends one `restore` revision. It decides nothing about who may restore: that is
 * the caller's access check.
 */
class RecordRestoreService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly UserContextService $userContextService,
        private readonly ActionPlanQueue $actionPlanQueue,
        private readonly DataRevisionService $dataRevisionService,
        private readonly DataRestoreService $dataRestoreService,
        private readonly RecordWriteGuard $writeGuard,
        private readonly RecordRowMarks $rowMarks,
        private readonly RecordChangeAnnouncer $announcer,
        private readonly DataService $dataService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * What restoring an earlier version of a record would do right now, and what
     * stands in the way ({@see RestorePlan}). Reads only; nothing is written.
     *
     * @param list<string>|null $fieldKeys restore only these fields; null: every field that differs
     * @throws ServiceException 404 record/version unknown, 403 when `$ownEntriesOnly` and the record is not the caller's
     */
    public function previewRestore(int $dataTableId, int $recordId, int $fromVersion, ?array $fieldKeys, bool $ownEntriesOnly = true): RestorePlan
    {
        $dataRow = $this->dataService->findRecordInTable($dataTableId, $recordId);
        if (!$dataRow) {
            $this->throwNotFound('Record not found');
        }
        $this->writeGuard->assertMayWriteRecord($dataRow, $ownEntriesOnly);

        return $this->dataRestoreService->plan($recordId, $fromVersion, $fieldKeys);
    }

    /**
     * Restore an earlier version of a record as a NEW revision.
     *
     * The fields of `$fromVersion` are written back, fields the record has now but
     * that version lacked are removed, and everything else (the owner, the
     * remaining fields) stays. The history is appended to, never rewound: the
     * versions between the old state and now stay readable. Like every write it
     * takes the record lock and refuses (409) a save based on an older version, so
     * `$context->expectedVersion` is REQUIRED: the person saw version N and chose
     * to replace it.
     *
     * Nothing is applied partially: a field that cannot be restored today (its
     * column or language is gone, the value is invalid for its column type, a file
     * it names was erased) makes the whole restore fail with 422 and the list of
     * blockers; the caller may then restore an explicit subset (`$fieldKeys`).
     * Restoring what the record already holds writes nothing and creates no revision.
     *
     * The restore carries the content reference (C19) the restored revision was written
     * with (a reference the caller's context holds is replaced), and the plugins that listen
     * for `record.saved` are told after the commit (C24).
     *
     * @param list<string>|null $fieldKeys restore only these fields; null: every field that differs
     * @return int the record's version after the restore (unchanged when nothing differed)
     * @throws ServiceException 400 without expected version, 404 unknown record/version, 409 stale, 422 blocked
     */
    public function restoreRecord(
        int $dataTableId,
        int $recordId,
        int $fromVersion,
        ?array $fieldKeys,
        bool $ownEntriesOnly,
        RecordWriteContext $context
    ): int {
        if ($context->expectedVersion === null || $context->expectedVersion < 1) {
            throw ServiceException::withText(
                'expected_version_required',
                'expected_version is required to restore a record',
                Response::HTTP_BAD_REQUEST,
                ['reason' => 'expected_version_required', 'record_id' => $recordId],
            );
        }
        // Bringing an earlier state back carries the content reference that state was written with (C19);
        // it is not checked against the registered types: the plugin may be gone, the history is not.
        $context = $context->restoringFrom(
            $fromVersion,
            $this->dataRevisionService->contentRefOf($recordId, $fromVersion),
            $this->dataRevisionService->pageRefOf($recordId, $fromVersion),
        );

        $this->entityManager->beginTransaction();
        $currentUser = $this->userContextService->getCurrentUser();

        try {
            $dataRow = $this->dataService->findRecordInTable($dataTableId, $recordId);
            if (!$dataRow) {
                $this->throwNotFound('Record not found');
            }
            $this->writeGuard->assertMayWriteRecord($dataRow, $ownEntriesOnly);

            $dataTable = $dataRow->getDataTable();
            if (!$dataTable) {
                $this->throwNotFound('Data table not found for record');
            }

            // The record lock first, then the plan: the plan must describe the state
            // this restore is going to replace.
            $currentVersion = $this->writeGuard->lockAndGuard($dataRow, $context, $ownEntriesOnly)->version;
            $plan = $this->dataRestoreService->plan($recordId, $fromVersion, $fieldKeys);
            if (!$plan->isRestorable()) {
                throw ServiceException::withText(
                    'restore_blocked',
                    'Version ' . $fromVersion . ' cannot be restored as it is: some of its fields no longer fit this form.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['reason' => 'restore_blocked', 'record_id' => $recordId, 'from_version' => $fromVersion, 'blockers' => $plan->blockers]
                );
            }
            // What the restore would write must also satisfy the form as it is now (a rule that changed since
            // the old version, a field that is required today). Refused as a whole, before anything is written.
            if ($context->planGuard !== null) {
                ($context->planGuard)($plan);
            }
            if ($plan->changes === []) {
                $this->entityManager->commit();

                return $currentVersion;
            }

            $stateBefore = $this->dataRevisionService->liveState($recordId);
            $this->dataRestoreService->apply($plan);

            // The owner is not touched: a restore changes what the record says, not whose it is.
            $dataRow->setTimestamp(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            $dataRow->setIdActionTriggerTypes($this->rowMarks->getTriggerTypeId(['trigger_type' => LookupService::ACTION_TRIGGER_TYPES_UPDATED]));
            $this->rowMarks->stampContentRef($dataRow, $context->contentRef);
            $this->rowMarks->stampPageRef($dataRow, $context->pageRef);
            $this->rowMarks->stampPromptRef($dataRow, $context->promptRef);

            $transaction = $this->transactionService->logTransaction(
                'update',
                LookupService::TRANSACTION_BY_BY_USER,
                'data_tables',
                $dataTable->getId()
            );
            $this->entityManager->flush();

            $stateAfter = $this->dataRevisionService->liveState($recordId);
            $newVersion = $this->dataRevisionService->recordChange(
                $recordId,
                $currentVersion,
                $stateBefore,
                $stateAfter,
                $context,
                $transaction->getId(),
                LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                $dataRow->getIdUsers(),
            );
            $dataRow->setVersion($newVersion ?? $currentVersion);
            // Actions see the record as it is after the restore (the version the plan reads), like after any update.
            $recordRef = VersionRef::record($recordId, $dataRow->getVersion());
            $planJobId = $this->actionPlanQueue->queueForRecord(
                $dataTable,
                $dataRow,
                LookupService::ACTION_TRIGGER_TYPES_UPDATED,
                $recordRef,
                $dataRow->getIdUsers(),
                LookupService::TRANSACTION_BY_BY_USER,
            );
            $this->entityManager->commit();

            $this->announcer->invalidateDataTableCache($dataTable, $currentUser ? $currentUser->getId() : null, $dataRow->getIdUsers());
            $this->announcer->announceRecordSaved($dataTable, $recordId, $dataRow->getIdUsers(), LookupService::ACTION_TRIGGER_TYPES_UPDATED, $context->contentRef, $recordRef);
            $this->actionPlanQueue->runNow($planJobId, LookupService::TRANSACTION_BY_BY_USER);

            return $newVersion ?? $currentVersion;
        } catch (ServiceException $e) {
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText(
                'failed_restore_record',
                'Failed to restore record: ' . $e->getMessage(),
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
