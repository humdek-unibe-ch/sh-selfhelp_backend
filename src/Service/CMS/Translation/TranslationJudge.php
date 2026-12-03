<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

/**
 * The verdict on one text of a save (contract C5), from the unit as it is stored now and what the person saw. Pure:
 * the same function judges the request before the write and, for a kind that writes under a lock, again under it.
 *
 * The order is the order of the answers: a unit that is not there or not the caller's is judged by the caller of this
 * class; then `unchanged` (a repeated request is idempotent), then the conflicts (source, target, record version).
 * The checks of the field's own validation and of the lock come from the kind and the page lock, not from here.
 */
final class TranslationJudge
{
    /** The verdict "nothing to refuse, nothing to write". */
    public const UNCHANGED = TranslationRefusal::UNCHANGED;

    /**
     * @return string|null null when the text may be written; {@see self::UNCHANGED} when the stored target already is
     *         the value; else the reason of a refusal
     */
    public static function verdict(TranslationUnitRow $row, TranslationWrite $write, int $sourceLanguageId, int $languageId): ?string
    {
        if ($row->valueIn($languageId) === $write->value || ($row->shownIn($languageId) === null && $write->value === '')) {
            return self::UNCHANGED;
        }
        if (TranslationUnitRow::hashOf($row->shownIn($sourceLanguageId)) !== $write->sourceHash) {
            return TranslationRefusal::SOURCE_CHANGED;
        }
        if (TranslationUnitRow::hashOf($row->shownIn($languageId)) !== $write->seenTargetHash) {
            return TranslationRefusal::TARGET_CHANGED;
        }
        if ($row->kind === TranslationKind::RECORD && ($write->expectedVersion === null || $write->expectedVersion !== $row->expectedVersion)) {
            return TranslationRefusal::STALE_VERSION;
        }

        return null;
    }
}
