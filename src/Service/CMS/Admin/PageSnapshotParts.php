<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Service\Revision\RevisionPart;

/**
 * How a page snapshot is cut into the parts the revision journal stores and put together again.
 *
 * The snapshot is what a page version holds (`pages.published_json`): `page` (settings, `fields` per language and the
 * nested `sections` tree with every language) and `bound_items` (the plugin item versions and the asset versions the
 * page showed). The journal stores values by content, once per item, so the unchanged parts of a page cost nothing in
 * the next version: the settings in one part, every section node in a part of its own, every language of a node's
 * translations in one part, so publishing a page where one text changed stores that text again, not the page.
 *
 * Parts, by path:
 *  - `page`: the page settings without `fields` and `sections`;
 *  - `fields`, one per language: `{field name: content}` of the versioned page fields;
 *  - `n:<i>.<j>…`: one section node, addressed by its place in the tree (index of the node among its siblings, at
 *    every level), without its `children` and `translations` (empty placeholders keep the keys that were there);
 *  - `t:<i>.<j>…`, one per language: the `translations` of that node for the language;
 *  - `bound_items` and `bound_assets`: the lists of what the page was bound to when it was published;
 *  - `metadata`: what the publisher added (change summary, tags); not part of the snapshot.
 */
final class PageSnapshotParts
{
    public const PATH_PAGE = 'page';
    public const PATH_FIELDS = 'fields';
    public const PATH_BOUND_ITEMS = 'bound_items';
    public const PATH_BOUND_ASSETS = 'bound_assets';
    public const PATH_METADATA = 'metadata';

    private const NODE_PREFIX = 'n:';
    private const TRANSLATION_PREFIX = 't:';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param array<string, mixed> $snapshot `{page: {...}, bound_items?: [...], bound_assets?: [...]}`
     * @param array<string, mixed>|null $metadata
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     */
    public static function split(array $snapshot, ?array $metadata = null): array
    {
        $parts = [];
        $page = is_array($snapshot['page'] ?? null) ? $snapshot['page'] : [];

        $fields = is_array($page['fields'] ?? null) ? $page['fields'] : [];
        $byLanguage = [];
        foreach ($fields as $name => $languages) {
            if (!is_array($languages)) {
                continue;
            }
            foreach ($languages as $languageId => $content) {
                $byLanguage[(int) $languageId][(string) $name] = $content;
            }
        }
        foreach ($byLanguage as $languageId => $values) {
            self::add($parts, new RevisionPart(self::PATH_FIELDS, 'Page settings', $languageId, self::encode($values)));
        }

        $settings = $page;
        unset($settings['fields'], $settings['sections']);
        $settings['__has_fields'] = array_key_exists('fields', $page);
        $settings['__has_sections'] = array_key_exists('sections', $page);
        self::add($parts, new RevisionPart(self::PATH_PAGE, 'Page', null, self::encode($settings)));

        $sections = is_array($page['sections'] ?? null) ? array_values($page['sections']) : [];
        self::splitNodes($parts, $sections, []);

        foreach ([self::PATH_BOUND_ITEMS => 'Bound plugin items', self::PATH_BOUND_ASSETS => 'Bound assets'] as $key => $label) {
            if (array_key_exists($key, $snapshot)) {
                self::add($parts, new RevisionPart($key, $label, null, self::encode($snapshot[$key])));
            }
        }

        if ($metadata !== null) {
            self::add($parts, new RevisionPart(self::PATH_METADATA, 'Metadata', null, self::encode($metadata)));
        }

        return $parts;
    }

    /**
     * The snapshot the parts hold (the inverse of {@see split()}; `metadata` is not part of it).
     *
     * @param array<string, RevisionPart> $parts
     * @return array<string, mixed>
     */
    public static function join(array $parts): array
    {
        $settings = [];
        $fields = [];
        $nodes = [];
        $translations = [];
        $snapshot = [];

        foreach ($parts as $part) {
            if ($part->path === self::PATH_PAGE) {
                $decoded = self::decode($part->value);
                $settings = is_array($decoded) ? $decoded : [];
            } elseif ($part->path === self::PATH_FIELDS) {
                $decoded = self::decode($part->value);
                if (is_array($decoded) && $part->languageId !== null) {
                    foreach ($decoded as $name => $content) {
                        $fields[(string) $name][$part->languageId] = $content;
                    }
                }
            } elseif (str_starts_with($part->path, self::NODE_PREFIX)) {
                $decoded = self::decode($part->value);
                if (is_array($decoded)) {
                    $nodes[substr($part->path, strlen(self::NODE_PREFIX))] = $decoded;
                }
            } elseif (str_starts_with($part->path, self::TRANSLATION_PREFIX)) {
                $decoded = self::decode($part->value);
                if (is_array($decoded) && $part->languageId !== null) {
                    $translations[substr($part->path, strlen(self::TRANSLATION_PREFIX))][$part->languageId] = $decoded;
                }
            } elseif ($part->path === self::PATH_BOUND_ITEMS || $part->path === self::PATH_BOUND_ASSETS) {
                $snapshot[$part->path] = self::decode($part->value);
            }
        }

        $hasFields = (bool) ($settings['__has_fields'] ?? true);
        $hasSections = (bool) ($settings['__has_sections'] ?? true);
        unset($settings['__has_fields'], $settings['__has_sections']);

        $page = $settings;
        if ($hasFields) {
            $page['fields'] = $fields;
        }
        if ($hasSections) {
            $page['sections'] = self::buildTree($nodes, $translations);
        }

        return ['page' => $page] + $snapshot;
    }

