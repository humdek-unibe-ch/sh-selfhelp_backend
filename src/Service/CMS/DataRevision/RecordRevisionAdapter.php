<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataRevision;

use App\Service\CMS\FormFileUploadService;
use App\Service\Revision\RevisionKindAdapter;
use App\Service\Revision\RevisionPart;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The record side of the revision journal (contract C2): a record of the generic data store is split into one
 * part per cell, addressed by the column's stable field key and the language, and its history lives in the scope
 * `record:<id>`.
 *
 * The journal knows nothing about records; everything that depends on this kind is here: how the live cells become
 * parts, the erasure scope, and which values may name uploaded form files.
 */
final class RecordRevisionAdapter implements RevisionKindAdapter
{
    /** The `revisions.kind` of a record. */
    public const KIND = 'record';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'record:' . $itemId;
    }

    /**
     * What the record holds right now, by stable field key and language.
     *
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     */
    public function liveState(int $itemId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT c.id_data_cols AS col, c.id_languages AS lang, dc.field_key, dc.display_name, c.value'
            . ' FROM data_cells c JOIN data_cols dc ON dc.id = c.id_data_cols'
            . ' WHERE c.id_data_rows = :id ORDER BY dc.field_key, c.id_languages',
            ['id' => $itemId],
        );

        $state = [];
        foreach ($rows as $row) {
            $columnId = is_numeric($row['col']) ? (int) $row['col'] : 0;
            $key = is_string($row['field_key']) ? $row['field_key'] : '';
            $part = new RevisionPart(
                $key !== '' ? $key : 'col_' . $columnId,
                is_string($row['display_name']) ? $row['display_name'] : null,
                is_numeric($row['lang']) ? (int) $row['lang'] : null,
                is_string($row['value']) ? $row['value'] : '',
            );
            $state[$part->identity()] = $part;
        }

        return $state;
    }

    public function fileMarker(): string
    {
        return '%' . FormFileUploadService::UPLOAD_DIR . '%';
    }

    public function fileKeysIn(string $content): array
    {
        return FormFileUploadService::keysIn($content);
    }
}
