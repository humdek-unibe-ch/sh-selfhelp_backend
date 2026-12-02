<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * What one revision did to one part, as {@see RevisionJournal::changes()} reads it back: the part and the
 * value it had before and after (null: the part did not exist before, or is gone after).
 */
final readonly class RevisionChangeRow
{
    public function __construct(
        public string $path,
        public ?string $label,
        public ?int $languageId,
        public ?string $before,
        public ?string $after,
    ) {
    }
}
