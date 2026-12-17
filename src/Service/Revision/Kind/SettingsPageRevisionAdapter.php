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
 * The journal kind `settings_page`: one part per field of a page of kind `settings`
 * (a property as `<field>`, a text as `<field>.<locale>`).
 * Written by {@see \App\Service\CMS\Admin\AdminPageWriter::updatePage()}.
 */
final class SettingsPageRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'settings_page';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'settings_page:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM pages WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $exists = $this->connection()->fetchOne('SELECT id FROM pages WHERE id = :id', ['id' => $itemId]);
        if ($exists === false) {
            return [];
        }

        $state = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT f.name, pp.content FROM page_properties pp'
            . ' INNER JOIN fields f ON f.id = pp.id_fields WHERE pp.id_pages = :id ORDER BY f.name',
            ['id' => $itemId],
        ) as $property) {
            $name = $this->text($property['name'] ?? null);
            if ($name === '') {
                continue;
            }
            $this->put($state, $name, $name, $this->text($property['content'] ?? null));
        }

        foreach ($this->connection()->fetchAllAssociative(
            'SELECT t.text_key, l.locale, t.content, t.id_languages FROM texts t'
            . ' INNER JOIN languages l ON l.id = t.id_languages'
            . ' WHERE t.id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'page'")
            . ' AND t.owner_id = :id ORDER BY t.text_key, l.locale',
            ['id' => $itemId],
        ) as $text) {
            $name = $this->text($text['text_key'] ?? null);
            $locale = $this->text($text['locale'] ?? null);
            if ($name === '' || $locale === '') {
                continue;
            }
            $this->put($state, $name . '.' . $locale, $name, $this->text($text['content'] ?? null), $this->integer($text['id_languages'] ?? 0));
        }

        return $state;
    }
}
