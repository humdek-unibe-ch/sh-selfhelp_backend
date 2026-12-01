<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Membership;

/**
 * What one change of a user's groups and roles was, handed to every {@see MembershipChangeHook} inside the
 * transaction of the change, after the `membership` revision was written and before the commit (contract C2).
 *
 * The lists hold only what changed: a group the user already belonged to is in neither list.
 */
final readonly class MembershipChanged
{
    /**
     * @param int $userId the user whose membership changed
     * @param list<int> $addedGroupIds groups the user joined by this change
     * @param list<int> $removedGroupIds groups the user left by this change
     * @param list<int> $addedRoleIds roles the user got by this change
     * @param list<int> $removedRoleIds roles the user lost by this change
     * @param string $door which door the change came through (a `dataRevisionSources` code: `admin`, `job`, `import`, …)
     * @param string $membershipRef the revision this change wrote (`membership:<userId>@v<n>`)
     */
    public function __construct(
        public int $userId,
        public array $addedGroupIds,
        public array $removedGroupIds,
        public array $addedRoleIds,
        public array $removedRoleIds,
        public string $door,
        public string $membershipRef,
    ) {
    }
}
