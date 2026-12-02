<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Service\Core\LookupService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionDraft;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionTraceResolver;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the versions of an action (kind `action` of the journal, contract C2) in the shape the planner plans from,
 * and gives an action that has no history yet its first version.
 *
 * Writing an edit is the job of {@see \App\Service\CMS\Admin\AdminActionService} (through the recorder); this class
 * only reads, plus the baseline: an action created before it had a history (a seeder, an import, a test) gets a
 * `baseline` revision of what it holds the first time a trigger pins it, so every pinned reference resolves.
 */
final class ActionRevisionService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionJournal $journal,
        private readonly ActionRevisionAdapter $adapter,
        private readonly RevisionRecorder $recorder,
        private readonly RevisionTraceResolver $traces,
    ) {
    }

    public function adapter(): ActionRevisionAdapter
    {
        return $this->adapter;
    }

    /** The current version of an action; 0 when it has no revision yet. */
    public function currentVersion(int $actionId): int
    {
        return $this->journal->currentVersion(ActionRevisionAdapter::KIND, $actionId);
    }

    /**
     * The current version of an action, written as the baseline first when the action has none. Runs inside the
     * transaction of the trigger that pins it.
     *
     * @return int 0 when the action does not exist
     */
    public function ensureVersion(int $actionId): int
    {
        $version = $this->currentVersion($actionId);
        if ($version >= 1) {
            return $version;
        }

        // The row lock makes two triggers that pin a fresh action at once write one baseline, not two.
        $state = $this->recorder->capture($this->adapter, $actionId);
        $version = $this->currentVersion($actionId);
        if ($version >= 1) {
            return $version;
        }
        if ($state === []) {
            return 0;
        }

        $this->journal->appendSnapshot(
            new RevisionDraft(
                ActionRevisionAdapter::KIND,
                $actionId,
                $this->adapter->scopeKey($actionId),
                1,
                LookupService::DATA_REVISION_OPERATIONS_BASELINE,
                LookupService::DATA_REVISION_SOURCES_SYSTEM,
                $this->traces->system(),
            ),
            $state,
        );

        return 1;
    }

    /**
     * The action as one of its versions held it. A reference the journal does not know throws the journal's 404.
     */
    public function snapshotAt(int $actionId, int $version): ActionSnapshot
    {
        return ActionSnapshot::fromParts(
            $actionId,
            $version,
            $this->journal->stateAt(ActionRevisionAdapter::KIND, $actionId, $version),
            $this->seedOf($actionId),
        );
    }

    /**
     * The action as it is now: its current version, or, when it has no history yet, the live row (version 0).
     *
     * @return ActionSnapshot|null null when the action does not exist
     */
    public function current(int $actionId): ?ActionSnapshot
    {
        $version = $this->currentVersion($actionId);
        if ($version >= 1) {
            return $this->snapshotAt($actionId, $version);
        }

        $parts = $this->adapter->liveState($actionId);
        if ($parts === []) {
            return null;
        }

        return ActionSnapshot::fromParts($actionId, 0, $parts, $this->seedOf($actionId));
    }

    /**
     * The action as its rows hold it right now, whatever the journal says (version 0): what a save that is not recorded
     * yet would leave. The admin save compares it with the state before to see whether an arm of a randomized action changed.
     *
     * @return ActionSnapshot|null null when the action does not exist
     */
    public function live(int $actionId): ?ActionSnapshot
    {
        $parts = $this->adapter->liveState($actionId);
        if ($parts === []) {
            return null;
        }

        return ActionSnapshot::fromParts($actionId, 0, $parts, $this->seedOf($actionId));
    }

    /** Whether the action is marked deleted now (a live read: the marker is on the row, not in the journal). */
    public function isDeleted(int $actionId): bool
    {
        return $this->connection()->fetchOne('SELECT 1 FROM actions WHERE id = :id AND deleted_at IS NOT NULL', ['id' => $actionId]) !== false;
    }

    private function seedOf(int $actionId): ?string
    {
        $seed = $this->connection()->fetchOne('SELECT random_seed FROM actions WHERE id = :id', ['id' => $actionId]);

        return is_string($seed) && $seed !== '' ? $seed : null;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
