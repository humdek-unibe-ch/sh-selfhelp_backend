<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

/**
 * One text as a translation file carries it (contracts C11 and C12): the unit id, the readable context and the source
 * and target values with their hashes. Writers emit these from the stored HTML; readers return the file form of the
 * source and target (XLIFF inline XML or CSV tokens). The import rebuilds stored HTML from the source's tag table.
 * The file never holds a right or a version: those are judged again when the file is imported.
 */
final class TranslationExchangeLine
{
    public function __construct(
        public readonly string $unitId,
        public readonly string $kind,
        public readonly string $itemLabel,
        public readonly string $context,
        public readonly string $format,
        public readonly ?string $source,
        public readonly ?string $target,
        public readonly string $sourceHash,
        public readonly string $targetHash,
        public readonly string $fieldType = 'text',
    ) {
    }
}
