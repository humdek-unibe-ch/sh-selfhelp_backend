<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\Action;
use App\Entity\DataTable;
use App\Service\Action\ActionConfig;
use App\Service\Core\DeletedFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Action>
 */
class ActionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Action::class);
    }

    /**
     * Find actions with pagination and optional search/sort
     *
     * @param int $page
     *   The requested page number.
     * @param int $pageSize
     *   The requested page size.
     * @param string|null $search
     *   Optional search term applied to action name and trigger labels.
     * @param string|null $sort
     *   Optional sort key.
     * @param string $sortDirection
     *   Requested sort direction.
     * @param list<int>|null $viewableIds
     *   The actions the caller may read (per-action grants, F343); null for no restriction (the superuser).
     * @param DeletedFilter $deleted
     *   Live actions, marked ones or both (contract C3).
     *
     * @return array{actions: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     *   Formatted action rows plus pagination metadata for admin listing.
     */
    public function findActionsWithPagination(
        int $page = 1,
        int $pageSize = 20,
        ?string $search = null,
        ?string $sort = null,
        string $sortDirection = 'asc',
        ?int $triggerTypeId = null,
        ?int $dataTableId = null,
        ?array $viewableIds = null,
        DeletedFilter $deleted = DeletedFilter::Exclude,
    ): array {
        $qb = $this->createQueryBuilder('a')
            ->leftJoin('a.actionTriggerType', 'att')
            ->addSelect('att')
            ->leftJoin('a.dataTable', 'dt')
            ->addSelect('dt');

        $deleted->applyTo($qb, 'a');
        if ($viewableIds !== null) {
            if ($viewableIds === []) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('a.id IN (:viewableIds)')->setParameter('viewableIds', $viewableIds);
            }
        }

        if ($search) {
            $qb->andWhere('a.name LIKE :search OR att.lookupValue LIKE :search OR att.lookupCode LIKE :search')
               ->setParameter('search', '%' . $search . '%');
        }

        // Add data table filter  
        if ($dataTableId) {
            $qb->andWhere('dt.id = :dataTableId')
                ->setParameter('dataTableId', $dataTableId);
        }

        // Add trigger type filter  
        if ($triggerTypeId) {
            $qb->andWhere('att.id = :triggerTypeId')
                ->setParameter('triggerTypeId', $triggerTypeId);
        }

        // Sorting whitelist
        $allowedSorts = [
            'id' => 'a.id',
            'name' => 'a.name',
        ];
        $sortField = $allowedSorts[$sort ?? 'id'] ?? 'a.id';
        $direction = strtolower($sortDirection) === 'desc' ? 'DESC' : 'ASC';

        // Total count
        $totalQb = clone $qb;
        $total = (int) $totalQb->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();

        $totalPages = (int) ceil($total / max(1, $pageSize));
        $page = max(1, $page);
        $pageSize = max(1, $pageSize);

        /** @var list<Action> $records */
        $records = $qb
            ->orderBy($sortField, $direction)
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        $actions = array_map(static function (Action $action): array {
            $trigger = $action->getActionTriggerType();
            $dataTable = $action->getDataTable();
            $configJson = $action->getConfig();
            $config = is_string($configJson) ? json_decode($configJson, true) : null;
            $randomized = is_array($config) && ($config[ActionConfig::RANDOMIZE] ?? false) === true;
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
                'id_data_tables' => $dataTable?->getId(),
                'data_table' => $dataTable ? [
                    'id' => $dataTable->getId(),
                    'name' => $dataTable->getName(),
                    'displayName' => $dataTable->getDisplayName(),
                ] : null,
                // C10: the list still shows the name; the web draws "Hidden (randomized)" from this flag.
                'randomized' => $randomized,
                'paused_at' => $action->getPausedAt()?->format(\DateTimeInterface::ATOM),
                'deleted_at' => $action->getDeletedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }, $records);

        return [
            'actions' => $actions,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'totalCount' => $total,
                'totalPages' => $totalPages,
                'hasNext' => $page < $totalPages,
                'hasPrevious' => $page > 1,
            ],
        ];
    }

    /**
     * Find actions attached to a specific data table and trigger type.
     *
     * @param DataTable $dataTable
     *   The data table whose actions should be loaded.
     * @param string $triggerTypeCode
     *   The action-trigger lookup code.
     *
     * @return Action[]
     *   Matching actions ordered by id.
     */
    public function findByDataTableAndTrigger(DataTable $dataTable, string $triggerTypeCode): array
    {
        /** @var list<Action> $result */
        $result = $this->createQueryBuilder('a')
            ->leftJoin('a.actionTriggerType', 'att')
            ->addSelect('att')
            ->leftJoin('a.dataTable', 'dt')
            ->addSelect('dt')
            ->andWhere('a.dataTable = :dataTable')
            ->andWhere('att.lookupCode = :triggerTypeCode')
            ->andWhere('a.deletedAt IS NULL')
            ->setParameter('dataTable', $dataTable)
            ->setParameter('triggerTypeCode', $triggerTypeCode)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Find the live actions of one trigger type that belong to no table (`group_joined`, `group_left`,
     * `user_registered`, `user_inactive`, `time`). An action marked deleted plans nothing (contract C3).
     *
     * @return Action[]
     *   Matching actions ordered by id.
     */
    public function findLiveByTrigger(string $triggerTypeCode): array
    {
        /** @var list<Action> $result */
        $result = $this->createQueryBuilder('a')
            ->leftJoin('a.actionTriggerType', 'att')
            ->addSelect('att')
            ->andWhere('att.lookupCode = :triggerTypeCode')
            ->andWhere('a.deletedAt IS NULL')
            ->setParameter('triggerTypeCode', $triggerTypeCode)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Every live action whose stored config mentions stop rules (contract C5); the caller reads the rules.
     *
     * @return Action[]
     */
    public function findLiveWithStopRules(): array
    {
        /** @var list<Action> $result */
        $result = $this->createQueryBuilder('a')
            ->andWhere('a.deletedAt IS NULL')
            ->andWhere('a.config LIKE :needle')
            ->setParameter('needle', '%"stop_rules"%')
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }
}


