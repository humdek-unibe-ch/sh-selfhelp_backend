<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\Group;
use App\Exception\ServiceException;
use App\Repository\RoleDataAccessRepository;
use App\Service\Auth\UserContextService;
use App\Service\Core\LookupService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\CreatorGrantService;
use App\Service\Security\DataAccessSecurityService;
use App\Util\ActionConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may see and change which action (finding F343, contract C5, rule 4.11).
 *
 * Actions carry per-item grants like pages, groups, assets and data tables: the resource type `action`, the CRUD bits of
 * `role_data_access`. The route rights (`admin.action.create`, `.update`, `.delete`) say what a role may attempt at all; a
 * grant says on which actions. The superuser role passes every check.
 *
 * Saving an action also needs what the action touches: read on the table it listens to and update on every group a task
 * job adds users to or removes them from (rule 4.6d: a group's members change only with update on the group).
 */
final class ActionAccessService
{
    public const PERM_CREATE = 'admin.action.create';
    public const PERM_UPDATE = 'admin.action.update';
    public const PERM_DELETE = 'admin.action.delete';
    /** The right to see which arm a participant is in and what a randomized block says (contract C10). */
    public const PERM_ARMS_READ = 'admin.action.arms.read';

    public function __construct(
        private readonly UserContextService $userContext,
        private readonly DataAccessSecurityService $dataAccess,
        private readonly CallerHoldingsService $holdings,
        private readonly RoleDataAccessRepository $grants,
        private readonly LookupService $lookups,
        private readonly CreatorGrantService $creatorGrants,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function callerId(): ?int
    {
        $userId = $this->userContext->getCurrentUser()?->getId();

        return $userId !== null && $userId > 0 ? $userId : null;
    }

    public function isSuperuser(): bool
    {
        $userId = $this->callerId();

        return $userId !== null && $this->dataAccess->userHasAdminRole($userId);
    }

    /**
     * Ids of the actions the caller may read, for scoping lists; null for the superuser (no restriction).
     *
     * @return list<int>|null
     */
    public function viewableIdsOrNull(): ?array
    {
        if ($this->isSuperuser()) {
            return null;
        }
        $userId = $this->callerId();
        if ($userId === null) {
            return [];
        }

        $ids = [];
        foreach ($this->grants->getUserPermissionsForResources($userId, $this->resourceTypeId()) as $actionId => $crud) {
            if (($crud & DataAccessSecurityService::PERMISSION_READ) !== 0) {
                $ids[] = (int) $actionId;
            }
        }
        sort($ids);

        return $ids;
    }

    /** Whether the caller holds the grant bit on one action (the superuser always does). */
    public function can(int $actionId, int $permission): bool
    {
        $userId = $this->callerId();

        return $userId !== null && $this->dataAccess->hasPermission($userId, LookupService::RESOURCE_TYPES_ACTION, $actionId, $permission);
    }

    /** @throws ServiceException 403 when the grant is missing */
    public function assertCan(int $actionId, int $permission): void
    {
        if (!$this->can($actionId, $permission)) {
            throw ServiceException::withText('access_denied', 'You do not have access to this action', Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * What the caller may do with each action, for the list and the detail (rule 4.11): the route right and the grant bit.
     * Read from the holdings loaded once per request, after any cached list, so a grant change shows at once.
     *
     * @param list<int> $actionIds
     * @return array<int, array{can_update: bool, can_delete: bool}>
     */
    public function rightsFor(array $actionIds): array
    {
        $userId = $this->callerId();
        $typeId = $this->resourceTypeId();
        $mayUpdate = $userId !== null && $this->holdings->holdsPermission($userId, self::PERM_UPDATE);
        $mayDelete = $userId !== null && $this->holdings->holdsPermission($userId, self::PERM_DELETE);

        $rights = [];
        foreach ($actionIds as $actionId) {
            $rights[$actionId] = [
                'can_update' => $userId !== null && $mayUpdate
                    && $this->holdings->holdsGrantBits($userId, $typeId, $actionId, DataAccessSecurityService::PERMISSION_UPDATE),
                'can_delete' => $userId !== null && $mayDelete
                    && $this->holdings->holdsGrantBits($userId, $typeId, $actionId, DataAccessSecurityService::PERMISSION_DELETE),
            ];
        }

        return $rights;
    }

    /** Whether the caller may see the arms of randomized actions (contract C10); the superuser may. */
    public function canSeeArms(): bool
    {
        $userId = $this->callerId();

        return $userId !== null && $this->holdings->holdsPermission($userId, self::PERM_ARMS_READ);
    }

    /**
     * Saving an action that listens to a table needs read on that table (F343).
     *
     * @throws ServiceException 403
     */
    public function assertCanReadTable(int $tableId): void
    {
        $userId = $this->callerId();
        if ($userId === null || !$this->dataAccess->hasPermission($userId, LookupService::RESOURCE_TYPES_DATA_TABLE, $tableId, DataAccessSecurityService::PERMISSION_READ)) {
            throw ServiceException::withText('access_denied', 'You do not have read access to the data table of this action', Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * A task job changes group memberships, so saving it needs update on each of its groups (rule 4.6d). A group named
     * by something that is no group is left to the job, which fails when it runs.
     *
     * @param array<string, mixed> $config the action config
     * @throws ServiceException 403
     */
    public function assertCanUpdateTaskGroups(array $config): void
    {
        $userId = $this->callerId();
        $missing = [];
        foreach ($this->taskGroupSpecs($config) as $spec) {
            $group = $this->resolveGroup($spec);
            if ($group === null || $group->getId() === null) {
                continue;
            }
            if ($userId === null || !$this->dataAccess->hasPermission($userId, LookupService::RESOURCE_TYPES_GROUP, $group->getId(), DataAccessSecurityService::PERMISSION_UPDATE)) {
                $missing[] = (string) $group->getName();
            }
        }
        if ($missing !== []) {
            throw ServiceException::withText(
                'access_denied',
                'Access denied: you need update on the group ' . implode(', ', array_unique($missing)) . ' to add a task job for it.',
                Response::HTTP_FORBIDDEN,
            );
        }
    }

    /** The creator's roles that hold `admin.action.create` get full access on the new action (rule 4.6b). */
    public function grantCreator(int $actionId): void
    {
        $this->creatorGrants->grantCallerRolesHolding(self::PERM_CREATE, LookupService::RESOURCE_TYPES_ACTION, $actionId);
    }

    private function resourceTypeId(): int
    {
        return (int) $this->lookups->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_ACTION);
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function taskGroupSpecs(array $config): array
    {
        $specs = [];
        $blocks = $config[ActionConfig::BLOCKS] ?? [];
        foreach (is_array($blocks) ? $blocks : [] as $block) {
            $jobs = is_array($block) ? ($block[ActionConfig::JOBS] ?? []) : [];
            foreach (is_array($jobs) ? $jobs : [] as $job) {
                if (!is_array($job)) {
                    continue;
                }
                $type = $job[ActionConfig::JOB_TYPE] ?? null;
                if ($type !== ActionConfig::JOB_TYPE_ADD_GROUP && $type !== ActionConfig::JOB_TYPE_REMOVE_GROUP) {
                    continue;
                }
                $groups = $job[ActionConfig::JOB_ADD_REMOVE_GROUPS] ?? [];
                foreach (is_array($groups) ? $groups : [] as $group) {
                    if (is_string($group) || is_int($group)) {
                        $specs[] = (string) $group;
                    }
                }
            }
        }

        return $specs;
    }

    /** A group spec is a group id or a group name, as {@see \App\Service\Core\TaskJobExecutorService} reads it. */
    private function resolveGroup(string $spec): ?Group
    {
        $repository = $this->entityManager->getRepository(Group::class);
        if (ctype_digit($spec)) {
            $group = $repository->find((int) $spec);
            if ($group instanceof Group) {
                return $group;
            }
        }
        $group = $repository->findOneBy(['name' => $spec]);

        return $group instanceof Group ? $group : null;
    }
}
