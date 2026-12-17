<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\Field;
use App\Entity\Page;
use App\Entity\PagesSection;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\FieldValueStore;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imports a section tree onto a page or under a parent section.
 *
 * The tree is the `sections` of a `tpfwb/section-bundle` or of one page of a `tpfwb/page-bundle` (see
 * {@see SectionExporter} for the node). Every node becomes a new section: its properties go to the property store, its
 * texts to the text store ({@see FieldValueStore}, {@see TextStore}); a text in a locale this install does not have is
 * skipped (the validation listed it as a warning).
 */
class SectionImporter extends BaseService
{
    /** @var array<string, Field>|null field name => field, every registered field */
    private ?array $fieldsByName = null;

    /** @var array<string, int>|null locale => language id */
    private ?array $localeMap = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleRepository $styleRepository,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly FormListPortability $listPortability,
        private readonly SectionImportValidator $importValidator,
        private readonly FieldValueStore $fieldValues,
        private readonly TextStore $texts,
        private readonly BundleReferences $references,
        private readonly PageBundleReader $reader,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Import sections from JSON into a target page
     *
     * @param int $pageId The ID of the target page
     * @param array<int, array<string, mixed>> $sectionsData The section nodes to import
     * @param int|null $position The position where the sections should be inserted
     * @param list<array{path: string, code: string, message: string}> $warnings receives what the import skipped (a text in a locale this install does not have)
     * @param bool $standalone true for a section import: its references (`@section:`, `@table:`) are checked and resolved
     *        inside this payload. A page bundle passes false: it checks and resolves them across all of its pages itself.
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If page not found or access denied
     */
    public function importSectionsToPage(int $pageId, array $sectionsData, ?int $position = null, array &$warnings = [], bool $standalone = true): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Phase 1: Dry-run validation — collect ALL issues, abort the request if any were found.
        $warnings = $this->assertImportable($sectionsData, $standalone);
        $this->forgetLookups();

        $this->entityManager->beginTransaction();

        try {
            $importedSections = $this->importSections($sectionsData, $page, null, $position);
            $this->resolveReferences($importedSections, $standalone);
            $this->relinkImportedLists($importedSections);

            // Page-level audit entry so the import is visible in the page's transaction history (mirrors
            // restoreSectionsFromVersion()).
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $page->getId(),
                (object) [
                    'id' => $page->getId(),
                    'keyword' => $page->getKeyword(),
                    'url' => $page->getUrl(),
                    'sections_imported' => count($importedSections),
                    'position' => $position,
                ],
                "Imported " . count($importedSections) . " section(s) into page '{$page->getKeyword()}'"
            );

            $this->invalidateImportCaches((int) $page->getId());

            $this->entityManager->commit();

            return $importedSections;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_import_sections',
                'Failed to import sections: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Import sections from JSON into a specific section
     *
     * @param int $pageId The ID of the target page
     * @param int $parentSectionId The ID of the parent section to import into
     * @param array<int, array<string, mixed>> $sectionsData The section nodes to import
     * @param int|null $position The position where the sections should be inserted
     * @param list<array{path: string, code: string, message: string}> $warnings receives what the import skipped
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array<string, mixed>> Result of the import operation
     * @throws ServiceException If section not found or access denied
     */
    public function importSectionsToSection(int $pageId, int $parentSectionId, array $sectionsData, ?int $position = null, array &$warnings = []): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');
        $this->sectionRelationshipService->checkSectionInPage($pageId, $parentSectionId);

        $parentSection = $this->sectionRepository->find($parentSectionId);
        if (!$parentSection) {
            $this->throwNotFound('Parent section not found');
        }

        // Phase 1: Dry-run validation — collect ALL issues, abort the request if any were found.
        $warnings = $this->assertImportable($sectionsData, true);
        $this->forgetLookups();

        $this->entityManager->beginTransaction();

