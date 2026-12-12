<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Effective;

use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Text\PropertyStore;

/**
 * The configuration of one page exactly as one visitor is served it: the
 * published version for everyone, the draft only for an authorized preview.
 *
 * Every endpoint that acts on a section of a page (the list state, the history,
 * a form write, a quick action, the row template of a data view) takes its
 * configuration from here, and from nowhere else. The page response and these
 * endpoints therefore describe the same page: a column, a filter, a form input
 * or an operation switch that was added or removed in the draft is not seen
 * (not even by its absence) until it is published, and a page tree is never
 * combined with the properties of another version.
 *
 * What stays live in both modes, by design: the page ACL, the routes and menus,
 * the data of the tables and the records' own history.
 *
 * Built by {@see EffectivePageResolver}; a value for one request.
 */
final class EffectivePage
{
    public const SOURCE_PUBLISHED = 'published';
    public const SOURCE_DRAFT = 'draft';

    /** Keys of a stored section node that are structure, not a stored field. */
    private const NODE_STRUCTURE = [
        'id', 'section_name', 'id_styles', 'style_name', 'can_have_children', 'condition', 'css', 'css_mobile',
        'debug', 'data_config', 'position', 'level', 'path', 'children', 'translations', 'properties',
    ];

    /** @var array<int, list<array<array-key, mixed>>> section id => its rows (one per place in the tree) */
    private array $rowsBySection = [];

    /** @var array<int, array<string, array<int, string>>>|null section id => field => language key (0: a property) => content; the draft reads it once, on the first read of a field */
    private ?array $fieldCache = null;

    /**
     * @param list<array<array-key, mixed>> $rows the section tree flattened like {@see \App\Repository\SectionRepository::fetchSectionsHierarchicalByPageId()}
     * @param array<int, array<string, array<int, string>>> $storedFields published: every section's stored fields
     * @param (\Closure(list<int>): array<int, array<string, array<int, string>>>)|null $liveFields draft: reads the stored fields of the
     *                                               given sections at once (a property under language key 0)
     * @param list<array<string, mixed>> $nodes published: the stored nested section tree (all languages)
     * @param TranslationResolver|null $translations applies the translation chain to a real-language read of
     *                                               {@see self::fieldContent()}; a page built without it reads
     *                                               properties only
     */
    private function __construct(
        public readonly int $pageId,
        public readonly string $source,
        public readonly ?int $publishedVersion,
        private readonly array $rows,
        private readonly array $storedFields,
        private readonly ?\Closure $liveFields,
        private readonly array $nodes,
        private readonly ?TranslationResolver $translations = null,
    ) {
        foreach ($rows as $row) {
            $id = self::intOf($row['id'] ?? null);
            if ($id > 0) {
                $this->rowsBySection[$id][] = $row;
            }
        }
    }

    /**
     * The page as its draft is: the live tree and the live fields.
     *
     * @param list<array<array-key, mixed>> $rows
     * @param \Closure(list<int>): array<int, array<string, array<int, string>>> $liveFields reads the stored fields of the given
     *                                               sections (every section of the page, once)
     */
    public static function draft(int $pageId, array $rows, \Closure $liveFields, ?TranslationResolver $translations = null): self
    {
        return new self($pageId, self::SOURCE_DRAFT, null, $rows, [], $liveFields, [], $translations);
    }

    /**
     * The page as one published version holds it. The nested tree is flattened
     * into the rows of the live tree, and the stored fields are read from the
     * `translations` of every node (the stored rows, like the draft reads them).
     *
     * @param int $publishedVersion the journal version the stored snapshot was taken from (`pages.published_version`)
     * @param list<array<string, mixed>> $nodes `page.sections` of the stored version JSON
     */
    public static function published(int $pageId, int $publishedVersion, array $nodes, ?TranslationResolver $translations = null): self
    {
        $rows = [];
        $fields = [];
        self::walk($nodes, [], 0, $rows, $fields);

        return new self($pageId, self::SOURCE_PUBLISHED, $publishedVersion, $rows, $fields, null, $nodes, $translations);
    }

    public function isPublished(): bool
    {
        return $this->source === self::SOURCE_PUBLISHED;
    }

    /**
     * @return list<array<array-key, mixed>> every place of every section, ordered like the page tree (path, position)
     */
    public function rows(): array
    {
        return $this->rows;
    }

    /**
     * @return list<array<array-key, mixed>> the places of one section in the tree (empty when it is not on the page)
     */
    public function rowsOf(int $sectionId): array
    {
        return $this->rowsBySection[$sectionId] ?? [];
    }

    public function contains(int $sectionId): bool
    {
        return isset($this->rowsBySection[$sectionId]);
    }

