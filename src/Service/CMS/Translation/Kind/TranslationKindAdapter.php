<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;

/**
 * One kind of item that carries translatable text (contract C2): how its units are read in bounded queries and how
 * the units of one item are written through the item's own domain service (contract C9). The Translations routes,
 * the export and the import of a file all go through the adapters; nothing else writes a translation around them.
 */
interface TranslationKindAdapter
{
    /** One of {@see \App\Service\CMS\Translation\TranslationKind::ALL}. */
    public function kind(): string;

    /**
     * The route permissions of which any one lets a caller list and export the units of this kind (rights as data,
     * read by {@see \App\Service\CMS\Translation\TranslationAccess}; the adapter still checks the grant of each item).
     *
     * @return list<string>
     */
    public function readPermissions(): array;

    /**
     * The route permissions of which any one lets a caller save and import the units of this kind.
     *
     * @return list<string>
     */
    public function updatePermissions(): array;

    /**
     * The units of the kind that hold a text in some real language (a unit that is missing everywhere is not one).
     * A fixed number of queries, whatever the number of items (no query per item).
     *
     * @param list<int>|null $itemIds null: the items the caller may read, each row with the caller's rights (the
     *        list, the count and the export); a list: exactly these items whatever the caller may do with them,
     *        so a save can tell an item the caller may not touch from one that does not exist (the record kind
     *        names its rows by id)
     * @return list<TranslationUnitRow>
     */
    public function units(TranslationCaller $caller, ?array $itemIds = null): array;

    /**
     * Whether the field's own validation accepts the text (length, no legacy placeholders). Pure: no database.
     */
    public function isValidValue(TranslationUnitRow $row, string $value): bool;

    /**
     * Write the texts of ONE item in one language, in the item's own transaction, through its domain service. The
     * texts were judged just before; a kind that writes under a lock reads them again and judges again.
     *
     * @param list<TranslationWrite> $writes all of one item, written together
     * @param string|null $queuedJobs `apply_text`, `keep` or `cancel` for an action with queued jobs, else null
     * @return array<string, string|null> unit id => null when written, `unchanged` when the text read under the lock
     *         already is the value, else the reason it was refused (see {@see \App\Service\CMS\Translation\TranslationRefusal})
     * @throws \App\Exception\ServiceException when the domain service refuses for a reason that is not one of the unit
     */
    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array;
}
