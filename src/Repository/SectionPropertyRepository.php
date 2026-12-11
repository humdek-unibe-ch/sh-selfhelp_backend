<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SectionProperty;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The SQL of `section_properties`: the language-less values of a section's fields. Only
 * {@see \App\Service\Text\PropertyStore} calls the mutating methods.
 *
 * @extends ServiceEntityRepository<SectionProperty>
 */
class SectionPropertyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SectionProperty::class);
    }

    /**
     * The properties of sections, by field name.
     *
     * @param list<int> $sectionIds
     * @param list<string>|null $fieldNames only these fields; null = every field
     *
     * @return array<int, array<string, array{field_id: int, content: string}>> section id => field name => value
     */
    public function fetchForSections(array $sectionIds, ?array $fieldNames = null): array
    {
        if ($sectionIds === [] || $fieldNames === []) {
            return [];
        }

        $sql = 'SELECT sp.id_sections, sp.id_fields, f.name, sp.content FROM section_properties sp '
            . 'INNER JOIN fields f ON f.id = sp.id_fields WHERE sp.id_sections IN (:sections)';
        $params = ['sections' => $sectionIds];
        $types = ['sections' => ArrayParameterType::INTEGER];
        if ($fieldNames !== null) {
            $sql .= ' AND f.name IN (:names)';
            $params['names'] = $fieldNames;
            $types['names'] = ArrayParameterType::STRING;
        }

        $byOwner = [];
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $content = $row['content'] ?? '';
            $byOwner[is_numeric($row['id_sections'] ?? null) ? (int) $row['id_sections'] : 0][$name] = [
                'field_id' => is_numeric($row['id_fields'] ?? null) ? (int) $row['id_fields'] : 0,
                'content' => is_scalar($content) ? (string) $content : '',
            ];
        }

        return $byOwner;
    }

    /**
     * The property of one field in every section that has it (a scan of one setting, for example every `data_config`).
     *
     * @return array<int, string> section id => content
     */
    public function fetchAllOfField(string $fieldName): array
    {
        $values = [];
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT sp.id_sections, sp.content FROM section_properties sp INNER JOIN fields f ON f.id = sp.id_fields WHERE f.name = :name',
            ['name' => $fieldName],
        );
        foreach ($rows as $row) {
            $content = $row['content'] ?? '';
            $values[is_numeric($row['id_sections'] ?? null) ? (int) $row['id_sections'] : 0] = is_scalar($content) ? (string) $content : '';
        }

        return $values;
    }

    /** Writes one property; a second write replaces its content. */
    public function upsert(int $sectionId, int $fieldId, string $content): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO section_properties (id_sections, id_fields, content) VALUES (:section, :field, :content) AS incoming '
            . 'ON DUPLICATE KEY UPDATE content = incoming.content',
            ['section' => $sectionId, 'field' => $fieldId, 'content' => $content],
            ['section' => ParameterType::INTEGER, 'field' => ParameterType::INTEGER],
        );
    }

    /** Deletes one property of a section. */
    public function delete(int $sectionId, int $fieldId): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM section_properties WHERE id_sections = :section AND id_fields = :field',
            ['section' => $sectionId, 'field' => $fieldId],
            ['section' => ParameterType::INTEGER, 'field' => ParameterType::INTEGER],
        );
    }

    /** Deletes every property of a section. */
    public function deleteSection(int $sectionId): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM section_properties WHERE id_sections = :section',
            ['section' => $sectionId],
            ['section' => ParameterType::INTEGER],
        );
    }

    /** Copies every property of one section to another (a duplicate). The target must have none yet. */
    public function copySection(int $fromId, int $toId): int
    {
        return (int) $this->connection()->executeStatement(
            'INSERT INTO section_properties (id_sections, id_fields, content) SELECT :to, id_fields, content FROM section_properties WHERE id_sections = :from',
            ['from' => $fromId, 'to' => $toId],
            ['from' => ParameterType::INTEGER, 'to' => ParameterType::INTEGER],
        );
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
