<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Service\Core\LookupService;

/**
 * What the caller knows about one change when it asks {@see RevisionRecorder} to record it: what happened, through
 * which door, for whom, and which earlier state a restore brought back. Who the actor is, which job runs and which
 * software writes is decided by the host ({@see RevisionTraceResolver}), never stated here.
 */
final readonly class RevisionWrite
{
    /**
     * @param string $operation a `LookupService::DATA_REVISION_OPERATIONS_*` code
     * @param string $source the door, a `LookupService::DATA_REVISION_SOURCES_*` code
     * @param bool $interactive the change is a person's request (a visitor without an account still counts)
     * @param ActorKind|null $actorKind only when the context decides the kind (never inferred from the request)
     * @param int|null $ownerUserId the person the item belongs to (a membership: the user)
     * @param int|null $transactionId the audit row ({@see \App\Service\Core\TransactionService}) of the same change
     * @param int|null $restoredFromVersion the version a restore brought back
     * @param string|null $membershipRef the owner's membership version, for kinds that carry one
     * @param string|null $label a short free text (a version name)
     * @param bool $force write a revision although no part changed (a mark deleted, a restore)
     */
    public function __construct(
        public string $operation = LookupService::DATA_REVISION_OPERATIONS_UPDATE,
        public string $source = LookupService::DATA_REVISION_SOURCES_ADMIN,
        public bool $interactive = true,
        public ?ActorKind $actorKind = null,
        public ?int $ownerUserId = null,
        public ?int $transactionId = null,
        public ?int $restoredFromVersion = null,
        public ?string $membershipRef = null,
        public ?string $label = null,
        public bool $force = false,
    ) {
    }
}