    /**
     * What the publisher added to a version (null when it added nothing).
     *
     * @param array<string, RevisionPart> $parts
     * @return array<string, mixed>|null
     */
    public static function metadataOf(array $parts): ?array
    {
        foreach ($parts as $part) {
            if ($part->path === self::PATH_METADATA) {
                $decoded = self::decode($part->value);

                return is_array($decoded) ? self::asMap($decoded) : null;
            }
        }

        return null;
    }

    /**
     * A decoded JSON object as a map keyed by string (a JSON object has no list index; numeric-looking keys stay
     * numeric in PHP, as they were).
     *
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    public static function asMap(array $value): array
    {
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * The parts of a snapshot, as the journal's snapshot revision takes them.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed>|null $metadata
     * @return array<string, RevisionPart>
     */
    public static function forSnapshot(array $snapshot, ?array $metadata): array
    {
        return self::split($snapshot, $metadata);
    }

    /**
     * @param array<string, RevisionPart> $parts
     * @param list<mixed> $nodes
     * @param list<int> $path
     */
    private static function splitNodes(array &$parts, array $nodes, array $path): void
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            $here = [...$path, $index];
            $key = implode('.', $here);

            $children = $node['children'] ?? null;
            $translations = $node['translations'] ?? null;
            $body = $node;
            if (array_key_exists('children', $node)) {
                $body['children'] = [];
            }
            if (array_key_exists('translations', $node)) {
                $body['translations'] = [];
            }
            $label = is_string($node['section_name'] ?? null) ? $node['section_name'] : null;
            self::add($parts, new RevisionPart(self::NODE_PREFIX . $key, $label, null, self::encode($body)));

            if (is_array($translations)) {
                foreach ($translations as $languageId => $byField) {
                    self::add($parts, new RevisionPart(self::TRANSLATION_PREFIX . $key, $label, (int) $languageId, self::encode($byField)));
                }
            }
            if (is_array($children)) {
                self::splitNodes($parts, array_values($children), $here);
            }
        }
    }

    /**
     * @param array<string, array<array-key, mixed>> $nodes node part path suffix => node body
     * @param array<string, array<int, mixed>> $translations node path suffix => language id => translations
     * @return list<array<array-key, mixed>>
     */
    private static function buildTree(array $nodes, array $translations): array
    {
        // PHP turns an all-digit key such as "0" into an int: make every key a string again.
        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($nodes));
        usort($keys, static function (string $a, string $b): int {
            return array_map('intval', explode('.', $a)) <=> array_map('intval', explode('.', $b));
        });

        $root = [];
        foreach ($keys as $key) {
            $node = $nodes[$key];
            if (array_key_exists('translations', $node) && isset($translations[$key])) {
                $node['translations'] = $translations[$key];
            }

            $indexes = array_map('intval', explode('.', $key));
            $last = array_pop($indexes);
            $level = &$root;
            foreach ($indexes as $index) {
                if (!isset($level[$index]) || !is_array($level[$index])) {
                    $level[$index] = ['children' => []];
                }
                if (!isset($level[$index]['children']) || !is_array($level[$index]['children'])) {
                    $level[$index]['children'] = [];
                }
                $level = &$level[$index]['children'];
            }
            $level[$last] = $node;
            unset($level);
        }

        return self::reindex($root);
    }

    /**
     * @param array<array-key, mixed> $nodes
     * @return list<array<array-key, mixed>>
     */
    private static function reindex(array $nodes): array
    {
        ksort($nodes);
        $list = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = self::reindex($node['children']);
            }
            $list[] = $node;
        }

        return $list;
    }

    /**
     * @param array<string, RevisionPart> $parts
     */
    private static function add(array &$parts, RevisionPart $part): void
    {
        $parts[$part->identity()] = $part;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, self::JSON_FLAGS);
    }

    private static function decode(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
