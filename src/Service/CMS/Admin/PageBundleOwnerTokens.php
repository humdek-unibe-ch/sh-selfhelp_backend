<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Section;
use App\Entity\SectionsFieldsTranslation;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\Core\BaseService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The portable link between a bundle's sections and the data tables they bind: the `@section:<owner name>`
 * token that stands in a bundle for an install-specific numeric table or section id.
 *
 * Export rewrites the numeric references to tokens ({@see rewriteExportTableRefs()}); validation lists the
 * owners a bundle names ({@see collectOwnerTokens()}); import resolves the tokens to the ids of the freshly
 * created sections and tables ({@see relinkOwnerTokens()}, {@see relinkEntryTableDataTables()}). Both
 * directions live here so the mapping has one home.
 */
class PageBundleOwnerTokens extends BaseService
{
    /**
     * Symbolic owner token written into a portable bundle in place of a numeric
     * `fields.data_table` reference, or of the `table` of a `data_config` entry of
     * a section that is not an entry style, that points at an in-bundle form
     * section. The numeric section id is install-specific and changes on import,
     * so the export rewrites `"table":"123"` to `"table":"@section:<owner section name>"`
     * and the import resolves it back to the freshly-created form section's id
     * (issue #30).
     */
    public const OWNER_TOKEN_PREFIX = '@section:';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SectionRepository $sectionRepository,
        private readonly DataService $dataService,
        private readonly DataTableService $dataTableService,
        private readonly PageBundleReader $reader,
    ) {
    }

    /**
     * Walk the raw hierarchical section tree (which still carries DB ids) and
     * record `section id -> name` plus a per-name count so the export can detect
     * a non-unique owner name (which would make the `@section:` token ambiguous
     * on import).
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param-out array<int, string> $idToName
     * @param-out array<string, int> $nameCounts
     */
    public function collectSectionIndex(array $sections, array &$idToName, array &$nameCounts): void
    {
        foreach ($sections as $section) {
            $id = $section['id'] ?? null;
            $name = $this->asString($section['section_name'] ?? '');
            if (is_numeric($id) && $name !== '') {
                // A section may legitimately appear on several bundle pages
                // (e.g. the wizard reuses the form section on the admin detail
                // page). Count each unique section id once so reuse is not
                // mistaken for an owner-name collision.
                if (!isset($idToName[(int) $id])) {
                    $idToName[(int) $id] = $name;
                    $nameCounts[$name] = ($nameCounts[$name] ?? 0) + 1;
                }
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectSectionIndex($this->reader->asSectionList($section['children']), $idToName, $nameCounts);
            }
        }
    }

    /**
     * Recursively rewrite every section's `global_fields.data_config` so a
     * numeric `table` that points at an in-bundle section becomes the portable
     * `@section:<owner name>` token. Records the owner section id so the caller
     * can export its table/rows. Throws if the owner name is not unique in the
     * bundle (the token could not be resolved deterministically on import).
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<int, array<string, mixed>> $sections
     * @param-out array<int, true> $ownerTableIds
     */
    public function rewriteExportTableRefs(array &$sections, array $idToName, array $nameCounts, array &$ownerTableIds): void
    {
        foreach ($sections as &$section) {
            $style = $this->asString($section['style_name'] ?? '');
            $globalFields = $section['global_fields'] ?? null;
            if (is_array($globalFields)) {
                $rawDataConfig = $globalFields['data_config'] ?? null;
                if (is_string($rawDataConfig) && $rawDataConfig !== '') {
                    $rewritten = $this->rewriteDataConfigForExport($rawDataConfig, $idToName, $nameCounts, $ownerTableIds);
                    if ($rewritten !== null) {
                        $globalFields['data_config'] = $rewritten;
                        $section['global_fields'] = $globalFields;
                    }
                }
            }
            if ($style !== StyleNames::STYLE_ENTRY_RECORD_FORM && $this->isDataTableFieldStyle($style)) {
                $this->rewriteEntryTableExportRef($section, $idToName, $nameCounts, $ownerTableIds);
            }
            if (is_array($section['children'] ?? null)) {
                $children = $this->reader->asSectionList($section['children']);
                $this->rewriteExportTableRefs($children, $idToName, $nameCounts, $ownerTableIds);
                $section['children'] = $children;
            }
        }
        unset($section);
    }

    /**
     * Make an `entry-table` section's `data_table` field portable: the stored
     * value is an install-specific numeric `data_tables.id`, so when the table
     * is owned by an in-bundle form section (its name is that section's id) the
     * exported field content becomes the `@section:<owner name>` token and the
     * owner is recorded for the bundle's `data_tables[]` block. References to
     * tables not owned by a bundled section are left numeric (they point at
     * install-local data the bundle cannot carry).
     *
     * @param array<string, mixed> $section
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<string, mixed> $section
     * @param-out array<int, true> $ownerTableIds
     */
    private function rewriteEntryTableExportRef(array &$section, array $idToName, array $nameCounts, array &$ownerTableIds): void
    {
        $fields = $section['fields'] ?? null;
        if (!is_array($fields) || !is_array($fields['data_table'] ?? null)) {
            return;
        }

        $changed = false;
        foreach ($fields['data_table'] as $locale => $entry) {
            if (!is_array($entry) || !is_numeric($entry['content'] ?? null)) {
                continue;
            }
            $dataTable = $this->dataService->getDataTableById((int) $entry['content']);
            if ($dataTable === null || !is_numeric($dataTable->getName())) {
                continue;
            }
            $ownerId = (int) $dataTable->getName();
            $ownerName = $idToName[$ownerId] ?? null;
            if ($ownerName === null) {
                continue;
            }
            if (($nameCounts[$ownerName] ?? 0) > 1) {
                $this->throwBadRequest(sprintf(
                    'Cannot export: the data-owning form section "%s" (id %d) shares its name with another section in the bundle, so its data link cannot be made portable. Rename it to a unique name and export again.',
                    $ownerName,
                    $ownerId
                ));
            }
            $entry['content'] = self::OWNER_TOKEN_PREFIX . $ownerName;
            $fields['data_table'][$locale] = $entry;
            $ownerTableIds[$ownerId] = true;
            $changed = true;
        }

        if ($changed) {
            $section['fields'] = $fields;
        }
    }

    /**
     * Rewrite a single `data_config` JSON string. Returns the new JSON when a
     * table reference was rewritten, or null when nothing changed.
     *
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<int, true> $ownerTableIds
     */
    private function rewriteDataConfigForExport(string $dataConfig, array $idToName, array $nameCounts, array &$ownerTableIds): ?string
    {
        $decoded = json_decode($dataConfig, true);
        if (!is_array($decoded)) {
            return null;
        }

        $changed = false;
        $walker = function (array &$node) use (&$walker, $idToName, $nameCounts, &$ownerTableIds, &$changed): void {
            foreach ($node as $key => &$value) {
                if ($key === 'table' && is_numeric($value) && isset($idToName[(int) $value])) {
                    $ownerId = (int) $value;
                    $ownerName = $idToName[$ownerId];
                    if (($nameCounts[$ownerName] ?? 0) > 1) {
                        $this->throwBadRequest(sprintf(
                            'Cannot export: the data-owning form section "%s" (id %d) shares its name with another section in the bundle, so its data link cannot be made portable. Rename it to a unique name and export again.',
                            $ownerName,
                            $ownerId
                        ));
                    }
                    $value = self::OWNER_TOKEN_PREFIX . $ownerName;
                    $ownerTableIds[$ownerId] = true;
                    $changed = true;
                } elseif (is_array($value)) {
                    $walker($value);
                }
            }
            unset($value);
        };
        $walker($decoded);

        if (!$changed) {
            return null;
        }

        $encoded = json_encode($decoded);

        return $encoded === false ? null : $encoded;
    }

    /**
     * Collect `section name -> numeric data_table id` for every entry-table
     * section in the tree whose binding was NOT rewritten to an owner token.
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, int> $numericRefs
     * @param-out array<string, int> $numericRefs
     */
    public function collectEntryTableNumericRefs(array $sections, array &$numericRefs): void
    {
        foreach ($sections as $section) {
            if ($this->isDataTableFieldStyle($this->asString($section['style_name'] ?? ''))) {
                $fields = $section['fields'] ?? null;
                $dataTable = is_array($fields) ? ($fields['data_table'] ?? null) : null;
                if (is_array($dataTable)) {
                    foreach ($dataTable as $entry) {
                        if (is_array($entry) && is_numeric($entry['content'] ?? null)) {
                            $name = $this->asString($section['section_name'] ?? '');
                            $numericRefs[$name !== '' ? $name : 'entry-table'] = (int) $entry['content'];
                            break;
                        }
                    }
                }
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectEntryTableNumericRefs($this->reader->asSectionList($section['children']), $numericRefs);
            }
        }
    }

    /**
     * Replace every `@section:<owner name>` owner token in the freshly-imported
     * sections' `data_config` with the owner's new section id. Runs after all
     * sections exist so cross-page references resolve. The owning section caches
     * were already dropped by the per-page section import and are not
     * re-populated before this rewrite, so no extra invalidation is needed.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     */
    public function relinkOwnerTokens(array $newSectionIds, array $sourceNameToNewId): void
    {
        $touched = false;
        foreach ($newSectionIds as $sectionId) {
            $section = $this->sectionRepository->find($sectionId);
            if (!$section instanceof Section) {
                continue;
            }
            $dataConfig = $section->getDataConfig();
            if (!is_string($dataConfig) || !str_contains($dataConfig, self::OWNER_TOKEN_PREFIX)) {
                continue;
            }
            $resolved = $this->resolveOwnerTokens($dataConfig, $sourceNameToNewId);
            $section->setDataConfig($resolved);
            $this->entityManager->persist($section);
            $touched = true;
        }

        if ($touched) {
            $this->entityManager->flush();
        }
    }

    /**
     * Replace every `@section:<owner name>` token stored in a freshly-imported
     * `entry-table` section's `data_table` field with the numeric id of the
     * owner's (freshly-created) data table. Runs after {@see PageBundleDataTables::restoreDataTables()}
     * so bundles that carry a `data_tables[]` block already have the table row;
     * for bundles without one the empty table is materialized here — the field
     * must hold a real `data_tables.id` either way.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     */
    public function relinkEntryTableDataTables(array $newSectionIds, array $sourceNameToNewId): void
    {
        $touched = false;
        foreach ($newSectionIds as $sectionId) {
            $section = $this->sectionRepository->find($sectionId);
            if (!$section instanceof Section) {
                continue;
            }
            $styleName = $section->getStyle()?->getName();
            if ($styleName === null || !$this->isDataTableFieldStyle($styleName)) {
                continue;
            }

            /** @var list<SectionsFieldsTranslation> $translations */
            $translations = $this->entityManager->getRepository(SectionsFieldsTranslation::class)
                ->createQueryBuilder('t')
                ->join('t.field', 'f')
                ->where('t.section = :sectionId')
                ->andWhere('f.name = :fieldName')
                ->setParameter('sectionId', $sectionId)
                ->setParameter('fieldName', 'data_table')
                ->getQuery()
                ->getResult();

            foreach ($translations as $translation) {
                $content = (string) $translation->getContent();
                if (!str_starts_with($content, self::OWNER_TOKEN_PREFIX)) {
                    continue;
                }
                $ownerName = substr($content, strlen(self::OWNER_TOKEN_PREFIX));
                $newOwnerId = $sourceNameToNewId[$ownerName] ?? null;
                if ($newOwnerId === null) {
                    throw new ServiceException(
                        sprintf('Import failed: data table link references owner section "%s" which is not part of this bundle.', $ownerName),
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        ['owner_section_name' => $ownerName]
                    );
                }

                $ownerSection = $this->sectionRepository->find($newOwnerId);
                $dataTable = $ownerSection instanceof Section
                    ? $this->dataTableService->createDataTableForFormSection($ownerSection)
                    : null;
                if ($dataTable === null) {
                    throw new ServiceException(
                        sprintf('Import failed: could not materialize the data table owned by section "%s".', $ownerName),
                        Response::HTTP_INTERNAL_SERVER_ERROR,
                        ['owner_section_name' => $ownerName]
                    );
                }

                $translation->setContent((string) $dataTable->getId());
                $this->entityManager->persist($translation);
                $touched = true;
            }
        }

        if ($touched) {
            $this->entityManager->flush();
        }
    }

    /**
     * Resolve `@section:<owner>` tokens in a single `data_config` JSON string to
     * the owner's new numeric section id (the new table name). Aborts the import
     * if a token references an owner that is not part of this bundle.
     *
     * @param array<string, int> $sourceNameToNewId
     */
    private function resolveOwnerTokens(string $dataConfig, array $sourceNameToNewId): string
    {
        $decoded = json_decode($dataConfig, true);
        if (!is_array($decoded)) {
            return $dataConfig;
        }

        $walker = function (array &$node) use (&$walker, $sourceNameToNewId): void {
            foreach ($node as $key => &$value) {
                if ($key === 'table' && is_string($value) && str_starts_with($value, self::OWNER_TOKEN_PREFIX)) {
                    $ownerName = substr($value, strlen(self::OWNER_TOKEN_PREFIX));
                    $newId = $sourceNameToNewId[$ownerName] ?? null;
                    if ($newId === null) {
                        throw new ServiceException(
                            sprintf('Import failed: data link references owner section "%s" which is not part of this bundle.', $ownerName),
                            Response::HTTP_UNPROCESSABLE_ENTITY,
                            ['owner_section_name' => $ownerName]
                        );
                    }
                    $value = (string) $newId;
                } elseif (is_array($value)) {
                    $walker($value);
                }
            }
            unset($value);
        };
        $walker($decoded);

        $encoded = json_encode($decoded);

        return $encoded === false ? $dataConfig : $encoded;
    }

    /**
     * Collect every `@section:<owner>` owner name referenced by a section's
     * `data_config` or by an `entry-table` `data_table` field (recursively).
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, true> $owners
     * @param-out array<string, true> $owners
     */
    public function collectOwnerTokens(array $sections, array &$owners): void
    {
        foreach ($sections as $section) {
            $globalFields = $section['global_fields'] ?? null;
            if (is_array($globalFields)) {
                $dataConfig = $globalFields['data_config'] ?? null;
                if (is_string($dataConfig) && str_contains($dataConfig, self::OWNER_TOKEN_PREFIX)) {
                    if (preg_match_all('/"table"\s*:\s*"' . preg_quote(self::OWNER_TOKEN_PREFIX, '/') . '([^"]+)"/', $dataConfig, $matches)) {
                        foreach ($matches[1] as $owner) {
                            $owners[$owner] = true;
                        }
                    }
                }
            }
            foreach ($this->entryTableOwnerTokens($section) as $owner) {
                $owners[$owner] = true;
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectOwnerTokens($this->reader->asSectionList($section['children']), $owners);
            }
        }
    }

    /**
     * Owner names referenced by a bundle section's `data_table` field token(s).
     * Empty for anything that is not an `entry-table` with `@section:` content.
     *
     * @param array<string, mixed> $section
     * @return list<string>
     */
    private function entryTableOwnerTokens(array $section): array
    {
        if (!$this->isDataTableFieldStyle($this->asString($section['style_name'] ?? ''))) {
            return [];
        }
        $fields = $section['fields'] ?? null;
        if (!is_array($fields) || !is_array($fields['data_table'] ?? null)) {
            return [];
        }

        $owners = [];
        foreach ($fields['data_table'] as $entry) {
            $content = is_array($entry) ? $this->asString($entry['content'] ?? '') : '';
            if (str_starts_with($content, self::OWNER_TOKEN_PREFIX)) {
                $owners[] = substr($content, strlen(self::OWNER_TOKEN_PREFIX));
            }
        }

        return $owners;
    }

    /**
     * Styles whose `data_table` field holds a data table id: the entry styles and
     * the two list styles.
     */
    private function isDataTableFieldStyle(string $styleName): bool
    {
        return in_array($styleName, [
            StyleNames::STYLE_ENTRY_TABLE,
            StyleNames::STYLE_ENTRY_LIST,
            StyleNames::STYLE_ENTRY_RECORD,
            StyleNames::STYLE_ENTRY_RECORD_FORM,
            ...StyleNames::LIST_STYLE_NAMES,
        ], true);
    }
}
