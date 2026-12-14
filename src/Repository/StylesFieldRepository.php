<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\StylesField;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StylesField>
 */
class StylesFieldRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StylesField::class);
    }

    /**
     * Find default values for all fields of multiple styles in a single query
     * This method eliminates N+1 queries when fetching default values for multiple styles
     *
     * @param list<int> $styleIds Array of style IDs
     * @return array<int|string, array<string, mixed>> Nested associative array with style ID as first key, field name as second key, and default value as value
     */
    public function findDefaultValuesByStyleIds(array $styleIds): array
    {
        if (empty($styleIds)) {
            return [];
        }

        $qb = $this->createQueryBuilder('sf')
            ->select('s.id AS style_id, f.name AS field_name, sf.defaultValue')
            ->leftJoin('sf.field', 'f')
            ->leftJoin('sf.style', 's')
            ->where('sf.style IN (:styleIds)')
            ->setParameter('styleIds', $styleIds);

        /** @var list<array{style_id: int|string, field_name: string, defaultValue: mixed}> $results */
        $results = $qb->getQuery()->getResult();
        
        // Organize results by style ID and field name
        $defaultValuesByStyle = [];
        foreach ($results as $result) {
            $styleId = $result['style_id'];
            $fieldName = $result['field_name'];
            $defaultValue = $result['defaultValue'];
            
            if (!isset($defaultValuesByStyle[$styleId])) {
                $defaultValuesByStyle[$styleId] = [];
            }
            
            $defaultValuesByStyle[$styleId][$fieldName] = $defaultValue;
        }
        
        return $defaultValuesByStyle;
    }

    /**
     * The editor's title, the field type and whether the field is translated (one
     * value per language) for every field of the named styles, so a page version
     * comparison can name a field the way the section inspector does.
     *
     * @param list<string> $styleNames
     * @return array<string, array<string, array{title: string|null, type: string|null, translatable: bool}>> style name => field name => info
     */
    public function findFieldInfoByStyleNames(array $styleNames): array
    {
        if ($styleNames === []) {
            return [];
        }

        /** @var list<array{style_name: string, field_name: string, title: string|null, type_name: string|null, translatable: bool|int|string}> $rows */
        $rows = $this->createQueryBuilder('sf')
            ->select('s.name AS style_name, f.name AS field_name, sf.title AS title, ft.name AS type_name, f.translatable AS translatable')
            ->innerJoin('sf.style', 's')
            ->innerJoin('sf.field', 'f')
            ->leftJoin('f.type', 'ft')
            ->where('s.name IN (:styleNames)')
            ->setParameter('styleNames', $styleNames)
            ->getQuery()
            ->getResult();

        $info = [];
        foreach ($rows as $row) {
            $title = $row['title'] !== null && trim($row['title']) !== '' ? $row['title'] : null;
            $info[$row['style_name']][$row['field_name']] = [
                'title' => $title,
                'type' => $row['type_name'],
                'translatable' => (bool) $row['translatable'],
            ];
        }

        return $info;
    }
}
