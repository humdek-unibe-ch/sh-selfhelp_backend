<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataWrite;

use App\Entity\DataRow;
use App\Entity\User;
use App\Service\Auth\UserContextService;
use App\Service\CMS\DataService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * What a write sets on a record row besides the data: the trigger type, the
 * references of the content and page version it was written under (C19, C15) and
 * the user the row names. Every write path (save, delete, restore) sets them the
 * same way.
 */
class RecordRowMarks extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly UserContextService $userContextService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The trigger type code a save stores: the one the caller named when it is a real one, else `finished`.
     *
     * @param array<string, mixed> $data Form data
     */
    public function triggerCodeOf(array $data): string
    {
        $triggerType = $this->asString($data['trigger_type'] ?? LookupService::ACTION_TRIGGER_TYPES_FINISHED);

        $validTriggerTypes = [
            LookupService::ACTION_TRIGGER_TYPES_STARTED,
            LookupService::ACTION_TRIGGER_TYPES_UPDATED,
            LookupService::ACTION_TRIGGER_TYPES_DELETED,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED
        ];

        return in_array($triggerType, $validTriggerTypes, true) ? $triggerType : LookupService::ACTION_TRIGGER_TYPES_FINISHED;
    }

    /**
     * Get trigger type ID from form data
     * 
     * @param array<string, mixed> $data Form data
     * @return int Trigger type ID
     */
    public function getTriggerTypeId(array $data): int
    {
        return $this->asInt($this->lookupService->getLookupIdByValue('actionTriggerTypes', $this->triggerCodeOf($data)));
    }

    /**
     * A trusted writer that stores the trigger type `deleted` on a record deletes it: the deletion marker
     * (contract C3) follows the event the row records, so such a record is hidden exactly as one that went
     * through {@see DataService::deleteData()}. A person's request cannot name a trigger type.
     *
     * @param array<string, mixed> $data the data of the save
     */
    public function markDeletedForDeletedTrigger(DataRow $dataRow, array $data): void
    {
        if ($this->triggerCodeOf($data) === LookupService::ACTION_TRIGGER_TYPES_DELETED) {
            $dataRow->markDeleted(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), $this->userReference($this->userContextService->getCurrentUser()));
        }
    }

    /**
     * The person as a reference this entity manager knows, so storing it on a record is never read as a new entity
     * (the signed-in user of a request can be an instance this entity manager does not manage).
     */
    public function userReference(?User $user): ?User
    {
        $id = $user?->getId();

        return $id === null ? null : $this->entityManager->getReference(User::class, $id);
    }

    /**
     * The record now carries the reference of its latest write that named one. A write that names none
     * (a job, an import) never clears it, so a record keeps the content version it was begun on.
     */
    public function stampContentRef(DataRow $dataRow, ?string $contentRef): void
    {
        if ($contentRef !== null) {
            $dataRow->setContentRef($contentRef);
        }
    }

    /**
     * The record now carries the page version of its latest write that named one (contract C15). Like the content
     * reference, a write that names none (a job, an import, a plugin) never clears it: a record keeps the page it
     * was collected on.
     */
    public function stampPageRef(DataRow $dataRow, ?string $pageRef): void
    {
        if ($pageRef !== null) {
            $dataRow->setPageRef($pageRef);
        }
    }

    /**
     * The record now carries the prompt of its latest write that named one (F421). A write that names none
     * never clears it, so a record keeps the job it was saved after.
     */
    public function stampPromptRef(DataRow $dataRow, ?string $promptRef): void
    {
        if ($promptRef !== null) {
            $dataRow->setPromptRef($promptRef);
        }
    }
}
