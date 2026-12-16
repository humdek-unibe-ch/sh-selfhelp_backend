<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\StyleRepository;
use App\Routing\RouteConflictValidator;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataService;
use App\Service\Core\BaseService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Validates a bundle without writing anything: keywords and parents, routes and their conflicts, styles, the page
 * and section nodes, locales, route params, references (`@section:`, `@table:`), owned data tables and the extra
 * rules of a CMS-in-CMS template. Returns a structured report with one entry per issue; the importer refuses to run
 * while an `error` remains. A text in a locale this install does not have is a warning: the import skips it.
 */
class PageBundleValidator extends BaseService
{
    private const ISSUE_ERROR = 'error';

    private const ISSUE_WARNING = 'warning';

    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly StyleRepository $styleRepository,
        private readonly RouteConflictValidator $conflictValidator,
        private readonly PageBundleReader $reader,
        private readonly BundleReferences $references,
        private readonly PageBundleCmsApp $cmsApp,
        private readonly PageBundleRoutePrefix $routePrefix,
        private readonly SectionImportValidator $sectionValidator,
        private readonly DataService $dataService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @var array<string, bool>|null field name => whether it is a translatable text */
    private ?array $translatableByField = null;

    /**
     * Validate a bundle without writing anything. Returns a structured report
     * with one entry per issue. The importer refuses to run while any
     * `error`-level issue remains (warnings are advisory).
     *
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     * @return array{valid:bool, issues:list<array{level:string, code:string, message:string, page_keyword:?string}>}
     */
    public function validateImport(array $bundle, array $options = []): array
    {
        // A body that is no page bundle of this version is refused before anything in it is read
        BundleEnvelope::assertImportable($bundle, BundleEnvelope::FORMAT_PAGE);
        $this->translatableByField = null;
        $issues = [];

        $pages = $this->reader->bundlePages($bundle);
        if ($pages === []) {
            $issues[] = $this->issue(self::ISSUE_ERROR, 'empty_bundle', 'The bundle contains no pages.', null);
            return ['valid' => false, 'issues' => $issues];
        }

        $keywordPrefix = $this->asString($options['keywordPrefix'] ?? '');
        $routePrefix = $this->asString($options['routePrefix'] ?? '');
        $skipConflictingRoutes = (bool) ($options['skipConflictingRoutes'] ?? false);

        $installedLocales = $this->reader->buildLocaleMap();
        // Every section name carried by the bundle, so `@section:` owner tokens
        // and `data_tables[].owner_section_name` can be checked up front.
        $bundleSectionNames = [];
        foreach ($pages as $page) {
            $this->reader->collectBundleSectionNames($this->reader->asSectionList($page['sections'] ?? null), $bundleSectionNames);
        }

        $isCmsInCmsBundle = $this->cmsApp->bundleLooksLikeCmsInCms($bundle, $pages);

        // Keywords present in the bundle (post-prefix), to resolve parent refs.
        $bundleKeywords = [];
        foreach ($pages as $page) {
            $bundleKeywords[$this->routePrefix->prefixKeyword($keywordPrefix, $this->asString($page['keyword'] ?? ''))] = true;
        }

        foreach ($pages as $page) {
            $keyword = $this->routePrefix->prefixKeyword($keywordPrefix, $this->asString($page['keyword'] ?? ''));
            if ($keyword === '') {
                $issues[] = $this->issue(self::ISSUE_ERROR, 'missing_keyword', 'A page in the bundle has no keyword.', null);
                continue;
            }

            // Duplicate keyword vs existing pages.
            if ($this->pageRepository->findOneBy(['keyword' => $keyword])) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'duplicate_keyword',
                    sprintf('A page with keyword "%s" already exists. Use a keyword prefix to import a copy.', $keyword),
                    $keyword
                );
                continue;
            }

            // Parent hierarchy: parent must be in the bundle or already exist.
            $parentKeyword = $page['parent_keyword'] ?? null;
            if (is_string($parentKeyword) && $parentKeyword !== '') {
                $prefixedParent = $this->routePrefix->prefixKeyword($keywordPrefix, $parentKeyword);
                if (!isset($bundleKeywords[$prefixedParent]) && !$this->pageRepository->findOneBy(['keyword' => $prefixedParent])) {
                    $issues[] = $this->issue(
                        self::ISSUE_ERROR,
                        'missing_parent',
                        sprintf('Page "%s" references parent "%s" which is neither in the bundle nor installed.', $keyword, $prefixedParent),
                        $keyword
                    );
                }
            }

