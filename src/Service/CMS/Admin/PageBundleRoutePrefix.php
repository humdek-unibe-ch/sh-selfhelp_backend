<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\Core\BaseService;

/**
 * Applies the keyword prefix and the route prefix of an import: prefixes a keyword or a route, and moves the
 * bundle's own in-content links (card links, entry-table and form URLs) with the routes they point at.
 */
class PageBundleRoutePrefix extends BaseService
{
    /**
     * Content field names that carry an in-app URL and therefore must follow
     * the route prefix on import: the `link`/`button` target, the entry-table
     * CRUD URLs, and the form redirect / cancel targets.
     */
    private const URL_FIELD_NAMES = [
        'url', 'add_url', 'edit_url', 'btn_cancel_url', 'cancel_url',
        'url_cancel', 'redirect_at_end', 'redirect_on_save', 'detail_url',
    ];

    public function __construct(
        private readonly PageBundleReader $reader,
    ) {
    }

    public function prefixKeyword(string $prefix, string $keyword): string
    {
        $keyword = trim($keyword);
        if ($prefix === '' || $keyword === '') {
            return $keyword;
        }

        return $prefix . $keyword;
    }

    public function prefixRoute(string $prefix, string $pattern): string
    {
        $pattern = trim($pattern);
        if ($prefix === '' || $pattern === '') {
            return $pattern;
        }
        $normalizedPrefix = '/' . trim($prefix, '/');

        return $normalizedPrefix . $pattern;
    }

    /**
     * Rewrite the bundle's own in-content links for a prefixed import: every
     * URL field value that targets an in-bundle route base (the static part of
     * a bundled page's route pattern, e.g. `/team-members` or
     * `/cms/team-members`) gets the route prefix prepended — matching what
     * {@see prefixRoute} does to the routes themselves. External URLs,
     * anchors, and links to routes not in the bundle are left untouched.
     * Dynamic tails (`{{route.record_id}}` tokens, single-brace `{record_id}`
     * templates) sit after the static base and survive unchanged.
     *
     * @param list<array<string, mixed>> $pages
     * @return list<array<string, mixed>>
     */
    public function rewriteInContentLinksForPrefix(array $pages, string $routePrefix): array
    {
        // Static URL bases of every in-bundle route, longest first so the most
        // specific base wins (e.g. `/cms/team-members` before `/team-members`).
        $bases = [];
        foreach ($pages as $page) {
            $routes = is_array($page['routes'] ?? null) ? $page['routes'] : [];
            foreach ($routes as $route) {
                if (!is_array($route)) {
                    continue;
                }
                $pattern = $this->asString($route['path_pattern'] ?? '');
                $base = rtrim($this->routeStaticBase($pattern), '/');
                if ($base !== '' && $base !== '/') {
                    $bases[$base] = true;
                }
            }
        }
        if ($bases === []) {
            return $pages;
        }
        $baseList = array_keys($bases);
        usort($baseList, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($pages as &$page) {
            $sections = $this->reader->asSectionList($page['sections'] ?? null);
            if ($sections !== []) {
                $this->rewriteSectionUrlFields($sections, $baseList, $routePrefix);
                $page['sections'] = $sections;
            }
        }
        unset($page);

        return $pages;
    }

    /**
     * The static prefix of a route pattern: everything before the first
     * `{placeholder}`.
     */
    private function routeStaticBase(string $pattern): string
    {
        $bracePos = strpos($pattern, '{');

        return $bracePos === false ? $pattern : substr($pattern, 0, $bracePos);
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param list<string> $baseList longest-first static route bases
     * @param-out array<int, array<string, mixed>> $sections
     */
    private function rewriteSectionUrlFields(array &$sections, array $baseList, string $routePrefix): void
    {
        foreach ($sections as &$section) {
            $properties = is_array($section['properties'] ?? null) ? $section['properties'] : [];
            $texts = is_array($section['texts'] ?? null) ? $section['texts'] : [];
            foreach (self::URL_FIELD_NAMES as $fieldName) {
                // A URL is a property (one value) or a text (one per locale), by the kind of its field
                $property = $properties[$fieldName] ?? null;
                if (is_string($property)) {
                    $rewritten = $this->prefixInBundleUrl($property, $baseList, $routePrefix);
                    if ($rewritten !== null) {
                        $properties[$fieldName] = $rewritten;
                    }
                }
                $byLocale = $texts[$fieldName] ?? null;
                if (is_array($byLocale)) {
                    foreach ($byLocale as $locale => $text) {
                        $rewritten = is_string($text) ? $this->prefixInBundleUrl($text, $baseList, $routePrefix) : null;
                        if ($rewritten !== null) {
                            $byLocale[$locale] = $rewritten;
                        }
                    }
                    $texts[$fieldName] = $byLocale;
                }
            }
            if ($properties !== []) {
                $section['properties'] = $properties;
            }
            if ($texts !== []) {
                $section['texts'] = $texts;
            }
            if (is_array($section['children'] ?? null)) {
                $children = $this->reader->asSectionList($section['children']);
                $this->rewriteSectionUrlFields($children, $baseList, $routePrefix);
                $section['children'] = $children;
            }
        }
        unset($section);
    }

    /**
     * Prefix a single URL value when it targets an in-bundle route base.
     * Returns the rewritten URL, or null when the value must stay unchanged
     * (external / anchor / empty / not an in-bundle target).
     *
     * @param list<string> $baseList longest-first static route bases
     */
    private function prefixInBundleUrl(string $url, array $baseList, string $routePrefix): ?string
    {
        if ($url === '' || $url[0] !== '/') {
            return null;
        }
        foreach ($baseList as $base) {
            if ($url === $base
                || str_starts_with($url, $base . '/')
                || str_starts_with($url, $base . '?')
                || str_starts_with($url, $base . '#')
            ) {
                return $this->prefixRoute($routePrefix, $url);
            }
        }

        return null;
    }
}
