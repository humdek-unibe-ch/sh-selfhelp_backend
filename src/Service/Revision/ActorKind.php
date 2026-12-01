<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * Who, in kind, made a change: the `actor_kind` of a revision header (contract C2).
 *
 * This is independent of the people named on the header (`id_users`, `id_impersonating_users`,
 * `id_owner_users`): an on-behalf write made during an impersonation session has all three.
 */
enum ActorKind: string
{
    /** A signed-in person acting in their own session. */
    case User = 'user';

    /** A person without an account on a public page. */
    case Visitor = 'visitor';

    /** The platform itself: an import, a command, a migration of data. */
    case System = 'system';

    /** A scheduled job (`id_scheduled_jobs` names it). */
    case Job = 'job';

    /** A person acting for somebody else (set by the on-behalf flows, never inferred). */
    case OnBehalf = 'on_behalf';
}
