<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\Core\BaseService;

/**
 * Entry point of the admin navigation screen. Items are AdminNavigationItemService; menu definitions and settings are AdminNavigationMenuService (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminNavigationService extends BaseService
{
    public function __construct(
        private readonly AdminNavigationItemService $items,
        private readonly AdminNavigationMenuService $menus,
    ) {
    }

    /**
     * The history of a menu item (kind `navigation_item`: its place, what it points at, its settings and its texts in
     * every language), newest first, in the shape of the other history routes.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws \App\Exception\ServiceException 404 when the menu item does not exist
     */
    public function getMenuItemHistory(int $itemId, int $page = 1, int $pageSize = 20): array
    {
        return $this->items->getMenuItemHistory($itemId, $page, $pageSize);
    }

    /** Set the logo alt in one language (the Translations screen), {@see AdminNavigationMenuService::writeLogoAlt()}. */
    public function writeLogoAlt(int $languageId, ?string $alt): void
    {
        $this->menus->writeLogoAlt($languageId, $alt);
    }

    /**
     * The history of a menu's settings (kind `navigation_menu`), newest first.
     *
     * @return array<string, mixed>
     * @throws \App\Exception\ServiceException 404 when the menu does not exist
     */
    public function getMenuHistory(string $menuKey, int $page = 1, int $pageSize = 20): array
    {
        return $this->menus->getMenuHistory($menuKey, $page, $pageSize);
    }

    /**
     * The history of the navigation settings and the logo alt (kind `navigation_settings`), newest first.
     *
     * @return array<string, mixed>
     */
    public function getSettingsHistory(int $page = 1, int $pageSize = 20): array
    {
        return $this->menus->getSettingsHistory($page, $pageSize);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function createMenuItem(string $menuKey, array $data): array
    {
        return $this->items->createMenuItem($menuKey, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateMenuItem(int $itemId, array $data): array
    {
        return $this->items->updateMenuItem($itemId, $data);
    }

    /**
     * Set texts of one item in one language and leave every other text as it is (the Translations screen writes
     * single texts; the builder's `PUT` replaces whole sets). One `navigation_item` revision with the door
     * `translation`, the navigation caches cleared and the change logged, like every other write of an item. The
     * caller has checked `admin.navigation.update`: a menu has no per-item grants.
     *
     * @param array<string, string|null> $texts `label`, `description` or `aria_label` => the new text (empty clears it)
     * @throws \App\Exception\ServiceException 404 the item does not exist
     */
    public function writeMenuItemTexts(int $itemId, int $languageId, array $texts): void
    {
        $this->items->writeMenuItemTexts($itemId, $languageId, $texts);
    }

    public function deleteMenuItem(int $itemId): void
    {
        $this->items->deleteMenuItem($itemId);
    }

    /**
     * @param list<array{item_id: int, position: int, parent_item_id?: int|null, layer?: string|null}> $order
     */
    public function reorderMenuItems(string $menuKey, array $order): void
    {
        $this->items->reorderMenuItems($menuKey, $order);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAdminOverview(?int $languageId = null): array
    {
        return $this->menus->getAdminOverview($languageId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMenuPreview(string $menuKey, ?int $languageId): array
    {
        return $this->menus->getMenuPreview($menuKey, $languageId);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateMenuDefinition(string $menuKey, array $data): array
    {
        return $this->menus->updateMenuDefinition($menuKey, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateSettings(array $data): array
    {
        return $this->menus->updateSettings($data);
    }

}