            $this->validatePageRoutes($page, $keyword, $routePrefix, $skipConflictingRoutes, $issues);
            $this->validatePageSectionsStyles($page, $keyword, $issues);
            $this->validatePageSectionNodes($page, $keyword, $issues);
            $this->validateRouteParamUsage($page, $keyword, $issues, $isCmsInCmsBundle);
            $this->validatePageFields($page, $keyword, $installedLocales, $issues);
            $this->validateReferences($page, $keyword, $bundleSectionNames, $issues, $isCmsInCmsBundle);
        }

        $this->validateBundleDataTables($bundle, $bundleSectionNames, $issues);

        if ($isCmsInCmsBundle) {
            $this->validateCmsAppTemplateSections($pages, $issues);
        }

        $hasError = false;
        foreach ($issues as $issue) {
            if ($issue['level'] === self::ISSUE_ERROR) {
                $hasError = true;
                break;
            }
        }

        return ['valid' => !$hasError, 'issues' => $issues];
    }

    /**
     * @param array<string, mixed> $page
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validatePageRoutes(array $page, string $keyword, string $routePrefix, bool $skipConflictingRoutes, array &$issues): void
    {
        $routes = is_array($page['routes'] ?? null) ? $page['routes'] : [];
        $activePatterns = [];
        $hasCanonical = false;

        foreach ($routes as $route) {
            if (!is_array($route)) {
                continue;
            }
            $pattern = $this->routePrefix->prefixRoute($routePrefix, $this->asString($route['path_pattern'] ?? ''));
            if ($pattern === '' || $pattern[0] !== '/') {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'invalid_pattern',
                    sprintf('Page "%s" has an invalid route pattern "%s" (must start with /).', $keyword, $pattern),
                    $keyword
                );
                continue;
            }
            if (!$this->placeholdersAreValid($pattern)) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'invalid_placeholder',
                    sprintf('Page "%s" route "%s" has a malformed {placeholder}.', $keyword, $pattern),
                    $keyword
                );
            }
            $isActive = !array_key_exists('is_active', $route) || (bool) $route['is_active'];
            if ($isActive) {
                $activePatterns[] = ['path_pattern' => $pattern];
                if (!empty($route['is_canonical'])) {
                    $hasCanonical = true;
                }
            }
        }

        if ($activePatterns !== [] && !$hasCanonical) {
            $issues[] = $this->issue(
                self::ISSUE_WARNING,
                'missing_canonical',
                sprintf('Page "%s" has active routes but no canonical route; the first active route will be promoted.', $keyword),
                $keyword
            );
        }

        // Global conflicts against installed routes (skipped if the importer is
        // going to drop conflicting routes anyway).
        if (!$skipConflictingRoutes && $activePatterns !== []) {
            foreach ($this->conflictValidator->findConflictsForSet($activePatterns, null) as $conflict) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'route_conflict',
                    sprintf('Page "%s": %s', $keyword, $conflict['message']),
                    $keyword
                );
            }
        }
    }

    /**
     * Every section style referenced by the bundle must exist on this install.
     *
     * @param array<string, mixed> $page
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validatePageSectionsStyles(array $page, string $keyword, array &$issues): void
    {
        $sections = $this->reader->asSectionList($page['sections'] ?? null);
        $styleNames = [];
        $this->reader->collectStyleNames($sections, $styleNames);

        foreach (array_keys($styleNames) as $styleName) {
            if ($styleName === '' || $this->styleRepository->findOneBy(['name' => $styleName]) === null) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'missing_style',
                    sprintf('Page "%s" uses style "%s" which is not installed.', $keyword, $styleName),
                    $keyword
                );
            }
        }
    }

    /**
     * Warn when a section `data_config` filters on `{{route.<param>}}` for a
     * param that none of the page's active route patterns define.
     *
     * @param array<string, mixed> $page
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validateRouteParamUsage(array $page, string $keyword, array &$issues, bool $isCmsInCmsBundle = false): void
    {
        $definedParams = [];
        $routes = is_array($page['routes'] ?? null) ? $page['routes'] : [];
        foreach ($routes as $route) {
            if (!is_array($route)) {
                continue;
            }
            foreach ($this->reader->extractPlaceholders($this->asString($route['path_pattern'] ?? '')) as $placeholder) {
                $definedParams[$placeholder] = true;
            }
        }

        $sections = $this->reader->asSectionList($page['sections'] ?? null);
        $usedParams = [];
        $this->reader->collectRouteParamUsage($sections, $usedParams);

        foreach (array_keys($usedParams) as $param) {
            if (!isset($definedParams[$param])) {
                $issues[] = $this->issue(
                    $isCmsInCmsBundle ? self::ISSUE_ERROR : self::ISSUE_WARNING,
                    'undefined_route_param',
                    sprintf('Page "%s" references {{route.%s}} but no route defines that parameter.', $keyword, $param),
                    $keyword
                );
            }
        }
    }

    /**
     * Check the page's own `texts` and `properties`: a field must be of the kind of its place (a text under `texts`, a
     * property under `properties`). A field this install does not know and a text in a locale this install does not
     * have are warnings: the import skips them, so the operator can either add the language or re-export without it.
     *
     * @param array<string, mixed> $page
     * @param array<string, int> $installedLocales
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validatePageFields(array $page, string $keyword, array $installedLocales, array &$issues): void
    {
        $translatable = $this->translatableFields();

        $properties = is_array($page['properties'] ?? null) ? $page['properties'] : [];
        foreach (array_keys($properties) as $name) {
            $name = (string) $name;
            if (!isset($translatable[$name])) {
                $issues[] = $this->issue(self::ISSUE_WARNING, 'unknown_page_field', sprintf('Page "%s" has a property "%s" which this install does not know; it is skipped.', $keyword, $name), $keyword);
            } elseif ($translatable[$name]) {
                $issues[] = $this->issue(self::ISSUE_ERROR, 'text_in_properties', sprintf('Page "%s" field "%s" is a text: it belongs under "texts", one text per locale.', $keyword, $name), $keyword);
            }
        }

        $missing = [];
        $texts = is_array($page['texts'] ?? null) ? $page['texts'] : [];
        foreach ($texts as $name => $byLocale) {
            $name = (string) $name;
            if (!isset($translatable[$name])) {
                $issues[] = $this->issue(self::ISSUE_WARNING, 'unknown_page_field', sprintf('Page "%s" has a text "%s" which this install does not know; it is skipped.', $keyword, $name), $keyword);
                continue;
            }
            if (!$translatable[$name]) {
                $issues[] = $this->issue(self::ISSUE_ERROR, 'property_in_texts', sprintf('Page "%s" field "%s" is a property: it belongs under "properties", one value for everybody.', $keyword, $name), $keyword);
                continue;
            }
            if (!is_array($byLocale)) {
                $issues[] = $this->issue(self::ISSUE_ERROR, 'invalid_text_entry', sprintf('Page "%s" text "%s" must be an object: locale => text.', $keyword, $name), $keyword);
                continue;
            }
            foreach ($byLocale as $locale => $content) {
                $locale = (string) $locale;
                if (!is_string($content)) {
                    $issues[] = $this->issue(self::ISSUE_ERROR, 'invalid_text', sprintf('Page "%s" text "%s" in locale "%s" must be a string.', $keyword, $name, $locale), $keyword);
                } elseif (!isset($installedLocales[$locale])) {
                    $missing[$locale] = true;
                }
            }
        }

        foreach (array_keys($missing) as $locale) {
            $issues[] = $this->issue(
                self::ISSUE_WARNING,
                'unknown_locale',
                sprintf('Page "%s" has texts in locale "%s" which is not installed; they are skipped. Add the language or re-export without it.', $keyword, $locale),
                $keyword
            );
        }
    }

    /**
     * The section nodes of a page, checked as a section import checks them: styles and fields, properties and texts, the
     * list configuration. References are checked across all pages by {@see self::validateReferences()}.
     *
     * @param array<string, mixed> $page
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validatePageSectionNodes(array $page, string $keyword, array &$issues): void
    {
        $sections = $this->reader->asSectionList($page['sections'] ?? null);
        if ($sections === []) {
            return;
        }

        $errors = [];
        try {
            $warnings = $this->sectionValidator->assertImportPayloadIsValid($sections, false);
        } catch (ServiceException $e) {
            $data = $e->getData();
            if (!is_array($data['errors'] ?? null) || $data['errors'] === []) {
                throw $e;
            }
            $errors = $data['errors'];
            $warnings = is_array($data['warnings'] ?? null) ? $data['warnings'] : [];
        }

        foreach ([self::ISSUE_ERROR => $errors, self::ISSUE_WARNING => $warnings] as $level => $problems) {
            foreach ($problems as $problem) {
                if (!is_array($problem)) {
                    continue;
                }
                $code = $this->asString($problem['code'] ?? '');
                // The unknown style of a node is reported once, by validatePageSectionsStyles()
                if ($code === 'unknown_style') {
                    continue;
                }
                $issues[] = $this->issue($level, $code, sprintf('Page "%s" %s: %s', $keyword, $this->asString($problem['path'] ?? ''), $this->asString($problem['message'] ?? '')), $keyword);
            }
        }
    }

    /**
     * Fail import when a reference of the page cannot be resolved: an `@section:<owner>` whose owner section is not in
     * the bundle (the link could not be relinked to a real table on import) or an `@table:<name>` of a table this
     * install does not have. The import refuses these as `400 bundle_reference`.
     *
     * @param array<string, mixed> $page
     * @param array<string, true> $bundleSectionNames
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validateReferences(array $page, string $keyword, array $bundleSectionNames, array &$issues, bool $isCmsInCmsBundle = false): void
    {
        $sections = $this->reader->asSectionList($page['sections'] ?? null);
        $owners = [];
        $tables = [];
        $this->references->collectTokens($sections, $owners, $tables);
        foreach (array_keys($owners) as $owner) {
            if (!isset($bundleSectionNames[$owner])) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    BundleEnvelope::CODE_REFERENCE,
                    sprintf('Page "%s" links to data owner section "%s" (%s) which is not part of this bundle.', $keyword, $owner, BundleReferences::section((string) $owner)),
                    $keyword
                );
            }
        }
        foreach (array_keys($tables) as $table) {
            if ($this->dataService->getDataTableByName((string) $table) === null) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    BundleEnvelope::CODE_REFERENCE,
                    sprintf('Page "%s" binds data table "%s" (%s) which does not exist on this install.', $keyword, $table, BundleReferences::table((string) $table)),
                    $keyword
                );
            }
        }

        // Numeric entry-binding refs survive import verbatim but point at
        // install-specific table ids — almost certainly the wrong table on the
        // target install. Exports rewrite in-bundle bindings to `@section:`
        // references and named tables to `@table:`; a remaining numeric value
        // means the table's owner form is not part of this bundle.
        $numericRefs = [];
        $this->references->collectNumericTableRefs($sections, $numericRefs);
        foreach ($numericRefs as $sectionName => $tableId) {
            $level = $isCmsInCmsBundle ? self::ISSUE_ERROR : self::ISSUE_WARNING;
            $message = $isCmsInCmsBundle
                ? sprintf(
                    'Page "%s": section "%s" binds to install-local data table id %d. CMS app templates must use @section:<owner> references instead.',
                    $keyword,
                    $sectionName,
                    $tableId,
                )
                : sprintf(
                    'Page "%s": list section "%s" is bound to data table id %d, which is install-specific. The imported list may show the wrong table; rebind it after import.',
                    $keyword,
                    $sectionName,
                    $tableId
                );
            $issues[] = $this->issue($level, 'unportable_data_table', $message, $keyword);
        }
    }
    /**
     * Fail import when a bundle `data_tables[]` entry names an owner section that
     * is not present in the bundle.
     *
     * @param array<string, mixed> $bundle
     * @param array<string, true> $bundleSectionNames
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validateBundleDataTables(array $bundle, array $bundleSectionNames, array &$issues): void
    {
        $dataTables = is_array($bundle['data_tables'] ?? null) ? $bundle['data_tables'] : [];
        foreach ($dataTables as $dataTable) {
            if (!is_array($dataTable)) {
                continue;
            }
            $owner = $this->asString($dataTable['owner_section_name'] ?? '');
            if ($owner !== '' && !isset($bundleSectionNames[$owner])) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    BundleEnvelope::CODE_REFERENCE,
                    sprintf('Bundle data table references owner section "%s" which is not part of this bundle.', $owner),
                    null
                );
            }
        }
    }

    /**
     * @return array<string, bool> field name => whether it is a translatable text, for every registered field
     */
    private function translatableFields(): array
    {
        if ($this->translatableByField === null) {
            $this->translatableByField = [];
            $rows = $this->entityManager->getConnection()->executeQuery('SELECT name, translatable FROM fields')->fetchAllAssociative();
            foreach ($rows as $row) {
                $this->translatableByField[$this->asString($row['name'])] = $this->asInt($row['translatable']) === 1;
            }
        }

        return $this->translatableByField;
    }

    private function placeholdersAreValid(string $pattern): bool
    {
        // Reject unbalanced braces; every {name} must be a simple token.
        if (substr_count($pattern, '{') !== substr_count($pattern, '}')) {
            return false;
        }
        if (preg_match_all('/\{([^}]*)\}/', $pattern, $matches)) {
            foreach ($matches[1] as $name) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array{level:string, code:string, message:string, page_keyword:?string}
     */
    private function issue(string $level, string $code, string $message, ?string $pageKeyword): array
    {
        return [
            'level' => $level,
            'code' => $code,
            'message' => $message,
            'page_keyword' => $pageKeyword,
        ];
    }

    /**
     * Extra CMS-in-CMS template checks beyond generic import validation.
     *
     * @param list<array<string, mixed>> $pages
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validateCmsAppTemplateSections(array $pages, array &$issues): void
    {
        foreach ($pages as $page) {
            $keyword = $this->asString($page['keyword'] ?? '');
            $this->walkCmsAppTemplateSections(
                $this->reader->asSectionList($page['sections'] ?? null),
                $keyword,
                $issues,
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function walkCmsAppTemplateSections(array $sections, string $keyword, array &$issues): void
    {
        foreach ($sections as $section) {
            $styleName = $this->asString($section['style_name'] ?? '');
            $sectionName = $this->asString($section['section_name'] ?? $styleName);

            if ($styleName === StyleNames::STYLE_DATA_VIEW) {
                $viewMode = trim($this->reader->readBundlePropertyFieldOrDefault($section, $styleName, 'view_mode'));
                if ($viewMode === 'record') {
                    $loadRecordFrom = trim($this->reader->readBundlePropertyFieldOrDefault($section, $styleName, 'load_record_from'));
                    if ($loadRecordFrom === '') {
                        $issues[] = $this->issue(
                            self::ISSUE_ERROR,
                            'missing_data_view_load_record_from',
                            sprintf(
                                'Page "%s": data-view section "%s" in record mode must set "Load record from route parameter" (e.g. record_id).',
                                $keyword,
                                $sectionName,
                            ),
                            $keyword,
                        );
                    } elseif (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $loadRecordFrom)) {
                        $issues[] = $this->issue(
                            self::ISSUE_ERROR,
                            'invalid_data_view_load_record_from',
                            sprintf(
                                'Page "%s": data-view section "%s" load_record_from must be a route parameter name (e.g. record_id).',
                                $keyword,
                                $sectionName,
                            ),
                            $keyword,
                        );
                    }
                }
            }

            $encoded = json_encode($section);
            if (is_string($encoded) && str_contains($encoded, '"url_param"')) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'stale_url_param',
                    sprintf(
                        'Page "%s": section "%s" still carries the removed url_param field. Use load_record_from on a data-view in record mode.',
                        $keyword,
                        $sectionName,
                    ),
                    $keyword,
                );
            }

            if (is_array($section['children'] ?? null)) {
                $this->walkCmsAppTemplateSections($this->reader->asSectionList($section['children']), $keyword, $issues);
            }
        }
    }
}
