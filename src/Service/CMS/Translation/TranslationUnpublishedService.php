<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Admin\PageSnapshotBuilder;
use App\Service\CMS\Translation\Kind\PageTranslationAdapter;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Util\TranslationContentHelper;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The pages whose translated text in the draft is not yet in the published copy (contract C6). A translation is
 * written to the draft, and visitors see the published version only (rule 5.4), so the Translations screen lists
 * what still has to be published.
 *
 * Computed on request, nothing is stored: the draft texts of the pages the caller may read are compared with the live
 * copy of each page (`pages.published_json`), per real language. A page that was never published counts when it holds
 * translatable text. The settings pages that are read live (`sh-global-values`, `sh-mail-config`,
 * `sh-cms-preferences`, `sh-mobile-config`) have no draft and are left out. Publishing uses the existing publish route.
 */
final class TranslationUnpublishedService
{
    public function __construct(
        private readonly TranslationAccess $access,
        private readonly TranslationResolver $resolver,
        private readonly TranslationReader $reader,
        private readonly PageEditLockService $pageLocks,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{pages: list<array{page_id: int, keyword: string, title: string, languages: list<int>, changed_units: int, can_publish: bool, locked_by: array{user_id: int, name: string}|null}>}
     */
    public function pages(): array
    {
        $caller = $this->access->caller();
        if (!$caller->holds('admin.page.read')) {
            return ['pages' => []];
        }
        $connection = $this->entityManager->getConnection();
        $readable = $caller->idsWithBit(LookupService::RESOURCE_TYPES_PAGES, DataAccessSecurityService::PERMISSION_READ);
        if ($readable === []) {
            return ['pages' => []];
        }

        /** @var array<int, string> $keywords page id => keyword */
        $keywords = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id, keyword FROM pages WHERE deleted_at IS NULL AND keyword NOT IN (:live)' . ($readable === null ? '' : ' AND id IN (:ids)') . ' ORDER BY keyword',
            ['live' => PageTranslationAdapter::LIVE_PAGES] + ($readable === null ? [] : ['ids' => $readable]),
            ['live' => ArrayParameterType::STRING] + ($readable === null ? [] : ['ids' => ArrayParameterType::INTEGER]),
        ) as $row) {
            $keywords[Rows::int($row['id'] ?? 0)] = Rows::string($row['keyword'] ?? '');
        }
        if ($keywords === []) {
            return ['pages' => []];
        }
        $ids = array_keys($keywords);

        $textFields = $this->textFieldNames();
        $draft = $this->draftTexts($ids);

        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();
        $pages = [];
        foreach ($connection->iterateAssociative(
            'SELECT id, published_json FROM pages WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $pageId = Rows::int($row['id'] ?? 0);
            $published = $this->publishedTexts(Rows::stringOrNull($row['published_json'] ?? null), $textFields);
            $changed = self::changedUnits($draft[$pageId] ?? [], $published);
            if ($changed['units'] === 0) {
                continue;
            }
            $titles = $draft[$pageId]['field:title'] ?? [];
            $title = TranslationResolver::pickAlong($titles, [$sourceLanguageId]) ?? $keywords[$pageId];
            $pages[$pageId] = [
                'page_id' => $pageId,
                'keyword' => $keywords[$pageId],
                'title' => $title,
                'languages' => $changed['languages'],
                'changed_units' => $changed['units'],
                'can_publish' => $this->pageLocks->callerMayPublishPage($caller->userId, $pageId),
                'locked_by' => $this->reader->lockedBy($pageId),
            ];
        }
        uasort($pages, static fn (array $a, array $b): int => strcmp($a['keyword'], $b['keyword']));

        return ['pages' => array_values($pages)];
    }

    /**
     * The names of the fields that hold translatable text (`display = 1`, a text type).
     *
     * @return array<string, true>
     */
    private function textFieldNames(): array
    {
        $names = [];
        foreach ($this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT f.name FROM fields f INNER JOIN field_types ft ON ft.id = f.id_field_types
             WHERE f.display = 1 AND ft.name IN (:types)',
            ['types' => array_keys(PageTranslationAdapter::TEXT_FIELD_TYPES)],
            ['types' => ArrayParameterType::STRING],
        ) as $name) {
            $names[Rows::string($name)] = true;
        }

