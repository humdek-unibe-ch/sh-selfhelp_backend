<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\DataCol;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Entity\Section;
use App\Entity\SectionProperty;
use App\Exception\ServiceException;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ParameterType;
use App\Service\Revision\Kind\DataColumnRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves data-source submission keys to immutable {@see DataCol} columns.
 *
 * Column identity is the immutable, opaque `field_key`; the mutable
 * `display_name` is a human label only. The caller is responsible for deriving
 * a STABLE key per source (core CMS forms => `section_<input section id>`;
 * SurveyJS => `question.name`) and passing the human label separately — this
 * service treats the key as an opaque literal and never re-derives it. It:
 *   - validates keys (opaque literal, dotted SurveyJS keys allowed) and rejects
 *     reserved / `__`-prefixed metadata keys so user fields never collide with
 *     system/projection/interpolation keys;
 *   - resolves a batch of keys in one indexed `field_key IN (...)` query;
 *   - creates missing columns with a concurrency-safe upsert
 *     (`INSERT IGNORE` keyed on the unique `(id_data_tables, field_key)`) so a
 *     concurrent submission can never close the Doctrine unit of work mid-save;
 *   - auto-populates `display_name` from incoming labels, but never overwrites a
 *     manually curated label (`display_name_source = manual`);
 *   - keeps the declared value type of each column (`text` when unset) in step
 *     with the form input that feeds it, so lists sort and filter numbers and
 *     dates as numbers and dates (see {@see FormFieldKeyResolver::valueTypeFor()}).
 */
