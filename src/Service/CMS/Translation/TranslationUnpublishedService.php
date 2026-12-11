<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Translation\Kind\PageTranslationAdapter;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Text\TextStore;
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
 * translatable text. Settings pages (page type kind `settings`) are read live, have no draft and are left out.
 * Publishing uses the existing publish route.
 */
final class TranslationUnpublishedService
{
    public function __construct(
        private readonly TranslationAccess $access,
        private readonly TranslationResolver $resolver,
        private readonly TranslationReader $reader,
        private readonly PageEditLockService $pageLocks,
        private readonly EntityManagerInterface $entityManager,
        private readonly TextStore $texts,
    ) {
    }

    /**
     * @return array{pages: list<array{page_id: int, keyword: string, title: string, languages: list<int>, changed_units: int, can_publish: bool, locked_by: array{user_id: int, name: string}|null}>}
     */
    public function pages(): array
    {
        $caller = $this->access->caller();
        if (!$caller->readsKind(TranslationKind::PAGE)) {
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
            'SELECT p.id, p.keyword
             FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types
             WHERE p.deleted_at IS NULL AND pt.kind <> \'settings\''
                . ($readable === null ? '' : ' AND p.id IN (:ids)')
                . ' ORDER BY p.keyword',
            $readable === null ? [] : ['ids' => $readable],
            $readable === null ? [] : ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $keywords[Rows::int($row['id'] ?? 0)] = Rows::string($row['keyword'] ?? '');
        }
        if ($keywords === []) {
            return ['pages' => []];
        }
        $ids = array_keys($keywords);

        $textFields = $this->textFieldNames();
        $draft = $this->draftTexts($ids, $textFields);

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
     * The names of the fields that hold translatable text (`translatable = 1`, a text type).
     *
     * @return array<string, true>
     */
    private function textFieldNames(): array
    {
        $names = [];
        foreach ($this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT f.name FROM fields f INNER JOIN field_types ft ON ft.id = f.id_field_types
             WHERE f.translatable = 1 AND ft.name IN (:types)',
            ['types' => array_keys(PageTranslationAdapter::TEXT_FIELD_TYPES)],
            ['types' => ArrayParameterType::STRING],
        ) as $name) {
            $names[Rows::string($name)] = true;
        }

        return $names;
    }

    /**
     * The draft texts of the pages: page id => text key => language id => value. The keys are `field:<name>` (the
     * texts of the page) and `section:<id>:<key>`, so the same text has the same key in the published copy. Every
     * page field waits for the publish; only the settings pages are live and they are left out above.
     *
     * @param list<int> $ids
     * @param array<string, true> $textFields
     * @return array<int, array<string, array<int, string>>>
     */
    private function draftTexts(array $ids, array $textFields): array
    {
        $texts = [];

        foreach ($this->texts->all(TextStore::OWNER_PAGE, $ids) as $pageId => $byKey) {
            foreach ($byKey as $key => $byLanguage) {
                if (!isset($textFields[(string) $key])) {
                    continue;
                }
                foreach ($byLanguage as $languageId => $content) {
                    $texts[$pageId]['field:' . $key][$languageId] = $content;
                }
            }
        }

        /** @var array<int, list<int>> $pagesOfSection */
        $pagesOfSection = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE tree (page_id, section_id) AS (
                 SELECT rps.id_pages, rps.id_sections FROM rel_pages_sections rps WHERE rps.id_pages IN (:ids)
                 UNION
                 SELECT t.page_id, h.id_child_section FROM tree t INNER JOIN rel_sections_hierarchy h ON h.id_parent_section = t.section_id
             )
             SELECT t.page_id AS page_id, t.section_id AS section_id FROM tree t',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $pagesOfSection[Rows::int($row['section_id'] ?? 0)][] = Rows::int($row['page_id'] ?? 0);
        }

        foreach ($this->texts->all(TextStore::OWNER_SECTION, array_keys($pagesOfSection)) as $sectionId => $byKey) {
            foreach ($byKey as $key => $byLanguage) {
                if (!self::isTextKey((string) $key, $textFields)) {
                    continue;
                }
                foreach ($pagesOfSection[$sectionId] ?? [] as $pageId) {
                    foreach ($byLanguage as $languageId => $content) {
                        $texts[$pageId]['section:' . $sectionId . ':' . $key][$languageId] = $content;
                    }
                }
            }
        }

        return $texts;
    }

    /**
     * Whether a key of a section holds a text a translator edits: a text field of a text type, or the text of an item
     * of a structured property (`options.A`: the dot always separates segments, see {@see \App\Service\Text\TextKey}).
     *
     * @param array<string, true> $textFields
     */
    private static function isTextKey(string $key, array $textFields): bool
    {
        return isset($textFields[$key]) || str_contains($key, '.');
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
            if (!is_array($byLanguage) || !isset($textFields[(string) $name])) {
                continue;
            }
            foreach ($byLanguage as $languageId => $content) {
                if ((int) $languageId > 0 && is_scalar($content)) {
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
                if ((int) $languageId <= 0 || !is_array($byField)) {
                    continue;
                }
                foreach ($byField as $name => $entry) {
                    if (!self::isTextKey((string) $name, $textFields) || !is_array($entry) || !is_scalar($entry['content'] ?? null)) {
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
