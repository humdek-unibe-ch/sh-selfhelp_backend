<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\Page;

/**
 * Repository for ACL operations
 * Queries only: {@see \App\Service\ACL\ACLService} caches the rows in the permissions category.
 *
 * @extends ServiceEntityRepository<Page>
 */
class AclRepository extends ServiceEntityRepository
{

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Page::class);
    }

    /**
     * Get all ACLs for a user, optionally filtered by page
     *
     * The pages the user's live groups grant, plus every open-access page, one row per page with the highest select
     * right; marked pages and marked groups give nothing. Not cached here: the caller keeps the rows in the
     * permissions category (user scope).
     *
     * @param int $userId User ID to get ACLs for
     * @param int|null $pageId Optional page ID to filter by (-1 or null for all pages)
     * @return list<array<string, mixed>> Rows with `id_users`, `id_pages`, `acl_select`, `keyword`, `url`,
     *                                    `id_parent_page`, `is_headless`, `id_page_types`, `id_page_access_types`,
     *                                    `is_system`, `is_settings`
     */
    public function getUserAcl(int $userId, ?int $pageId = -1): array
    {
        $sql = <<<'SQL'
            SELECT CAST(:userId AS SIGNED) AS id_users, id_pages, MAX(acl_select) AS acl_select, keyword, url, id_parent_page, is_headless,
                   id_page_types, id_page_access_types, is_system, is_settings
            FROM (
                SELECT ug.id_users, acl.id_pages, acl.acl_select, p.keyword, p.url, p.id_parent_page, p.is_headless, p.id_page_types,
                       p.id_page_access_types,
                       CASE WHEN pt.kind = 'system' THEN 1 ELSE 0 END AS is_system,
                       CASE WHEN pt.kind = 'settings' THEN 1 ELSE 0 END AS is_settings
                FROM rel_groups_users ug
                JOIN users u ON ug.id_users = u.id
                JOIN `groups` g ON g.id = ug.id_groups
                JOIN page_acl_groups acl ON acl.id_groups = ug.id_groups
                JOIN pages p ON p.id = acl.id_pages
                JOIN page_types pt ON pt.id = p.id_page_types
                WHERE ug.id_users = :userId AND (:pageId = -1 OR acl.id_pages = :pageId) AND g.deleted_at IS NULL AND p.deleted_at IS NULL
                UNION ALL
                SELECT :userId, p.id, 1, p.keyword, p.url, p.id_parent_page, p.is_headless, p.id_page_types, p.id_page_access_types,
                       CASE WHEN pt.kind = 'system' THEN 1 ELSE 0 END,
                       CASE WHEN pt.kind = 'settings' THEN 1 ELSE 0 END
                FROM pages p JOIN page_types pt ON pt.id = p.id_page_types
                WHERE p.is_open_access = 1 AND (:pageId = -1 OR p.id = :pageId) AND p.deleted_at IS NULL
            ) AS combined_acl
            GROUP BY id_pages, keyword, url, id_parent_page, is_headless, id_page_types, is_system, is_settings, id_page_access_types
            SQL;

        return $this->getEntityManager()->getConnection()
            ->executeQuery(
                $sql,
                ['userId' => $userId, 'pageId' => $pageId ?? -1],
                ['userId' => ParameterType::INTEGER, 'pageId' => ParameterType::INTEGER],
            )
            ->fetchAllAssociative();
    }

    /**
     * Every page with select rights, in the shape {@see getUserAcl()} returns.
     *
     * For the admin role, which may open any page by its address
     * (`ACLService::hasAccess`): menus, search and page lists must answer
     * "may this caller see the page?" the same way (F89). Not cached here; the
     * caller caches it in the permissions category, which a page change clears.
     *
     * @return list<array<string, mixed>>
     */
    public function getFullAccessToAllPages(int $userId): array
    {
        $sql = <<<'SQL'
            SELECT
                CAST(:userId AS SIGNED) AS id_users,
                p.id AS id_pages,
                1 AS acl_select,
                p.keyword,
                p.url,
                p.id_parent_page,
                p.is_headless,
                p.id_page_types,
                p.id_page_access_types,
                CASE WHEN pt.kind = 'system' THEN 1 ELSE 0 END AS is_system,
                CASE WHEN pt.kind = 'settings' THEN 1 ELSE 0 END AS is_settings
            FROM pages p
            JOIN page_types pt ON pt.id = p.id_page_types
            WHERE p.deleted_at IS NULL
            SQL;

        return $this->getEntityManager()->getConnection()
            ->executeQuery($sql, ['userId' => $userId])
            ->fetchAllAssociative();
    }

}
