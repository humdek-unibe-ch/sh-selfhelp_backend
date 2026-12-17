<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `data_table`: name, display name, curated provenance and the deleted marker.
 * Written by {@see \App\Service\CMS\DataTableService}.
 */
final class DataTableRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'data_table';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'data_table:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM data_tables WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT t.name, t.display_name, l.lookup_code AS curated_name, t.deleted_at'
            . ' FROM data_tables t LEFT JOIN lookups l ON l.id = t.id_display_name_source WHERE t.id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'name', 'Name', $this->text($row['name'] ?? null));
        $this->put($state, 'display_name', 'Display name', $this->text($row['display_name'] ?? null));
        $this->put($state, 'curated_name', 'Curated name', $this->text($row['curated_name'] ?? null));
        $this->put($state, 'deleted_at', 'Deleted at', $this->stored($row['deleted_at'] ?? null));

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
