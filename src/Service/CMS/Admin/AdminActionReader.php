<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Action;
use App\Exception\ServiceException;
use App\Plugin\ScheduledJob\PluginActionJobTypes;
use App\Repository\ActionRepository;
use App\Repository\LookupCodeSql;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionBlinding;
use App\Service\Action\ActionPlanner;
use App\Service\Action\ActionRandomizationSummary;
use App\Service\Action\ActionRandomizer;
use App\Service\Action\ActionRevisionService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionJournal;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Versioning\VersionRef;
use App\Util\DeletedFilter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The reads of actions: the list, the detail, the version history and the comparison of two versions, the trigger logs,
 * the dry run, and the job types that plugins offer to actions (contracts C5, C10, C12, C19).
 *
 * The list and the detail are cached; what the caller may do with each action (`can_update`, `can_delete`, rule 4.11),
 * its current version and, for a randomized action, the account of its randomization are added after the cache read. A
 * randomized action answers `403 arms_hidden` to a caller who may not see arms (C10). {@see AdminActionService} writes
 * actions.
 */
class AdminActionReader extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActionRepository $actionRepository,
        private readonly CacheService $cache,
        private readonly PluginActionJobTypes $pluginJobTypes,
        private readonly ActionAccessService $access,
        private readonly ActionRevisionService $revisions,
        private readonly ActionRandomizationSummary $summary,
        private readonly ActionBlinding $blinding,
        private readonly ActionPlanner $planner,
        private readonly RevisionHistoryService $history,
        private readonly RevisionJournal $journal,
        private readonly AdminDataHistoryService $dataHistory,
        private readonly AdminUserGuard $userGuard,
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
            throw ServiceException::withText('action_not_found', 'Action not found', Response::HTTP_NOT_FOUND);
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
                    throw ServiceException::withText('record_not_found', 'Record not found', Response::HTTP_NOT_FOUND);
                }
                throw $e;
            }
            $ownerId = $row['id_users'] === null ? null : $this->asInt($row['id_users']);
        }

        if ($userId !== null) {
            if (!$this->userGuard->canAccessUser($callerId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                throw ServiceException::withText('user_not_found', 'User not found', Response::HTTP_NOT_FOUND);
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
    public function findLive(int $actionId): Action
    {
        $action = $this->entityManager->find(Action::class, $actionId);
        if (!$action instanceof Action || $action->isDeleted()) {
            throw ServiceException::withText('action_not_found', 'Action not found', Response::HTTP_NOT_FOUND);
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
            throw ServiceException::withText('action_not_found', 'Action not found', Response::HTTP_NOT_FOUND);
        }
        $this->access->assertCan($actionId, DataAccessSecurityService::PERMISSION_READ);

        return $action;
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
            'SELECT item_id, MAX(version) AS version FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind')
            . ' AND item_id IN (:ids) GROUP BY item_id',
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
     * The action as the detail shows it. What the caller may do with it, its version and, for a randomized action, the
     * account of its randomization are added after the cached part (rule 4.11).
     *
     * @return array<string, mixed>
     */
    public function detail(Action $action, bool $useCache = true): array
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
