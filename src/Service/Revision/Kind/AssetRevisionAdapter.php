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
 * The `asset` kind of the revision journal (contract C2, F285): what an uploaded file is at a moment, in the scope
 * `asset:<id>`. A version holds the hash of the bytes (the file itself stays on disk under that hash, so an old
 * version can be sent or shown), the name, the extension, the folder and the groups that may view it.
 *
 * Who manages the asset is not here: that is the asset's grants, a part of the `role` kind of each role.
 */
final class AssetRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'asset';

    /** The part that names the bytes of a version. */
    public const PART_HASH = 'hash';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'asset:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM assets WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT content_hash, name, extension, id_assets_folders FROM assets WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        if ($row['content_hash'] !== null) {
            $this->put($state, self::PART_HASH, 'File', $this->text($row['content_hash']));
        }
        $this->put($state, 'name', 'Name', $this->text($row['name']));
        $this->put($state, 'extension', 'Extension', $this->text($row['extension']));
        if ($row['id_assets_folders'] !== null) {
            $this->put($state, 'folder', 'Folder', (string) $this->integer($row['id_assets_folders']));
        }

        $groups = array_map(
            $this->integer(...),
            $this->connection()->fetchFirstColumn(
                'SELECT id_groups FROM rel_assets_groups WHERE id_assets = :id ORDER BY id_groups',
                ['id' => $itemId],
            ),
        );
        $this->put($state, 'groups', 'Groups that may view it', $this->json($groups));

        // The alt per language (owner `asset` of the text store)
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id_languages, content FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'asset'")
            . " AND owner_id = :id AND text_key = 'alt'"
            . ' ORDER BY id_languages',
            ['id' => $itemId],
        ) as $text) {
            $content = $this->text($text['content']);
            if ($content !== '') {
                $this->put($state, 'alt', 'Alt text', $content, $this->integer($text['id_languages']));
            }
        }

        return $state;
    }
}
