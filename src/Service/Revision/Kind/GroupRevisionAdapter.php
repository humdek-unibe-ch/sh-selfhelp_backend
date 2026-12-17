<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The `group` kind of the revision journal (contract C2): the name, the description, the flags and the page access
 * list of a group, in the scope `group:<id>`. The members of a group are the `membership` kind of their users; the
 * history of one page's access is the `page_access` kind of that page.
 */
final class GroupRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'group';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'group:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM `groups` WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT name, description, requires_2fa, add_to_new_pages, track_activity FROM `groups` WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'name', 'Name', $this->text($row['name']));
        $this->put($state, 'description', 'Description', $this->text($row['description']));
        $this->put($state, 'requires_2fa', 'Requires two-factor sign-in', $this->integer($row['requires_2fa']) === 1 ? '1' : '0');
        $this->put($state, 'add_to_new_pages', 'Added to new pages', $this->integer($row['add_to_new_pages']) === 1 ? '1' : '0');
        $this->put($state, 'track_activity', 'Track activity', $this->integer($row['track_activity']) === 1 ? '1' : '0');

        $access = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id_pages, acl_select FROM page_acl_groups WHERE id_groups = :id ORDER BY id_pages',
            ['id' => $itemId],
        ) as $acl) {
            $access[] = ['page_id' => $this->integer($acl['id_pages']), 'acl_select' => $this->integer($acl['acl_select']) === 1 ? 1 : 0];
        }
        $this->put($state, 'page_access', 'Page access', $this->json($access));

        return $state;
    }
}
