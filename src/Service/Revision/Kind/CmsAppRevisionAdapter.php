<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `cms_app`: every column of `cms_apps` except `id`, plus the assigned pages.
 * Written by {@see \App\Service\CMS\Admin\CmsAppService} and {@see \App\Service\CMS\Admin\CmsAppWizardService}.
 */
final class CmsAppRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'cms_app';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'cms_app:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM cms_apps WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT name, slug, slug_live, description, id_form_section, id_cms_list_page, id_cms_detail_page,'
            . ' id_public_list_page, id_public_detail_page, created_at, updated_at, deleted_at, id_deleted_by_users'
            . ' FROM cms_apps WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        foreach ([
            'name' => 'Name',
            'slug' => 'Slug',
            'slug_live' => 'Live slug',
            'description' => 'Description',
            'id_form_section' => 'Form section',
            'id_cms_list_page' => 'CMS list page',
            'id_cms_detail_page' => 'CMS detail page',
            'id_public_list_page' => 'Public list page',
            'id_public_detail_page' => 'Public detail page',
            'created_at' => 'Created at',
            'updated_at' => 'Updated at',
            'deleted_at' => 'Deleted at',
            'id_deleted_by_users' => 'Deleted by',
        ] as $column => $label) {
            $this->put($state, $column, $label, $this->stored($row[$column] ?? null));
        }

        $pages = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id, cms_app_role FROM pages WHERE id_cms_app = :id ORDER BY id',
            ['id' => $itemId],
        ) as $page) {
            $pages[] = [
                'page_id' => $this->integer($page['id']),
                'role' => $this->text($page['cms_app_role'] ?? null),
            ];
        }
        $this->put($state, 'pages', 'Pages', $this->json($pages));

        return $state;
    }

    private function stored(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $this->text($value);
    }
}
