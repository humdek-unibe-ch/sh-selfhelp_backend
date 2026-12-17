<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Service\Core\BaseService;
use App\Service\System\SystemInstanceService;
use Psr\Clock\ClockInterface;

/**
 * Entry point for section export, import and version restore. The work lives in SectionExporter, SectionImportValidator, SectionImporter and SectionVersionRestorer (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionExportImportService extends BaseService
{
    public function __construct(
        private readonly SectionExporter $exporter,
        private readonly SectionImporter $importer,
        private readonly SectionVersionRestorer $versionRestorer,
        private readonly SystemInstanceService $instance,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Export all sections of a given page (including all nested sections) as JSON
     * 
     * @param int $pageId The ID of the page to export sections from
     * @return array<int, array<string, mixed>> JSON-serializable nodes of all page sections
     * @throws ServiceException If page not found or access denied
     */
    public function exportPageSections(int $pageId): array
    {
        return $this->exporter->exportPageSections($pageId);
    }

    /**
     * The sections of a page as a `tpfwb/section-bundle`: the envelope ({@see BundleEnvelope}) around the nodes.
     *
     * @param int $pageId The ID of the page to export sections from
     * @return array<string, mixed> the section bundle
     * @throws ServiceException If page not found or access denied
     */
    public function exportPageSectionsBundle(int $pageId): array
    {
        return $this->sectionBundle($this->exporter->exportPageSections($pageId));
    }

    /**
     * One section (and all of its nested children) as a `tpfwb/section-bundle`.
     *
     * @return array<string, mixed> the section bundle
     * @throws ServiceException If section not found or access denied
     */
    public function exportSectionBundle(int $pageId, int $sectionId): array
    {
        return $this->sectionBundle($this->exporter->exportSection($pageId, $sectionId));
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, mixed>
     */
    private function sectionBundle(array $nodes): array
    {
        return BundleEnvelope::wrap(BundleEnvelope::FORMAT_SECTION, $this->instance->getCmsVersion(), \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), ['sections' => $nodes]);
    }

    /**
     * Export a specific section (and all of its nested children) as nodes
     *
     * @param int $pageId The ID of the page the section belongs to
     * @param int $sectionId The ID of the section to export
     * @return array<int, array<string, mixed>> JSON-serializable nodes: the section and its children
     * @throws ServiceException If section not found or access denied
     */
    public function exportSection(int $pageId, int $sectionId): array
    {
        return $this->exporter->exportSection($pageId, $sectionId);
    }

    /**
     * Import sections from JSON into a target page
     * 
     * @param int $pageId The ID of the target page
     * @param array<int, array<string, mixed>> $sectionsData The section nodes to import
     * @param int|null $position The position where the sections should be inserted
     * @param list<array{path: string, code: string, message: string}> $warnings receives what the import skipped (see {@see SectionImporter::importSectionsToPage()})
     * @param bool $standalone false when a page bundle resolves the references across its pages itself
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If page not found or access denied
     */
    public function importSectionsToPage(int $pageId, array $sectionsData, ?int $position = null, array &$warnings = [], bool $standalone = true): array
    {
        return $this->importer->importSectionsToPage($pageId, $sectionsData, $position, $warnings, $standalone);
    }

    /**
     * Import sections from JSON into a specific section
     * 
     * @param int $pageId The ID of the target page
     * @param int $parentSectionId The ID of the parent section to import into
     * @param array<int, array<string, mixed>> $sectionsData The sections data to import
     * @param int|null $position The position where the sections should be inserted
     * @param list<array{path: string, code: string, message: string}> $warnings receives what the import skipped
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If section not found or access denied
     */
    public function importSectionsToSection(int $pageId, int $parentSectionId, array $sectionsData, ?int $position = null, array &$warnings = []): array
    {
        return $this->importer->importSectionsToSection($pageId, $parentSectionId, $sectionsData, $position, $warnings);
    }

    /**
     * Restore sections from a published version to the current draft
     *
     * This method takes sections from a published version and replaces all current
     * sections on the page with those sections, preserving the original section IDs
     * to maintain referential integrity with data_tables and other relationships.
     * It writes the DRAFT only: the live copy a visitor is served (`pages.published_json`)
     * is not touched, so visitors stay on what is published until the editor publishes
     * again. The version is read from the page's journal (the version id is its number).
     *
     * @param int $pageId The ID of the page to restore sections to
     * @param int $versionId The version (journal version number) to restore from
     * @return array<string, mixed> Result of the restoration operation
     * @throws ServiceException If page/version not found, version not published, or access denied
     */
    public function restoreSectionsFromVersion(int $pageId, int $versionId): array
    {
        return $this->versionRestorer->restoreSectionsFromVersion($pageId, $versionId);
    }

}
