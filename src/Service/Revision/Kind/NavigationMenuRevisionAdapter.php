<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `navigation_menu`: the settings of one of the four menus (web header, web footer, mobile drawer,
 * mobile tabs): preset, depth, item limit, child navigation, breadcrumbs and pager. Its items have their own kind,
 * `navigation_item`. Written by {@see \App\Service\CMS\Admin\AdminNavigationMenuService::updateMenuDefinition()}.
 */
final class NavigationMenuRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'navigation_menu';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'navigation_menu:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM navigation_menus WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT m.max_depth, m.item_limit, m.show_breadcrumbs, m.show_pager, mk.lookup_code AS menu_key,'
            . ' pr.lookup_code AS preset, cn.lookup_code AS children_nav'
            . ' FROM navigation_menus m'
            . ' INNER JOIN lookups mk ON mk.id = m.id_navigation_menu_key'
            . ' LEFT JOIN lookups pr ON pr.id = m.id_preset'
            . ' LEFT JOIN lookups cn ON cn.id = m.id_children_nav'
            . ' WHERE m.id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'menu', 'Menu', $this->text($row['menu_key']));
        $this->put($state, 'preset', 'Preset', $this->text($row['preset']));
        $this->put($state, 'max_depth', 'Depth', $this->text($row['max_depth']));
        $this->put($state, 'item_limit', 'Item limit', $this->text($row['item_limit']));
        $this->put($state, 'children_nav', 'Children navigation', $this->text($row['children_nav']));
        $this->put($state, 'show_breadcrumbs', 'Breadcrumbs', $this->integer($row['show_breadcrumbs']) === 1 ? '1' : '0');
        $this->put($state, 'show_pager', 'Pager', $this->integer($row['show_pager']) === 1 ? '1' : '0');

        return $state;
    }
}
