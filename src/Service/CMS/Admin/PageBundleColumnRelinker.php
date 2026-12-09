<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Entity\Section;
use App\Entity\SectionsFieldsTranslation;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\FormListConfigReader;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\Core\BaseService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relinks the columns of imported data views to the inputs of the imported forms: the `fields_map` and
 * `fields_map_labels` of an entry table, and the columns of a list. A bundle names a column by its input name;
 * the new form inputs have new ids, so the names are rewritten to the new `section_<id>` field keys once the
 * forms and their tables exist.
 */
class PageBundleColumnRelinker extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SectionRepository $sectionRepository,
        private readonly FormListPortability $listPortability,
        private readonly FormListConfigValidator $listValidator,
        private readonly FormListConfigReader $listReader,
    ) {
    }

    /**
     * Give the imported lists the column keys of the form inputs the import has
     * created (the bundle names the columns by input name), then check each list
     * the way a save would: a bundle whose list cannot work with its data fails
     * the import instead of importing a list that shows an error.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     */
    public function relinkListColumns(array $newSectionIds, array $sourceNameToNewId): void
    {
        $sourceNames = array_flip($sourceNameToNewId);
        foreach ($newSectionIds as $sectionId) {
            $section = $this->sectionRepository->find($sectionId);
            $style = $section?->getStyle()?->getName();
            if ($section === null || $style === null || !in_array($style, StyleNames::LIST_STYLE_NAMES, true)) {
                continue;
            }

            $this->listPortability->relink($sectionId);

            $problems = $this->listValidator->problems($sectionId, $style, $this->listReader->rawFields($sectionId));
            if ($problems !== []) {
                $name = $sourceNames[$sectionId] ?? $section->getName();
                throw new ServiceException(
                    sprintf('Import failed: the list "%s" cannot work with its data: %s', $name, $problems[0]['message']),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['section_name' => $name, 'issues' => $problems]
                );
            }
        }
    }

    /**
     * Rewrite entry-table `fields_map` / `fields_map_labels` from portable
     * logical column names (bundle `data_tables[].columns`) to immutable field_keys
     * after the owner form section and its data table exist.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     */
    public function relinkEntryTableFieldsMap(array $newSectionIds, array $sourceNameToNewId): void
    {
        $touched = false;
        foreach ($newSectionIds as $sectionId) {
            $section = $this->sectionRepository->find($sectionId);
            if (!$section instanceof Section || $section->getStyle()?->getName() !== StyleNames::STYLE_ENTRY_TABLE) {
                continue;
            }

            $dataTableTranslation = $this->findSectionFieldTranslation($sectionId, 'data_table');
            if ($dataTableTranslation === null) {
                continue;
            }

            // After {@see PageBundleOwnerTokens::relinkEntryTableDataTables()} the field stores a
            // `data_tables.id`, not the owner form section id.
            $dataTableId = (int) $dataTableTranslation->getContent();
            if ($dataTableId <= 0) {
                continue;
            }

            $dataTable = $this->entityManager->getRepository(DataTable::class)->find($dataTableId);
            if (!$dataTable instanceof DataTable) {
                continue;
            }

            $ownerSectionId = (int) $dataTable->getName();
            if ($ownerSectionId <= 0) {
                continue;
            }

            $ownerSection = $this->sectionRepository->find($ownerSectionId);
            if (!$ownerSection instanceof Section) {
                continue;
            }

            $nameToFieldKey = $this->buildLogicalNameToFieldKeyMap($ownerSection);
            if ($nameToFieldKey === []) {
                continue;
            }

            $fieldsMapTranslation = $this->findSectionFieldTranslation($sectionId, 'fields_map');
            if ($fieldsMapTranslation !== null) {
                $rewritten = $this->rewriteFieldsMapCatalog((string) $fieldsMapTranslation->getContent(), $nameToFieldKey);
                if ($rewritten !== null) {
                    $fieldsMapTranslation->setContent($rewritten);
                    $this->entityManager->persist($fieldsMapTranslation);
                    $touched = true;
                }
            }

            $labelTranslationsResult = $this->entityManager->getRepository(SectionsFieldsTranslation::class)
                ->createQueryBuilder('t')
                ->join('t.field', 'f')
                ->where('t.section = :sectionId')
                ->andWhere('f.name = :fieldName')
                ->setParameter('sectionId', $sectionId)
                ->setParameter('fieldName', 'fields_map_labels')
                ->getQuery()
                ->getResult();

            $labelTranslations = is_array($labelTranslationsResult) ? $labelTranslationsResult : [];
            foreach ($labelTranslations as $labelTranslation) {
                if (!$labelTranslation instanceof SectionsFieldsTranslation) {
                    continue;
                }
                $rewrittenLabels = $this->rewriteFieldsMapLabels((string) $labelTranslation->getContent(), $nameToFieldKey);
                if ($rewrittenLabels !== null) {
                    $labelTranslation->setContent($rewrittenLabels);
                    $this->entityManager->persist($labelTranslation);
                    $touched = true;
                }
            }
        }

        if ($touched) {
            $this->entityManager->flush();
        }
    }

    private function findSectionFieldTranslation(int $sectionId, string $fieldName): ?SectionsFieldsTranslation
    {
        $translation = $this->entityManager->getRepository(SectionsFieldsTranslation::class)
            ->createQueryBuilder('t')
            ->join('t.field', 'f')
            ->where('t.section = :sectionId')
            ->andWhere('f.name = :fieldName')
            ->setParameter('sectionId', $sectionId)
            ->setParameter('fieldName', $fieldName)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $translation instanceof SectionsFieldsTranslation ? $translation : null;
    }

    /**
     * @return array<string, string> logical input name => field_key
     */
    private function buildLogicalNameToFieldKeyMap(Section $ownerSection): array
    {
        $map = [
            'record_id' => 'record_id',
            'entry_date' => 'entry_date',
        ];

        /** @var list<SectionsHierarchy> $links */
        $links = $this->entityManager->getRepository(SectionsHierarchy::class)
            ->findBy(['parentSection' => $ownerSection]);

        foreach ($links as $link) {
            $child = $link->getChildSection();
            if (!$child instanceof Section) {
                continue;
            }
            $childId = (int) $child->getId();
            if ($childId <= 0) {
                continue;
            }
            $nameTranslation = $this->findSectionFieldTranslation($childId, 'name');
            if ($nameTranslation === null) {
                continue;
            }
            $inputName = trim((string) $nameTranslation->getContent());
            if ($inputName === '') {
                continue;
            }
            $map[$inputName] = 'section_' . $childId;
        }

        return $map;
    }

    /**
     * @param array<string, string> $nameToFieldKey
     */
    private function rewriteFieldsMapCatalog(string $raw, array $nameToFieldKey): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        try {
            $parsed = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $keys = [];
        if (is_array($parsed) && array_is_list($parsed)) {
            foreach ($parsed as $item) {
                if (!is_string($item) || trim($item) === '') {
                    continue;
                }
                $logical = trim($item);
                $keys[] = $nameToFieldKey[$logical] ?? $logical;
            }
        } elseif (is_array($parsed)) {
            foreach ($parsed as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $logical = trim($this->asString($item['field_name'] ?? ''));
                if ($logical === '') {
                    continue;
                }
                $keys[] = $nameToFieldKey[$logical] ?? $logical;
            }
        }

        if ($keys === []) {
            return null;
        }

        $encoded = json_encode($keys);

        return $encoded === false ? null : $encoded;
    }

    /**
     * @param array<string, string> $nameToFieldKey
     */
    private function rewriteFieldsMapLabels(string $raw, array $nameToFieldKey): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        try {
            $parsed = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($parsed)) {
            return null;
        }

        $rewritten = [];
        foreach ($parsed as $key => $label) {
            if (!is_string($key) || !is_string($label)) {
                continue;
            }
            $fieldKey = $nameToFieldKey[$key] ?? $key;
            $rewritten[$fieldKey] = $label;
        }

        if ($rewritten === []) {
            return null;
        }

        $encoded = json_encode($rewritten);

        return $encoded === false ? null : $encoded;
    }
}
