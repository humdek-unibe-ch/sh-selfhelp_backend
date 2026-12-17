<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Data;

use App\Entity\DataCol;
use App\Entity\DataTable;
use App\Entity\Plugin\Plugin;
use App\Repository\RoleDataAccessRepository;
use App\Service\CMS\DataColumnService;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\Core\LookupService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\CreatorGrantService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * {@see PluginDataTableInterface} on the core's data store: the table rows are
 * the core's own (created through Doctrine, so the admin role gets its rights
 * from the same listener as any new table), and deleting goes through the data
 * browser's delete, which only marks the table deleted (rule 5.6c).
 */
final class PluginDataTables implements PluginDataTableInterface
{
    public function __construct(
        private readonly PluginOwnedTables $tables,
        private readonly DataService $dataService,
        private readonly DataTableService $dataTableService,
        private readonly DataColumnService $columns,
        private readonly CreatorGrantService $creatorGrants,
        private readonly RoleDataAccessRepository $grants,
        private readonly LookupService $lookups,
        private readonly CallerHoldingsService $holdings,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    public function ensure(
        string $pluginId,
        string $tableName,
        string $displayName,
        ?string $grantEditorsOfType = null,
        ?int $grantEditorsOfId = null,
    ): int {
        $this->tables->assertOwned($pluginId, $tableName);
        if (($grantEditorsOfType === null) !== ($grantEditorsOfId === null)) {
            throw new \InvalidArgumentException('Name both the item type and the item id whose editors get the table, or neither.');
        }
        // A managed row: the registry hands out cached copies Doctrine does not track.
        $plugin = $this->em->getRepository(Plugin::class)->findOneBy(['pluginId' => $pluginId]);

        $existing = $this->dataService->getDataTableByName($tableName);
        if ($existing instanceof DataTable) {
            $changed = false;
            if ($existing->getDisplayName() === null || $existing->getDisplayName() === '') {
                $existing->setDisplayName($displayName);
                $changed = true;
            }
            if ($plugin !== null && $existing->getPlugin() === null) {
                $existing->setPlugin($plugin);
                $changed = true;
            }
            if ($changed) {
                $this->em->flush();
            }

            return (int) $existing->getId();
        }

        $table = new DataTable(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $table->setName($tableName);
        $table->setDisplayName($displayName);
        $table->setPlugin($plugin);
        $this->em->persist($table);
        $this->em->flush();
        $tableId = (int) $table->getId();

        if ($grantEditorsOfType !== null && $grantEditorsOfId !== null) {
            $typeId = $this->lookups->getLookupIdByCode(LookupService::RESOURCE_TYPES, $grantEditorsOfType);
            if ($typeId === null) {
                throw new \InvalidArgumentException(sprintf('Unknown resource type "%s".', $grantEditorsOfType));
            }
            $this->creatorGrants->grantFullAccess(
                $this->grants->findRoleIdsWithPermission($typeId, $grantEditorsOfId, DataAccessSecurityService::PERMISSION_UPDATE),
                LookupService::RESOURCE_TYPES_DATA_TABLE,
                $tableId,
            );
        }

        return $tableId;
    }

    public function findId(string $pluginId, string $tableName): ?int
    {
        $this->tables->assertOwned($pluginId, $tableName);
        $id = $this->dataService->getDataTableByName($tableName)?->getId();

        return $id === null ? null : (int) $id;
    }

    public function columnNames(string $pluginId, string $tableName): array
    {
        $this->tables->assertOwned($pluginId, $tableName);
        $table = $this->dataService->getDataTableByName($tableName);
        if (!$table instanceof DataTable) {
            return [];
        }
        // Read from the database: the table's loaded column collection misses columns written since it was loaded.
        $names = [];
        foreach ($this->em->getRepository(DataCol::class)->findBy(['dataTable' => $table], ['id' => 'ASC']) as $column) {
            $names[] = (string) $column->getFieldKey();
        }

        return $names;
    }

    public function markFileColumns(string $pluginId, string $tableName, array $fieldKeys): void
    {
        $this->tables->assertOwned($pluginId, $tableName);
        $table = $this->dataService->getDataTableByName($tableName);
        if ($table instanceof DataTable && $fieldKeys !== []) {
            $this->columns->markFileColumns($table, $fieldKeys);
        }
    }

    public function delete(string $pluginId, string $tableName): void
    {
        $this->tables->assertOwned($pluginId, $tableName);
        if ($this->dataService->getDataTableByName($tableName) instanceof DataTable) {
            $this->dataTableService->deleteDataTable($tableName);
        }
    }

    public function restore(string $pluginId, int $tableId): void
    {
        $table = $this->em->getRepository(DataTable::class)->find($tableId);
        if (!$table instanceof DataTable) {
            return;
        }
        $this->tables->assertOwned($pluginId, (string) $table->getName());
        if ($table->isDeleted()) {
            $this->dataTableService->restoreDataTable($tableId);
        }
    }

    public function rightsOn(string $pluginId, string $tableName, int $userId): array
    {
        $this->tables->assertOwned($pluginId, $tableName);
        $tableId = $this->dataService->getDataTableByName($tableName)?->getId();
        if ($tableId === null || $userId < 1) {
            return ['can_view' => false, 'can_update' => false, 'can_delete' => false];
        }
        // The core's one answer to "what does this person hold" (superuser included), as the page rights and the
        // action rights read it; no second copy of the grant decision here.
        $typeId = (int) $this->lookups->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_DATA_TABLE);
        $holds = fn (int $bit): bool => $this->holdings->holdsGrantBits($userId, $typeId, (int) $tableId, $bit);

        return [
            'can_view' => $holds(DataAccessSecurityService::PERMISSION_READ),
            'can_update' => $holds(DataAccessSecurityService::PERMISSION_UPDATE),
            'can_delete' => $holds(DataAccessSecurityService::PERMISSION_DELETE),
        ];
    }

    public function isReservedColumnKey(string $fieldKey): bool
    {
        return $this->columns->isReservedKey($fieldKey);
    }
}
