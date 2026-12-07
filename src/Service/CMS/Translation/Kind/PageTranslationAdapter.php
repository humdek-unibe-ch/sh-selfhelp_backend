<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Entity\PageKind;
use App\Exception\ServiceException;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminPageService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Admin\PageDraftVersionService;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\CMS\Translation\ParsedUnitId;
use App\Service\CMS\Translation\Rows;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationJudge;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The texts of pages: the translatable fields of a page (`display = 1`, also of the system pages), the translatable
 * fields of its sections and the variables of the global values (contract C2).
 *
 * Reads: three bounded queries (page fields, the section tree of all pages with its fields, the global values), the
 * rights from the caller's holdings. A section that sits on several pages is one unit, listed under the lowest page
 * id the caller may read.
 *
 * Writes (contract C9): one page is one transaction. The row of the page is locked, the texts are read again and
 * judged under the lock, the draft version is raised by one like any draft write and the texts go through
 * {@see AdminPageService::updatePage()} / {@see AdminSectionService::updateSection()}, so validation, journal and
 * cache clearing are theirs. The caches are cleared again after the commit (the domain services clear inside the
 * transaction), and the `page_draft` notice goes out after it. The edit lock of the page is only read, never taken.
 * Settings pages (page type kind `settings`) are read live: no draft, no publish. Their units change the live
 * value and the draft version stays.
 */
final class PageTranslationAdapter implements TranslationKindAdapter
{
    public const GLOBAL_VALUES_PAGE = 'sh-global-values';

    /** The field of the global values page that holds the per-language JSON object. */
    public const GLOBAL_VALUES_FIELD = 'global_values';

    /**
     * The CMS field types whose text a translator edits. Values are placeholders; storage {@see storageFormat()}
     * decides `format` from type and field name (K1a).
     *
     * @var array<string, true>
     */
    public const TEXT_FIELD_TYPES = [
        'text' => true,
        'email' => true,
        'textarea' => true,
        'markdown' => true,
        'markdown-inline' => true,
        'code' => true,
    ];

    /**
     * Field names that stay plain text in the item editor even when the CMS type is `text` or `markdown-inline`.
     * Mirrors `PLAIN_IDENTIFIER_FIELD_NAMES` in frontend `FieldRenderer.tsx`.
     *
     * @var array<string, true>
     */
    public const PLAIN_IDENTIFIER_FIELD_NAMES = [
        'name' => true,
        'value' => true,
        'title' => true,
        'scope' => true,
        'load_record_from' => true,
    ];

    /**
     * Storage kind for a page/section field (K1a): `html` when the item editor is RichTextField or
     * TextInputWithMentions, `markdown` for type `markdown`, else `text` (plain identifiers, email, code, …).
     */
    public static function storageFormat(string $fieldType, string $fieldName): string
    {
        if ($fieldType === 'markdown') {
            return TranslationUnitRow::FORMAT_MARKDOWN;
        }
        if ($fieldType === 'code' || $fieldType === 'email') {
            return TranslationUnitRow::FORMAT_TEXT;
        }
        // textarea → RichTextField except name `name` (FieldRenderer); that name stays plain.
        if ($fieldType === 'textarea') {
            return $fieldName === 'name'
                ? TranslationUnitRow::FORMAT_TEXT
                : TranslationUnitRow::FORMAT_HTML;
        }
        // text / markdown-inline → TextInputWithMentions except the plain identifier names.
        if ($fieldType === 'text' || $fieldType === 'markdown-inline') {
            return isset(self::PLAIN_IDENTIFIER_FIELD_NAMES[$fieldName])
                ? TranslationUnitRow::FORMAT_TEXT
                : TranslationUnitRow::FORMAT_HTML;
        }

        return TranslationUnitRow::FORMAT_TEXT;
    }

