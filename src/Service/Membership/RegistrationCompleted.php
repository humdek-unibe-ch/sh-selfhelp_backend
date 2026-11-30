<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Membership;

/**
 * A registration finished: the account exists and its groups are set (contract C2). Handed to every
 * {@see MembershipChangeHook} inside the registration transaction, after the `membership` revision of the new user
 * was written and before the commit. It is a different object from {@see MembershipChanged} because a registration
 * is a different event for a trigger ("a person registered into these groups"), even though it also joins groups.
 */
final readonly class RegistrationCompleted
{
    /**
     * @param int $userId the new user
     * @param list<int> $groupIds the groups the registration put the user into
     * @param string $membershipRef the revision of the new user's membership (`membership:<userId>@v<n>`)
     */
    public function __construct(
        public int $userId,
        public array $groupIds,
        public string $membershipRef,
    ) {
    }
}
