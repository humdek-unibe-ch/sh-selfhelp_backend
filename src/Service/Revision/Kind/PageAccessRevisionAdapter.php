<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The `page_access` kind of the revision journal (contract C2): who may reach one page: the groups that may see it
 * (`page_acl_groups`), its routes (`page_routes`) and whether it is open to everybody. Access itself stays live
 * (the rows are what the server decides on); this is the history of how it changed, in the scope
 * `page_access:<pageId>`.
 */
final class PageAccessRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'page_access';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'page_access:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM pages WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $page = $this->connection()->fetchAssociative(
            'SELECT is_open_access FROM pages WHERE id = :id',
            ['id' => $itemId],
        );
        if ($page === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'open_access', 'Open to everybody', $this->integer($page['is_open_access']) === 1 ? '1' : '0');

        $groups = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id_groups, acl_select FROM page_acl_groups WHERE id_pages = :id ORDER BY id_groups',
            ['id' => $itemId],
        ) as $acl) {
            $groups[] = ['group_id' => $this->integer($acl['id_groups']), 'acl_select' => $this->integer($acl['acl_select']) === 1 ? 1 : 0];
        }
        $this->put($state, 'groups', 'Groups', $this->json($groups));

        $routes = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT path_pattern, requirements, is_canonical, is_active, priority FROM page_routes WHERE id_pages = :id ORDER BY path_pattern',
            ['id' => $itemId],
        ) as $route) {
            $requirements = is_string($route['requirements'] ?? null) ? json_decode($route['requirements'], true) : null;
            $routes[] = [
                'path_pattern' => $this->text($route['path_pattern']),
                'requirements' => is_array($requirements) ? $requirements : null,
                'is_canonical' => $this->integer($route['is_canonical']) === 1 ? 1 : 0,
                'is_active' => $this->integer($route['is_active']) === 1 ? 1 : 0,
                'priority' => $this->integer($route['priority']),
            ];
        }
        $this->put($state, 'routes', 'Routes', $this->json($routes));

        return $state;
    }
}