    /** The longest text a translation row holds (a TEXT column). */
    private const MAX_BYTES = 65535;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslationResolver $resolver,
        private readonly AdminPageService $pageService,
        private readonly AdminSectionService $sectionService,
        private readonly PageDraftVersionService $draftVersions,
        private readonly NavigationCacheInvalidator $navigationCaches,
        private readonly CacheService $cache,
        private readonly ChangeNoticeService $notices,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::PAGE;
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        $pages = $this->pages($caller, $itemIds);
        if ($pages === []) {
            return [];
        }
        $ids = array_keys($pages);

        $units = [];
        foreach ($this->pageFieldUnits($pages, $ids) as $unit) {
            $units[] = $unit;
        }
        foreach ($this->sectionFieldUnits($pages, $ids) as $unit) {
            $units[] = $unit;
        }
        foreach ($this->globalUnits($pages, $ids) as $unit) {
            $units[] = $unit;
        }

        return array_values(array_filter($units, static fn (TranslationUnitRow $unit): bool => $unit->exists()));
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return strlen($value) <= self::MAX_BYTES && mb_check_encoding($value, 'UTF-8');
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        if ($writes === []) {
            return [];
        }
        $pageId = $writes[0]->unit->itemId;
        $results = [];
        $connection = $this->entityManager->getConnection();
        $pageRow = $connection->fetchAssociative(
            'SELECT p.keyword, pt.kind
             FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types
             WHERE p.id = :id AND p.deleted_at IS NULL',
            ['id' => $pageId],
            ['id' => ParameterType::INTEGER],
        );
        if (!is_array($pageRow) || !is_string($pageRow['keyword'] ?? null)) {
            foreach ($writes as $write) {
                $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
            }

            return $results;
        }
        $keyword = $pageRow['keyword'];
        $live = ($pageRow['kind'] ?? '') === PageKind::Settings->value;
        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();
        $touchedSections = [];