class DataColumnService extends BaseService
{
    /**
     * Opaque field-key grammar: must start with a letter, then letters, digits,
     * underscores or dots (dots are part of the literal SurveyJS key, never an
     * object path), up to 255 characters total. Core form keys are
     * `section_<id>` and SurveyJS keys are `question.name`, both of which match.
     */
    private const KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_.]{0,254}$/';

    /**
     * Keys that must never become dynamic data columns because they collide with
     * row metadata, stored-procedure projection columns, or interpolation scope
     * words. Comparison is an exact string match.
     *
     * @var list<string>
     */
    public const RESERVED_KEYS = [
        'id',
        'id_data_tables',
        'id_data_rows',
        'id_data_cols',
        'id_languages',
        'id_users',
        'id_action_trigger_types',
        'record_id',
        'entry_date',
        'user_name',
        'user_code',
        'triggerType',
        'trigger_type',
        'language_id',
        'deleted',
        'record',
        'scope',
        'user',
        'metadata',
        'content_ref',
    ];

    /**
     * Lookup id of each value type code. Ids only: an entity kept here would be
     * detached when the entity manager is cleared (a worker clears it between
     * messages) and could not be assigned to a column afterwards.
     *
     * @var array<string, int|null>
     */
    private array $valueTypeLookupIds = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
        private readonly RevisionRecorder $recorder,
        private readonly DataColumnRevisionAdapter $dataColumnAdapter,
    ) {
    }

    /**
     * True when the key is reserved: any `__`-prefixed meta key (SurveyJS uses
     * e.g. `__editor`) or one of {@see self::RESERVED_KEYS}.
     */
    public function isReservedKey(string $key): bool
    {
        if (str_starts_with($key, '__')) {
            return true;
        }
        // System-generated hydration fields (`_{field}_label` / `_labels`) are
        // reserved and must never become real data columns.
        if ($this->isGeneratedOptionLabelKey($key)) {
            return true;
        }

        return in_array($key, self::RESERVED_KEYS, true);
    }

    /**
     * Drop reserved/metadata keys so they never become dynamic columns.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function filterFieldData(array $data): array
    {
        foreach (array_keys($data) as $key) {
            if ($this->isReservedKey((string) $key)) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /**
     * Validate that every non-reserved key in a submission is a legal field key.
     * Call this BEFORE opening the save transaction so invalid input surfaces as
     * a clean 400 instead of a wrapped 500.
     *
     * @param array<string, mixed> $data
     * @throws ServiceException
     */
    public function assertValidFieldData(array $data): void
    {
        foreach (array_keys($data) as $key) {
            $fieldKey = (string) $key;
            if ($this->isGeneratedOptionLabelKey($fieldKey)) {
                throw ServiceException::withText(
                    'reserved_field_key',
                    sprintf('Reserved runtime option label key "%s" cannot be submitted as a field.', $fieldKey),
                    Response::HTTP_BAD_REQUEST
                );
            }
            if (!$this->isReservedKey($fieldKey)) {
                $this->assertValidFieldKey($fieldKey);
            }
        }
    }

    /**
     * Resolve the given field keys to managed {@see DataCol} entities, creating
     * any that do not exist yet. Returns a `field_key => DataCol` map.
     *
     * @param list<string> $fieldKeys
     * @param array<string, string|null> $labels field_key => incoming display label
     * @return array<string, DataCol>
     * @throws ServiceException
     */
    public function resolveColumns(DataTable $dataTable, array $fieldKeys, array $labels = []): array
    {
        $keys = [];
        foreach ($fieldKeys as $key) {
            $key = (string) $key;
            $this->assertValidFieldKey($key);
            $keys[$key] = true;
        }
        $keys = array_keys($keys);

        if ($keys === []) {
            return [];
        }

        $columns = $this->fetchColumns($dataTable, $keys);
        $types = $this->formFieldKeyResolver->getFieldKeyToValueType((string) $dataTable->getName());

        $missing = array_values(array_diff($keys, array_keys($columns)));
        if ($missing !== []) {
            $this->insertMissingColumns((int) $dataTable->getId(), $missing, $labels, $types);
            // Re-read so the rows just inserted via DBAL become managed entities.
            $columns = $this->fetchColumns($dataTable, $keys);
        }

        $this->applyLabels($columns, $labels);
        $this->applyValueTypes($columns, $types);

        return $columns;
    }

    /**
     * Fetch existing columns for the given keys as a `field_key => DataCol` map.
     *
     * @param list<string> $keys
     * @return array<string, DataCol>
     */
    private function fetchColumns(DataTable $dataTable, array $keys): array
    {
        /** @var list<DataCol> $cols */
        $cols = $this->entityManager->getRepository(DataCol::class)
            ->createQueryBuilder('c')
            ->where('c.dataTable = :table')
            ->andWhere('c.fieldKey IN (:keys)')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('table', $dataTable)
            ->setParameter('keys', $keys)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($cols as $col) {
            $map[(string) $col->getFieldKey()] = $col;
        }

        return $map;
    }

    /**
     * Concurrency-safe creation of missing columns. `INSERT IGNORE` against the
     * unique `(id_data_tables, field_key)` key makes a racing creator a no-op
     * instead of a fatal unique-violation that would close the EntityManager.
     *
     * @param list<string> $missing
     * @param array<string, string|null> $labels
     * @param array<string, string> $types field_key => declared value type (missing = text)
     */
    private function insertMissingColumns(int $tableId, array $missing, array $labels, array $types): void
    {
        $conn = $this->entityManager->getConnection();

        foreach ($missing as $key) {
            $label = $labels[$key] ?? null;
            $label = is_string($label) && $label !== '' ? $label : null;
            $typeCode = $types[$key] ?? LookupService::DATA_COL_VALUE_TYPES_TEXT;
            $valueTypeId = $typeCode === LookupService::DATA_COL_VALUE_TYPES_TEXT ? null : $this->valueTypeLookupId($typeCode);

            // id_display_name_source is left NULL, which the entity interprets as
            // the default `auto` provenance (issue #56). It only becomes the
            // `manual` lookup FK once an admin curates the label.
            $conn->executeStatement(
                'INSERT IGNORE INTO data_cols (id_data_tables, field_key, display_name, id_display_name_source, id_value_type) '
                . 'VALUES (:tableId, :fieldKey, :displayName, NULL, :valueType)',
                [
                    'tableId' => $tableId,
                    'fieldKey' => $key,
                    'displayName' => $label,
                    'valueType' => $valueTypeId,
                ],
                [
                    'tableId' => ParameterType::INTEGER,
                    'fieldKey' => ParameterType::STRING,
                    'displayName' => $label === null ? ParameterType::NULL : ParameterType::STRING,
                    'valueType' => $valueTypeId === null ? ParameterType::NULL : ParameterType::INTEGER,
                ]
            );
        }
    }

    /**
     * Refresh `display_name` from incoming labels for auto-curated columns only.
     * Manually curated labels (`display_name_source = manual`) are never touched.
     *
     * @param array<string, DataCol> $columns
     * @param array<string, string|null> $labels
     */
    private function applyLabels(array $columns, array $labels): void
    {
        foreach ($columns as $key => $column) {
            if (!array_key_exists($key, $labels)) {
                continue;
            }

            $label = $labels[$key];
            if (!is_string($label) || $label === '') {
                continue;
            }

            if ($column->isDisplayNameManual()) {
                continue;
            }

            if ($column->getDisplayName() !== $label) {
                // Stays `auto` provenance (NULL FK); we never overwrite a manually
                // curated label above, so no need to touch the source here.
                $column->setDisplayName($label);
            }
        }
    }

    /**
     * Keep the declared value type of the columns in step with the form inputs
     * that feed them. A column with no declared type counts as `text`.
     *
     * @param array<string, DataCol> $columns
     * @param array<string, string> $types field_key => declared value type (missing = text)
     */
    private function applyValueTypes(array $columns, array $types): void
    {
        foreach ($columns as $key => $column) {
            // Only core form inputs state a type. A column of another source
            // (SurveyJS, validation inputs) keeps the type it has.
            if (!isset($types[$key]) && !$this->isCoreFormKey($key)) {
                continue;
            }
            $wanted = $types[$key] ?? LookupService::DATA_COL_VALUE_TYPES_TEXT;
            if ($column->getValueTypeCode() === $wanted) {
                continue;
            }
            $this->recorder->around($this->dataColumnAdapter, (int) $column->getId(), new RevisionWrite(), function () use ($column, $wanted): void {
                $this->setColumnValueType($column, $wanted);
                $this->entityManager->flush();
            });
        }
    }

    /**
     * After a form input section was edited, move the declared type of its data
     * column to what the input stores now (for example `number` after the input
     * type changed from text to number). A no-op when no column exists yet.
     *
     * @return list<int> ids of the data tables whose column changed
     */
    public function syncValueTypeForInputSection(Section $section): array
    {
        $fieldKey = FormFieldKeyResolver::FIELD_KEY_PREFIX . (int) $section->getId();

        /** @var list<array{fieldName: mixed, content: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('f.name AS fieldName', 't.content AS content')
            ->from(SectionProperty::class, 't')
            ->join('t.field', 'f')
            ->where('t.section = :section')
            ->andWhere('f.name IN (:names)')
            ->setParameter('section', $section)
            ->setParameter('names', ['type_input', 'web_datepicker_type'])
            ->getQuery()
            ->getResult();

        $typeInput = null;
        $pickerType = null;
        foreach ($rows as $row) {
            if (!is_scalar($row['content'])) {
                continue;
            }
            if ($row['fieldName'] === 'type_input' && $typeInput === null) {
                $typeInput = (string) $row['content'];
            }
            if ($row['fieldName'] === 'web_datepicker_type' && $pickerType === null) {
                $pickerType = (string) $row['content'];
            }
        }

        $wanted = FormFieldKeyResolver::valueTypeFor($section->getStyle()?->getName(), $typeInput, $pickerType);

        /** @var list<DataCol> $columns */
        $columns = $this->entityManager->getRepository(DataCol::class)->findBy(['fieldKey' => $fieldKey, 'deletedAt' => null]);
        $affected = [];
        foreach ($columns as $column) {
            if ($column->getValueTypeCode() === $wanted) {
                continue;
            }
            $this->recorder->around($this->dataColumnAdapter, (int) $column->getId(), new RevisionWrite(), function () use ($column, $wanted): void {
                $this->setColumnValueType($column, $wanted);
                $this->entityManager->flush();
            });
            $table = $column->getDataTable();
            if ($table !== null && $table->getId() !== null) {
                $affected[(int) $table->getId()] = true;
            }
        }

        return array_keys($affected);
    }

    private function setColumnValueType(DataCol $column, string $typeCode): void
    {
        // Text is stored as no value (NULL), the same as a column that never had a type.
        $lookupId = $typeCode === LookupService::DATA_COL_VALUE_TYPES_TEXT ? null : $this->valueTypeLookupId($typeCode);
        $column->setValueType($lookupId === null ? null : $this->entityManager->getReference(Lookup::class, $lookupId));
    }

    private function valueTypeLookupId(string $code): ?int
    {
        if (!array_key_exists($code, $this->valueTypeLookupIds)) {
            $lookup = $this->entityManager->getRepository(Lookup::class)->findOneBy([
                'typeCode' => LookupService::DATA_COL_VALUE_TYPES,
                'lookupCode' => $code,
            ]);
            $this->valueTypeLookupIds[$code] = $lookup instanceof Lookup ? $lookup->getId() : null;
        }

        return $this->valueTypeLookupIds[$code];
    }

    private function isCoreFormKey(string $key): bool
    {
        return str_starts_with($key, FormFieldKeyResolver::FIELD_KEY_PREFIX);
    }

    /**
     * Mark columns of a table as holding uploaded files (value type `file`),
     * creating them when missing. For a source that stores form file keys
     * without a `file-input` section, such as a plugin; a core form column
     * keeps the type its input states.
     *
     * @param list<string> $fieldKeys
     */
    public function markFileColumns(DataTable $dataTable, array $fieldKeys): void
    {
        foreach ($this->resolveColumns($dataTable, $fieldKeys) as $key => $column) {
            if ($this->isCoreFormKey($key) || $column->getValueTypeCode() === LookupService::DATA_COL_VALUE_TYPES_FILE) {
                continue;
            }
            $this->recorder->around($this->dataColumnAdapter, (int) $column->getId(), new RevisionWrite(), function () use ($column): void {
                $this->setColumnValueType($column, LookupService::DATA_COL_VALUE_TYPES_FILE);
                $this->entityManager->flush();
            });
        }
    }

    /**
     * Which of the given values the records of one column hold: as the whole answer, or as one of the comma-separated
     * answers of a multi-select. A deleted record or column does not count. The comparison is case-sensitive, as an
     * option value is (`A` and `a` are two answers).
     *
     * @param list<string> $values
     *
     * @return list<string> the values that are held, in the order given
     */
    public function valuesHeldByColumn(string $fieldKey, array $values): array
    {
        $held = [];
        foreach ($values as $value) {
            $found = $this->entityManager->getConnection()->fetchOne(
                'SELECT 1 FROM data_cells c'
                . ' INNER JOIN data_cols col ON col.id = c.id_data_cols AND col.deleted_at IS NULL'
                . ' INNER JOIN data_rows r ON r.id = c.id_data_rows AND r.deleted_at IS NULL'
                . ' WHERE col.field_key = :key'
                . ' AND (CAST(c.value AS BINARY) = CAST(:whole AS BINARY) OR FIND_IN_SET(CAST(:member AS BINARY), CAST(c.value AS BINARY)) > 0)'
                . ' LIMIT 1',
                ['key' => $fieldKey, 'whole' => $value, 'member' => $value],
            );
            if ($found !== false) {
                $held[] = $value;
            }
        }

        return $held;
    }

    /**
     * Propagate a renamed core form input to its data column label: refresh the
     * auto-curated display_name of the column addressed by the immutable
     * field_key (`section_<input id>`). A no-op when the column does not exist
     * yet (no submission has created it) or when an admin has manually locked the
     * label (`display_name_source = manual`) (issue #56).
     *
     * Returns the affected data table ids so the caller can bust the
     * variable-picker / column caches for those tables.
     *
     * @return list<int>
     */
    public function renameAutoColumnByFieldKey(string $fieldKey, ?string $displayName): array
    {
        $label = is_string($displayName) && $displayName !== '' ? $displayName : null;
        if ($label === null) {
            return [];
        }

        /** @var list<DataCol> $columns */
        $columns = $this->entityManager->getRepository(DataCol::class)
            ->findBy(['fieldKey' => $fieldKey, 'deletedAt' => null]);

        $affected = [];
        foreach ($columns as $column) {
            if ($column->isDisplayNameManual()) {
                continue;
            }
            if ($column->getDisplayName() !== $label) {
                $column->setDisplayName($label);
            }
            $table = $column->getDataTable();
            if ($table !== null && $table->getId() !== null) {
                $affected[(int) $table->getId()] = true;
            }
        }

        if ($affected !== []) {
            $this->entityManager->flush();
        }

        return array_keys($affected);
    }

    /**
     * @throws ServiceException when the key is malformed or reserved.
     */
    private function assertValidFieldKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ServiceException::withText(
                'invalid_column_key',
                sprintf('Invalid data column key "%s". Keys must match %s.', $key, self::KEY_PATTERN),
                Response::HTTP_BAD_REQUEST
            );
        }

        if ($this->isReservedKey($key)) {
            throw ServiceException::withText(
                'reserved_column_key',
                sprintf('Reserved data column key "%s" cannot be used as a field.', $key),
                Response::HTTP_BAD_REQUEST
            );
        }
    }

    private function isGeneratedOptionLabelKey(string $key): bool
    {
        return preg_match('/^_[A-Za-z0-9_.]+_(label|labels)$/', $key) === 1;
    }
}
