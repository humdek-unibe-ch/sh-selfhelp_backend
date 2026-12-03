<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\SectionsFieldsTranslation;
use App\Service\CMS\Translation\TranslationResolver;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SectionsFieldsTranslation>
 */
class SectionsFieldsTranslationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SectionsFieldsTranslation::class);
    }

    /**
     * Fetch all section field translations for a list of section IDs and specific language
     *
     * @param list<int> $sectionIds Array of section IDs
     * @param int $languageId Language ID
     * @return array<int|string, array<string, array{content: mixed, meta: mixed}>> Associative array with section_id as key and translations as values
     */
    public function fetchTranslationsForSections(array $sectionIds, int $languageId): array
    {
        if (empty($sectionIds)) {
            return [];
        }

        $qb = $this->createQueryBuilder('sft')
            ->select('s.id AS section_id, f.id AS field_id, f.name AS field_name, l.locale AS locale, sft.content, sft.meta')
            ->leftJoin('sft.section', 's')
            ->leftJoin('sft.field', 'f')
            ->leftJoin('sft.language', 'l')
            ->where('s.id IN (:sectionIds)')
            ->andWhere('l.id = :languageId')
            ->setParameter('sectionIds', $sectionIds)
            ->setParameter('languageId', $languageId);

        /** @var list<array{section_id: int|string, field_id: int|string, field_name: string, locale: string, content: mixed, meta: mixed}> $results */
        $results = $qb->getQuery()->getResult();
        
        // Organize results by section_id
        $translations = [];
        foreach ($results as $result) {
            $sectionId = $result['section_id'];
            if (!isset($translations[$sectionId])) {
                $translations[$sectionId] = [];
            }
            
            $translations[$sectionId][$result['field_name']] = [
                'content' => $result['content'],
                'meta' => $result['meta']
            ];
        }
        
        return $translations;
    }

    /**
     * Fetch the section field translations of a list of sections along a language chain.
     *
     * One query reads every language of the chain; each field then takes the first
     * language of the chain whose content is not missing (absent, null, `''` or an
     * effectively empty rich-text wrapper such as `<p class="single-line-paragraph"></p>`
     * or `<p><br></p>`; see {@see TranslationResolver::pickEntryAlong()}). A field with
     * no value anywhere along the chain is not in the result.
     *
     * The chain comes from {@see TranslationResolver::chain()}: this repository
     * neither builds it nor reads the CMS default language. Property fields
     * (stored under id 1) are read with {@see self::fetchTranslationsForSections()}.
     *
     * @param list<int> $sectionIds Array of section IDs
     * @param list<int> $chain Language ids to read, in order
     * @return array<int|string, array<string, array{content: mixed, meta: mixed}>> Associative array with section_id as key and translations as values
     */
    public function fetchTranslationsForSectionsWithFallback(array $sectionIds, array $chain): array
    {
        if ($sectionIds === [] || $chain === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('sft')
            ->select('IDENTITY(sft.section) AS section_id, f.name AS field_name, IDENTITY(sft.language) AS language_id, sft.content, sft.meta')
            ->innerJoin('sft.field', 'f')
            ->where('IDENTITY(sft.section) IN (:sectionIds)')
            ->andWhere('IDENTITY(sft.language) IN (:chain)')
            ->setParameter('sectionIds', $sectionIds)
            ->setParameter('chain', $chain);

        /** @var list<array{section_id: int|string, field_name: string, language_id: int|string, content: mixed, meta: mixed}> $rows */
        $rows = $qb->getQuery()->getResult();

        /** @var array<int|string, array<string, array<int, array{content: mixed, meta: mixed}>>> $bySection */
        $bySection = [];
        foreach ($rows as $row) {
            $bySection[$row['section_id']][$row['field_name']][(int) $row['language_id']] = [
                'content' => $row['content'],
                'meta' => $row['meta'],
            ];
        }

        $translations = [];
        foreach ($bySection as $sectionId => $fields) {
            foreach ($fields as $fieldName => $entriesByLanguage) {
                $entry = TranslationResolver::pickEntryAlong($entriesByLanguage, $chain);
                if ($entry !== null) {
                    $translations[$sectionId][$fieldName] = $entry;
                }
            }
        }

        return $translations;
    }
}
