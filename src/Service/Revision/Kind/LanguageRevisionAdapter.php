<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `language`: every column of `languages` except `id`.
 * Written by {@see \App\Service\CMS\LanguageService}.
 */
final class LanguageRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'language';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'language:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM languages WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT locale, locale_live, language, csv_separator, deleted_at, id_deleted_by_users FROM languages WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        foreach ([
            'locale' => 'Locale',
            'locale_live' => 'Live locale',
            'language' => 'Language',
            'csv_separator' => 'CSV separator',
            'deleted_at' => 'Deleted at',
            'id_deleted_by_users' => 'Deleted by',
        ] as $column => $label) {
            $this->put($state, $column, $label, $this->stored($row[$column] ?? null));
        }

        return $state;
    }

    private function stored(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $this->text($value);
    }
}