        try {
            $importedSections = $this->importSections($sectionsData, null, $parentSection, $position);
            $this->resolveReferences($importedSections, true);
            $this->relinkImportedLists($importedSections);

            // Page-level audit entry so the import shows up in the parent page's transaction history. Without this the
            // page audit trail would silently miss every nested-section import operation.
            $page = $this->pageRepository->find($pageId);
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) [
                    'id' => $pageId,
                    'keyword' => $page?->getKeyword(),
                    'url' => $page?->getUrl(),
                    'parent_section_id' => $parentSectionId,
                    'parent_section_name' => $parentSection->getName(),
                    'sections_imported' => count($importedSections),
                    'position' => $position,
                ],
                "Imported " . count($importedSections) . " section(s) under parent section '{$parentSection->getName()}' (ID: {$parentSectionId}) in page '{$page?->getKeyword()}'"
            );

            $this->invalidateImportCaches($pageId);

            $this->entityManager->commit();

            return $importedSections;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();

            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_import_sections',
                'Failed to import sections: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * What a refused import must not have touched: the payload is valid, binds only what the editor may read, and
     * every reference resolves.
     *
     * @param array<int, array<string, mixed>> $sectionsData
     * @return list<array{path: string, code: string, message: string}> the warnings of the validation
     */
    private function assertImportable(array $sectionsData, bool $standalone): array
    {
        $warnings = $this->importValidator->assertImportPayloadIsValid($sectionsData, $standalone);
        // F07: the importer may bind only tables their role can read. Checked before anything is written.
        $this->importValidator->assertImportBindingsAllowed($sectionsData);

        return $warnings;
    }

    /**
     * Resolve the `@section:` / `@table:` references of the sections this import created, by the names the payload
     * gave them. A page bundle resolves them itself, once its pages are all imported.
     *
     * @param list<array<string, mixed>> $importedSections the result of {@see importSections()}
     */
    private function resolveReferences(array $importedSections, bool $standalone): void
    {
        if (!$standalone) {
            return;
        }
        $ids = [];
        $nameToId = [];
        foreach ($importedSections as $imported) {
            $id = $this->asInt($imported['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $ids[] = $id;
            $source = $this->asString($imported['source_name'] ?? '');
            if ($source !== '') {
                $nameToId[$source] = $id;
            }
        }
        $this->references->relinkDataConfigs($ids, $nameToId);
        $this->references->relinkTableProperties($ids, $nameToId);
    }

    /**
     * Give the lists of an import the column keys of the form inputs the import
     * created: the bundle names the columns by input name. A list bound to a table
     * the import has not created yet (a reference of a page bundle) is
     * relinked by the bundle import once the table exists.
     *
     * @param list<array<string, mixed>> $importedSections the result of {@see importSections()}
     */
    private function relinkImportedLists(array $importedSections): void
    {
        foreach ($importedSections as $imported) {
            $style = $this->asStringOrNull($imported['style_name'] ?? null);
            $id = $this->asInt($imported['id'] ?? 0);
            if ($id > 0 && $style !== null && in_array($style, StyleNames::LIST_STYLE_NAMES, true)) {
                $this->listPortability->relink($id);
            }
        }
    }

    /**
     * Invalidate the cache categories that import / restore can affect.
     *
     * - PAGES: scoped to the affected page (its sections list / page payload).
     * - SECTIONS: every list — imported / restored sections can land anywhere in
     *   the hierarchy and we don't track per-list keys.
     * - CONDITIONS: imported sections can carry the `condition` property, so
     *   condition-cache entries for the page must be dropped too.
     *
     * Kept centralized so the three import paths
     * ({@see importSectionsToPage()}, {@see importSectionsToSection()},
     * {@see SectionVersionRestorer}) stay in sync as cache categories evolve.
     */
    public function invalidateImportCaches(int $pageId): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_CONDITIONS)
            ->invalidateAllListsInCategory();
    }

    /**
     * Import sections from JSON data.
     *
     * Always appends a `-{timestamp}` suffix to the section name so concurrent
     * imports can never collide. The `restoreSectionsFromVersion` flow does NOT
     * go through this method — it preserves IDs via `performSmartSectionRestoration`.
     *
     * @param array<int, array<string, mixed>> $sectionsData The section nodes to import
     * @param Page|null $page The target page (if importing to page)
     * @param Section|null $parentSection The parent section (if importing to section)
     * @param int|null $globalPosition The global position for the first level of imported sections
     * @return list<array<string, mixed>> Result of the import operation
     */
    private function importSections(array $sectionsData, ?Page $page = null, ?Section $parentSection = null, ?int $globalPosition = null): array
    {
        $importedSections = [];
        $currentPosition = $globalPosition;

        foreach ($sectionsData as $index => $sectionData) {
            $section = new Section();

            // Auto-name when `section_name` is omitted — falls back to style name (or `section`) + timestamp.
            $baseName = $this->asString($sectionData['section_name']
                ?? ($sectionData['style_name'] ?? 'section'));
            $sectionName = $baseName . '-' . $this->clock->now()->getTimestamp();

            $section->setName($sectionName);

            // Find style by name
            $styleName = $this->asStringOrNull($sectionData['style_name'] ?? null);
            if ($styleName) {
                $style = $this->styleRepository->findOneBy(['name' => $styleName]);
                if ($style) {
                    $section->setStyle($style);
                } else {
                    // Log warning but continue with import
                    $this->transactionService->logTransaction(
                        LookupService::TRANSACTION_TYPES_UPDATE, // Using update type for warnings
                        LookupService::TRANSACTION_BY_BY_USER,
                        'sections',
                        0,
                        (object) ['message' => "Style not found: {$styleName}", 'warning' => true],
                        "Style not found during section import: {$styleName}"
                    );
                }
            }

            $this->entityManager->persist($section);
            $this->entityManager->flush();

            // Properties first (a structured property fixes the items its texts may have), then the texts
            $this->writeProperties($section, $this->mapOf($sectionData['properties'] ?? null));
            $this->writeTexts($section, $this->mapOf($sectionData['texts'] ?? null));

            // Determine position for this section
            $sectionPosition = null;
            if ($currentPosition !== null) {
                // Use the global position for the first section, then increment
                $sectionPosition = $currentPosition + $index;
            } else {
                // Use section-specific position if provided, otherwise auto-assign
                $sectionPosition = $this->asIntOrNull($sectionData['position'] ?? null);
            }

            // Add section to page or parent section
            if ($page) {
                $pageSection = new PagesSection();
                $pageSection->setPage($page);
                $pageSection->setSection($section);

                if ($sectionPosition !== null) {
                    $pageSection->setPosition($sectionPosition);
                } else {
                    // Auto-assign position if not provided
                    $maxPosition = (int) $this->entityManager->createQueryBuilder()
                        ->select('MAX(ps.position)')
                        ->from(PagesSection::class, 'ps')
                        ->where('ps.page = :page')
                        ->setParameter('page', $page)
                        ->getQuery()
                        ->getSingleScalarResult();
                    $pageSection->setPosition($maxPosition + 1);
                }

                $this->entityManager->persist($pageSection);
            } elseif ($parentSection) {
                $sectionHierarchy = new SectionsHierarchy();
                $sectionHierarchy->setParentSection($parentSection);
                $sectionHierarchy->setChildSection($section);

                if ($sectionPosition !== null) {
                    $sectionHierarchy->setPosition($sectionPosition);
                } else {
                    // Auto-assign position if not provided
                    $maxPosition = (int) $this->entityManager->createQueryBuilder()
                        ->select('MAX(sh.position)')
                        ->from(SectionsHierarchy::class, 'sh')
                        ->where('sh.parentSection = :parent')
                        ->setParameter('parent', $parentSection)
                        ->getQuery()
                        ->getSingleScalarResult();
                    $sectionHierarchy->setPosition($maxPosition + 1);
                }

                $this->entityManager->persist($sectionHierarchy);
            }

            $this->entityManager->flush();

            // Record the imported section. `source_name` is the ORIGINAL bundle
            // section name (before the `-{timestamp}` collision suffix this
            // method appends) — the page bundle importer needs it to build a
            // deterministic `bundle section_name -> new section id` map so it can
            // relink list `data_config` `@section:<name>`
            // references to the freshly-created form section's id (issue #30).
            $importedSections[] = [
                'id' => $section->getId(),
                'section_name' => $section->getName(),
                'source_name' => $this->asString($sectionData['section_name'] ?? ''),
                'style_name' => $styleName,
                'position' => $sectionPosition,
            ];

            // Import child sections recursively if present
            if (isset($sectionData['children']) && is_array($sectionData['children'])) {
                /** @var array<int, array<string, mixed>> $childSections */
                $childSections = $sectionData['children'];
                $childResults = $this->importSections($childSections, null, $section, null);
                $importedSections = array_merge($importedSections, $childResults);
            }
        }

        return $importedSections;
    }

    /**
     * Store the properties of an imported node. Pre-validation guarantees every field exists, is valid for the style
     * and is a property.
     *
     * @param array<string, mixed> $properties field name => value as the bundle carries it
     */
    private function writeProperties(Section $section, array $properties): void
    {
        foreach ($properties as $name => $value) {
            $field = $this->field((string) $name);
            $content = BundlePropertyValue::toStored($value);
            if ($field === null || $content === null || $field->isTranslatable()) {
                // Should be unreachable thanks to assertImportPayloadIsValid(); guard anyway.
                throw ServiceException::withText(
                    'property_not_importable',
                    "Property '{$name}' cannot be imported (post-validation).",
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            $this->fieldValues->writeSectionField((int) $section->getId(), $field, null, $content);
        }
    }

    /**
     * Store the texts of an imported node: one row per key and locale. A locale this install does not have is skipped.
     *
     * @param array<string, mixed> $texts text key => locale => text
     */
    private function writeTexts(Section $section, array $texts): void
    {
        $locales = $this->localeMap();
        foreach ($texts as $key => $byLocale) {
            if (!is_array($byLocale)) {
                continue;
            }
            foreach ($byLocale as $locale => $content) {
                $languageId = $locales[(string) $locale] ?? null;
                if ($languageId !== null && is_string($content)) {
                    $this->texts->write(TextStore::OWNER_SECTION, (int) $section->getId(), (string) $key, $languageId, $content);
                }
            }
        }
    }

    /** The fields and locales are read once per import, not once per request: a field or a language may be added between two imports. */
    private function forgetLookups(): void
    {
        $this->fieldsByName = null;
        $this->localeMap = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapOf(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $entry) {
            $map[(string) $key] = $entry;
        }

        return $map;
    }

    private function field(string $name): ?Field
    {
        if ($this->fieldsByName === null) {
            $this->fieldsByName = [];
            foreach ($this->entityManager->getRepository(Field::class)->findAll() as $field) {
                $this->fieldsByName[(string) $field->getName()] = $field;
            }
        }

        return $this->fieldsByName[$name] ?? null;
    }

    /**
     * @return array<string, int>
     */
    private function localeMap(): array
    {
        return $this->localeMap ??= $this->reader->buildLocaleMap();
    }
}
