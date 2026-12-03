<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\PagesFieldsTranslation;
use App\Service\CMS\Translation\TranslationResolver;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PagesFieldsTranslation>
 */
class PagesFieldsTranslationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PagesFieldsTranslation::class);
    }

    /**
     * Fetch all page field translations for a list of page IDs and specific language
     * Only fetches translations for fields with display=1 (title fields)
     *
     * @param list<int> $pageIds Array of page IDs
     * @param int $languageId Language ID
     * @return array<int|string, array<string, mixed>> Associative array with page_id as key and translations as values
     */
    public function fetchTitleTranslationsForPages(array $pageIds, int $languageId): array
    {
        if (empty($pageIds)) {
            return [];
        }

        $qb = $this->createQueryBuilder('pft')
            ->select('p.id AS page_id, f.id AS field_id, f.name AS field_name, pft.content')
            ->leftJoin('pft.page', 'p')
            ->leftJoin('pft.field', 'f')
            ->leftJoin('pft.language', 'l')
            ->where('p.id IN (:pageIds)')
            ->andWhere('l.id = :languageId')
            ->andWhere('f.display = true') // Only display fields (title fields)
            ->setParameter('pageIds', $pageIds)
            ->setParameter('languageId', $languageId);

        /** @var list<array{page_id: int|string, field_id: int|string, field_name: string, content: mixed}> $results */
        $results = $qb->getQuery()->getResult();
        
        // Organize results by page_id
        $translations = [];
        foreach ($results as $result) {
            $pageId = $result['page_id'];
            if (!isset($translations[$pageId])) {
                $translations[$pageId] = [];
            }
            
            $translations[$pageId][$result['field_name']] = $result['content'];
        }
        
        return $translations;
    }

    /**
     * Fetch page PROPERTY field values (display = 0) by field name for a list of
     * pages, in one query. Property fields are non-translatable and normally
     * stored as a single row; when several language rows exist the lowest
     * language id wins deterministically, and an empty lower-language value is
     * superseded by a non-empty higher-language one.
     *
     * Used to project page property fields (e.g. `icon`, `mobile_icon`,
     * `icon`, `mobile_icon`, `search_visibility`) into the ACL-filtered page tree
     * without an N+1 per page and without touching the `get_user_acl` procedure.
     *
     * @param list<int> $pageIds Array of page IDs
     * @param list<string> $fieldNames Property field names to fetch
     * @return array<int, array<string, string|null>> page_id => [field_name => content]
     */
    public function fetchPropertyFieldsForPages(array $pageIds, array $fieldNames): array
    {
        if (empty($pageIds) || empty($fieldNames)) {
            return [];
        }

        $qb = $this->createQueryBuilder('pft')
            ->select('p.id AS page_id, f.name AS field_name, l.id AS language_id, pft.content')
            ->leftJoin('pft.page', 'p')
            ->leftJoin('pft.field', 'f')
            ->leftJoin('pft.language', 'l')
            ->where('p.id IN (:pageIds)')
            ->andWhere('f.name IN (:fieldNames)')
            ->setParameter('pageIds', $pageIds)
            ->setParameter('fieldNames', $fieldNames)
            ->orderBy('l.id', 'ASC');

        /** @var list<array{page_id: int|string, field_name: string, language_id: int|string|null, content: mixed}> $results */
        $results = $qb->getQuery()->getResult();

        $values = [];
        foreach ($results as $result) {
            $pageId = (int) $result['page_id'];
            $name = $result['field_name'];
            $content = $result['content'];
            if (is_string($content)) {
                $stringContent = $content;
            } elseif (is_scalar($content)) {
                $stringContent = (string) $content;
            } else {
                $stringContent = null;
            }

            if (!isset($values[$pageId])) {
                $values[$pageId] = [];
            }

            $existing = $values[$pageId][$name] ?? null;
            if (!array_key_exists($name, $values[$pageId]) || $existing === null || $existing === '') {
                $values[$pageId][$name] = $stringContent;
            }
        }

        return $values;
    }

    /**
     * Fetch every display-field text (title/description) of the given pages in
     * ALL languages, flattened per page. Used by the public search so a query
     * typed in any site language finds the page ("Impressum" also matches the
     * English UI), while the hit itself is still rendered in the current
     * language.
     *
     * @param list<int> $pageIds
     * @return array<int, list<string>> page_id => distinct non-empty texts across languages
     */
    public function fetchDisplayFieldTextsAllLanguages(array $pageIds): array
    {
        if (empty($pageIds)) {
            return [];
        }

        $qb = $this->createQueryBuilder('pft')
            ->select('p.id AS page_id, pft.content')
            ->leftJoin('pft.page', 'p')
            ->leftJoin('pft.field', 'f')
            ->where('p.id IN (:pageIds)')
            ->andWhere('f.display = true')
            ->setParameter('pageIds', $pageIds);

        /** @var list<array{page_id: int|string, content: mixed}> $results */
        $results = $qb->getQuery()->getResult();

        $texts = [];
        foreach ($results as $result) {
            $content = $result['content'];
            if (!is_string($content) || trim($content) === '') {
                continue;
            }
            $pageId = (int) $result['page_id'];
            $texts[$pageId] ??= [];
            if (!in_array($content, $texts[$pageId], true)) {
                $texts[$pageId][] = $content;
            }
        }

        return $texts;
    }

    /**
     * Fetch the `title` field of the given pages in every language, keyed by
     * page and language. Lets admin pickers label pages in the admin's current
     * UI language without a per-language refetch.
     *
     * @param list<int> $pageIds
     * @return array<int, array<int, string>> page_id => [language_id => title]
     */
    public function fetchTitleByLanguageForPages(array $pageIds): array
    {
        if (empty($pageIds)) {
            return [];
        }

        $qb = $this->createQueryBuilder('pft')
            ->select('p.id AS page_id, l.id AS language_id, pft.content')
            ->leftJoin('pft.page', 'p')
            ->leftJoin('pft.field', 'f')
            ->leftJoin('pft.language', 'l')
            ->where('p.id IN (:pageIds)')
            ->andWhere("f.name = 'title'")
            ->andWhere('f.display = true')
            ->setParameter('pageIds', $pageIds);

        /** @var list<array{page_id: int|string, language_id: int|string|null, content: mixed}> $results */
        $results = $qb->getQuery()->getResult();

        $titles = [];
        foreach ($results as $result) {
            $content = $result['content'];
            if (!is_string($content) || trim($content) === '' || $result['language_id'] === null) {
                continue;
            }
            $titles[(int) $result['page_id']][(int) $result['language_id']] = $content;
        }

        return $titles;
    }

    /**
     * The named fields of one page in every language, for the version snapshot.
     *
     * @param list<string> $fieldNames
     * @return array<string, array<int, string>> field name => [language id => content]
     */
    public function fetchFieldsByLanguageForPage(int $pageId, array $fieldNames): array
    {
        if (empty($fieldNames)) {
            return [];
        }

        $qb = $this->createQueryBuilder('pft')
            ->select('f.name AS field_name, l.id AS language_id, pft.content')
            ->innerJoin('pft.field', 'f')
            ->innerJoin('pft.language', 'l')
            ->where('IDENTITY(pft.page) = :pageId')
            ->andWhere('f.name IN (:fieldNames)')
            ->setParameter('pageId', $pageId)
            ->setParameter('fieldNames', $fieldNames)
            ->orderBy('f.name', 'ASC')
            ->addOrderBy('l.id', 'ASC');

        /** @var list<array{field_name: string, language_id: int|string, content: mixed}> $rows */
        $rows = $qb->getQuery()->getResult();

        $fields = [];
        foreach ($rows as $row) {
            if (is_scalar($row['content'])) {
                $fields[$row['field_name']][(int) $row['language_id']] = (string) $row['content'];
            }
        }

        return $fields;
    }

    /**
     * Fetch the display-field texts (title, description) of a list of pages along a
     * language chain. Only fetches translations for fields with display=1.
     *
     * One query reads every language of the chain; each field then takes the first
     * language of the chain whose content is not missing (absent, null, `''` or an
     * effectively empty rich-text wrapper such as `<p></p>` or
     * `<p class="single-line-paragraph"></p>`; see {@see TranslationResolver::pickAlong()}).
     * Every requested page has an entry; a field with no value anywhere along the
     * chain is not in it.
     *
     * The chain comes from {@see TranslationResolver::chain()}: this repository
     * neither builds it nor reads the CMS default language.
     *
     * @param list<int> $pageIds Array of page IDs
     * @param list<int> $chain Language ids to read, in order
     * @return array<int|string, array<string, mixed>> Associative array with page_id as key and translations as values
     */
    public function fetchTitleTranslationsWithFallback(array $pageIds, array $chain): array
    {
        if ($pageIds === []) {
            return [];
        }

        $translations = [];
        foreach ($pageIds as $pageId) {
            $translations[$pageId] = [];
        }
        if ($chain === []) {
            return $translations;
        }

        $qb = $this->createQueryBuilder('pft')
            ->select('IDENTITY(pft.page) AS page_id, f.name AS field_name, IDENTITY(pft.language) AS language_id, pft.content')
            ->innerJoin('pft.field', 'f')
            ->where('IDENTITY(pft.page) IN (:pageIds)')
            ->andWhere('IDENTITY(pft.language) IN (:chain)')
            ->andWhere('f.display = true') // Only display fields (title fields)
            ->setParameter('pageIds', $pageIds)
            ->setParameter('chain', $chain);

        /** @var list<array{page_id: int|string, field_name: string, language_id: int|string, content: mixed}> $rows */
        $rows = $qb->getQuery()->getResult();

        /** @var array<int|string, array<string, array<int, string|null>>> $byPage */
        $byPage = [];
        foreach ($rows as $row) {
            $content = $row['content'];
            $byPage[$row['page_id']][$row['field_name']][(int) $row['language_id']] = is_string($content) ? $content : null;
        }

        foreach ($byPage as $pageId => $fields) {
            foreach ($fields as $fieldName => $valuesByLanguage) {
                $value = TranslationResolver::pickAlong($valuesByLanguage, $chain);
                if ($value !== null) {
                    $translations[$pageId][$fieldName] = $value;
                }
            }
        }

        return $translations;
    }
} 