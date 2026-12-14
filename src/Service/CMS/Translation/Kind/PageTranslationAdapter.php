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
use App\Service\Text\TextStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The texts of pages: the translatable fields of a page (`translatable = 1`, also of the system pages) (contract C2).
 * The texts of sections are {@see SectionTranslationAdapter}'s, the global values {@see GlobalTranslationAdapter}'s. A
 * unit is one stored text: `text:page:<page_id>:<field name>`.
 *
 * Reads: one bounded query (the text fields of the pages' types) and the store's own; the rights from
 * {@see \App\Service\CMS\Translation\TranslationAccess} through the caller.
 *
 * Writes (contract C9): one page is one transaction. The row of the page is locked, the texts are read again and
 * judged under the lock, the draft version is raised by one like any draft write and the texts go through
 * {@see AdminPageService::updatePage()}, so validation, journal and cache clearing are its own. The caches are cleared again after the commit (the domain services clear inside the
 * transaction), and the `page_draft` notice goes out after it. The edit lock of the page is only read, never taken.
 * Settings pages (page type kind `settings`) are read live: no draft, no publish. Their units change the live
 * value and the draft version stays.
 */
final class PageTranslationAdapter implements TranslationKindAdapter
{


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

    /** The longest text one unit holds on the Translations screen. */
    public const MAX_BYTES = 65535;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslationResolver $resolver,
        private readonly AdminPageService $pageService,
        private readonly TextStore $texts,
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
        $pages = $this->pages($caller, $itemIds);
        if ($pages === []) {
            return [];
        }
        $ids = array_keys($pages);

        $units = [];
        foreach ($this->pageFieldUnits($pages, $ids) as $unit) {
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
                $this->writeTexts($pageId, $languageId, $toWrite, $results);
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
            $this->afterCommit($pageId, $live);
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
            if (!$caller->readsKind(TranslationKind::PAGE)) {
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

        $mayRead = $caller->readsKind(TranslationKind::PAGE);
        $mayUpdate = $caller->updatesKind(TranslationKind::PAGE);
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
        // Only fields the page's type owns (rel_fields_page_types), matching PageFieldService / updatePage: a text of a
        // field outside the type would list but fail on save.
        /** @var array<int, array<string, string>> $typeOf page id => field name => field type */
        $typeOf = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT p.id AS page_id, f.name AS field_name, ft.name AS field_type
             FROM pages p
             INNER JOIN rel_fields_page_types rfpt ON rfpt.id_page_types = p.id_page_types
             INNER JOIN fields f ON f.id = rfpt.id_fields AND f.translatable = 1
             INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name IN (:types)
             WHERE p.id IN (:ids) AND p.deleted_at IS NULL',
            ['types' => array_keys(self::TEXT_FIELD_TYPES), 'ids' => $ids],
            ['types' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $typeOf[Rows::int($row['page_id'] ?? 0)][Rows::string($row['field_name'] ?? '')] = Rows::string($row['field_type'] ?? '');
        }

        $units = [];
        foreach ($this->texts->all(TextStore::OWNER_PAGE, $ids) as $pageId => $byKey) {
            $page = $pages[$pageId] ?? null;
            if ($page === null) {
                continue;
            }
            foreach ($byKey as $key => $values) {
                $field = (string) $key;
                $fieldType = $typeOf[$pageId][$field] ?? null;
                if ($fieldType === null) {
                    continue;
                }
                $units[] = new TranslationUnitRow(
                    TranslationUnitId::text(TranslationKind::PAGE, $pageId, $field),
                    TranslationKind::PAGE,
                    $pageId,
                    $page['keyword'],
                    $page['keyword'] . ' › ' . self::labelOf($field),
                    self::storageFormat($fieldType, $field),
                    $values,
                    $page['read'],
                    $page['update'],
                    $pageId,
                    null,
                    $fieldType,
                    $field,
                    ['context' => 'page', 'id' => $pageId],
                );
            }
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
     * Write the judged texts of the page through the page service.
     *
     * @param list<TranslationWrite> $writes
     * @param array<string, string|null> $results filled for the units a service refuses
     */
    private function writeTexts(int $pageId, int $languageId, array $writes, array &$results): void
    {
        /** @var list<TranslationWrite> $pageFields */
        $pageFields = $writes;
        $names = array_map(static fn (TranslationWrite $write): string => $write->unit->name, $writes);

        $fieldIds = $this->fieldIds($names);

        $pageEntries = [];
        foreach ($pageFields as $write) {
            $fieldId = $fieldIds[$write->unit->name] ?? 0;
            if ($fieldId === 0) {
                $results[$write->unit->unitId] = TranslationRefusal::NOT_FOUND;
                continue;
            }
            $pageEntries[] = ['fieldId' => $fieldId, 'languageId' => $languageId, 'content' => $write->value];
        }
        if ($pageEntries !== []) {
            $this->callService(
                $pageFields,
                $results,
                function () use ($pageId, $pageEntries): void {
                    $this->pageService->updatePage($pageId, [], $pageEntries);
                },
            );
        }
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
     */
    private function afterCommit(int $pageId, bool $live): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->invalidateAllListsInCategory();
        $this->navigationCaches->invalidateAll();
        if (!$live) {
            $this->notices->pageDraftChanged($pageId);
        }
    }
    /** The words of a field name as a label: `empty_text` becomes `Empty text`. */
    public static function labelOf(string $fieldName): string
    {
        return ucfirst(str_replace('_', ' ', $fieldName));
    }
}
