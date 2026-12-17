<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `data_column`: field key, display name, value type and the deleted marker.
 * Written by {@see \App\Service\CMS\DataColumnAdminService} and {@see \App\Service\CMS\DataColumnService}.
 */
final class DataColumnRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'data_column';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'data_column:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM data_cols WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT c.field_key, c.display_name, l.lookup_code AS value_type, c.deleted_at'
            . ' FROM data_cols c LEFT JOIN lookups l ON l.id = c.id_value_type WHERE c.id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'field_key', 'Field key', $this->text($row['field_key'] ?? null));
        $this->put($state, 'display_name', 'Display name', $this->text($row['display_name'] ?? null));
        $this->put($state, 'value_type', 'Value type', $this->text($row['value_type'] ?? null));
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
