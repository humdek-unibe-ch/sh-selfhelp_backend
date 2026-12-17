<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Service\Core\BaseService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Places the cells of one page of record ids into rows: the projected columns only,
 * one language or all languages, each value chosen by the same rule the filter and
 * the sort use ({@see DataQueryExpressions::cellText()}).
 */
class DataQueryHydrator extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<int> $ids record ids of the page, in order
     * @param array<string, array{id: int, type: string}> $columns
     * @param list<int> $chain languages a cell is read from, in order
     * @return list<array<string, mixed>>
     */
    public function hydrate(DataQuery $query, array $ids, array $columns, array $chain): array
    {
        if ($ids === []) {
            return [];
        }

        $projected = $query->columns === null ? array_keys($columns) : array_values(array_unique($query->columns));
        $columnIds = [];
        foreach ($projected as $key) {
            if (!isset($columns[$key])) {
                throw new DataQueryException(sprintf('Unknown column "%s".', $key));
            }
            $columnIds[$columns[$key]['id']] = $key;
        }

        $meta = $this->metaRows($ids, $query->timezone, $query->analysis !== null);

        if ($query->allLanguages) {
            return $this->hydrateAllLanguages($ids, $meta, $columnIds, $projected);
        }

        /** @var array<int, array<string, array<int, mixed>>> $stored record id => column key => language key (0: no language) => stored text */
        $stored = [];
        if ($columnIds !== []) {
            $cells = $this->connection()->fetchAllAssociative(
                'SELECT c.id_data_rows AS rid, c.id_data_cols AS cid, c.language_key AS lid, c.`value` AS cell_value'
                . ' FROM data_cells c WHERE c.id_data_rows IN (:ids) AND c.id_data_cols IN (:cols) AND c.language_key IN (:langs)',
                ['ids' => $ids, 'cols' => array_keys($columnIds), 'langs' => $chain],
                ['ids' => ArrayParameterType::INTEGER, 'cols' => ArrayParameterType::INTEGER, 'langs' => ArrayParameterType::INTEGER],
            );
            foreach ($cells as $cell) {
                $stored[$this->asInt($cell['rid'])][$columnIds[$this->asInt($cell['cid'])]][$this->asInt($cell['lid'])] = $cell['cell_value'];
            }
        }

        $rows = [];
        foreach ($ids as $id) {
            if (!isset($meta[$id])) {
                continue;
            }
            $row = $meta[$id];
            foreach ($projected as $key) {
                $row[$key] = self::pickCell($stored[$id][$key] ?? [], $chain);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * One row per record and language that has at least one cell.
     *
     * @param list<int> $ids
     * @param array<int, array<string, mixed>> $meta
     * @param array<int, string> $columnIds column id => key
     * @param list<string> $projected
     * @return list<array<string, mixed>>
     */
    private function hydrateAllLanguages(array $ids, array $meta, array $columnIds, array $projected): array
    {
        $cells = $this->connection()->fetchAllAssociative(
            'SELECT c.id_data_rows AS rid, c.id_data_cols AS cid, c.language_key AS lid, c.`value` AS cell_value,'
            . ' lang.locale AS language_locale, lang.`language` AS language_name'
            . ' FROM data_cells c LEFT JOIN languages lang ON lang.id = c.id_languages'
            . ' WHERE c.id_data_rows IN (:ids)'
            . ($columnIds === [] ? '' : ' AND c.id_data_cols IN (:cols)')
            . ' ORDER BY c.id_data_rows, c.language_key',
            $columnIds === [] ? ['ids' => $ids] : ['ids' => $ids, 'cols' => array_keys($columnIds)],
            $columnIds === [] ? ['ids' => ArrayParameterType::INTEGER] : ['ids' => ArrayParameterType::INTEGER, 'cols' => ArrayParameterType::INTEGER],
        );

        /** @var array<int, array<int, array{id_languages: int|null, language_locale: mixed, language_name: mixed, values: array<string, mixed>}>> $byRecordAndLanguage */
        $byRecordAndLanguage = [];
        foreach ($cells as $cell) {
            $rid = $this->asInt($cell['rid']);
            $lid = $this->asInt($cell['lid']);
            if (!isset($byRecordAndLanguage[$rid][$lid])) {
                $byRecordAndLanguage[$rid][$lid] = [
                    // The cells without a language form one row of their own: no language id, no locale
                    'id_languages' => $lid > 0 ? $lid : null,
                    'language_locale' => $cell['language_locale'],
                    'language_name' => $cell['language_name'],
                    'values' => [],
                ];
            }
            $columnKey = $columnIds[$this->asInt($cell['cid'])] ?? null;
            if ($columnKey !== null) {
                $byRecordAndLanguage[$rid][$lid]['values'][$columnKey] = $cell['cell_value'];
            }
        }

        $rows = [];
        foreach ($ids as $id) {
            if (!isset($meta[$id], $byRecordAndLanguage[$id])) {
                continue;
            }
            foreach ($byRecordAndLanguage[$id] as $languageRow) {
                $row = $meta[$id];
                $row['id_languages'] = $languageRow['id_languages'];
                $row['language_locale'] = $languageRow['language_locale'];
                $row['language_name'] = $languageRow['language_name'];
                foreach ($projected as $key) {
                    $row[$key] = $languageRow['values'][$key] ?? null;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Record fields of a page of ids, keyed by record id.
     *
     * @param list<int> $ids
     * @param bool $marks add the analysis marks `_is_test`, `_excluded_at` and `_excluded_reason` (an analysis read)
     * @return array<int, array<string, mixed>>
     */
    private function metaRows(array $ids, string $timezone, bool $marks = false): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT r.id AS record_id, r.public_id, r.`timestamp` AS entry_date_utc, r.id_users, u.public_id AS owner_public_id,'
            . ' u.`name` AS user_name, (SELECT MIN(vc.code) FROM validation_codes vc WHERE vc.id_users = u.id) AS user_code,'
            . ' r.id_action_trigger_types, l.lookup_code AS triggerType'
            . ($marks
                ? ', COALESCE(u.is_test, 0) AS _is_test, r.excluded_at AS _excluded_at_utc,'
                    . ' r.excluded_reason AS _excluded_reason'
                : '')
            . ' FROM data_rows r'
            . ' LEFT JOIN users u ON u.id = r.id_users'
            . ' LEFT JOIN lookups l ON l.id = r.id_action_trigger_types'
            . ' WHERE r.id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $meta = [];
        foreach ($rows as $row) {
            $row['entry_date'] = $this->formatInTimezone($row['entry_date_utc'] ?? null, $timezone);
            unset($row['entry_date_utc']);
            if ($marks) {
                $row['_excluded_at'] = $this->formatInTimezone($row['_excluded_at_utc'] ?? null, $timezone);
                unset($row['_excluded_at_utc']);
            }
            $meta[$this->asInt($row['record_id'])] = $row;
        }

        return $meta;
    }

    /**
     * What the dropped `convert_entry_date_timezone` function returned (D270): a `Y-m-d H:i:s` string in the
     * given zone, or null when the instant is null.
     */
    private function formatInTimezone(mixed $utcValue, string $timezone): ?string
    {
        if ($utcValue === null || $utcValue === '') {
            return null;
        }
        if ($utcValue instanceof \DateTimeInterface) {
            $utc = \DateTimeImmutable::createFromInterface($utcValue)->setTimezone(new \DateTimeZone('UTC'));
        } elseif (is_string($utcValue) || is_numeric($utcValue)) {
            $utc = new \DateTimeImmutable((string) $utcValue, new \DateTimeZone('UTC'));
        } else {
            return null;
        }
        $zone = trim($timezone);
        if ($zone !== '' && strtoupper($zone) !== 'UTC') {
            $utc = $utc->setTimezone(new \DateTimeZone($zone));
        }

        return $utc->format('Y-m-d H:i:s');
    }

    /**
     * The value of one cell of a row, read along the language chain: the first
     * stored text that is not empty, else the first stored one, else null.
     * The same rule as {@see DataQueryExpressions::cellText()}, so a value shown, filtered and
     * sorted by is the same value.
     *
     * @param array<int, mixed> $storedByLanguage stored text of the cell by language id
     * @param list<int> $chain
     */
    private static function pickCell(array $storedByLanguage, array $chain): mixed
    {
        foreach ($chain as $languageId) {
            $stored = $storedByLanguage[$languageId] ?? null;
            if ($stored !== null && $stored !== '') {
                return $stored;
            }
        }
        foreach ($chain as $languageId) {
            if (array_key_exists($languageId, $storedByLanguage)) {
                return $storedByLanguage[$languageId];
            }
        }

        return null;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
