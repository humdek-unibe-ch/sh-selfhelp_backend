<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Membership;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The in-transaction hook of a membership change (contract C2): called after the `membership` revision of the user
 * was written and before the transaction commits, on every path that changes a user's groups or roles (one user,
 * bulk, CSV import, task jobs, the command line) and, with its own event, on registration.
 *
 * A hook runs inside the transaction on purpose: an after-commit signal is lost when the process dies right after
 * the commit. So a hook that throws rolls the whole change back, the membership and its revision together; a hook
 * must be quick, do no network I/O and write only through the transaction it is called in.
 *
 * The core has no implementation (nothing is called); a trigger feature implements this interface and the host
 * collects it by the tag.
 */
#[AutoconfigureTag(MembershipChangeHook::TAG)]
interface MembershipChangeHook
{
    public const TAG = 'selfhelp.membership_change_hook';

    /** Groups or roles of a user changed. */
    public function onChanged(MembershipChanged $event): void;

    /** A registration finished (validation completed); the new user is in the groups of the event. */
    public function onRegistered(RegistrationCompleted $event): void;
}