        return $names;
    }

    /**
     * The draft texts of the pages: page id => text key => language id => value. The keys are `field:<name>` (the
     * versioned page fields) and `section:<id>:<name>`, so the same text has the same key in the published copy.
     *
     * @param list<int> $ids
     * @return array<int, array<string, array<int, string>>>
     */
    private function draftTexts(array $ids): array
    {
        $connection = $this->entityManager->getConnection();
        $types = array_keys(PageTranslationAdapter::TEXT_FIELD_TYPES);
        $texts = [];

        foreach ($connection->fetchAllAssociative(
            'SELECT pft.id_pages AS page_id, f.name AS field_name, pft.id_languages AS language_id, pft.content AS content
             FROM pages_fields_translation pft
             INNER JOIN fields f ON f.id = pft.id_fields AND f.display = 1
             INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name IN (:types)
             WHERE pft.id_languages > 1 AND pft.id_pages IN (:ids) AND f.name IN (:versioned)',
            ['types' => $types, 'ids' => $ids, 'versioned' => PageSnapshotBuilder::VERSIONED_PAGE_FIELDS],
            ['types' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::INTEGER, 'versioned' => ArrayParameterType::STRING],
        ) as $row) {
            $texts[Rows::int($row['page_id'] ?? 0)]['field:' . Rows::string($row['field_name'] ?? '')][Rows::int($row['language_id'] ?? 0)] = Rows::string($row['content'] ?? '');
        }

        foreach ($connection->fetchAllAssociative(
            'WITH RECURSIVE tree (page_id, section_id) AS (
                 SELECT rps.id_pages, rps.id_sections FROM rel_pages_sections rps WHERE rps.id_pages IN (:ids)
                 UNION
                 SELECT t.page_id, h.id_child_section FROM tree t INNER JOIN rel_sections_hierarchy h ON h.id_parent_section = t.section_id
             )
             SELECT t.page_id AS page_id, t.section_id AS section_id, f.name AS field_name, sft.id_languages AS language_id, sft.content AS content
             FROM tree t
             INNER JOIN sections_fields_translation sft ON sft.id_sections = t.section_id AND sft.id_languages > 1
             INNER JOIN fields f ON f.id = sft.id_fields AND f.display = 1
             INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name IN (:types)',
            ['ids' => $ids, 'types' => $types],
            ['ids' => ArrayParameterType::INTEGER, 'types' => ArrayParameterType::STRING],
        ) as $row) {
            $texts[Rows::int($row['page_id'] ?? 0)]['section:' . Rows::int($row['section_id'] ?? 0) . ':' . Rows::string($row['field_name'] ?? '')][Rows::int($row['language_id'] ?? 0)] = Rows::string($row['content'] ?? '');
        }

        return $texts;
    }

    /**
     * The texts of the published copy of a page, in the keys of {@see self::draftTexts()}; empty for a page that was never published.
     *
     * @param array<string, true> $textFields
     * @return array<string, array<int, string>>
     */
    private function publishedTexts(?string $json, array $textFields): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $snapshot = json_decode($json, true);
        $page = is_array($snapshot) && is_array($snapshot['page'] ?? null) ? $snapshot['page'] : [];
        $texts = [];

        $fields = is_array($page['fields'] ?? null) ? $page['fields'] : [];
        foreach ($fields as $name => $byLanguage) {
            if (!is_array($byLanguage) || !in_array((string) $name, PageSnapshotBuilder::VERSIONED_PAGE_FIELDS, true) || !isset($textFields[(string) $name])) {
                continue;
            }
            foreach ($byLanguage as $languageId => $content) {
                if ((int) $languageId > 1 && is_scalar($content)) {
                    $texts['field:' . $name][(int) $languageId] = (string) $content;
                }
            }
        }

        $this->collectSectionTexts(is_array($page['sections'] ?? null) ? $page['sections'] : [], $textFields, $texts);

        return $texts;
    }

    /**
     * @param array<array-key, mixed> $sections the nested sections of a snapshot
     * @param array<string, true> $textFields
     * @param array<string, array<int, string>> $texts
     */
    private function collectSectionTexts(array $sections, array $textFields, array &$texts): void
    {
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $sectionId = Rows::int($section['id'] ?? 0);
            $translations = is_array($section['translations'] ?? null) ? $section['translations'] : [];
            foreach ($translations as $languageId => $byField) {
                if ((int) $languageId <= 1 || !is_array($byField)) {
                    continue;
                }
                foreach ($byField as $name => $entry) {
                    if (!isset($textFields[(string) $name]) || !is_array($entry) || !is_scalar($entry['content'] ?? null)) {
                        continue;
                    }
                    $texts['section:' . $sectionId . ':' . $name][(int) $languageId] = (string) $entry['content'];
                }
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectSectionTexts($section['children'], $textFields, $texts);
            }
        }
    }

    /**
     * How much of the draft differs from the published copy. A text counts when it differs in any language; a missing
     * text and an empty one are the same. A page never published ($published empty) counts every text it holds.
     *
     * @param array<string, array<int, string>> $draft
     * @param array<string, array<int, string>> $published
     * @return array{units: int, languages: list<int>}
     */
    private static function changedUnits(array $draft, array $published): array
    {
        $units = 0;
        $languages = [];
        foreach (array_unique(array_merge(array_keys($draft), array_keys($published))) as $key) {
            $differs = false;
            $languageIds = array_unique(array_merge(array_keys($draft[$key] ?? []), array_keys($published[$key] ?? [])));
            foreach ($languageIds as $languageId) {
                $now = $draft[$key][$languageId] ?? '';
                $live = $published[$key][$languageId] ?? '';
                $nowMissing = TranslationContentHelper::isEffectivelyEmpty($now);
                $liveMissing = TranslationContentHelper::isEffectivelyEmpty($live);
                if ($nowMissing && $liveMissing) {
                    continue;
                }
                if ($now !== $live) {
                    $differs = true;
                    $languages[$languageId] = $languageId;
                }
            }
            if ($differs) {
                ++$units;
            }
        }
        sort($languages);

        return ['units' => $units, 'languages' => $languages];
    }
}
