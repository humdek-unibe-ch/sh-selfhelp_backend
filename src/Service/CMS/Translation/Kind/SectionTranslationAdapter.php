<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Entity\PageKind;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Admin\PageDraftVersionService;
use App\Service\CMS\NavigationCacheInvalidator;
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
use App\Service\Text\StructureTexts;
use App\Service\Text\TextKey;
use App\Service\Text\TextStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The texts of sections (contract C2): the translatable fields of a section and the texts of the items of its
 * structured properties (an option's label, a quick action's confirm text) and of their child items (the choice of a
 * list control, a field of a data source entry), one unit per stored text: `text:section:<section_id>:<key>`.
 *
 * A section can be shown on several pages (a reference container and what it holds). The unit is the text, never a
 * page: it is listed once, under the lowest page the caller may read ({@see TranslationUnitRow::$pageId}), with the
 * pages the caller may write it through ({@see TranslationUnitRow::$contextPageIds}). A write names its context, one
 * of those pages.
 *
 * Reads: a fixed number of queries whatever the number of sections (the pages of the sections, their names, the text
 * fields, the texts of the store).
 *
 * Writes (contract C9): the texts of one section written through one page are one transaction. The row of the
 * section is locked (`SELECT ... FOR UPDATE`), so two writers of the same text through different pages wait for each
 * other and the second is judged against the text the first one stored (`target_changed`). The texts are read again
 * and judged under the lock, the draft version of the context page is raised by one like any draft write (that of
 * every other page that shows the section is raised by {@see AdminSectionService::updateSection()}), and the texts go
 * through the section service, so validation, journal, cache clearing and the change notice are its own. The edit
 * lock of the context page is only read, never taken. A page of a settings page type is live: its draft version stays.
 */
