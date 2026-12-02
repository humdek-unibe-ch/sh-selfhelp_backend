<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Membership;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Calls every {@see MembershipChangeHook} in turn. With no hook installed (the default of the core) a call does
 * nothing. An exception of a hook is not caught: the transaction the hook runs in must roll back with it.
 */
final class MembershipChangeHooks
{
    /**
     * @param iterable<MembershipChangeHook> $hooks
     */
    public function __construct(
        #[AutowireIterator(MembershipChangeHook::TAG)]
        private readonly iterable $hooks,
    ) {
    }

    public function changed(MembershipChanged $event): void
    {
        foreach ($this->hooks as $hook) {
            $hook->onChanged($event);
        }
    }

    public function registered(RegistrationCompleted $event): void
    {
        foreach ($this->hooks as $hook) {
            $hook->onRegistered($event);
        }
    }
}
