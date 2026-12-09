<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
     * Not cached here: the caller keeps the rows in the permissions category (user scope).
     *
     * @param int $userId User ID to get ACLs for
     * @param int $pageId Optional page ID to filter by (-1 for all pages)
     * @return list<array<string, mixed>> Array of page ACLs with access rights
     */
    public function getUserAcl(int $userId, ?int $pageId = -1): array
    {
        $conn = $this->getEntityManager()->getConnection();

        // Call the stored procedure directly
        $sql = 'CALL get_user_acl(:userId, :pageId)';
        $stmt = $conn->prepare($sql);
        $stmt->bindValue('userId', $userId, \Doctrine\DBAL\ParameterType::INTEGER);
        $stmt->bindValue('pageId', $pageId, \Doctrine\DBAL\ParameterType::INTEGER);

        return $stmt->executeQuery()->fetchAllAssociative();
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
