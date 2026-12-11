<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PageProperty;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The SQL of `page_properties`: the language-less values of a page's fields. Only
 * {@see \App\Service\Text\PropertyStore} calls the mutating methods.
 *
 * @extends ServiceEntityRepository<PageProperty>
 */
class PagePropertyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PageProperty::class);
    }

    /**
     * The properties of pages, by field name.
     *
     * @param list<int> $pageIds
     * @param list<string>|null $fieldNames only these fields; null = every field
     *
     * @return array<int, array<string, array{field_id: int, content: string}>> page id => field name => value
     */
    public function fetchForPages(array $pageIds, ?array $fieldNames = null): array
    {
        if ($pageIds === [] || $fieldNames === []) {
            return [];
        }

        $sql = 'SELECT pp.id_pages, pp.id_fields, f.name, pp.content FROM page_properties pp '
            . 'INNER JOIN fields f ON f.id = pp.id_fields WHERE pp.id_pages IN (:pages)';
        $params = ['pages' => $pageIds];
        $types = ['pages' => ArrayParameterType::INTEGER];
        if ($fieldNames !== null) {
            $sql .= ' AND f.name IN (:names)';
            $params['names'] = $fieldNames;
            $types['names'] = ArrayParameterType::STRING;
        }

        $byOwner = [];
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $content = $row['content'] ?? '';
            $byOwner[is_numeric($row['id_pages'] ?? null) ? (int) $row['id_pages'] : 0][$name] = [
                'field_id' => is_numeric($row['id_fields'] ?? null) ? (int) $row['id_fields'] : 0,
                'content' => is_scalar($content) ? (string) $content : '',
            ];
        }

        return $byOwner;
    }

    /** Writes one property; a second write replaces its content. */
    public function upsert(int $pageId, int $fieldId, string $content): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO page_properties (id_pages, id_fields, content) VALUES (:page, :field, :content) AS incoming '
            . 'ON DUPLICATE KEY UPDATE content = incoming.content',
            ['page' => $pageId, 'field' => $fieldId, 'content' => $content],
            ['page' => ParameterType::INTEGER, 'field' => ParameterType::INTEGER],
        );
    }

    /** Deletes one property of a page. */
    public function delete(int $pageId, int $fieldId): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM page_properties WHERE id_pages = :page AND id_fields = :field',
            ['page' => $pageId, 'field' => $fieldId],
            ['page' => ParameterType::INTEGER, 'field' => ParameterType::INTEGER],
        );
    }

    /** Deletes every property of a page. */
    public function deletePage(int $pageId): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM page_properties WHERE id_pages = :page',
            ['page' => $pageId],
            ['page' => ParameterType::INTEGER],
        );
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
