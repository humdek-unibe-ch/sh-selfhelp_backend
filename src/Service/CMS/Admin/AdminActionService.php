<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Action;
use App\Entity\Lookup;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionKeyService;
use App\Service\Action\ActionLifecycleService;
use App\Service\Action\ActionQueuedJobService;
use App\Service\Action\ActionRandomizationSummary;
use App\Service\Action\ActionRandomizer;
use App\Service\Action\ActionRevisionService;
use App\Service\Action\ActionSnapshot;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ResourceReadIndex;
use App\Util\ActionConfig;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The writes of actions: create, edit, delete and restore, pause and resume (contracts C2, C3, C5, C9, C10, C16 to C19).
 *
 * Every save is a version of the action in the journal (kind `action`): the name, the trigger and its settings, the table,
 * the blocks with their jobs and reminders, the paused state and the texts. Blocks, jobs and reminders get stable keys
 * from the server (C17); the texts follow the keys. Who may see and change which action is decided per action
 * (resource type `action`, F343); saving also needs read on the action's table and update on every group a task job
 * touches. An action with assigned participants cannot change its allocation without a confirmation (C17), and an
 * action with queued jobs asks what to do with them (keep, cancel, apply the new texts, C5).
 *
 * What a save sends is read and checked by {@see AdminActionInputNormalizer}; the list, the detail, the history, the
 * comparison, the trigger logs and the dry run are {@see AdminActionReader}'s work.
 */
