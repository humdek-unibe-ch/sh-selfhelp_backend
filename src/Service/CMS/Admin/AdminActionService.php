<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Action;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Plugin\ScheduledJob\PluginActionJobTypes;
use App\Repository\ActionRepository;
use App\Repository\LookupRepository;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionBlinding;
use App\Service\Action\ActionConfig;
use App\Service\Action\ActionKeyService;
use App\Service\Action\ActionLifecycleService;
use App\Service\Action\ActionPlanner;
use App\Service\Action\ActionQueuedJobService;
use App\Service\Action\ActionRandomizationSummary;
use App\Service\Action\ActionRandomizer;
use App\Service\Action\ActionRevisionService;
use App\Service\Action\ActionSnapshot;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedFilter;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ResourceReadIndex;
use App\Service\Versioning\VersionRef;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin side of actions: list, detail, create, edit, delete and restore, pause and resume, history and comparison,
 * trigger logs and the dry run (contracts C2, C3, C5, C9, C10, C16 to C19).
 *
 * Every save is a version of the action in the journal (kind `action`): the name, the trigger and its settings, the table,
 * the blocks with their jobs and reminders, the paused state and the texts. Blocks, jobs and reminders get stable keys
 * from the server (C17); the texts follow the keys. Who may see and change which action is decided per action
 * (resource type `action`, F343); saving also needs read on the action's table and update on every group a task job
 * touches. An action with assigned participants cannot change its allocation without a confirmation (C17), and an
 * action with queued jobs asks what to do with them (keep, cancel, apply the new texts, C5).
 */
class AdminActionService extends BaseService
{
    /** The triggers that listen to a table. */
    private const RECORD_TRIGGERS = [
        LookupService::ACTION_TRIGGER_TYPES_STARTED,
        LookupService::ACTION_TRIGGER_TYPES_UPDATED,
        LookupService::ACTION_TRIGGER_TYPES_FINISHED,
        LookupService::ACTION_TRIGGER_TYPES_DELETED,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly ActionRepository $actionRepository,
        private readonly LookupRepository $lookupRepository,
        private readonly AdminActionTranslationService $adminActionTranslationService,
        private readonly CacheService $cache,
        private readonly ActionAttachmentValidator $attachmentValidator,
        private readonly ActionPluginJobValidator $pluginJobValidator,
        private readonly ActionConditionValidator $conditionValidator,
        private readonly ResourceReadIndex $resourceReadIndex,
        private readonly PluginActionJobTypes $pluginJobTypes,
        private readonly ActionAccessService $access,
        private readonly ActionRevisionService $revisions,
        private readonly RevisionRecorder $recorder,
        private readonly ActionRevisionAdapter $adapter,
        private readonly ActionKeyService $keys,
        private readonly ActionRandomizer $randomizer,
        private readonly ActionRandomizationSummary $summary,
        private readonly ActionBlinding $blinding,
        private readonly ActionQueuedJobService $queued,
        private readonly ActionLifecycleService $lifecycle,
        private readonly ActionPlanner $planner,
        private readonly DeletedMarker $deletedMarker,
        private readonly RevisionHistoryService $history,
        private readonly RevisionJournal $journal,
        private readonly AdminDataHistoryService $dataHistory,
        private readonly AdminUserService $users,
    ) {
    }

    /**
     * The job types that enabled plugins offer to actions (C12), for the action editor.
     *
     * Empty maps are returned as objects so that they stay `{}` in the JSON answer.
     *
     * @return list<array{type: string, plugin_id: string, label: string, config_schema: array<string, mixed>, resource_fields: array<string, string>|\stdClass}>
     */
    public function getPluginJobTypes(): array
    {
        $types = [];
        foreach ($this->pluginJobTypes->all() as $type) {
            $schema = $type['config_schema'];
            if (($schema['properties'] ?? null) === []) {
                $schema['properties'] = new \stdClass();
            }
            $types[] = [
                'type' => $type['type'],
                'plugin_id' => $type['plugin_id'],
                'label' => $type['label'],
                'config_schema' => $schema,
                'resource_fields' => $type['resource_fields'] === [] ? new \stdClass() : $type['resource_fields'],
            ];
        }

        return $types;
    }

