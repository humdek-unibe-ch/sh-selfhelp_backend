<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;
use App\Service\Versioning\VersionRef;

/**
 * The `membership` kind of the revision journal (contract C2): the groups and the roles one user holds, in the
 * scope `membership:<userId>`. A list that is empty is not a part, so a user who never had a membership starts with
 * the revision of the first one (no empty baseline) and a user who loses the last group has that part removed.
 *
 * A record revision names the version of its owner's membership that was current when it was written
 * (`membership_ref`, `membership:<userId>@v<n>`), so "which groups did the author belong to" can be answered later.
 */
final class MembershipRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'membership';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'membership:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM users WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $groups = array_map(
            $this->integer(...),
            $this->connection()->fetchFirstColumn(
                'SELECT id_groups FROM rel_groups_users WHERE id_users = :id ORDER BY id_groups',
                ['id' => $itemId],
            ),
        );
        $roles = array_map(
            $this->integer(...),
            $this->connection()->fetchFirstColumn(
                'SELECT id_roles FROM rel_roles_users WHERE id_users = :id ORDER BY id_roles',
                ['id' => $itemId],
            ),
        );

        $state = [];
        if ($groups !== []) {
            $this->put($state, 'groups', 'Groups', $this->json($groups));
        }
        if ($roles !== []) {
            $this->put($state, 'roles', 'Roles', $this->json($roles));
        }

        return $state;
    }

    /** The reference of one version of a user's membership. */
    public static function refOf(int $userId, int $version): string
    {
        return VersionRef::membership($userId, $version);
    }
}
