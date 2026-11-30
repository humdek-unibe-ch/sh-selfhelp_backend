<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * One open change of one item, between {@see RevisionRecorder::begin()} and {@see RevisionRecorder::finish()}: the
 * state the item had before the change. A scope opened inside another scope of the same item is nested and inert:
 * the outermost writer records the whole change once.
 */
final readonly class RevisionScope
{
    /**
     * @param array<string, RevisionPart>|null $before the state before the change; null: nested, records nothing
     * @param bool $ownTransaction the recorder opened the transaction (the writer had none) and closes it
     */
    public function __construct(
        public LockableRevisionKindAdapter $adapter,
        public int $itemId,
        public ?array $before,
        public bool $ownTransaction,
    ) {
    }

    public function isNested(): bool
    {
        return $this->before === null;
    }
}
