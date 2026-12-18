<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

/**
 * A structured read of one generic data table, executed by
 * {@see DataQueryEngine}. Every reader of the generic store (lists, tables,
 * repeaters, prefills, exports, admin screens) describes its read with this
 * object, so access, typing, language fallback and paging behave the same
 * everywhere.
 *
 * The engine selects the candidate record ids first, pages them, and only then
 * reads the cells of that page. The cells it reads are limited to the
 * projected columns.
 */
final readonly class DataQuery
{
    /** No owner restriction: admin and global readers. */
    public const OWNER_ANY = 'any';

    /** Only the records of `$userId`. Without a signed-in user (no id) nothing matches, so a guest never reads anonymous records. */
    public const OWNER_USER = 'user';

    /** Only the records of users in the groups that the roles of `$userId` may access. */
    public const OWNER_GROUPS = 'groups';

    /** No language requested: a read starts at the cells without a language, then the default language. */
    public const NO_LANGUAGE = 0;

    /**
     * @param int $tableId the generic table to read
     * @param string $ownerScope one of the OWNER_* constants
     * @param int|null $userId the user for OWNER_USER and OWNER_GROUPS
     * @param DataFilterGroup $filter the fixed dataset boundary and any visitor filters, combined by the group
     * @param DataSearch|null $search visitor text search; narrows the filtered set
     * @param list<DataSort> $sorts sort keys in priority order; the record id breaks ties
     * @param int|null $limit page size; null reads every matching record (legacy complete reads, a caller must choose this on purpose)
     * @param int $offset records to skip
     * @param list<string>|null $columns projected column keys; null reads every column of the table
     * @param bool $excludeDeleted leave out soft-deleted records
     * @param int $languageId requested language ({@see self::NO_LANGUAGE} for none); missing cells fall back in the engine (requested language, the cell without a language, the default language)
     * @param bool $allLanguages one result row per record and language instead of one per record
     * @param string $timezone time zone code that `entry_date` is shown in
     * @param bool $withTotal also count the matching records
     * @param array<string, string> $optionalColumns columns the table may not have yet (an input of its form that nobody
     *                                              submitted so far), by key with the value type; they read as empty
     *                                              instead of being refused as unknown
     * @param AnalysisScope|null $analysis an analysis read (data browser, export): leaves out the records of test users and
     *                                     the excluded records unless the scope includes them, and adds the columns
     *                                     `_is_test`, `_excluded_at` and `_excluded_reason`; null: every record, no marks
     */
    public function __construct(
        public int $tableId,
        public string $ownerScope = self::OWNER_ANY,
        public ?int $userId = null,
        public DataFilterGroup $filter = new DataFilterGroup(),
        public ?DataSearch $search = null,
        public array $sorts = [],
        public ?int $limit = DataQueryLimits::DEFAULT_PAGE_SIZE,
        public int $offset = 0,
        public ?array $columns = null,
        public bool $excludeDeleted = true,
        public int $languageId = self::NO_LANGUAGE,
        public bool $allLanguages = false,
        public string $timezone = 'UTC',
        public bool $withTotal = false,
        public array $optionalColumns = [],
        public ?AnalysisScope $analysis = null,
    ) {
    }

    /**
     * The same query narrowed to one record of the table.
     */
    public function forRecord(int $recordId): self
    {
        return new self(
            tableId: $this->tableId,
            ownerScope: $this->ownerScope,
            userId: $this->userId,
            filter: new DataFilterGroup(DataFilterGroup::MODE_AND, [
                // An "and" filter is merged, not wrapped: same meaning, one level less.
                ...($this->filter->mode === DataFilterGroup::MODE_AND ? $this->filter->children : [$this->filter]),
                new DataFilter('record_id', DataFilter::OP_EQ, $recordId),
            ]),
            search: null,
            sorts: [],
            limit: 1,
            offset: 0,
            columns: $this->columns,
            excludeDeleted: $this->excludeDeleted,
            languageId: $this->languageId,
            allLanguages: $this->allLanguages,
            timezone: $this->timezone,
            withTotal: false,
            optionalColumns: $this->optionalColumns,
            analysis: $this->analysis,
        );
    }

    /**
     * A query of one table narrowed to the record with this public id.
     */
    public static function forPublicRecord(int $tableId, string $publicId): self
    {
        return (new self(tableId: $tableId))->forRecordByPublicId($publicId);
    }

    /**
     * The same query narrowed to the record with this public id.
     */
    public function forRecordByPublicId(string $publicId): self
    {
        return new self(
            tableId: $this->tableId,
            ownerScope: $this->ownerScope,
            userId: $this->userId,
            filter: new DataFilterGroup(DataFilterGroup::MODE_AND, [
                ...($this->filter->mode === DataFilterGroup::MODE_AND ? $this->filter->children : [$this->filter]),
                new DataFilter('public_id', DataFilter::OP_EQ, $publicId),
            ]),
            search: null,
            sorts: [],
            limit: 1,
            offset: 0,
            columns: $this->columns,
            excludeDeleted: $this->excludeDeleted,
            languageId: $this->languageId,
            allLanguages: $this->allLanguages,
            timezone: $this->timezone,
            withTotal: false,
            optionalColumns: $this->optionalColumns,
            analysis: $this->analysis,
        );
    }

    /**
     * The same query with another page window.
     */
    public function withPage(?int $limit, int $offset): self
    {
        return new self(
            tableId: $this->tableId,
            ownerScope: $this->ownerScope,
            userId: $this->userId,
            filter: $this->filter,
            search: $this->search,
            sorts: $this->sorts,
            limit: $limit,
            offset: $offset,
            columns: $this->columns,
            excludeDeleted: $this->excludeDeleted,
            languageId: $this->languageId,
            allLanguages: $this->allLanguages,
            timezone: $this->timezone,
            withTotal: $this->withTotal,
            optionalColumns: $this->optionalColumns,
            analysis: $this->analysis,
        );
    }

    /**
     * The same query with another owner scope.
     */
    public function withOwner(string $ownerScope, ?int $userId): self
    {
        return new self(
            tableId: $this->tableId,
            ownerScope: $ownerScope,
            userId: $userId,
            filter: $this->filter,
            search: $this->search,
            sorts: $this->sorts,
            limit: $this->limit,
            offset: $this->offset,
            columns: $this->columns,
            excludeDeleted: $this->excludeDeleted,
            languageId: $this->languageId,
            allLanguages: $this->allLanguages,
            timezone: $this->timezone,
            withTotal: $this->withTotal,
            optionalColumns: $this->optionalColumns,
            analysis: $this->analysis,
        );
    }
}
