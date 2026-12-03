<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The `navigation_item` kind of the revision journal (contract C7): one menu item, its place in the menu (menu,
 * parent, position, layer), what it points at (the page, the external link), its presentation settings and its texts
 * in every language (`label`, `description`, `aria_label`, one part per language), in the scope `navigation_item:<id>`.
 *
 * Every write of a menu item appends a revision: the builder (create, update, move, delete), the Translations screen,
 * a bundle import and the assignment of a new page to a menu. A deleted item keeps its history in the journal; the
 * history route answers for items that exist. There is no restore route: the journal is the trace.
 */
final class NavigationItemRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'navigation_item';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'navigation_item:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM navigation_menu_items WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT i.id_parent_item, i.id_pages, i.external_url, i.icon, i.mobile_icon, i.label, i.position, i.layer, i.show_pager,'
            . ' i.is_active, mk.lookup_code AS menu_key, it.lookup_code AS item_type, cn.lookup_code AS children_nav'
            . ' FROM navigation_menu_items i'
            . ' INNER JOIN navigation_menus m ON m.id = i.id_navigation_menus'
            . ' INNER JOIN lookups mk ON mk.id = m.id_navigation_menu_key'
            . ' INNER JOIN lookups it ON it.id = i.id_item_type'
            . ' LEFT JOIN lookups cn ON cn.id = i.id_children_nav'
            . ' WHERE i.id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'menu', 'Menu', $this->text($row['menu_key']));
        $this->put($state, 'item_type', 'Type', $this->text($row['item_type']));
        $this->put($state, 'parent_item_id', 'Parent item', $this->text($row['id_parent_item']));
        $this->put($state, 'page_id', 'Page', $this->text($row['id_pages']));
        $this->put($state, 'external_url', 'External link', $this->text($row['external_url']));
        $this->put($state, 'icon', 'Icon', $this->text($row['icon']));
        $this->put($state, 'mobile_icon', 'Mobile icon', $this->text($row['mobile_icon']));
        $this->put($state, 'position', 'Position', $this->text($row['position']));
        $this->put($state, 'layer', 'Header row', $this->text($row['layer']));
        $this->put($state, 'children_nav', 'Children navigation', $this->text($row['children_nav']));
        $this->put($state, 'show_pager', 'Pager', $row['show_pager'] === null ? '' : ($this->integer($row['show_pager']) === 1 ? '1' : '0'));
        $this->put($state, 'is_active', 'Active', $this->integer($row['is_active']) === 1 ? '1' : '0');
        $this->put($state, 'label', 'Stored label', $this->text($row['label']));

        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id_languages, label, description, aria_label FROM navigation_menu_item_translations'
            . ' WHERE id_navigation_menu_items = :id ORDER BY id_languages',
            ['id' => $itemId],
        ) as $translation) {
            $languageId = $this->integer($translation['id_languages']);
            // A text that is empty is no part: adding the English label is one change, not three.
            foreach (['label' => 'Label', 'description' => 'Description', 'aria_label' => 'Accessible label'] as $field => $title) {
                $text = $this->text($translation[$field]);
                if ($text !== '') {
                    $this->put($state, $field, $title, $text, $languageId);
                }
            }
        }

        return $state;
    }
}