    /**
     * The style of a section of this page; null when the section is not on it.
     */
    public function styleOf(int $sectionId): ?string
    {
        $style = $this->rowsBySection[$sectionId][0]['style_name'] ?? null;

        return is_string($style) ? $style : null;
    }

    /**
     * The stored content of every field of a section of this page: field name => language id => content.
     *
     * @return array<string, array<int, string>>
     */
    public function rawFields(int $sectionId): array
    {
        if (!$this->contains($sectionId)) {
            return [];
        }
        if ($this->liveFields === null) {
            return $this->storedFields[$sectionId] ?? [];
        }

        // The fields of every section of the page are read once, on the first read: a page of many sections costs the
        // queries of a page of few (rule 11.2)
        $this->fieldCache ??= ($this->liveFields)(array_keys($this->rowsBySection));

        return $this->fieldCache[$sectionId] ?? [];
    }

    /**
     * The stored content of a field of a section in one language ('' when it holds none).
     *
     * Without a language (0, the default) a property is read: its value, never a text. A language follows the
     * translation chain (that language, then the effective default language; an empty or effectively empty value
     * counts as missing), never "whichever language is stored first".
     *
     * @throws \LogicException when a language is asked of a page built without a {@see TranslationResolver}
     */
    public function fieldContent(int $sectionId, string $field, int $languageId = PropertyStore::NO_LANGUAGE): string
    {
        $stored = $this->rawFields($sectionId)[$field] ?? [];

        if ($languageId <= PropertyStore::NO_LANGUAGE) {
            return $stored[PropertyStore::NO_LANGUAGE] ?? '';
        }
        if ($this->translations === null) {
            throw new \LogicException('This page was built without a TranslationResolver: only a property can be read.');
        }

        return $this->translations->pick($stored, $languageId) ?? '';
    }

    /**
     * The ids of every section below a section in this page's tree, nearest first.
     *
     * @return list<int>
     */
    public function descendantIds(int $sectionId): array
    {
        $found = [];
        foreach ($this->rows as $row) {
            $ids = self::pathIds($row);
            $position = array_search($sectionId, $ids, true);
            if ($position === false) {
                continue;
            }
            foreach (array_slice($ids, $position + 1) as $id) {
                $found[$id] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * The stored nested section tree of a published page, with all languages.
     *
     * @return list<array<string, mixed>>
     */
    public function publishedNodes(): array
    {
        return $this->nodes;
    }

    /**
     * The ids of the sections on the way from the page root to a row, root first.
     *
     * @param array<array-key, mixed> $row
     * @return list<int>
     */
    public static function pathIds(array $row): array
    {
        $path = $row['path'] ?? null;
        if (!is_string($path) || $path === '') {
            return [];
        }

        return array_map('intval', explode(',', $path));
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<int> $ancestors
     * @param list<array<array-key, mixed>> $rows
     * @param array<int, array<string, array<int, string>>> $fields
     */
    private static function walk(array $nodes, array $ancestors, int $level, array &$rows, array &$fields): void
    {
        foreach ($nodes as $node) {
            $id = self::intOf($node['id'] ?? null);
            if ($id < 1) {
                continue;
            }
            $path = [...$ancestors, $id];

            $row = [];
            foreach (self::NODE_STRUCTURE as $key) {
                if ($key !== 'children' && $key !== 'translations' && array_key_exists($key, $node)) {
                    $row[$key] = $node[$key];
                }
            }
            $row['id'] = $id;
            $row['level'] = $level;
            $row['path'] = implode(',', $path);
            $rows[] = $row;

            if (!isset($fields[$id])) {
                $fields[$id] = self::storedFieldsOf($node);
            }

            $children = $node['children'] ?? null;
            if (is_array($children)) {
                /** @var list<array<string, mixed>> $children */
                self::walk($children, $path, $level + 1, $rows, $fields);
            }
        }
    }

    /**
     * What a stored node holds: its texts per language (`translations`) and its stored properties (`properties`, no
     * style default), under {@see PropertyStore::NO_LANGUAGE}.
     *
     * @param array<string, mixed> $node
     * @return array<string, array<int, string>>
     */
    private static function storedFieldsOf(array $node): array
    {
        $fields = [];
        $properties = $node['properties'] ?? null;
        if (is_array($properties)) {
            foreach ($properties as $name => $content) {
                $fields[(string) $name][PropertyStore::NO_LANGUAGE] = is_scalar($content) ? (string) $content : '';
            }
        }
        $translations = $node['translations'] ?? null;
        if (!is_array($translations)) {
            return $fields;
        }
        foreach ($translations as $languageId => $byField) {
            if (!is_array($byField)) {
                continue;
            }
            foreach ($byField as $field => $value) {
                $content = is_array($value) ? ($value['content'] ?? null) : $value;
                $fields[(string) $field][(int) $languageId] = is_scalar($content) ? (string) $content : '';
            }
        }

        return $fields;
    }

    private static function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
