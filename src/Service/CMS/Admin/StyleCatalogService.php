<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Plugin\Event\StyleRegistryEvent;
use App\Repository\StyleRepository;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The style catalog the admin builder reads: the styles grouped by style group,
 * with the styles that enabled plugins add (`StyleRegistryEvent`).
 */
class StyleCatalogService
{
    public function __construct(
        private readonly StyleRepository $styleRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * All styles grouped by style group with relationship information.
     *
     * Returns styles with:
     * - Basic style information (id, name, description, type)
     * - canHaveChildren flag
     * - Relationship constraints (allowedChildren, allowedParents)
     *
     * @return array<int, array<string, mixed>>
     */
    public function getGroupedStyles(): array
    {
        return $this->mergePluginStyles($this->styleRepository->findAllStylesGroupedByGroup());
    }

    /**
     * Append plugin-contributed styles to the grouped catalog.
     *
     * Plugins declare styles by subscribing to `StyleRegistryEvent`. The
     * event's `category` field maps to a `style_groups.name` (case-insensitive);
     * unknown categories fall into a synthetic "Plugins" group appended
     * at the end so the admin builder still surfaces the styles.
     *
     * Synthetic entries are tagged with `plugin_id` so the frontend can
     * render a "plugin" badge and link to the plugin detail page. Real
     * DB rows are left untouched.
     *
     * @param array<int, array<string, mixed>> $groupedStyles
     * @return array<int, array<string, mixed>>
     */
    private function mergePluginStyles(array $groupedStyles): array
    {
        $event = new StyleRegistryEvent();
        $this->eventDispatcher->dispatch($event);
        $contributions = $event->getStyles();
        if ($contributions === []) {
            return $groupedStyles;
        }

        $groupIndexByName = [];
        $existingStyleNames = [];
        foreach ($groupedStyles as $i => $group) {
            $name = strtolower($this->stringField($group, 'name'));
            if ($name !== '') {
                $groupIndexByName[$name] = $i;
            }
            foreach ($this->listOfArrays($group['styles'] ?? null) as $style) {
                $styleName = strtolower($this->stringField($style, 'name'));
                if ($styleName !== '') {
                    $existingStyleNames[$styleName] = true;
                }
            }
        }

        $pluginGroupKey = null;
        foreach ($contributions as $contribution) {
            $styleName = strtolower($contribution['name']);
            if ($styleName !== '' && isset($existingStyleNames[$styleName])) {
                continue;
            }

            $entry = [
                'id' => null,
                'name' => $contribution['name'],
                'description' => $contribution['description'],
                'relationships' => [
                    'allowedChildren' => $contribution['canHaveChildren'] ? [] : [],
                    'allowedParents' => [],
                ],
                'plugin_id' => $contribution['pluginId'],
            ];

            $category = strtolower($contribution['category']);
            if ($category !== '' && isset($groupIndexByName[$category])) {
                $targetIdx = $groupIndexByName[$category];
                $targetStyles = $this->listOfArrays($groupedStyles[$targetIdx]['styles'] ?? null);
                $targetStyles[] = $entry;
                $groupedStyles[$targetIdx]['styles'] = $targetStyles;
                if ($styleName !== '') {
                    $existingStyleNames[$styleName] = true;
                }
                continue;
            }

            if ($pluginGroupKey === null) {
                $pluginGroupKey = count($groupedStyles);
                $groupedStyles[$pluginGroupKey] = [
                    'id' => null,
                    'name' => 'plugins',
                    'description' => 'Plugin-contributed styles.',
                    'position' => PHP_INT_MAX,
                    'styles' => [],
                ];
            }
            $pluginStyles = $this->listOfArrays($groupedStyles[$pluginGroupKey]['styles'] ?? null);
            $pluginStyles[] = $entry;
            $groupedStyles[$pluginGroupKey]['styles'] = $pluginStyles;
            if ($styleName !== '') {
                $existingStyleNames[$styleName] = true;
            }
        }

        return array_values($groupedStyles);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A mixed value as a list of string-keyed arrays (entries that are not arrays are dropped).
     *
     * @return list<array<string, mixed>>
     */
    private function listOfArrays(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $entry) {
            if (is_array($entry)) {
                $row = [];
                foreach ($entry as $k => $v) {
                    $row[(string) $k] = $v;
                }
                $result[] = $row;
            }
        }

        return $result;
    }
}
