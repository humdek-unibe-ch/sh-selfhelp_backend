<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The `role` kind of the revision journal (contract C2): the name, the description, the superuser flag, the
 * permissions and the data-access grants of a role (what it may do on which resource), in the scope `role:<id>`.
 * `RevisionJournal::versionAt()` answers what the role held at a moment.
 */
final class RoleRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'role';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'role:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM roles WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT name, description, is_superuser FROM roles WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'name', 'Name', $this->text($row['name']));
        $this->put($state, 'description', 'Description', $this->text($row['description']));
        $this->put($state, 'is_superuser', 'Superuser', $this->integer($row['is_superuser']) === 1 ? '1' : '0');

        $permissions = array_map(
            $this->text(...),
            $this->connection()->fetchFirstColumn(
                'SELECT p.name FROM rel_permissions_roles rp JOIN permissions p ON p.id = rp.id_permissions'
                . ' WHERE rp.id_roles = :id ORDER BY p.name',
                ['id' => $itemId],
            ),
        );
        $this->put($state, 'permissions', 'Permissions', $this->json($permissions));

        $grants = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT rt.lookup_code AS resource_type, rda.resource_id, rda.crud_permissions'
            . ' FROM role_data_access rda JOIN lookups rt ON rt.id = rda.id_resource_types'
            . ' WHERE rda.id_roles = :id ORDER BY rt.lookup_code, rda.resource_id',
            ['id' => $itemId],
        ) as $grant) {
            $grants[] = [
                'resource_type' => $this->text($grant['resource_type']),
                'resource_id' => $this->integer($grant['resource_id']),
                'crud_permissions' => $this->integer($grant['crud_permissions']),
            ];
        }
        $this->put($state, 'data_access', 'Data access grants', $this->json($grants));

        return $state;
    }
}
