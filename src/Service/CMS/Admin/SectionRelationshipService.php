<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Service\Core\BaseService;

/**
 * Entry point for section linking on a page. Attach is SectionLinker; detach/delete is SectionUnlinker (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionRelationshipService extends BaseService
{
    public function __construct(
        private readonly SectionRelationshipSupport $relationshipSupport,
        private readonly SectionLinker $linker,
        private readonly SectionUnlinker $unlinker,
    ) {
    }

    /**
     * Add one or more sections to a page in a single atomic operation.
     *
     * The whole batch runs inside one transaction: each section's old parent
     * relationship is removed and the new page-section relationship is
     * created/updated, then a single flush + normalize is performed at the end.
     * This avoids the N-transaction, N-flush, N-normalize overhead of calling
     * the single-section flow in a loop from the controller.
     *
     * @param int   $pageId   The ID of the page to attach the sections to
     * @param list<array<string, mixed>> $sections Batch of section payloads. Each item must contain
     *                        `sectionId` and may include `position` and
     *                        `oldParentSectionId`.
     * @return array<int, array{id: int, position: int|null, sectionId: int}>
     *         Result for each input section, in the same order.
     * @throws ServiceException If the page is missing, access is denied, or
     *                          any section in the batch is not found.
     */
    public function addSectionToPage(int $pageId, array $sections): array
    {
        return $this->linker->addSectionToPage($pageId, $sections);
    }

    /**
     * Add one or more child sections to a parent section in a single atomic operation.
     *
     * Validates page access and parent-section membership once, then iterates the
     * batch inside a single transaction: each child's old parent relationships are
     * removed (and flushed before creating the new hierarchy row to avoid
     * identity-map conflicts on `(parentSection, childSection)`), the new hierarchy
     * row is created/updated, and a single normalize is performed at the end.
     *
     * @param int   $pageId          The page the parent section belongs to
     * @param int   $parentSectionId The section to nest the child sections under
     * @param list<array<string, mixed>> $sections        Batch of section payloads. Each item must
     *                               contain `sectionId` and may include `position`,
     *                               `oldParentPageId`, and `oldParentSectionId`.
     * @return array<int, array{id: int, position: int|null, sectionId: int}>
     *         Result for each input section, in the same order.
     * @throws ServiceException If access is denied, the parent section is missing,
     *                          or any child section in the batch is not found.
     */
    public function addSectionToSection(int $pageId, int $parentSectionId, array $sections): array
    {
        return $this->linker->addSectionToSection($pageId, $parentSectionId, $sections);
    }

    /**
     * Detach a section from a page without destroying the section record.
     *
     * "Remove" means unlink only: the section is removed from the place where
     * it sits on this page (its direct rel_pages_sections row, or its
     * rel_sections_hierarchy row when it is nested under a parent section on
     * this page). The `sections` row itself is left intact so the same section
     * — e.g. a shared refContainer — keeps rendering on every other page that
     * references it. To destroy the record entirely use {@see deleteSection()}.
     *
     * @param int $pageId The ID of the page to detach from
     * @param int $sectionId The ID of the section to detach
     * @throws ServiceException If the page or the section/link is not found
     */
    public function removeSectionFromPage(int $pageId, int $sectionId): void
    {
        $this->unlinker->removeSectionFromPage($pageId, $sectionId);
    }

    /**
     * Detach multiple sections from a page in one atomic operation.
     *
     * This is the batch form of {@see removeSectionFromPage()} and shares its
     * detach-only semantics: each section is unlinked from this page (its direct
     * rel_pages_sections row, or its rel_sections_hierarchy row when nested) but
     * the `sections` rows themselves are kept, so a shared section — e.g. a
     * refContainer reused on other pages — keeps rendering everywhere else. To
     * permanently destroy a section use {@see deleteSection()}.
     *
     * @param int $pageId The ID of the page to detach from
     * @param list<int> $sectionIds The IDs of the sections to detach
     * @return array{deleted_count: int, errors: list<array{sectionId: int, error: string}>}
     * @throws ServiceException If the page is missing, access is denied, or any
     *                          section is not found / not on this page
     */
    public function bulkRemoveSections(int $pageId, array $sectionIds): array
    {
        return $this->unlinker->bulkRemoveSections($pageId, $sectionIds);
    }

    /**
     * Remove a section from another section
     * 
     * @param int $pageId The page ID
     * @param int $parentSectionId The ID of the parent section
     * @param int $childSectionId The ID of the child section
     * @throws ServiceException If the relationship does not exist
     */
    public function removeSectionFromSection(int $pageId, int $parentSectionId, int $childSectionId): void
    {
        $this->unlinker->removeSectionFromSection($pageId, $parentSectionId, $childSectionId);
    }

    /**
     * Permanently delete a section record.
     *
     * Destroys the section row and its own relationships. Each page that
     * referenced it is independent and handles the missing section on its own.
     * To merely unlink a section from one page while keeping the record for
     * other usages, use {@see removeSectionFromPage()}.
     *
     * @param int $sectionId The ID of the section to delete
     * @throws ServiceException If the section is not found
     */
    public function deleteSection(int $sectionId): void
    {
        $this->unlinker->deleteSection($sectionId);
    }

    /**
     * Check if the section is in the page
     * 
     * Important check for api calls in order to manipulate sections. 
     * 
     * @param int $pageId The page ID
     * @param int $sectionId The section ID
     * @throws ServiceException If the section is not found or access denied
     */
    public function checkSectionInPage(int $pageId, int $sectionId): void
    {
        $this->relationshipSupport->checkSectionInPage($pageId, $sectionId);
    }

}