    /**
     * The actions the caller may read, with pagination.
     *
     * The list itself is cached per set of viewable actions; what the caller may do with each action (`can_update`,
     * `can_delete`, rule 4.11) and its current version are added after the cache read.
     *
     * @return array<string, mixed>
     */
    public function getActions(
        int $page = 1,
        int $pageSize = 20,
        ?string $search = null,
        ?string $sort = null,
        string $sortDirection = 'asc',
        ?int $triggerTypeId = null,
        ?int $dataTableId = null,
        DeletedFilter $deleted = DeletedFilter::Exclude,
    ): array {
        $viewable = $this->access->viewableIdsOrNull();
        $cacheKey = "actions_list_{$page}_{$pageSize}_" . md5(implode('|', [
            $search ?? '',
            $sort ?? '',
            $sortDirection,
            (string) ($triggerTypeId ?? ''),
            (string) ($dataTableId ?? ''),
            $deleted->value,
            $viewable === null ? '*' : implode(',', $viewable),
        ]));

        $result = $this->asAssocArray($this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->getList(
                $cacheKey,
                fn () => $this->actionRepository->findActionsWithPagination(
                    $page,
                    $pageSize,
                    $search,
                    $sort,
                    $sortDirection,
                    $triggerTypeId,
                    $dataTableId,
                    $viewable,
                    $deleted,
                )
            ));

        $rows = [];
        $ids = [];
        foreach ($this->asArray($result['actions'] ?? []) as $row) {
            $row = $this->asAssocArray($row);
            $rows[] = $row;
            $ids[] = $this->asInt($row['id'] ?? 0);
        }
        $rights = $this->access->rightsFor($ids);
        $versions = $this->versionsOf($ids);
        foreach ($rows as $index => $row) {
            $id = $this->asInt($row['id'] ?? 0);
            $rows[$index]['version'] = $versions[$id] ?? 0;
            $rows[$index]['can_update'] = $rights[$id]['can_update'] ?? false;
            $rows[$index]['can_delete'] = $rights[$id]['can_delete'] ?? false;
        }
        $result['actions'] = $rows;

        return $result;
    }

    /**
     * One action. A randomized action answers `403 arms_hidden` to a caller who may not see arms (C10).
     *
     * @return array<string, mixed>
     * @throws ServiceException 403 without the read grant, 403 `arms_hidden`, 404
     */
    public function getActionById(int $actionId): array
    {
        $action = $this->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_READ);
        $this->blinding->assertArmsVisible($actionId);

