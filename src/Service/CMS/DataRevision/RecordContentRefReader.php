<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataRevision;

use App\Repository\LookupCodeSql;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the content reference (contract C19), the page reference (contract C15) and the seed of the draw
 * (contract C14) of records for the places that show a record next to its data: the data browser and the exports.
 *
 * One query per {@see self::CHUNK} records, never one per record. A record written before the reference
 * existed (or only by jobs and imports) has none; it is shown as empty, never guessed.
 */
final class RecordContentRefReader
{
    /** Records per query, so a large table never builds an oversized `IN (...)` list. */
    private const CHUNK = 1000;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * The rows of the data store (each names its record in `record_id`) with the reference of the record under `$key`.
     * A row that already has `$key` (a data column of that name) is left alone: stored data is never overwritten.
     *
     * @param list<array<string, mixed>> $rows
     * @param bool $withEmpty true: a record without a reference gets `null`; false: it gets no key at all
     * @return list<array<string, mixed>>
     */
    public function attach(array $rows, string $key, bool $withEmpty): array
    {
        return $this->attachBoth($rows, $key, null, $withEmpty);
    }

    /**
     * The same, for both references in one read: the content reference under `$contentKey` and, when `$pageKey` is
     * given, the page reference under `$pageKey`.
     *
     * @param list<array<string, mixed>> $rows
     * @param bool $withEmpty true: a record without a reference gets `null`; false: it gets no key at all
     * @return list<array<string, mixed>>
     */
    public function attachBoth(array $rows, string $contentKey, ?string $pageKey, bool $withEmpty): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = $row['record_id'] ?? null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        $refs = $this->read($ids);

        $wanted = [$contentKey => 'content_ref'];
        if ($pageKey !== null) {
            $wanted[$pageKey] = 'page_ref';
        }

        foreach ($rows as $index => $row) {
            $id = $row['record_id'] ?? null;
            $found = is_numeric($id) ? ($refs[(int) $id] ?? null) : null;
            foreach ($wanted as $key => $field) {
                if (array_key_exists($key, $row)) {
                    continue;
                }
                $ref = $found[$field] ?? null;
                if ($ref !== null || $withEmpty) {
                    $rows[$index][$key] = $ref;
                }
            }
        }

        return $rows;
    }

    /**
     * The seed of the random draw each record came out of (contract C14): the one the newest revision of the record
     * that names a seed carries. A record no plugin wrote with a seed has no entry. One query per
     * {@see self::CHUNK} records.
     *
     * @param list<int> $recordIds
     * @return array<int, string> record id => seed
     */
    public function seedsOf(array $recordIds): array
    {
        $recordIds = array_values(array_unique(array_filter($recordIds, static fn (int $id): bool => $id > 0)));

        $seeds = [];
        foreach (array_chunk($recordIds, self::CHUNK) as $chunk) {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT item_id, random_seed FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind')
                . ' AND item_id IN (:ids) AND random_seed IS NOT NULL ORDER BY item_id, version',
                ['kind' => RecordRevisionAdapter::KIND, 'ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $id = $row['item_id'] ?? null;
                $seed = $row['random_seed'] ?? null;
                if (is_numeric($id) && is_string($seed)) {
                    // Oldest first: the last one of a record is the newest.
                    $seeds[(int) $id] = $seed;
                }
            }
        }

        return $seeds;
    }

    /**
     * The rows of the data store (each names its record in `record_id`) with the seed of the draw the record came out
     * of under `$key`. A record without a seed gets no key at all, and a row that already has `$key` is left alone.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function attachSeeds(array $rows, string $key): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = $row['record_id'] ?? null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        $seeds = $this->seedsOf($ids);
        if ($seeds === []) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            $id = $row['record_id'] ?? null;
            $seed = is_numeric($id) ? ($seeds[(int) $id] ?? null) : null;
            if ($seed !== null && !array_key_exists($key, $row)) {
                $rows[$index][$key] = $seed;
            }
        }

        return $rows;
    }

    /**
     * @param list<int> $recordIds
     * @return array<int, array{content_ref: string|null, page_ref: string|null}> a record without any reference has no entry
     */
    private function read(array $recordIds): array
    {
        $recordIds = array_values(array_unique(array_filter($recordIds, static fn (int $id): bool => $id > 0)));

        $refs = [];
        foreach (array_chunk($recordIds, self::CHUNK) as $chunk) {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, content_ref, page_ref FROM data_rows WHERE id IN (:ids) AND (content_ref IS NOT NULL OR page_ref IS NOT NULL)',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                if (!is_numeric($id)) {
                    continue;
                }
                $contentRef = $row['content_ref'] ?? null;
                $pageRef = $row['page_ref'] ?? null;
                $refs[(int) $id] = [
                    'content_ref' => is_string($contentRef) ? $contentRef : null,
                    'page_ref' => is_string($pageRef) ? $pageRef : null,
                ];
            }
        }

        return $refs;
    }
}
