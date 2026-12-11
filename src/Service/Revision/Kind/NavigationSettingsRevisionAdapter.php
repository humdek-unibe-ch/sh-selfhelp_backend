<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Repository\LookupCodeSql;
use App\Service\Revision\RevisionPart;

/**
 * The journal kind `navigation_settings`: the one row of navigation settings (start pages, search, route sync, logo)
 * and the logo alt per language (owner `navigation_settings` of the text store). Written by
 * {@see \App\Service\CMS\Admin\AdminNavigationMenuService::updateSettings()}.
 */
final class NavigationSettingsRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'navigation_settings';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'navigation_settings:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM navigation_settings WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT s.web_header_search_min_chars, s.web_header_search_result_limit, s.id_web_guest_start_page, s.id_web_user_start_page,'
            . ' s.id_mobile_guest_start_page, s.id_mobile_user_start_page, s.logo_asset_path, s.id_logo_link_page, s.logo_size, s.logo_variant,'
            . ' sm.lookup_code AS search_mode, dv.lookup_code AS search_visibility, fp.lookup_code AS search_field_policy,'
            . ' wu.lookup_code AS web_user_start_mode, mu.lookup_code AS mobile_user_start_mode, ms.lookup_code AS mobile_start_page_source,'
            . ' rp.lookup_code AS route_sync_old_route_policy'
            . ' FROM navigation_settings s'
            . ' LEFT JOIN lookups sm ON sm.id = s.id_web_header_search_mode'
            . ' LEFT JOIN lookups dv ON dv.id = s.id_search_default_visibility'
            . ' LEFT JOIN lookups fp ON fp.id = s.id_search_field_policy'
            . ' LEFT JOIN lookups wu ON wu.id = s.id_web_user_start_mode'
            . ' LEFT JOIN lookups mu ON mu.id = s.id_mobile_user_start_mode'
            . ' LEFT JOIN lookups ms ON ms.id = s.id_mobile_start_page_source'
            . ' LEFT JOIN lookups rp ON rp.id = s.id_route_sync_old_route_policy'
            . ' WHERE s.id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        foreach ([
            'web_header_search_mode' => ['search_mode', 'Header search'],
            'web_header_search_min_chars' => ['web_header_search_min_chars', 'Search: minimum characters'],
            'web_header_search_result_limit' => ['web_header_search_result_limit', 'Search: result limit'],
            'search_default_visibility' => ['search_visibility', 'Search: default visibility'],
            'search_field_policy' => ['search_field_policy', 'Search: fields'],
            'web_guest_start_page_id' => ['id_web_guest_start_page', 'Web start page for guests'],
            'web_user_start_page_id' => ['id_web_user_start_page', 'Web start page for users'],
            'web_user_start_mode' => ['web_user_start_mode', 'Web start for users'],
            'mobile_guest_start_page_id' => ['id_mobile_guest_start_page', 'Mobile start page for guests'],
            'mobile_user_start_page_id' => ['id_mobile_user_start_page', 'Mobile start page for users'],
            'mobile_user_start_mode' => ['mobile_user_start_mode', 'Mobile start for users'],
            'mobile_start_page_source' => ['mobile_start_page_source', 'Mobile start page source'],
            'route_sync_old_route_policy' => ['route_sync_old_route_policy', 'Old routes after a change'],
            'logo_asset_path' => ['logo_asset_path', 'Logo'],
            'logo_link_page_id' => ['id_logo_link_page', 'Logo link'],
            'logo_size' => ['logo_size', 'Logo size'],
            'logo_variant' => ['logo_variant', 'Logo variant'],
        ] as $path => [$column, $label]) {
            $this->put($state, $path, $label, $this->text($row[$column]));
        }

        // The logo alt per language (owner `navigation_settings` of the text store)
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id_languages, content FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'navigation_settings'")
            . " AND owner_id = 0 AND text_key = 'logo_alt' ORDER BY id_languages",
        ) as $text) {
            $content = $this->text($text['content']);
            if ($content !== '') {
                $this->put($state, 'logo_alt', 'Logo alt text', $content, $this->integer($text['id_languages']));
            }
        }

        return $state;
    }
}
