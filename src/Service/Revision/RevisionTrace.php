<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * Who and what made a change, as the header of a revision stores it (contract C2): the kind of actor, the
 * people involved, the job that ran and the software that wrote it.
 *
 * Built by {@see RevisionTraceResolver} from the session, the ambient job scope and the context of the write.
 */
final readonly class RevisionTrace
{
    /**
     * @param int|null $userId the effective actor (`id_users`); the impersonated user during an impersonation session
     * @param int|null $impersonatingUserId the administrator behind an impersonation session
     * @param int|null $scheduledJobId the job whose run wrote the change
     * @param string $writer `core@<selfhelp.cms_version>` or `plugin:<id>@<semver>`
     */
    public function __construct(
        public ActorKind $actorKind,
        public ?int $userId,
        public ?int $impersonatingUserId,
        public ?int $scheduledJobId,
        public string $writer,
    ) {
    }
}