        return $this->detail($action);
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
        $action = $this->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_UPDATE);

        $decision = $this->optionalChoice($data, 'queued_jobs', [ActionQueuedJobService::DECISION_KEEP, ActionQueuedJobService::DECISION_CANCEL, ActionQueuedJobService::DECISION_APPLY_TEXT]);
        $confirmed = ($data['randomization_change'] ?? null) === 'confirm';

        // Everything that can refuse is checked before the first write.
        $trigger = $action->getActionTriggerType();
        if (array_key_exists('id_action_trigger_types', $data)) {
            $trigger = $this->triggerLookup($data['id_action_trigger_types']);
        }
        $triggerCode = (string) $trigger?->getLookupCode();
        $table = $this->tableFor($triggerCode, $data, $action);
        if ($table !== null) {
            $this->access->assertCanReadTable((int) $table->getId());
        }
        $triggerConfig = array_key_exists('trigger_config', $data) || array_key_exists('id_action_trigger_types', $data)
            ? $this->triggerConfigFor($triggerCode, $this->configInput($data['trigger_config'] ?? $action->getTriggerConfig()))
            : $action->getTriggerConfig();

        $renames = [];
        $kept = [];
        $configJson = null;
        $configChanged = array_key_exists('config', $data);
        if ($configChanged) {
            $normalized = $this->normalizedConfig($data['config']);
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
            throw $e instanceof ServiceException ? $e : new ServiceException(
                'Failed to update action: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }

        $this->invalidate($actionId);

        $result = $this->detail($action, false);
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
        $trigger = $this->triggerLookup($data['id_action_trigger_types']);
        $triggerCode = (string) $trigger->getLookupCode();
        $table = $this->tableFor($triggerCode, $data, null);
        if ($table !== null) {
            $this->access->assertCanReadTable((int) $table->getId());
        }
        $triggerConfig = $this->triggerConfigFor($triggerCode, $this->configInput($data['trigger_config'] ?? null));

        $renames = [];
        $kept = [];
        $configJson = null;
        if (array_key_exists('config', $data)) {
            $normalized = $this->normalizedConfig($data['config']);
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
            throw $e instanceof ServiceException ? $e : new ServiceException(
                'Failed to create action: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }

        $this->invalidate($actionId);

        $result = $this->detail($action, false);
        if ($translationsResult !== null) {
            $result['translations'] = $translationsResult;
        }

        return $result;
    }

    /**
     * Delete an action: it is marked deleted, nothing is removed (rule 5.6c, contract C3). A deleted action plans nothing
     * and can be restored. With queued jobs the caller must say what happens to them: `keep` (they still run) or `cancel`.
     *
     * @throws ServiceException 403, 404, 409 `queued_jobs_decision_required`, 400 for `apply_text` (a delete has no new text)
     */
    public function deleteAction(int $actionId, ?string $queuedJobs = null): bool
    {
        $action = $this->findLive($actionId);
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
            throw $e instanceof ServiceException ? $e : new ServiceException(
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
            throw new ServiceException('Action not found', Response::HTTP_NOT_FOUND);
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
        $action = $this->findLive($actionId);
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
        $action = $this->findLive($actionId);
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_UPDATE);
        $this->lifecycle->resume($action, $overdue);
        $this->entityManager->refresh($action);
        $this->invalidate($actionId);

        return $this->state($action);
    }

    /**
     * The version history of an action, newest first. Like the detail it is for the roles that may see arms when the
     * action is randomized (C19).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getActionHistory(int $actionId, int $page = 1, int $pageSize = 20): array
    {
        $this->findForRead($actionId);
        $this->blinding->assertArmsVisible($actionId);

        return $this->history->page(ActionRevisionAdapter::KIND, $actionId, $page, $pageSize);
    }

    /**
     * What changed between two versions of an action: one entry per part that differs (the name, the trigger, the config,
     * a text, ...), with the value before and after as the journal stores it.
     *
     * @return array{from_version: int, to_version: int, current_version: int, changes: list<array{part: string, label: string|null, language_id: int|null, before: string|null, after: string|null}>}
     * @throws ServiceException 404 when the action lacks one of the versions
     */
    public function compareActionVersions(int $actionId, int $fromVersion, int $toVersion): array
    {
        $this->findForRead($actionId);
        $this->blinding->assertArmsVisible($actionId);

        $changes = [];
        foreach ($this->journal->compare(ActionRevisionAdapter::KIND, $actionId, $fromVersion, $toVersion) as $change) {
            $part = $change['after'] ?? $change['before'];
            if ($part === null) {
                continue;
            }
            $changes[] = [
                'part' => $part->path,
                'label' => $part->label,
                'language_id' => $part->languageId,
                'before' => $change['before']?->value,
                'after' => $change['after']?->value,
            ];
        }

        return [
            'from_version' => $fromVersion,
            'to_version' => $toVersion,
            'current_version' => $this->journal->currentVersion(ActionRevisionAdapter::KIND, $actionId),
            'changes' => $changes,
        ];
    }

    /**
     * The trigger log of an action: one row per trigger, newest first. For a randomized action a caller who may not see
     * arms gets `planned` and the action-level reason only (C19).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function getActionTriggerLogs(int $actionId, int $page = 1, int $pageSize = 20): array
    {
        $this->findForRead($actionId);
        $page = max(1, $page);
        $pageSize = min(100, max(1, $pageSize));
        $blind = $this->blinding->applies() && $this->blinding->isRandomizedAction($actionId);

        $total = $this->connection()->fetchOne('SELECT COUNT(*) FROM action_trigger_logs WHERE id_actions = :action', ['action' => $actionId]);
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, action_ref, record_ref, id_users, trigger_type, occurred_at, outcome, id_scheduled_jobs
               FROM action_trigger_logs WHERE id_actions = :action ORDER BY occurred_at DESC, id DESC LIMIT :limit OFFSET :offset',
            ['action' => $actionId, 'limit' => $pageSize, 'offset' => ($page - 1) * $pageSize],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER, 'offset' => \Doctrine\DBAL\ParameterType::INTEGER],
        );

        $items = [];
        foreach ($rows as $row) {
            $outcome = is_string($row['outcome']) ? json_decode($row['outcome'], true) : null;
            $outcome = is_array($outcome) ? $this->asAssocArray($outcome) : ['planned' => false, 'blocks' => []];
            if ($blind) {
                $outcome = $this->blinding->blindOutcome($outcome);
            }
            $items[] = [
                'id' => $this->asInt($row['id']),
                'action_ref' => $this->asString($row['action_ref']),
                'record_ref' => $row['record_ref'] === null ? null : $this->asString($row['record_ref']),
                'id_users' => $row['id_users'] === null ? null : $this->asInt($row['id_users']),
                'trigger' => $this->asString($row['trigger_type']),
                'occurred_at' => (new \DateTimeImmutable($this->asString($row['occurred_at']), new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
                'plan_job_id' => $row['id_scheduled_jobs'] === null ? null : $this->asInt($row['id_scheduled_jobs']),
                'outcome' => $outcome,
            ];
        }

        return ['items' => $items, 'total' => $this->asInt($total), 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * What the current version of an action would do for the given inputs, writing nothing (contract C5, F358, F365).
     *
     * Access is checked before anything is planned. A refusal (no view grant on the action, no history right on the
     * record's table, a user the caller may not reach) answers 404 so the endpoint reveals nothing; inputs that do not fit
     * answer 400.
     *
     * @return array{outcome: array<string, mixed>}
     */
    public function dryRunAction(int $actionId, ?int $userId, ?string $recordRef): array
    {
        $callerId = $this->access->callerId() ?? 0;
        $action = $this->entityManager->find(Action::class, $actionId);
        if (!$action instanceof Action || $action->isDeleted() || !$this->access->can($actionId, DataAccessSecurityService::PERMISSION_READ)) {
            throw new ServiceException('Action not found', Response::HTTP_NOT_FOUND);
        }

        $ownerId = null;
        if ($recordRef !== null) {
            $reference = VersionRef::parse($recordRef);
            $table = $action->getDataTable();
            if ($reference === null || $reference['kind'] !== 'record') {
                throw new ServiceException('invalid_record_ref', Response::HTTP_BAD_REQUEST);
            }
            $row = $this->connection()->fetchAssociative('SELECT id_data_tables, id_users FROM data_rows WHERE id = :id', ['id' => $reference['id']]);
            if ($table === null || $row === false || (int) $this->asInt($row['id_data_tables']) !== (int) $table->getId()) {
                throw new ServiceException('record_not_in_action_table', Response::HTTP_BAD_REQUEST);
            }
            try {
                $this->dataHistory->assertCanRead((string) $table->getName(), $reference['id'], $callerId);
            } catch (ServiceException $e) {
                if ($e->getCode() === Response::HTTP_FORBIDDEN || $e->getCode() === Response::HTTP_NOT_FOUND) {
                    throw new ServiceException('Record not found', Response::HTTP_NOT_FOUND);
                }
                throw $e;
            }
            $ownerId = $row['id_users'] === null ? null : $this->asInt($row['id_users']);
        }

        if ($userId !== null) {
            if (!$this->users->canAccessUser($callerId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                throw new ServiceException('User not found', Response::HTTP_NOT_FOUND);
            }
            if ($recordRef !== null && $ownerId !== $userId) {
                throw new ServiceException('dry_run_inputs_mismatch', Response::HTTP_BAD_REQUEST);
            }
        }

        $outcome = $this->planner->dryRun($actionId, $userId ?? $ownerId, $recordRef);
        if ($this->blinding->applies() && $this->blinding->isRandomizedAction($actionId)) {
            $outcome = $this->blinding->blindOutcome($outcome);
        }

        return ['outcome' => $outcome];
    }

    /**
     * An action that is not marked deleted.
     *
     * @throws ServiceException 404
     */
    private function findLive(int $actionId): Action
    {
        $action = $this->entityManager->find(Action::class, $actionId);
        if (!$action instanceof Action || $action->isDeleted()) {
            throw new ServiceException('Action not found', Response::HTTP_NOT_FOUND);
        }

        return $action;
    }

    /**
     * An action the caller may read, marked deleted or not.
     *
     * @throws ServiceException 404, 403
     */
    private function findForRead(int $actionId): Action
    {
        $action = $this->entityManager->find(Action::class, $actionId);
        if (!$action instanceof Action) {
            throw new ServiceException('Action not found', Response::HTTP_NOT_FOUND);
        }
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_READ);

        return $action;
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
     * The config as JSON text with the stable keys of C17 assigned, and the renames the texts have to follow. Every
     * condition must be the text the condition builder saves, files an action mails out must be assets the caller may
     * view (F75), plugin jobs must be valid (C12) and a task job needs update on its groups (rule 4.6d).
     *
     * @return array{json: string|null, renames: array<string, list<string>>, kept: list<string>} `kept`: the text keys the
     *         normalized config still refers to (an old key that a copy left behind is one of them)
     */
    private function normalizedConfig(mixed $config): array
    {
        $decoded = ActionRevisionAdapter::decodeStored($config);
        if ($decoded === null) {
            return ['json' => null, 'renames' => [], 'kept' => []];
        }
        $assoc = $this->asAssocArray($decoded);

        $this->conditionValidator->assertShape($assoc);
        $this->attachmentValidator->assertAllowed($assoc);
        $this->pluginJobValidator->assertValid($assoc);
        $this->access->assertCanUpdateTaskGroups($assoc);

        $normalized = $this->keys->normalize($assoc);
        $json = json_encode($normalized['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'json' => $json === false ? null : $json,
            'renames' => $normalized['renames'],
            'kept' => ActionKeyService::textKeysIn($normalized['config']),
        ];
    }

    private function triggerLookup(mixed $id): Lookup
    {
        $lookup = $this->lookupRepository->find($id);
        if (!$lookup instanceof Lookup || $lookup->getTypeCode() !== LookupService::ACTION_TRIGGER_TYPES) {
            $this->throwBadRequest('Invalid action trigger type');
        }

        return $lookup;
    }

    /**
     * The table of an action: required for the record triggers, none for the others.
     *
     * @param array<string, mixed> $data
     */
    private function tableFor(string $triggerCode, array $data, ?Action $current): ?DataTable
    {
        if (!in_array($triggerCode, self::RECORD_TRIGGERS, true)) {
            return null;
        }

        $tableId = array_key_exists('id_data_tables', $data) ? $data['id_data_tables'] : $current?->getDataTable()?->getId();
        if ($tableId === null || $tableId === '') {
            $this->throwBadRequest('Field "id_data_tables" is required');
        }
        $table = $this->entityManager->find(DataTable::class, $this->asInt($tableId));
        if (!$table instanceof DataTable || $table->isDeleted()) {
            $this->throwBadRequest('Invalid data table');
        }

        return $table;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function configInput(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $this->asAssocArray($value) : null;
    }

    /**
     * The settings of a non-record trigger (contract C5), checked against the trigger. A record trigger has none.
     *
     * @param array<string, mixed>|null $config
     * @return array<string, mixed>|null
     */
    private function triggerConfigFor(string $triggerCode, ?array $config): ?array
    {
        if (in_array($triggerCode, self::RECORD_TRIGGERS, true)) {
            return null;
        }
        $config ??= [];
        $groupIds = [];
        foreach ($this->asArray($config['group_ids'] ?? []) as $groupId) {
            if (is_numeric($groupId) && (int) $groupId > 0) {
                $groupIds[] = (int) $groupId;
            }
        }
        $groupIds = array_values(array_unique($groupIds));
        if ($groupIds !== []) {
            $found = $this->connection()->fetchFirstColumn('SELECT id FROM `groups` WHERE id IN (:ids)', ['ids' => $groupIds], ['ids' => ArrayParameterType::INTEGER]);
            if (count($found) !== count($groupIds)) {
                $this->throwBadRequest('Unknown group id in trigger_config.group_ids');
            }
        }

        switch ($triggerCode) {
            case LookupService::ACTION_TRIGGER_TYPES_GROUP_JOINED:
            case LookupService::ACTION_TRIGGER_TYPES_GROUP_LEFT:
                if ($groupIds === []) {
                    $this->throwBadRequest('trigger_config.group_ids needs at least one group');
                }

                return ['group_ids' => $groupIds];

            case LookupService::ACTION_TRIGGER_TYPES_USER_REGISTERED:
                return $groupIds === [] ? [] : ['group_ids' => $groupIds];

            case LookupService::ACTION_TRIGGER_TYPES_USER_INACTIVE:
                $days = $config['inactive_days'] ?? null;
                if (!is_numeric($days) || (int) $days < 1) {
                    $this->throwBadRequest('trigger_config.inactive_days must be a whole number of days, 1 or more');
                }

                return ['inactive_days' => (int) $days] + ($groupIds === [] ? [] : ['group_ids' => $groupIds]);

            case LookupService::ACTION_TRIGGER_TYPES_TIME:
                $time = $this->asAssocArray($config['time'] ?? []);
                $at = $time['at'] ?? null;
                if (!is_string($at) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $at) !== 1) {
                    $this->throwBadRequest('trigger_config.time.at must be a time of day as HH:MM');
                }
                if ($groupIds === []) {
                    $this->throwBadRequest('trigger_config.group_ids needs at least one group');
                }
                $normalized = ['at' => $at];
                $days = [];
                foreach ($this->asArray($time['days_of_week'] ?? []) as $day) {
                    if (is_string($day) && in_array(strtolower($day), ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], true)) {
                        $days[] = strtolower($day);
                    }
                }
                if ($days !== []) {
                    $normalized['days_of_week'] = array_values(array_unique($days));
                }

                return ['time' => $normalized, 'group_ids' => $groupIds];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    private function optionalChoice(array $data, string $field, array $allowed): ?string
    {
        $value = $data[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->throwBadRequest(sprintf('%s must be one of: %s', $field, implode(', ', $allowed)));
        }

        return $value;
    }

    /**
     * The current version of each action (0 for one that has no history yet).
     *
     * @param list<int> $actionIds
     * @return array<int, int>
     */
    private function versionsOf(array $actionIds): array
    {
        if ($actionIds === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT item_id, MAX(version) AS version FROM revisions WHERE kind = :kind AND item_id IN (:ids) GROUP BY item_id',
            ['kind' => ActionRevisionAdapter::KIND, 'ids' => $actionIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $versions = [];
        foreach ($rows as $row) {
            $versions[$this->asInt($row['item_id'])] = $this->asInt($row['version']);
        }

        return $versions;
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

    /**
     * The action as the detail shows it. What the caller may do with it, its version and, for a randomized action, the
     * account of its randomization are added after the cached part (rule 4.11).
     *
     * @return array<string, mixed>
     */
    private function detail(Action $action, bool $useCache = true): array
    {
        $actionId = (int) $action->getId();
        $static = $useCache
            ? $this->asAssocArray($this->cache
                ->withCategory(CacheService::CATEGORY_ACTIONS)
                ->withEntityScope(CacheService::ENTITY_SCOPE_ACTION, $actionId)
                ->getItem("action_{$actionId}", fn () => $this->formatAction($action)))
            : $this->formatAction($action);

        $rights = $this->access->rightsFor([$actionId])[$actionId] ?? ['can_update' => false, 'can_delete' => false];
        $static['can_update'] = $rights['can_update'];
        $static['can_delete'] = $rights['can_delete'];
        $static['version'] = $this->revisions->currentVersion($actionId);

        $snapshot = $this->revisions->current($actionId);
        $randomized = $snapshot !== null && ActionRandomizer::isRandomized($snapshot);
        $static['randomized'] = $randomized;
        if ($snapshot !== null && $randomized && $this->access->canSeeArms()) {
            $static['randomization_summary'] = $this->summary->build($snapshot);
            $static['random_seed'] = $snapshot->randomSeed;
        }

        return $static;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAction(Action $action): array
    {
        $trigger = $action->getActionTriggerType();
        $dataTable = $action->getDataTable();

        return [
            'id' => $action->getId(),
            'name' => $action->getName(),
            'trigger' => $trigger?->getLookupCode(),
            'action_trigger_type' => $trigger ? [
                'id' => $trigger->getId(),
                'type_code' => $trigger->getTypeCode(),
                'lookup_code' => $trigger->getLookupCode(),
                'lookup_value' => $trigger->getLookupValue(),
            ] : null,
            'trigger_config' => $action->getTriggerConfig(),
            'config' => $action->getConfig() ? json_decode($action->getConfig(), true) : null,
            'id_data_tables' => $dataTable?->getId(),
            'data_table' => $dataTable ? [
                'id' => $dataTable->getId(),
                'name' => $dataTable->getName(),
                'displayName' => $dataTable->getDisplayName(),
            ] : null,
            'paused_at' => $action->getPausedAt()?->format(\DateTimeInterface::ATOM),
            'deleted_at' => $action->getDeletedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
