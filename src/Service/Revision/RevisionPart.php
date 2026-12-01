<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * One part of a versioned item as the item holds it now or as a revision reconstructs it: a field of a
 * record in one language, a part of a page snapshot. The `path` is the stable key of the part (a field key,
 * `section_<id>` for a core form), never the label, so the same part is recognised across renames.
 *
 * `languageId` is set for translated parts and null for parts that have no language.
 */
final readonly class RevisionPart
{
    public function __construct(
        public string $path,
        public ?string $label,
        public ?int $languageId,
        public string $value,
    ) {
    }

    /** Identity of the part inside its item. */
    public function identity(): string
    {
        return self::identityOf($this->path, $this->languageId);
    }

    public static function identityOf(string $path, ?int $languageId): string
    {
        return $path . '|' . ($languageId ?? 0);
    }
}
