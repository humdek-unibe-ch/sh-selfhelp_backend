<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `asset_folder`: name, parent and the deleted marker.
 * Written by {@see \App\Service\CMS\Admin\AdminAssetFolderService}.
 */
final class AssetFolderRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'asset_folder';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'asset_folder:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM assets_folders WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT name, id_parent, deleted_at FROM assets_folders WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'name', 'Name', $this->text($row['name'] ?? null));
        $this->put($state, 'id_parent', 'Parent', $this->text($row['id_parent'] ?? null));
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
