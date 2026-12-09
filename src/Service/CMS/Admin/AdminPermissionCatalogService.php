<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Permission;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Security\CallerHoldingsService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The catalogs the role screens read: every permission with what the caller may hand out (`can_assign`, `implied_read`),
 * and every API route with the permissions it needs. Both are cached; the way a permission looks in the API is here, so
 * the role detail and the permission list of a role show it the same way.
 */
class AdminPermissionCatalogService extends BaseService
{
    public function __construct(
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly CallerHoldingsService $callerHoldings,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAllPermissions(int $callerId): array
    {
        $cached = $this->cache
            ->withCategory(CacheService::CATEGORY_ROLES)
            ->getList('all_permissions', function () {
                /** @var list<Permission> $permissions */
                $permissions = $this->entityManager->getRepository(Permission::class)
                    ->createQueryBuilder('p')
                    ->orderBy('p.name', 'asc')
                    ->getQuery()
                    ->getResult();

                return array_map(self::formatPermissionForResponse(...), $permissions);
            });

        $result = [];
        foreach ($cached as $permission) {
            $name = $this->asString($permission['name'] ?? '');
            $result[] = array_merge($permission, [
                'can_assign' => $this->callerHoldings->holdsPermission($callerId, $name),
                'implied_read' => $this->callerHoldings->impliedReadOf($name),
            ]);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function formatPermissionForResponse(Permission $permission): array
    {
        return [
            'id' => $permission->getId(),
            'name' => $permission->getName(),
            'description' => $permission->getDescription()
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getApiRoutesWithPermissions(): array
    {
        $cacheKey = "api_routes_with_permissions";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->getList($cacheKey, function () {
                return $this->fetchApiRoutesWithPermissionsFromDatabase();
            });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchApiRoutesWithPermissionsFromDatabase(): array
    {
        $sql = "
            SELECT
                ar.id,
                ar.route_name,
                ar.version,
                ar.path,
                ar.controller,
                ar.methods,
                ar.requirements,
                ar.params,
                GROUP_CONCAT(DISTINCT p.name ORDER BY p.name SEPARATOR ',') as required_permissions,
                GROUP_CONCAT(DISTINCT p.description ORDER BY p.name SEPARATOR '||') as permission_descriptions
            FROM api_routes ar
            LEFT JOIN rel_api_routes_permissions arp ON ar.id = arp.id_api_routes
            LEFT JOIN permissions p ON arp.id_permissions = p.id
            WHERE ar.route_name NOT LIKE 'auth_%'
            GROUP BY ar.id, ar.route_name, ar.version, ar.path, ar.controller, ar.methods, ar.requirements, ar.params
            ORDER BY ar.route_name ASC
        ";

        $stmt = $this->entityManager->getConnection()->prepare($sql);
        $result = $stmt->executeQuery();
        $rows = $result->fetchAllAssociative();

        $routes = [];
        foreach ($rows as $row) {
            $permissions = [];
            if (!empty($row['required_permissions'])) {
                $permissionNames = explode(',', $this->asString($row['required_permissions']));
                $permissionDescriptions = explode('||', $this->asString($row['permission_descriptions']));

                for ($i = 0; $i < count($permissionNames); $i++) {
                    $permissions[] = [
                        'name' => $permissionNames[$i],
                        'description' => $permissionDescriptions[$i] ?? null
                    ];
                }
            }

            $routes[] = [
                'id' => $this->asInt($row['id']),
                'route_name' => $row['route_name'],
                'version' => $row['version'],
                'path' => $row['path'],
                'controller' => $row['controller'],
                'methods' => $row['methods'],
                'requirements' => $row['requirements'] ? json_decode($this->asString($row['requirements']), true) : null,
                'params' => $row['params'] ? json_decode($this->asString($row['params']), true) : null,
                'required_permissions' => $permissions
            ];
        }

        return $routes;
    }
}
