<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

/**
 * One text to write: the unit, the new target and what the person saw when they made the change (contract C5).
 * `row` is the unit as it was read just before the write; a kind that writes under a lock reads it again and judges
 * again ({@see TranslationJudge}).
 */
final class TranslationWrite
{
    public function __construct(
        public readonly ParsedUnitId $unit,
        public readonly string $value,
        public readonly string $sourceHash,
        public readonly string $seenTargetHash,
        public readonly ?int $expectedVersion,
        public readonly TranslationUnitRow $row,
    ) {
    }

    /** The same text with the unit read again (under the lock of the item). */
    public function withRow(TranslationUnitRow $row): self
    {
        return new self($this->unit, $this->value, $this->sourceHash, $this->seenTargetHash, $this->expectedVersion, $row);
    }
}