        $this->entityManager->beginTransaction();
        try {
            // The row of the page is the lock: every other writer of the draft waits for it, and what is read now is what is written over.
            $connection->fetchOne('SELECT draft_version FROM pages WHERE id = :id FOR UPDATE', ['id' => $pageId], ['id' => ParameterType::INTEGER]);

            $rows = [];
            foreach ($this->units($caller, [$pageId]) as $row) {
                $rows[$row->unitId] = $row;
            }

            /** @var list<TranslationWrite> $toWrite */
            $toWrite = [];
            foreach ($writes as $write) {
                $row = $rows[$write->unit->unitId] ?? null;
                if ($row === null) {
                    $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                    continue;
                }
                $judged = $write->withRow($row);
                $verdict = TranslationJudge::verdict($row, $judged, $sourceLanguageId, $languageId);
                if ($verdict !== null) {
                    $results[$write->unit->unitId] = $verdict;
                    continue;
                }
                $toWrite[] = $judged;
            }

            if ($toWrite !== []) {
                if (!$live) {
                    $this->claimDraft($pageId);
                }
                $touchedSections = $this->writeTexts($pageId, $languageId, $toWrite, $results);
                foreach ($toWrite as $write) {
                    // A text the services did not refuse is written.
                    if (!array_key_exists($write->unit->unitId, $results)) {
                        $results[$write->unit->unitId] = null;
                    }
                }
            }
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->rollback();
            }
            throw $e;
        }

        $written = array_filter($results, static fn (?string $result): bool => $result === null);
        if ($written !== []) {
            $this->afterCommit($pageId, $live, $touchedSections);
        }

        return $results;
    }

    /**
     * The pages of the request: the pages the caller may read (no ids), or exactly the named ones, each with the
     * caller's rights.
     *
     * @param list<int>|null $itemIds
     * @return array<int, array{keyword: string, read: bool, update: bool}>
     */
    private function pages(TranslationCaller $caller, ?array $itemIds): array
    {
        $connection = $this->entityManager->getConnection();
        if ($itemIds === null) {
            if (!$caller->holds('admin.page.read')) {
                return [];
            }
            $readable = $caller->idsWithBit(LookupService::RESOURCE_TYPES_PAGES, DataAccessSecurityService::PERMISSION_READ);
            if ($readable === []) {
                return [];
            }
            $sql = 'SELECT id, keyword FROM pages WHERE deleted_at IS NULL' . ($readable === null ? '' : ' AND id IN (:ids)') . ' ORDER BY id';
            $params = $readable === null ? [] : ['ids' => $readable];
            $types = $readable === null ? [] : ['ids' => ArrayParameterType::INTEGER];
        } else {
            if ($itemIds === []) {
                return [];
            }
            $sql = 'SELECT id, keyword FROM pages WHERE deleted_at IS NULL AND id IN (:ids) ORDER BY id';
            $params = ['ids' => $itemIds];
            $types = ['ids' => ArrayParameterType::INTEGER];
        }

        $mayRead = $caller->holds('admin.page.read');
        $mayUpdate = $caller->holds('admin.page.update');
        $pages = [];
        foreach ($connection->fetchAllAssociative($sql, $params, $types) as $row) {
            $id = Rows::int($row['id'] ?? 0);
            $pages[$id] = [
                'keyword' => Rows::string($row['keyword'] ?? ''),
                'read' => $mayRead && $caller->mayRead(LookupService::RESOURCE_TYPES_PAGES, $id),
                'update' => $mayUpdate && $caller->mayUpdate(LookupService::RESOURCE_TYPES_PAGES, $id),
            ];
        }

        return $pages;
    }

    /**
     * @param array<int, array{keyword: string, read: bool, update: bool}> $pages
     * @param list<int> $ids
     * @return list<TranslationUnitRow>
     */
    private function pageFieldUnits(array $pages, array $ids): array
    {
        // Only fields the page's type owns (rel_fields_page_types), matching PageFieldService / updatePage.
        // Orphan rows in pages_fields_translation for fields outside the type used to list but fail on save.
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT pft.id_pages AS page_id, f.name AS field_name, ft.name AS field_type, pft.id_languages AS language_id, pft.content AS content
             FROM pages_fields_translation pft
             INNER JOIN pages p ON p.id = pft.id_pages
             INNER JOIN fields f ON f.id = pft.id_fields AND f.display = 1
             INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name IN (:types)
             INNER JOIN rel_fields_page_types rfpt ON rfpt.id_fields = f.id AND rfpt.id_page_types = p.id_page_types
             WHERE pft.id_languages > 1 AND pft.id_pages IN (:ids)
             ORDER BY pft.id_pages, f.name, pft.id_languages',
            ['types' => array_keys(self::TEXT_FIELD_TYPES), 'ids' => $ids],
            ['types' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::INTEGER],
        );

        /** @var array<string, array{page: int, field: string, field_type: string, format: string, values: array<int, string>}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $pageId = Rows::int($row['page_id'] ?? 0);
            $field = Rows::string($row['field_name'] ?? '');
            $fieldType = Rows::string($row['field_type'] ?? '');
            $key = $pageId . '|' . $field;
            $grouped[$key] ??= [
                'page' => $pageId,
                'field' => $field,
                'field_type' => $fieldType !== '' ? $fieldType : 'text',
                'format' => self::storageFormat($fieldType !== '' ? $fieldType : 'text', $field),
                'values' => [],
            ];
            $grouped[$key]['values'][Rows::int($row['language_id'] ?? 0)] = Rows::string($row['content'] ?? '');
        }

        $units = [];
        foreach ($grouped as $group) {
            $page = $pages[$group['page']];
            $units[] = new TranslationUnitRow(
                TranslationUnitId::pageField($group['page'], $group['field']),
                TranslationKind::PAGE,
                $group['page'],
                $page['keyword'],
                $page['keyword'] . ' › ' . self::labelOf($group['field']),
                $group['format'],
                $group['values'],
                $page['read'],
                $page['update'],
                $group['page'],
                null,
                $group['field_type'],
                $group['field'],
                ['context' => 'page', 'id' => $group['page']],
            );
        }

        return $units;
    }

    /**
     * @param array<int, array{keyword: string, read: bool, update: bool}> $pages
     * @param list<int> $ids
     * @return list<TranslationUnitRow>
     */
    private function sectionFieldUnits(array $pages, array $ids): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE tree (page_id, section_id) AS (
                 SELECT rps.id_pages, rps.id_sections FROM rel_pages_sections rps WHERE rps.id_pages IN (:ids)
                 UNION
                 SELECT t.page_id, h.id_child_section FROM tree t INNER JOIN rel_sections_hierarchy h ON h.id_parent_section = t.section_id
             ),
             owner AS (SELECT section_id, MIN(page_id) AS page_id FROM tree GROUP BY section_id)
             SELECT o.page_id AS page_id, o.section_id AS section_id, s.name AS section_name, f.name AS field_name, ft.name AS field_type,
                    sft.id_languages AS language_id, sft.content AS content
             FROM owner o
             INNER JOIN sections s ON s.id = o.section_id
             INNER JOIN sections_fields_translation sft ON sft.id_sections = o.section_id AND sft.id_languages > 1
             INNER JOIN fields f ON f.id = sft.id_fields AND f.display = 1
             INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name IN (:types)
             ORDER BY o.page_id, o.section_id, f.name, sft.id_languages',
            ['ids' => $ids, 'types' => array_keys(self::TEXT_FIELD_TYPES)],
            ['ids' => ArrayParameterType::INTEGER, 'types' => ArrayParameterType::STRING],
        );

        /** @var array<string, array{page: int, section: int, name: string, field: string, field_type: string, format: string, values: array<int, string>}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $pageId = Rows::int($row['page_id'] ?? 0);
            $sectionId = Rows::int($row['section_id'] ?? 0);
            $field = Rows::string($row['field_name'] ?? '');
            $fieldType = Rows::string($row['field_type'] ?? '');
            $key = $sectionId . '|' . $field;
            $grouped[$key] ??= [
                'page' => $pageId,
                'section' => $sectionId,
                'name' => Rows::string($row['section_name'] ?? ''),
                'field' => $field,
                'field_type' => $fieldType !== '' ? $fieldType : 'text',
                'format' => self::storageFormat($fieldType !== '' ? $fieldType : 'text', $field),
                'values' => [],
            ];
            $grouped[$key]['values'][Rows::int($row['language_id'] ?? 0)] = Rows::string($row['content'] ?? '');
        }

        $units = [];
        foreach ($grouped as $group) {
            $page = $pages[$group['page']] ?? null;
            if ($page === null) {
                continue;
            }
            $units[] = new TranslationUnitRow(
                TranslationUnitId::sectionField($group['page'], $group['section'], $group['field']),
                TranslationKind::PAGE,
                $group['page'],
                $page['keyword'],
                $page['keyword'] . ' › ' . $group['name'] . ' (section ' . $group['section'] . ') › ' . self::labelOf($group['field']),
                $group['format'],
                $group['values'],
                $page['read'],
                $page['update'],
                $group['page'],
                null,
                $group['field_type'],
                $group['field'],
                ['context' => 'section', 'id' => $group['section']],
            );
        }

        return $units;
    }

    /**
     * @param array<int, array{keyword: string, read: bool, update: bool}> $pages
     * @param list<int> $ids
     * @return list<TranslationUnitRow>
     */
    private function globalUnits(array $pages, array $ids): array
    {
        $globalPageId = 0;
        foreach ($pages as $id => $page) {
            if ($page['keyword'] === self::GLOBAL_VALUES_PAGE) {
                $globalPageId = $id;
            }
        }
        if ($globalPageId === 0) {
            return [];
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT pft.id_languages AS language_id, pft.content AS content
             FROM pages_fields_translation pft
             INNER JOIN fields f ON f.id = pft.id_fields AND f.name = :field
             WHERE pft.id_pages = :page AND pft.id_languages > 1',
            ['field' => self::GLOBAL_VALUES_FIELD, 'page' => $globalPageId],
            ['field' => ParameterType::STRING, 'page' => ParameterType::INTEGER],
        );

        /** @var array<string, array<int, string>> $variables variable name => language id => value */
        $variables = [];
        foreach ($rows as $row) {
            $decoded = json_decode(Rows::string($row['content'] ?? ''), true);
            if (!is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $name => $value) {
                if (is_string($value)) {
                    $variables[(string) $name][Rows::int($row['language_id'] ?? 0)] = $value;
                }
            }
        }

        $page = $pages[$globalPageId];
        $units = [];
        foreach ($variables as $name => $values) {
            $units[] = new TranslationUnitRow(
                TranslationUnitId::globalValue($globalPageId, $name),
                TranslationKind::PAGE,
                $globalPageId,
                $page['keyword'],
                $page['keyword'] . ' › ' . $name,
                TranslationUnitRow::FORMAT_TEXT,
                $values,
                $page['read'],
                $page['update'],
                $globalPageId,
                null,
                'text',
                $name,
                ['context' => 'global', 'id' => null],
            );
        }

        return $units;
    }

    /**
     * Raise the version of the draft by one, under the lock of the page row, like every draft write does.
     */
    private function claimDraft(int $pageId): void
    {
        $current = $this->draftVersions->current($pageId);
        if ($current === null || !$this->draftVersions->claim($pageId, $current)) {
            throw new ServiceException(PageDraftVersionService::ERROR_STALE, Response::HTTP_CONFLICT);
        }
    }

    /**
     * Write the judged texts of the page through the page and section services.
     *
     * @param list<TranslationWrite> $writes
     * @param array<string, string|null> $results filled for the units a service refuses
     * @return list<int> the sections written
     */
    private function writeTexts(int $pageId, int $languageId, array $writes, array &$results): array
    {
        /** @var list<TranslationWrite> $pageFields */
        $pageFields = [];
        /** @var array<int, list<TranslationWrite>> $bySection */
        $bySection = [];
        /** @var list<TranslationWrite> $globals */
        $globals = [];
        /** @var list<string> $names the fields to look up */
        $names = [];
        foreach ($writes as $write) {
            if ($write->unit->part === TranslationUnitId::PART_SECTION) {
                $bySection[$write->unit->sectionId][] = $write;
                $names[] = $write->unit->name;
            } elseif ($write->unit->part === TranslationUnitId::PART_GLOBAL) {
                $globals[] = $write;
                $names[] = self::GLOBAL_VALUES_FIELD;
            } else {
                $pageFields[] = $write;
                $names[] = $write->unit->name;
            }
        }

        $fieldIds = $this->fieldIds($names);

        foreach ($bySection as $sectionId => $sectionWrites) {
            $entries = [];
            foreach ($sectionWrites as $write) {
                $fieldId = $fieldIds[$write->unit->name] ?? 0;
                if ($fieldId === 0) {
                    $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                    continue;
                }
                $entries[] = ['fieldId' => $fieldId, 'languageId' => $languageId, 'value' => $write->value];
            }
            $this->callService(
                $sectionWrites,
                $results,
                function () use ($pageId, $sectionId, $entries): void {
                    if ($entries !== []) {
                        $this->sectionService->updateSection($pageId, $sectionId, null, $entries, []);
                    }
                },
            );
        }

        $pageEntries = [];
        foreach ($pageFields as $write) {
            $fieldId = $fieldIds[$write->unit->name] ?? 0;
            if ($fieldId === 0) {
                $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                continue;
            }
            $pageEntries[] = ['fieldId' => $fieldId, 'languageId' => $languageId, 'content' => $write->value];
        }
        if ($globals !== []) {
            $json = $this->globalValuesJson($pageId, $languageId, $globals);
            $fieldId = $fieldIds[self::GLOBAL_VALUES_FIELD] ?? 0;
            if ($json === null || strlen($json) > self::MAX_BYTES) {
                foreach ($globals as $write) {
                    $results[$write->unit->unitId] = TranslationRefusal::INVALID_VALUE;
                }
            } elseif ($fieldId === 0) {
                foreach ($globals as $write) {
                    $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                }
            } else {
                $pageEntries[] = ['fieldId' => $fieldId, 'languageId' => $languageId, 'content' => $json];
            }
        }
        if ($pageEntries !== []) {
            $this->callService(
                array_merge($pageFields, $globals),
                $results,
                function () use ($pageId, $pageEntries): void {
                    $this->pageService->updatePage($pageId, [], $pageEntries);
                },
            );
        }

        return array_keys($bySection);
    }

    /**
     * Run one call of a domain service; a refusal of the service (no right, not found, invalid) becomes the reason of
     * the units of the call, any other failure ends the whole page.
     *
     * @param list<TranslationWrite> $writes
     * @param array<string, string|null> $results
     */
    private function callService(array $writes, array &$results, \Closure $call): void
    {
        try {
            $call();
        } catch (ServiceException $e) {
            $reason = match ($e->getCode()) {
                Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                default => null,
            };
            if ($reason === null) {
                throw $e;
            }
            foreach ($writes as $write) {
                if (!array_key_exists($write->unit->unitId, $results)) {
                    $results[$write->unit->unitId] = $reason;
                }
            }
        }
    }

    /**
     * The JSON of the global values of one language with the new values in it, every other variable as it is.
     *
     * @param list<TranslationWrite> $writes
     */
    private function globalValuesJson(int $pageId, int $languageId, array $writes): ?string
    {
        $stored = $this->entityManager->getConnection()->fetchOne(
            'SELECT pft.content FROM pages_fields_translation pft INNER JOIN fields f ON f.id = pft.id_fields AND f.name = :field
             WHERE pft.id_pages = :page AND pft.id_languages = :language',
            ['field' => self::GLOBAL_VALUES_FIELD, 'page' => $pageId, 'language' => $languageId],
            ['field' => ParameterType::STRING, 'page' => ParameterType::INTEGER, 'language' => ParameterType::INTEGER],
        );
        $values = is_string($stored) && $stored !== '' ? json_decode($stored, true) : [];
        if (!is_array($values)) {
            return null;
        }
        foreach ($writes as $write) {
            $values[$write->unit->name] = $write->value;
        }
        $json = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $json === false ? null : $json;
    }

    /**
     * @param list<string> $names
     * @return array<string, int> field name => id
     */
    private function fieldIds(array $names): array
    {
        $names = array_values(array_unique($names));
        if ($names === []) {
            return [];
        }
        $ids = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, name FROM fields WHERE name IN (:names)',
            ['names' => $names],
            ['names' => ArrayParameterType::STRING],
        ) as $row) {
            $ids[Rows::string($row['name'] ?? '')] = Rows::int($row['id'] ?? 0);
        }

        return $ids;
    }

    /**
     * The domain services clear the caches inside the transaction; a request that read in between could have
     * stored the old state again, so the page's caches are cleared once more now that the new state is committed.
     *
     * @param list<int> $sectionIds
     */
    private function afterCommit(int $pageId, bool $live, array $sectionIds): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        foreach ($sectionIds as $sectionId) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $sectionId);
        }
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->invalidateAllListsInCategory();
        $this->navigationCaches->invalidateAll();
        if (!$live) {
            $this->notices->pageDraftChanged($pageId);
        }
    }

    private static function labelOf(string $fieldName): string
    {
        return ucfirst(str_replace('_', ' ', $fieldName));
    }
}
