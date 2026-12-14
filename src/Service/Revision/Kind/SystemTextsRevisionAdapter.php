<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Repository\LookupCodeSql;
use App\Service\Revision\RevisionPart;

/**
 * The journal kind `system_texts`: every override of a system text (owner `system` of the text store) in every
 * language, as one item (id 0). A part per key and language: path `system.<key>`, the language in
 * `revision_changes.id_languages` (D264). Written by {@see \App\Service\Text\SystemTextService}.
 */
final class SystemTextsRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'system_texts';

    /** The one item of the kind: the overrides are one set. */
    public const ITEM_ID = 0;

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'system_texts:' . $itemId;
    }

    public function lockSql(): string
    {
        // The rows of the set and the gap around them (index idx_texts_owner): a second writer waits, and so does an insert
        return 'SELECT id FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'system'") . ' AND owner_id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $state = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT text_key, id_languages, content FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'system'")
            . ' AND owner_id = :id ORDER BY text_key, id_languages',
            ['id' => $itemId],
        ) as $text) {
            $key = $this->text($text['text_key']);
            $this->put($state, 'system.' . $key, $key, $this->text($text['content']), $this->integer($text['id_languages']));
        }

        return $state;
    }
}
