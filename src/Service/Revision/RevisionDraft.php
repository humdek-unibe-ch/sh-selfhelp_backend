<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * The header of a revision about to be written ({@see RevisionJournal::append()}): which item, which
 * version, what happened, through which door, by whom and for what content.
 *
 * `operation` and `source` are lookup codes (`dataRevisionOperations`, `dataRevisionSources`). The item's
 * adapter builds the draft; the journal adds nothing but the checkpoint flag and the time.
 */
final readonly class RevisionDraft
{
    /**
     * @param string $kind the kind of item (the adapter's {@see RevisionKindAdapter::kind()})
     * @param string $scopeKey what erasure removes together (the adapter's {@see RevisionKindAdapter::scopeKey()})
     * @param int $version the item's version after this event
     * @param string|null $contentRef what the write was made for (contract C19)
     * @param string|null $pageRef the page version at submit (contract C15)
     * @param string|null $membershipRef the actor-owner's membership version at write time (records only)
     * @param string|null $randomSeed the seed a plugin drew for the write (contract C14)
     */
    public function __construct(
        public string $kind,
        public int $itemId,
        public string $scopeKey,
        public int $version,
        public string $operation,
        public string $source,
        public RevisionTrace $trace,
        public ?int $ownerUserId = null,
        public ?int $transactionId = null,
        public ?int $restoredFromVersion = null,
        public ?string $contentRef = null,
        public ?string $pageRef = null,
        public ?string $membershipRef = null,
        public ?string $randomSeed = null,
        public ?string $label = null,
        public ?\DateTimeImmutable $publishedAt = null,
    ) {
    }
}