final class SectionTranslationAdapter implements TranslationKindAdapter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslationResolver $resolver,
        private readonly AdminSectionService $sectionService,
        private readonly PageDraftVersionService $draftVersions,
        private readonly SectionRepository $sections,
        private readonly TextStore $texts,
        private readonly NavigationCacheInvalidator $navigationCaches,
        private readonly CacheService $cache,
        private readonly ChangeNoticeService $notices,
        private readonly StructureTexts $structures,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::SECTION;
    }

    public function readPermissions(): array
    {
        return ['admin.page.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.page.update'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        $scope = $this->scope($caller, $itemIds);
        $pagesOfSection = $scope['sections'];
        if ($pagesOfSection === []) {
            return [];
        }
        $sectionIds = array_keys($pagesOfSection);
        $connection = $this->entityManager->getConnection();

        /** @var array<int, string> $names section id => name */
        $names = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id, name FROM sections WHERE id IN (:ids)',
            ['ids' => $sectionIds],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $names[Rows::int($row['id'] ?? 0)] = Rows::string($row['name'] ?? '');
        }

        /** @var array<string, string> $typeOf text field name => field type */
        $typeOf = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT f.name AS field_name, ft.name AS field_type
             FROM fields f
             INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name IN (:types)
             WHERE f.translatable = 1',
            ['types' => array_keys(PageTranslationAdapter::TEXT_FIELD_TYPES)],
            ['types' => ArrayParameterType::STRING],
        ) as $row) {
            $typeOf[Rows::string($row['field_name'] ?? '')] = Rows::string($row['field_type'] ?? '');
        }

        $units = [];
        foreach ($this->texts->all(TextStore::OWNER_SECTION, $sectionIds) as $sectionId => $byKey) {
            $pages = $pagesOfSection[$sectionId] ?? [];
            if ($pages === []) {
                continue;
            }
            $readable = array_values(array_filter($pages, static fn (int $pageId): bool => $scope['pages'][$pageId]['read']));
            $updatable = array_values(array_filter($pages, static fn (int $pageId): bool => $scope['pages'][$pageId]['update']));
            $canRead = $readable !== [];
            $displayPageId = $readable[0] ?? $pages[0];
            $keyword = $scope['pages'][$displayPageId]['keyword'];
            $sectionName = $names[$sectionId] ?? '';

            foreach ($byKey as $key => $values) {
                $key = (string) $key;
                $item = $this->itemOf($key);
                if ($item === null) {
                    $fieldType = $typeOf[$key] ?? null;
                    if ($fieldType === null) {
                        continue;
                    }
                    $format = PageTranslationAdapter::storageFormat($fieldType, $key);
                    $label = PageTranslationAdapter::labelOf($key);
                } else {
                    // The text of an item of a structured property (or of a child item of it) is plain text
                    $fieldType = 'text';
                    $format = TranslationUnitRow::FORMAT_TEXT;
                    $label = PageTranslationAdapter::labelOf($item['property']) . ' › ' . $item['itemId']
                        . ($item['childId'] !== null ? ' › ' . $item['childId'] : '')
                        . ($item['part'] !== null ? ' › ' . PageTranslationAdapter::labelOf($item['part']) : '');
                }
                $units[] = new TranslationUnitRow(
                    TranslationUnitId::text(TranslationKind::SECTION, $sectionId, $key),
                    TranslationKind::SECTION,
                    $sectionId,
                    $keyword,
                    $keyword . ' › ' . $sectionName . ' (section ' . $sectionId . ') › ' . $label,
                    $format,
                    $values,
                    $canRead,
                    $canRead && $updatable !== [],
                    $displayPageId,
                    null,
                    $fieldType,
                    $key,
                    ['context' => 'section', 'id' => $sectionId],
                    $canRead ? $updatable : [],
                );
            }
        }

        return array_values(array_filter($units, static fn (TranslationUnitRow $unit): bool => $unit->exists()));
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return strlen($value) <= PageTranslationAdapter::MAX_BYTES && mb_check_encoding($value, 'UTF-8');
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        if ($writes === []) {
            return [];
        }
        $sectionId = $writes[0]->unit->itemId;

        /** @var array<string, string|null> $results */
        $results = [];
        /** @var array<int, list<TranslationWrite>> $byContext */
        $byContext = [];
        foreach ($writes as $write) {
            if ($write->contextPageId === null) {
                // A section text is written through a page; a write that names none is refused
                $results[$write->unit->unitId] = TranslationRefusal::NO_RIGHT;
                continue;
            }
            $byContext[$write->contextPageId][] = $write;
        }
        foreach ($byContext as $contextPageId => $group) {
            foreach ($this->writeThrough($caller, $contextPageId, $sectionId, $languageId, $group) as $unitId => $result) {
                $results[$unitId] = $result;
            }
        }

        return $results;
    }

    /**
     * The pages of the sections of the request and what the caller may do with each: the sections of the pages the
     * caller may read (no ids), or exactly the named sections wherever they are shown.
     *
     * @param list<int>|null $itemIds
     * @return array{sections: array<int, list<int>>, pages: array<int, array{keyword: string, read: bool, update: bool}>}
     */
    private function scope(TranslationCaller $caller, ?array $itemIds): array
    {
        $none = ['sections' => [], 'pages' => []];
        $connection = $this->entityManager->getConnection();

        /** @var array<int, array<int, true>> $linked section id => page id => true */
        $linked = [];
        if ($itemIds === null) {
            if (!$caller->readsKind(TranslationKind::SECTION)) {
                return $none;
            }
            $readable = $caller->idsWithBit(LookupService::RESOURCE_TYPES_PAGES, DataAccessSecurityService::PERMISSION_READ);
            if ($readable === []) {
                return $none;
            }
            $pageIds = array_map(
                static fn (mixed $id): int => Rows::int($id),
                $connection->fetchFirstColumn(
                    'SELECT id FROM pages WHERE deleted_at IS NULL' . ($readable === null ? '' : ' AND id IN (:ids)') . ' ORDER BY id',
                    $readable === null ? [] : ['ids' => $readable],
                    $readable === null ? [] : ['ids' => ArrayParameterType::INTEGER],
                ),
            );
            if ($pageIds === []) {
                return $none;
            }
            foreach ($connection->fetchAllAssociative(
                'WITH RECURSIVE tree (page_id, section_id) AS (
                     SELECT rps.id_pages, rps.id_sections FROM rel_pages_sections rps WHERE rps.id_pages IN (:ids)
                     UNION
                     SELECT t.page_id, h.id_child_section FROM tree t INNER JOIN rel_sections_hierarchy h ON h.id_parent_section = t.section_id
                 )
                 SELECT page_id, section_id FROM tree',
                ['ids' => $pageIds],
                ['ids' => ArrayParameterType::INTEGER],
            ) as $row) {
                $linked[Rows::int($row['section_id'] ?? 0)][Rows::int($row['page_id'] ?? 0)] = true;
            }
        } else {
            if ($itemIds === []) {
                return $none;
            }
            foreach ($connection->fetchAllAssociative(
                'WITH RECURSIVE up (section_id, ancestor_id) AS (
                     SELECT s.id, s.id FROM sections s WHERE s.id IN (:ids)
                     UNION
                     SELECT u.section_id, h.id_parent_section FROM up u INNER JOIN rel_sections_hierarchy h ON h.id_child_section = u.ancestor_id
                 )
                 SELECT u.section_id AS section_id, rps.id_pages AS page_id
                 FROM up u
                 INNER JOIN rel_pages_sections rps ON rps.id_sections = u.ancestor_id
                 INNER JOIN pages p ON p.id = rps.id_pages AND p.deleted_at IS NULL',
                ['ids' => $itemIds],
                ['ids' => ArrayParameterType::INTEGER],
            ) as $row) {
                $linked[Rows::int($row['section_id'] ?? 0)][Rows::int($row['page_id'] ?? 0)] = true;
            }
        }

        $pageIds = [];
        foreach ($linked as $pageSet) {
            foreach (array_keys($pageSet) as $pageId) {
                $pageIds[$pageId] = true;
            }
        }
        if ($pageIds === []) {
            return $none;
        }

        $mayRead = $caller->readsKind(TranslationKind::SECTION);
        $mayUpdate = $caller->updatesKind(TranslationKind::SECTION);
        $pages = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id, keyword FROM pages WHERE id IN (:ids)',
            ['ids' => array_keys($pageIds)],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $id = Rows::int($row['id'] ?? 0);
            $pages[$id] = [
                'keyword' => Rows::string($row['keyword'] ?? ''),
                'read' => $mayRead && $caller->mayRead(LookupService::RESOURCE_TYPES_PAGES, $id),
                'update' => $mayUpdate && $caller->mayUpdate(LookupService::RESOURCE_TYPES_PAGES, $id),
            ];
        }

        $sections = [];
        foreach ($linked as $sectionId => $pageSet) {
            $ids = array_values(array_filter(array_keys($pageSet), static fn (int $pageId): bool => isset($pages[$pageId])));
            sort($ids);
            if ($ids !== []) {
                $sections[$sectionId] = $ids;
            }
        }
        ksort($sections);

        return ['sections' => $sections, 'pages' => $pages];
    }

    /**
     * Write judged texts of one section through one page, in one transaction.
     *
     * @param list<TranslationWrite> $writes
     * @return array<string, string|null> unit id => null when written, `unchanged` or the reason it was refused
     */
    private function writeThrough(TranslationCaller $caller, int $contextPageId, int $sectionId, int $languageId, array $writes): array
    {
        $results = [];
        $connection = $this->entityManager->getConnection();
        $kind = $connection->fetchOne(
            'SELECT pt.kind FROM pages p JOIN page_types pt ON pt.id = p.id_page_types WHERE p.id = :id AND p.deleted_at IS NULL',
            ['id' => $contextPageId],
            ['id' => ParameterType::INTEGER],
        );
        if (!is_string($kind)) {
            foreach ($writes as $write) {
                $results[$write->unit->unitId] = TranslationRefusal::NO_RIGHT;
            }

            return $results;
        }
        $live = $kind === PageKind::Settings->value;
        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();

        $this->entityManager->beginTransaction();
        try {
            // The row of the section is the lock: every other writer of its texts waits for it, and what is read now is what is written over.
            $locked = $connection->fetchOne('SELECT id FROM sections WHERE id = :id FOR UPDATE', ['id' => $sectionId], ['id' => ParameterType::INTEGER]);

            $rows = [];
            if ($locked !== false) {
                foreach ($this->units($caller, [$sectionId]) as $row) {
                    $rows[$row->unitId] = $row;
                }
            }

            /** @var list<TranslationWrite> $toWrite */
            $toWrite = [];
            foreach ($writes as $write) {
                $row = $rows[$write->unit->unitId] ?? null;
                if ($row === null) {
                    $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                    continue;
                }
                if (!$row->canRead || !in_array($contextPageId, $row->contextPageIds, true)) {
                    $results[$write->unit->unitId] = TranslationRefusal::NO_RIGHT;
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
                    $this->claimDraft($contextPageId);
                }
                $this->writeTexts($contextPageId, $sectionId, $languageId, $toWrite, $results);
                foreach ($toWrite as $write) {
                    // A text the service did not refuse is written.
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

        if (array_filter($results, static fn (?string $result): bool => $result === null) !== []) {
            $this->afterCommit($sectionId);
        }

        return $results;
    }

    /**
     * Raise the version of the draft of the context page by one, under the lock, like every draft write does.
     */
    private function claimDraft(int $pageId): void
    {
        $current = $this->draftVersions->current($pageId);
        if ($current === null || !$this->draftVersions->claim($pageId, $current)) {
            throw new ServiceException(PageDraftVersionService::ERROR_STALE, Response::HTTP_CONFLICT);
        }
    }

    /**
     * Write the judged texts through the section service: a text field is a text of the section, the text of an item
     * of a structured property goes with the property and the item.
     *
     * @param list<TranslationWrite> $writes
     * @param array<string, string|null> $results filled for the units the service refuses
     */
    private function writeTexts(int $contextPageId, int $sectionId, int $languageId, array $writes, array &$results): void
    {
        $names = [];
        foreach ($writes as $write) {
            $names[] = $this->itemOf($write->unit->name)['property'] ?? $write->unit->name;
        }
        $fieldIds = $this->fieldIds($names);

        /** @var list<array<string, mixed>> $contentFields */
        $contentFields = [];
        /** @var list<array<string, mixed>> $itemTexts */
        $itemTexts = [];
        foreach ($writes as $write) {
            $item = $this->itemOf($write->unit->name);
            $fieldId = $fieldIds[$item['property'] ?? $write->unit->name] ?? 0;
            if ($fieldId === 0) {
                $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                continue;
            }
            if ($item === null) {
                $contentFields[] = ['fieldId' => $fieldId, 'languageId' => $languageId, 'value' => $write->value];
            } else {
                $itemTexts[] = [
                    'fieldId' => $fieldId,
                    'itemId' => $item['itemId'],
                    'childId' => $item['childId'],
                    'part' => $item['part'],
                    'languageId' => $languageId,
                    'value' => $write->value,
                ];
            }
        }
        if ($contentFields === [] && $itemTexts === []) {
            return;
        }

        try {
            $this->sectionService->updateSection($contextPageId, $sectionId, null, $contentFields, [], $itemTexts);
        } catch (ServiceException $e) {
            $reason = TranslationRefusal::ofStatus($e->getCode());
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
     * The parts of the key of the text of an item of a structured property, or of a child item of it (the choice of a
     * list control, a field of a data source entry); null for the key of a plain text field.
     *
     * @return array{property: string, itemId: string, childId: string|null, part: string|null}|null
     */
    private function itemOf(string $key): ?array
    {
        $item = TextKey::parseItem($key);
        if ($item !== null) {
            return ['property' => $item['property'], 'itemId' => $item['itemId'], 'childId' => null, 'part' => $item['member']];
        }

        return $this->structures->parseKey($key);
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
     * The section service clears the caches inside the transaction; a request that read in between could have stored
     * the old state again, so the caches of the section and of every page that shows it are cleared once more now
     * that the new state is committed, and the editors of those pages are told again.
     */
    private function afterCommit(int $sectionId): void
    {
        $pageIds = $this->sections->getPageIdsContainingSection($sectionId);
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, $sectionId);
        foreach ($pageIds as $pageId) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_PAGES)
                ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
                ->invalidateAllListsInCategory();
        }
        $this->navigationCaches->invalidateAll();
        $this->notices->sectionSaved($sectionId, $pageIds);
    }
}
