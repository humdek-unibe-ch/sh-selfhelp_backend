<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataWrite;

use App\Entity\DataCell;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Language;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Service\CMS\DataColumnService;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores one record save: updates the cells of an existing record or creates a new
 * record, each with its revision, inside the transaction and lock that
 * {@see \App\Service\CMS\DataService::saveData()} opened.
 */
class RecordRowWriter extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly DataColumnService $dataColumnService,
        private readonly DataRevisionService $dataRevisionService,
        private readonly RecordWriteGuard $writeGuard,
        private readonly RecordRowMarks $rowMarks,
        private readonly LanguageRepository $languageRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Update existing record
     * 
     * @param DataRow $dataRow The record to update (already resolved INSIDE the target table, see {@see DataService::findRecordInTable()})
     * @param array<string, mixed> $data New data
     * @param string $transactionBy Transaction initiator
     * @param array<string, string|null>|null $fieldLabels Optional field_key => label map
     * @param bool $reassignOwner Whether $data['id_users'] was explicitly provided
     *                            by the caller; when false the existing owner is
     *                            preserved (a foreign editor must not steal the row)
     * @param RecordWriteContext $context History source and the version the caller based the update on
     * @param bool $ownEntriesOnly the caller may change only its own records (checked again under the lock)
     * @return int Record ID
     */
    public function updateExistingRecord(DataRow $dataRow, array $data, string $transactionBy, ?array $fieldLabels, bool $reassignOwner, RecordWriteContext $context, bool $ownEntriesOnly): int
    {
        $dataTable = $dataRow->getDataTable();
        if (!$dataTable) {
            $this->throwNotFound('Data table not found for record');
        }

        // C10: a per-language value of a translatable column names a language that exists.
        $this->assertTranslationsNameKnownLanguages($data);

        // The record lock serialises the writers of this record. A save based on
        // an older version stops here, before anything is written, and so does a
        // record that left the caller's dataset while the request waited.
        $recordId = (int) $dataRow->getId();
        $currentVersion = $this->writeGuard->lockAndGuard($dataRow, $context, $ownEntriesOnly)->version;
        $stateBefore = $this->dataRevisionService->liveState($recordId);

        // Update timestamp and trigger type (use UTC for consistency)
        $dataRow->setTimestamp(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        if ($reassignOwner) {
            $ownerId = $this->asIntOrNull($data['id_users'] ?? null);
            $dataRow->setOwner($ownerId === null ? null : $this->entityManager->getReference(User::class, $ownerId));
        }

        $triggerTypeId = $this->rowMarks->getTriggerTypeId($data);
        $dataRow->setIdActionTriggerTypes($triggerTypeId);
        $this->rowMarks->markDeletedForDeletedTrigger($dataRow, $data);
        $this->rowMarks->stampContentRef($dataRow, $context->contentRef);
        $this->rowMarks->stampPageRef($dataRow, $context->pageRef);
        $this->rowMarks->stampPromptRef($dataRow, $context->promptRef);

        // Strip reserved/row-metadata keys (id_users, trigger_type, ...) so they
        // never become dynamic data columns, then resolve columns by immutable key.
        $fieldData = $this->dataColumnService->filterFieldData($data);
        $columns = $this->dataColumnService->resolveColumns($dataTable, array_keys($fieldData), $fieldLabels ?? []);

        foreach ($fieldData as $fieldName => $fieldValue) {
            $column = $columns[$fieldName];

            // Handle language-specific data
            if (is_array($fieldValue) && isset($fieldValue[0]) && is_array($fieldValue[0]) && isset($fieldValue[0]['language_id'])) {
                // Multi-language field: array of {language_id, value} objects
                foreach ($fieldValue as $languageData) {
                    if (is_array($languageData) && isset($languageData['language_id']) && isset($languageData['value'])) {
                        $language = $this->languageRepository->findLive($this->asInt($languageData['language_id']));
                        if ($language) {
                            // Find existing cell or create new one for this language
                            $dataCell = $this->entityManager->getRepository(DataCell::class)
                                ->findOneBy(['dataRow' => $dataRow, 'dataCol' => $column, 'language' => $language]);

                            if (!$dataCell) {
                                $dataCell = new DataCell();
                                $dataCell->setDataRow($dataRow);
                                $dataCell->setDataCol($column);
                                $dataCell->setLanguage($language);
                                $this->entityManager->persist($dataCell);
                            }

                            $dataCell->setValue($this->asString($languageData['value']));
                        }
                    }
                }
            } else {
                // A plain value is the same for everybody: the cell without a language.
                // Find existing cell or create new one.
                $dataCell = $this->entityManager->getRepository(DataCell::class)
                    ->findOneBy(['dataRow' => $dataRow, 'dataCol' => $column, 'language' => null]);

                if (!$dataCell) {
                    $dataCell = new DataCell();
                    $dataCell->setDataRow($dataRow);
                    $dataCell->setDataCol($column);
                    $this->entityManager->persist($dataCell);
                }

                //if field value is empty array, set it to []
                if (is_array($fieldValue) && empty($fieldValue)) {
                    $fieldValue = '[]';
                }
                $dataCell->setValue($this->asString($fieldValue));
            }
        }

        // Log transaction
        $transaction = $this->transactionService->logTransaction(
            'update',
            $transactionBy,
            'data_tables',
            $dataTable->getId()
        );

        $this->entityManager->flush();

        // History: one revision, and the version moves forward by one, only when a value really changed.
        $newVersion = $this->dataRevisionService->recordChange(
            $recordId,
            $currentVersion,
            $stateBefore,
            $this->dataRevisionService->liveState($recordId),
            $context,
            $transaction->getId(),
            $context->restoredFromVersion !== null
                ? LookupService::DATA_REVISION_OPERATIONS_RESTORE
                : LookupService::DATA_REVISION_OPERATIONS_UPDATE,
            $dataRow->getIdUsers(),
        );
        $dataRow->setVersion($newVersion ?? $currentVersion);

        return $recordId;
    }

    /**
     * Create new record
     * 
     * @param DataTable $dataTable The data table
     * @param array<string, mixed> $data Form data
     * @param string $transactionBy Transaction initiator
     * @param array<string, string|null>|null $fieldLabels Optional field_key => label map
     * @return int Record ID
     */
    public function createNewRecord(DataTable $dataTable, array $data, string $transactionBy, ?array $fieldLabels, RecordWriteContext $context): int
    {
        // C10: a per-language value of a translatable column names a language that exists. Refused before the row
        // is created, so nothing is written.
        $this->assertTranslationsNameKnownLanguages($data);

        // Create data row
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $dataRow = new DataRow($now, PublicId::generate());
        $dataRow->setDataTable($dataTable);
        $dataRow->setTimestamp($now);
        $ownerId = $this->asIntOrNull($data['id_users'] ?? null);
        $dataRow->setOwner($ownerId === null ? null : $this->entityManager->getReference(User::class, $ownerId));

        $triggerTypeId = $this->rowMarks->getTriggerTypeId($data);
        $dataRow->setIdActionTriggerTypes($triggerTypeId);
        $this->rowMarks->markDeletedForDeletedTrigger($dataRow, $data);
        $dataRow->setContentRef($context->contentRef);
        $dataRow->setPageRef($context->pageRef);
        $this->rowMarks->stampPromptRef($dataRow, $context->promptRef);

        $this->entityManager->persist($dataRow);
        $this->entityManager->flush(); // Flush to get the ID

        // Strip reserved/row-metadata keys (id_users, trigger_type, ...) so they
        // never become dynamic data columns, then resolve columns by immutable key.
        $fieldData = $this->dataColumnService->filterFieldData($data);
        $columns = $this->dataColumnService->resolveColumns($dataTable, array_keys($fieldData), $fieldLabels ?? []);

        // Create data cells
        foreach ($fieldData as $fieldName => $fieldValue) {
            $column = $columns[$fieldName];

            // Handle language-specific data
            if (is_array($fieldValue) && isset($fieldValue[0]) && is_array($fieldValue[0]) && isset($fieldValue[0]['language_id'])) {
                // Multi-language field: array of {language_id, value} objects
                foreach ($fieldValue as $languageData) {
                    if (is_array($languageData) && isset($languageData['language_id']) && isset($languageData['value'])) {
                        $language = $this->languageRepository->findLive($this->asInt($languageData['language_id']));
                        if ($language) {
                            $dataCell = new DataCell();
                            $dataCell->setDataRow($dataRow);
                            $dataCell->setDataCol($column);
                            $dataCell->setLanguage($language);
                            $dataCell->setValue($this->asString($languageData['value']));
                            $this->entityManager->persist($dataCell);
                        }
                    }
                }
            } else {
                // A plain value is the same for everybody: the cell without a language
                $dataCell = new DataCell();
                $dataCell->setDataRow($dataRow);
                $dataCell->setDataCol($column);
                //if field value is empty array, set it to []
                if (is_array($fieldValue) && empty($fieldValue)) {
                    $fieldValue = '[]';
                }
                $dataCell->setValue($this->asString($fieldValue));
                $this->entityManager->persist($dataCell);
            }
        }

        // Log transaction
        $transaction = $this->transactionService->logTransaction(
            'insert',
            $transactionBy,
            'data_tables',
            $dataTable->getId()
        );

        $this->entityManager->flush();

        // History: version 1 of the record, with every value it starts with.
        $recordId = (int) $dataRow->getId();
        $this->dataRevisionService->recordCreated(
            $recordId,
            $this->dataRevisionService->liveState($recordId),
            $context,
            $transaction->getId(),
            $dataRow->getIdUsers(),
        );

        return $recordId;
    }

    /**
     * The per-language form of a value (`[{language_id, value}, ...]`) is how a translatable column gets its cells: one
     * per language. An entry naming a language that does not exist would be dropped, so the whole write is refused
     * before it starts (contract C10). A plain value (a single value, a list of choices) is the same for everybody and
     * is stored in the cell without a language.
     *
     * @param array<string, mixed> $data
     * @throws ServiceException 400 `language_unknown`
     */
    private function assertTranslationsNameKnownLanguages(array $data): void
    {
        foreach ($data as $fieldValue) {
            if (!is_array($fieldValue) || !isset($fieldValue[0]) || !is_array($fieldValue[0]) || !isset($fieldValue[0]['language_id'])) {
                continue;
            }
            foreach ($fieldValue as $entry) {
                if (!is_array($entry) || !isset($entry['language_id']) || !is_numeric($entry['language_id'])) {
                    continue;
                }
                $languageId = (int) $entry['language_id'];
                if ($this->languageRepository->findLive($languageId) === null) {
                    throw new ServiceException('language_unknown', Response::HTTP_BAD_REQUEST, ['code' => 'language_unknown', 'language_id' => $languageId]);
                }
            }
        }
    }
}