class AdminActionService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly AdminActionTranslationService $adminActionTranslationService,
        private readonly CacheService $cache,
        private readonly ResourceReadIndex $resourceReadIndex,
        private readonly ActionAccessService $access,
        private readonly ActionRevisionService $revisions,
        private readonly RevisionRecorder $recorder,
        private readonly ActionRevisionAdapter $adapter,
        private readonly ActionRandomizer $randomizer,
        private readonly ActionQueuedJobService $queued,
        private readonly ActionLifecycleService $lifecycle,
        private readonly DeletedMarker $deletedMarker,
        private readonly AdminActionReader $reader,
        private readonly AdminActionInputNormalizer $input,
    ) {
    }

    /**
     * Update an action: its name, trigger, table, trigger settings, config and texts.
     *
     * Order of the checks: access, then what the action touches (table, groups, attachments, plugin jobs), then the arm lock
     * of a randomized action (`409 randomization_locked`), then the queued jobs (`409 queued_jobs_decision_required`).
     * Both questions are asked only when the save would change something, and nothing is written when they are asked.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateAction(int $actionId, array $data): array
    {
        $action = $this->reader->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_UPDATE);

        $decision = $this->input->optionalChoice($data, 'queued_jobs', [ActionQueuedJobService::DECISION_KEEP, ActionQueuedJobService::DECISION_CANCEL, ActionQueuedJobService::DECISION_APPLY_TEXT]);
        $confirmed = ($data['randomization_change'] ?? null) === 'confirm';

        // Everything that can refuse is checked before the first write.
        $trigger = $action->getActionTriggerType();
        if (array_key_exists('id_action_trigger_types', $data)) {
            $trigger = $this->input->triggerLookup($data['id_action_trigger_types']);
        }
        $triggerCode = (string) $trigger?->getLookupCode();
        $table = $this->input->tableFor($triggerCode, $data, $action);
        if ($table !== null) {
            $this->access->assertCanReadTable((int) $table->getId());
        }
        $triggerConfig = array_key_exists('trigger_config', $data) || array_key_exists('id_action_trigger_types', $data)
            ? $this->input->triggerConfigFor($triggerCode, $this->input->configInput($data['trigger_config'] ?? $action->getTriggerConfig()))
            : $action->getTriggerConfig();

        $renames = [];
        $kept = [];
        $configJson = null;
        $configChanged = array_key_exists('config', $data);
        if ($configChanged) {
            $normalized = $this->input->normalizedConfig($data['config']);
            $renames = $normalized['renames'];
            $kept = $normalized['kept'];
            $configJson = $normalized['json'];
        }

        $old = $this->revisions->current($actionId);
        // The arm lock is asked before the first write (contract C17); a confirmed change names itself in the label of the version.
        $label = $configChanged ? $this->armLockLabel($actionId, $old, $configJson, $confirmed) : null;
        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $scope = $this->recorder->begin($this->adapter, $actionId);

            if (array_key_exists('name', $data)) {
                $action->setName($this->asString($data['name']));
            }
            if ($trigger instanceof Lookup) {
                $action->setActionTriggerType($trigger);
            }
            $action->setDataTable($table);
            $action->setTriggerConfig($triggerConfig);
            if ($configChanged) {
                $action->setConfig($configJson);
            }
            $this->entityManager->flush();

            if ($renames !== []) {
                $this->adminActionTranslationService->followKeys($actionId, $renames, $kept);
            }
            $translationsResult = $this->saveTranslations($actionId, $data['translations'] ?? null, $renames, $kept);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'actions',
                $action->getId(),
                false,
                'Action updated: ' . $action->getName() . ' (ID: ' . $action->getId() . ')'
            );
            $version = $this->recorder->finish($scope, new RevisionWrite(transactionId: $transaction->getId(), label: $label));

            if ($version !== null) {
                $this->settleQueuedJobs($actionId, $version, $old, $decision);
            }

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_update_action',
                'Failed to update action: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }

        $this->invalidate($actionId);

        $result = $this->reader->detail($action, false);
        if ($translationsResult !== null) {
            $result['translations'] = $translationsResult;
        }

        return $result;
    }

    /**
     * Create an action. The creator's roles that hold `admin.action.create` get full access on it (rule 4.6b).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createAction(array $data): array
    {
        if (empty($data['name'])) {
            $this->throwBadRequest('Field "name" is required');
        }
        if (empty($data['id_action_trigger_types'])) {
            $this->throwBadRequest('Field "id_action_trigger_types" is required');
        }
        $trigger = $this->input->triggerLookup($data['id_action_trigger_types']);
        $triggerCode = (string) $trigger->getLookupCode();
        $table = $this->input->tableFor($triggerCode, $data, null);
        if ($table !== null) {
            $this->access->assertCanReadTable((int) $table->getId());
        }
        $triggerConfig = $this->input->triggerConfigFor($triggerCode, $this->input->configInput($data['trigger_config'] ?? null));

        $renames = [];
        $kept = [];
        $configJson = null;
        if (array_key_exists('config', $data)) {
            $normalized = $this->input->normalizedConfig($data['config']);
            $renames = $normalized['renames'];
            $kept = $normalized['kept'];
            $configJson = $normalized['json'];
        }

        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $action = new Action();
            $action->setName($this->asString($data['name']));
            $action->setActionTriggerType($trigger);
            $action->setDataTable($table);
            $action->setTriggerConfig($triggerConfig);
            $action->setConfig($configJson);

            $this->entityManager->persist($action);
            $this->entityManager->flush();
            $actionId = (int) $action->getId();

            // The first state of the action is its first `action` revision.
            $scope = $this->recorder->begin($this->adapter, $actionId, []);

            $translationsResult = $this->saveTranslations($actionId, $data['translations'] ?? null, $renames, $kept);
            $this->access->grantCreator($actionId);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'actions',
                $actionId,
                $action,
                'Action created: ' . $action->getName()
            );
            $this->recorder->finish($scope, new RevisionWrite(transactionId: $transaction->getId(), force: true));

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_create_action',
                'Failed to create action: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }

        $this->invalidate($actionId);

        $result = $this->reader->detail($action, false);
        if ($translationsResult !== null) {
            $result['translations'] = $translationsResult;
        }

        return $result;
    }

    /**
     * Create several actions as one unit (an import): each through {@see createAction()}, so every check, the texts, the
     * creator's grants and the journal are the ones of a normal creation, and all or none are made. A refusal of one
     * action undoes the ones before it, their texts, grants and journal entries included.
     *
     * The caches are cleared by each creation and cleared once more after the outer commit: a request in between may
     * have read the state from before the import.
     *
     * @param list<array<string, mixed>> $items the data of each action, as {@see createAction()} takes it
     * @return list<array<string, mixed>> the created actions as the detail shows them, in the order given
     */
    public function createActions(array $items): array
    {
        $created = [];
        $this->entityManager->beginTransaction();
        try {
            foreach ($items as $item) {
                $created[] = $this->createAction($item);
            }
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }

        foreach ($created as $action) {
            $this->invalidate($this->asInt($action['id'] ?? 0));
        }

        return $created;
    }

    /**
     * Delete an action: it is marked deleted, nothing is removed (rule 5.6c, contract C3). A deleted action plans nothing
     * and can be restored. With queued jobs the caller must say what happens to them: `keep` (they still run) or `cancel`.
     *
     * @throws ServiceException 403, 404, 409 `queued_jobs_decision_required`, 400 for `apply_text` (a delete has no new text)
     */
    public function deleteAction(int $actionId, ?string $queuedJobs = null): bool
    {
        $action = $this->reader->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_DELETE);
        if ($queuedJobs === ActionQueuedJobService::DECISION_APPLY_TEXT) {
            throw new ServiceException('apply_text_not_possible', Response::HTTP_BAD_REQUEST);
        }
        if ($queuedJobs !== null && $queuedJobs !== ActionQueuedJobService::DECISION_KEEP && $queuedJobs !== ActionQueuedJobService::DECISION_CANCEL) {
            $this->throwBadRequest('queued_jobs must be keep or cancel');
        }

        $queuedCount = $this->queued->queuedCount($actionId);
        if ($queuedCount > 0 && $queuedJobs === null) {
            throw new ServiceException('queued_jobs_decision_required', Response::HTTP_CONFLICT, ['queued_count' => $queuedCount, 'apply_text_possible' => false]);
        }

        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $scope = $this->recorder->begin($this->adapter, $actionId);
            if ($queuedJobs === ActionQueuedJobService::DECISION_CANCEL) {
                $this->queued->cancel($actionId, LookupService::TRANSACTION_BY_BY_USER);
            }
            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'actions',
                $actionId,
                false,
                'Action marked deleted: ' . $action->getName() . ' (ID: ' . $actionId . ')'
            );
            $this->deletedMarker->mark('actions', $actionId, $this->access->callerId());
            $this->recorder->finish($scope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_delete_action',
                'Failed to delete action: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
        $this->entityManager->refresh($action);

        $this->invalidate($actionId);

        return true;
    }

    /**
     * Bring an action marked deleted back (needs the delete right on it). A live action with the same name blocks it.
     *
     * @throws NameTakenException 409 `name_taken`
     */
    public function restoreAction(int $actionId): bool
    {
        $action = $this->entityManager->find(Action::class, $actionId);
        if (!$action instanceof Action || !$action->isDeleted()) {
            throw ServiceException::withText('action_not_found', 'Action not found', Response::HTTP_NOT_FOUND);
        }
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_DELETE);

        $name = (string) $action->getName();
        $namesake = $this->connection()->fetchOne(
            'SELECT id FROM actions WHERE name = :name AND deleted_at IS NULL AND id <> :id LIMIT 1',
            ['name' => $name, 'id' => $actionId],
        );
        if ($namesake !== false) {
            throw new NameTakenException('action', $name);
        }

        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $scope = $this->recorder->begin($this->adapter, $actionId);
            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'actions',
                $actionId,
                false,
                'Action restored: ' . $name . ' (ID: ' . $actionId . ')'
            );
            $this->deletedMarker->restore('actions', $actionId);
            $this->recorder->finish($scope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
        $this->entityManager->refresh($action);

        $this->invalidate($actionId);

        return true;
    }

    /**
     * Pause an action: it plans nothing and its queued jobs wait.
     *
     * @return array<string, mixed> `{id, paused_at, version}`
     */
    public function pauseAction(int $actionId): array
    {
        $action = $this->reader->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_UPDATE);
        $this->lifecycle->pause($action);
        $this->entityManager->refresh($action);
        $this->invalidate($actionId);

        return $this->state($action);
    }

    /**
     * Resume a paused action. Queued jobs that became due meanwhile need a decision (`overdue`: `send` or `skip`).
     *
     * @return array<string, mixed> `{id, paused_at, version}`
     * @throws ServiceException 409 `overdue_decision_required`
     */
    public function resumeAction(int $actionId, ?string $overdue): array
    {
        $action = $this->reader->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_UPDATE);
        $this->lifecycle->resume($action, $overdue);
        $this->entityManager->refresh($action);
        $this->invalidate($actionId);

        return $this->state($action);
    }

    /**
     * What to do with the queued jobs after a version was written. Throws the question when none was answered.
     *
     * @throws ServiceException 409 `queued_jobs_decision_required`, 400 `apply_text_not_possible`
     */
    private function settleQueuedJobs(int $actionId, int $version, ?ActionSnapshot $old, ?string $decision): void
    {
        $queuedJobs = $this->queued->queuedJobs($actionId);
        if ($queuedJobs === []) {
            return;
        }

        $new = $this->revisions->snapshotAt($actionId, $version);
        $possible = $old !== null && $this->queued->applyTextPossible($old, $new, $queuedJobs);
        if ($decision === null) {
            throw new ServiceException('queued_jobs_decision_required', Response::HTTP_CONFLICT, ['queued_count' => count($queuedJobs), 'apply_text_possible' => $possible]);
        }
        if ($decision === ActionQueuedJobService::DECISION_APPLY_TEXT && !$possible) {
            throw new ServiceException('apply_text_not_possible', Response::HTTP_BAD_REQUEST);
        }

        if ($decision === ActionQueuedJobService::DECISION_CANCEL) {
            $this->queued->cancel($actionId, LookupService::TRANSACTION_BY_BY_USER);
        } elseif ($decision === ActionQueuedJobService::DECISION_APPLY_TEXT) {
            $this->queued->applyText($new, $queuedJobs);
        }
    }

    /**
     * The arm lock (contract C17): once real participants were assigned, a save that changes what the blocks of a randomized
     * action may draw answers `409 randomization_locked` unless the caller confirmed it. It runs on the proposed config, so
     * nothing has been written (not even in memory) when it refuses.
     *
     * @return string|null the label of the new version when a confirmed change is saved; null when the allocation stays
     */
    private function armLockLabel(int $actionId, ?ActionSnapshot $old, ?string $configJson, bool $confirmed): ?string
    {
        if ($old === null) {
            return null;
        }
        $proposed = $this->asAssocArray(ActionRevisionAdapter::decodeStored($configJson) ?? []);
        if (!ActionRandomizer::configIsRandomized($old->config) && !ActionRandomizer::configIsRandomized($proposed)) {
            return null;
        }
        if ($this->allocationOf($old->config) === $this->allocationOf($proposed)) {
            return null;
        }
        $assigned = $this->randomizer->assignedCount($actionId);
        if ($assigned === 0) {
            return null;
        }
        if (!$confirmed) {
            throw new ServiceException('randomization_locked', Response::HTTP_CONFLICT, ['assigned_count' => $assigned]);
        }

        return ActionRandomizationSummary::CHANGE_LABEL_PREFIX . ' (' . $assigned . ' assigned)';
    }

    /**
     * What a config lets the blocks draw (contract C17): the set of block keys, the number of random elements, even
     * presentation, the mode, or randomizing at all.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function allocationOf(array $config): array
    {
        $settings = is_array($config[ActionConfig::RANDOMIZER] ?? null) ? $config[ActionConfig::RANDOMIZER] : [];
        $blocks = ActionKeyService::blockKeys($config);
        sort($blocks);

        return [
            'randomized' => ActionRandomizer::configIsRandomized($config),
            'blocks' => $blocks,
            'random_elements' => max(1, is_numeric($settings[ActionConfig::RANDOMIZER_RANDOM_ELEMENTS] ?? null) ? (int) $settings[ActionConfig::RANDOMIZER_RANDOM_ELEMENTS] : 1),
            'even_presentation' => ($settings[ActionConfig::RANDOMIZER_EVEN_PRESENTATION] ?? false) === true,
            'mode' => ActionRandomizer::configMode($config),
        ];
    }

    /**
     * Save the texts sent with the action. A text sent under an old key follows the renames of the keys (a copied block
     * gets the text under each of its new keys); when the original block still refers to the old key the text is also saved
     * under it, so an edit of the original text is not lost to the copy.
     *
     * @param array<string, list<string>> $renames
     * @param list<string> $kept the text keys the new config still refers to
     * @return array<string, array<int, array<string, mixed>>>|null
     */
    private function saveTranslations(int $actionId, mixed $translations, array $renames, array $kept): ?array
    {
        if (!is_array($translations) || $translations === []) {
            return null;
        }

        $entries = [];
        foreach ($translations as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entry = $this->asAssocArray($entry);
            $key = $entry['translation_key'] ?? null;
            if (is_string($key) && isset($renames[$key])) {
                foreach (array_values(array_unique($renames[$key])) as $newKey) {
                    $copy = $entry;
                    $copy['translation_key'] = $newKey;
                    $entries[] = $copy;
                }
                if (!in_array($key, $kept, true)) {
                    continue;
                }
            }
            $entries[] = $entry;
        }

        return $this->adminActionTranslationService->bulkCreateTranslations($actionId, $entries);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Action $action): array
    {
        return [
            'id' => $action->getId(),
            'paused_at' => $action->getPausedAt()?->format(\DateTimeInterface::ATOM),
            'version' => $this->revisions->currentVersion((int) $action->getId()),
        ];
    }

    private function invalidate(int $actionId): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ACTION, $actionId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->invalidateAllListsInCategory();
        // The action part of the resource index reads the job configs (C12).
        $this->resourceReadIndex->invalidate();
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
