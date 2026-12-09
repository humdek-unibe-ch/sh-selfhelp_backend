<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\Page;
use App\Repository\PageRepository;
use App\Repository\StyleRepository;
use App\Routing\RouteConflictValidator;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\Translation\TranslatableWriteGuard;
use App\Service\Core\BaseService;

/**
 * Validates a bundle without writing anything: keywords and parents, routes and their conflicts, styles,
 * locales, route params, owner tokens, owned data tables and the extra rules of a CMS-in-CMS template. Returns
 * a structured report with one entry per issue; the importer refuses to run while an `error` remains.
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
        private readonly PageBundleOwnerTokens $ownerTokens,
        private readonly PageBundleCmsApp $cmsApp,
        private readonly PageBundleRoutePrefix $routePrefix,
    ) {
    }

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
            $this->validateRouteParamUsage($page, $keyword, $issues, $isCmsInCmsBundle);
            $this->validatePageLocales($page, $keyword, $installedLocales, $issues);
            $this->validateOwnerTokens($page, $keyword, $bundleSectionNames, $issues, $isCmsInCmsBundle);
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
     * Fail import when a translatable (display=1) field carries content in a
     * locale that is not installed on this CMS, naming the missing locale so the
     * operator can either add the language or re-export. Property (display=0)
     * fields are stored on the language-independent row and are not checked.
     *
     * @param array<string, mixed> $page
     * @param array<string, int> $installedLocales
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validatePageLocales(array $page, string $keyword, array $installedLocales, array &$issues): void
    {
        $missing = [];
        $fields = is_array($page['fields'] ?? null) ? $page['fields'] : [];
        foreach ($fields as $field) {
            if (!is_array($field) || !(bool) ($field['display'] ?? false)) {
                continue;
            }
            $translations = is_array($field['translations'] ?? null) ? $field['translations'] : [];
            foreach ($translations as $translation) {
                if (!is_array($translation)) {
                    continue;
                }
                $locale = $this->asString($translation['language_code'] ?? '');
                if ($locale !== '' && !isset($installedLocales[$locale])) {
                    $missing[$locale] = true;
                }
                // C10: a translatable field's text belongs to a real language, never to the language-independent row.
                if ($locale === Language::INDEPENDENT_LOCALE && TranslatableWriteGuard::refuses(Language::INDEPENDENT_ID, $this->asString($translation['content'] ?? ''))) {
                    $issues[] = $this->issue(
                        self::ISSUE_ERROR,
                        TranslatableWriteGuard::CODE,
                        sprintf('Page "%s" field "%s" holds translatable text under the language-independent locale "%s". Move it to a real language.', $keyword, $this->asString($field['name'] ?? ''), $locale),
                        $keyword
                    );
                }
            }
        }

        foreach (array_keys($missing) as $locale) {
            $issues[] = $this->issue(
                self::ISSUE_ERROR,
                'missing_locale',
                sprintf('Page "%s" has translatable content in locale "%s" which is not installed. Add the language or re-export without it.', $keyword, $locale),
                $keyword
            );
        }
    }

    /**
     * Fail import when a section `data_config` carries an `@section:<owner>`
     * owner token whose owner section is not present in the bundle (the link
     * could not be relinked to a real table on import).
     *
     * @param array<string, mixed> $page
     * @param array<string, true> $bundleSectionNames
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @param-out list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     */
    private function validateOwnerTokens(array $page, string $keyword, array $bundleSectionNames, array &$issues, bool $isCmsInCmsBundle = false): void
    {
        $owners = [];
        $this->ownerTokens->collectOwnerTokens($this->reader->asSectionList($page['sections'] ?? null), $owners);
        foreach (array_keys($owners) as $owner) {
            if (!isset($bundleSectionNames[$owner])) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'missing_owner_section',
                    sprintf('Page "%s" links to data owner section "%s" which is not part of this bundle.', $keyword, $owner),
                    $keyword
                );
            }
        }

        // Numeric entry-binding refs survive import verbatim but point at
        // install-specific table ids — almost certainly the wrong table on the
        // target install. Exports rewrite in-bundle bindings to `@section:`
        // tokens; a remaining numeric value means the table's owner form is
        // not part of this bundle.
        $numericRefs = [];
        $this->ownerTokens->collectEntryTableNumericRefs($this->reader->asSectionList($page['sections'] ?? null), $numericRefs);
        foreach ($numericRefs as $sectionName => $tableId) {
            $level = $isCmsInCmsBundle ? self::ISSUE_ERROR : self::ISSUE_WARNING;
            $message = $isCmsInCmsBundle
                ? sprintf(
                    'Page "%s": section "%s" binds to install-local data table id %d. CMS app templates must use @section:<owner> tokens instead.',
                    $keyword,
                    $sectionName,
                    $tableId,
                )
                : sprintf(
                    'Page "%s": entry-table section "%s" is bound to data table id %d, which is install-specific. The imported grid may show the wrong table; rebind it after import.',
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
                    'missing_owner_section',
                    sprintf('Bundle data table references owner section "%s" which is not part of this bundle.', $owner),
                    null
                );
            }
        }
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

            if ($styleName === StyleNames::STYLE_ENTRY_RECORD) {
                $loadRecordFrom = trim($this->reader->readBundlePropertyFieldOrDefault($section, $styleName, 'load_record_from'));
                if ($loadRecordFrom === '') {
                    $issues[] = $this->issue(
                        self::ISSUE_ERROR,
                        'missing_entry_record_load_record_from',
                        sprintf(
                            'Page "%s": entry-record section "%s" must set "Load record from route parameter" (e.g. record_id).',
                            $keyword,
                            $sectionName,
                        ),
                        $keyword,
                    );
                } elseif (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $loadRecordFrom)) {
                    $issues[] = $this->issue(
                        self::ISSUE_ERROR,
                        'invalid_entry_record_load_record_from',
                        sprintf(
                            'Page "%s": entry-record section "%s" load_record_from must be a route parameter name (e.g. record_id).',
                            $keyword,
                            $sectionName,
                        ),
                        $keyword,
                    );
                }
            }

            $encoded = json_encode($section);
            if (is_string($encoded) && str_contains($encoded, '"url_param"')) {
                $issues[] = $this->issue(
                    self::ISSUE_ERROR,
                    'stale_url_param',
                    sprintf(
                        'Page "%s": section "%s" still carries the removed url_param field. Use load_record_from on entry-record (same as entry-record-form).',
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
