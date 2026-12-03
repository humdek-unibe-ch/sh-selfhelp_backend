<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

/**
 * A unit id taken apart (see {@see TranslationUnitId}). `part` is `field`, `section` or `global` for a page unit and
 * empty for the other kinds; `name` is the field name, the variable, the text key, the menu text or the column key.
 */
final class ParsedUnitId
{
    public function __construct(
        public readonly string $unitId,
        public readonly string $kind,
        /** The page, action or menu item; for a record the row. */
        public readonly int $itemId,
        public readonly string $part,
        public readonly string $name,
        public readonly int $sectionId = 0,
        public readonly int $tableId = 0,
    ) {
    }

    /** The item the unit belongs to: units with the same key are written together, in one transaction. */
    public function itemKey(): string
    {
        return $this->kind === TranslationKind::RECORD
            ? $this->kind . ':' . $this->tableId . ':' . $this->itemId
            : $this->kind . ':' . $this->itemId;
    }
}
