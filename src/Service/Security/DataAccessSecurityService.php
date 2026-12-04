<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Security;

use App\Entity\DataAccessAudit;
use App\Entity\User;
use App\Repository\RoleDataAccessRepository;
use App\Repository\UserRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Data Access Security Service
 *
 * Implements role-based data access control with audit logging
 * Security-first approach with deny-by-default model
 * Advanced caching with CacheService integration
 *
 * The audit (F26) records refusals only. An allowed decision writes nothing: a page list
 * asks this service once per page, so a row per allowed decision (200 pages = 200 rows)
 * drowned the refusals that matter. What a user really changed is in the transaction log
 * and, for records, in the revision journal. A refusal that names a record version
 * (`record:<id>@v<n>`) keeps it in `record_ref`.
 */
class DataAccessSecurityService
{
    // CRUD Permission Bit Flags
    public const PERMISSION_CREATE = 1;  // 0001
    public const PERMISSION_READ = 2;    // 0010
    public const PERMISSION_UPDATE = 4;  // 0100
    public const PERMISSION_DELETE = 8;  // 1000

    public function __construct(
        private RoleDataAccessRepository $roleDataAccessRepository,
        private UserRepository $userRepository,
        private LookupService $lookupService,
        private EntityManagerInterface $entityManager,
        private CacheService $cache,
        private RequestStack $requestStack,
        private LoggerInterface $logger,
        private ChangeNoticeService $notices,
    ) {
    }








    /**
     * Check permissions for CREATE/UPDATE/DELETE operations
     *
     * @param int $userId User ID performing the operation
     * @param string $resourceType Resource type (group, data_table, pages)
     * @param int $resourceId Specific resource ID
     * @param int $requiredPermission Required permission bit flag
     * @param string|null $recordRef The record version the request names (`record:<id>@v<n>`), kept on the audit row of a refusal
     * @return bool True if permission granted, false otherwise
     */
    public function hasPermission(int $userId, string $resourceType, int $resourceId, int $requiredPermission, ?string $recordRef = null): bool
    {
        // Admin role has all permissions. An allowed decision writes no audit row (F26).
        if ($this->userHasAdminRole($userId)) {
            return true;
        }

        return $this->hasStoredPermission($userId, $resourceType, $resourceId, $requiredPermission, $recordRef);
    }

    /**
     * Single source of truth for "may this user delete this form/entry-table
     * record?". Shared by the delete endpoint (enforcement, FormController) and
     * the entry-table renderer (per-row `_can_delete` flag, SectionUtilityService)
     * so the two never drift.
     *
     * - own_entries_only=true: the section only ever shows the user's own
     *   records, so deletion is always allowed.
     * - own_entries_only=false: the user may always delete their own record;
     *   deleting someone else's requires DELETE permission on the data table.
     *
     * Callers resolve $hasDeletePermission themselves (typically hoisted out of
     * a per-row loop) so this stays a pure decision with no extra queries.
     */
    public function canDeleteOwnedRecord(bool $ownEntriesOnly, bool $isOwnRecord, bool $hasDeletePermission): bool
    {
        return $ownEntriesOnly || $isOwnRecord || $hasDeletePermission;
    }

    /**
     * Single source of truth for "may this user update this form record?"
     * (issue #30 record edit mode). Shared by the update endpoint
     * (enforcement, FormController::updateForm) and the form-record prefill
     * loader (DataService::getFormRecordDataForRecord) so the two never drift.
     *
     * - own_entries_only=true: the form only ever loads/updates the user's own
     *   records — DataService enforces ownership at the query, so the decision
     *   here is always allow.
     * - own_entries_only=false: the user may always update their own record;
     *   updating someone else's requires UPDATE permission on the data table.
     *
     * Callers resolve $hasUpdatePermission themselves so this stays a pure
     * decision with no extra queries.
     */
    public function canUpdateOwnedRecord(bool $ownEntriesOnly, bool $isOwnRecord, bool $hasUpdatePermission): bool
    {
        return $ownEntriesOnly || $isOwnRecord || $hasUpdatePermission;
    }

    /**
     * Check permissions only through role_data_access, without role-name overrides.
     *
     * A refusal writes one audit row (F26); an allowed decision writes none.
     *
     * @param string|null $recordRef The record version the request names (`record:<id>@v<n>`), kept on the audit row of a refusal
     */
    public function hasStoredPermission(int $userId, string $resourceType, int $resourceId, int $requiredPermission, ?string $recordRef = null): bool
    {
        // Get resource type ID
        $resourceTypeId = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, $resourceType);

        if (!$resourceTypeId) {
            $this->auditRefusal($userId, $resourceType, $resourceId, $requiredPermission, 'Invalid resource type', $recordRef);
            return false;
        }

        // Check specific resource permissions
        $permissions = $this->roleDataAccessRepository->getUserPermissionsForResource($userId, $resourceTypeId, $resourceId);

        // Check if user has the required permission (bitwise AND)
        $hasPermission = $permissions !== null && ($permissions & $requiredPermission) === $requiredPermission;

        if (!$hasPermission) {
            $this->auditRefusal($userId, $resourceType, $resourceId, $requiredPermission, 'Insufficient permissions', $recordRef);
        }

        return $hasPermission;
    }




    /**
     * Write the audit row of a refusal that another service decided (F26: refusals only), for example a form write on
     * behalf of a participant the signed-in person does not manage: the rule is not a grant on one resource, so the
     * caller names the resource the request was aimed at and says why in `$notes`. Same row, same separate
     * transaction as the refusals this service decides itself; nothing is written for a visitor.
     *
     * @param int $requiredPermission the permission bit of the refused operation (create 1, read 2, update 4, delete 8)
     * @param string|null $recordRef the record version the request names (`record:<id>@v<n>`)
     */
    public function auditRefusedRequest(int $userId, string $resourceType, int $resourceId, int $requiredPermission, string $notes, ?string $recordRef = null): void
    {
        $this->auditRefusal($userId, $resourceType, $resourceId, $requiredPermission, $notes, $recordRef);
    }

    /**
     * Log a refused permission check to the audit table (F26: refusals only).
     * Uses its own transaction to ensure audit logs are committed even if main operations fail
     */
    private function auditRefusal(?int $userId, string $resourceType, int $resourceId, int $permission, string $notes, ?string $recordRef): void
    {
        $action = $this->getActionName($permission);
        $result = LookupService::PERMISSION_RESULTS_DENIED;

        // Skip audit logging when there is no real user. Anonymous callers are
        // represented as the guest sentinel (id 0) in permission checks; that
        // id is not a `users` row, so persisting an audit FK to it closes the
        // EntityManager on flush and poisons the rest of the request.
        if ($userId === null || $userId === \App\Service\Auth\UserContextService::GUEST_USER_ID) {
            return;
        }

        // Resolve the three mandatory FK lookups (resource type, action, result)
        // BEFORE touching the database. data_access_audits requires
        // id_resource_types / id_audit_actions / id_permission_results to be
        // NOT NULL, so when any of them cannot be resolved there is no valid row
        // to write — for example a denial on an unknown resource type, which has
        // no entry in the resourceTypes lookup. Persisting anyway would raise an
        // "id_resource_types cannot be null" integrity error that the catch below
        // would swallow invisibly. Record a warning and skip instead.
        $resourceTypeLookup = $this->lookupService->findByTypeAndCode(LookupService::RESOURCE_TYPES, $resourceType);
        $actionLookup = $this->lookupService->findByTypeAndCode(LookupService::AUDIT_ACTIONS, $action);
        $resultLookup = $this->lookupService->findByTypeAndCode(LookupService::PERMISSION_RESULTS, $result);

        if ($resourceTypeLookup === null || $actionLookup === null || $resultLookup === null) {
            $this->logger->warning('Skipping data access audit: unresolved lookup(s); the referenced resource type/action/result has no lookup entry.', [
                'resource_type' => $resourceType,
                'resource_type_resolved' => $resourceTypeLookup !== null,
                'action' => $action,
                'action_resolved' => $actionLookup !== null,
                'result' => $result,
                'result_resolved' => $resultLookup !== null,
            ]);

            return;
        }

        // Start audit logging transaction - separate from main operation transactions
        $this->entityManager->beginTransaction();

        try {
            // Create and save audit log entry with all mandatory FKs populated.
            $audit = new DataAccessAudit();

            $user = $this->entityManager->getReference(User::class, $userId);
            assert($user instanceof User);
            $audit->setUser($user);
            $audit->setResourceType($resourceTypeLookup);
            $audit->setResourceId($resourceId);
            $audit->setAction($actionLookup);
            $audit->setPermissionResult($resultLookup);
            $audit->setCrudPermission($permission);
            $audit->setRecordRef($recordRef);
            $audit->setHttpMethod($this->getHttpMethod());
            $audit->setRequestBodyHash($this->getRequestBodyHash());
            $audit->setIpAddress($this->getClientIp());
            $audit->setUserAgent($this->getUserAgent());
            $audit->setRequestUri($this->getRequestUri());
            $audit->setNotes($notes);

            $this->entityManager->persist($audit);
            $this->entityManager->flush(); // Ensure audit is committed immediately

            // Commit the audit transaction
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            // Roll back the audit transaction on an unexpected error, but never
            // fail the main operation because of an audit-write problem.
            try {
                $this->entityManager->rollback();
            } catch (\Throwable $rollbackException) {
                $this->logger->error('Failed to roll back data access audit transaction', ['exception' => $rollbackException]);
            }

            $this->logger->error('Failed to log data access audit', ['exception' => $e]);
        }
    }

    /**
     * Get action name from permission bit
     */
    private function getActionName(int $permission): string
    {
        return match ($permission) {
            self::PERMISSION_CREATE => LookupService::AUDIT_ACTIONS_CREATE,
            self::PERMISSION_READ => LookupService::AUDIT_ACTIONS_READ,
            self::PERMISSION_UPDATE => LookupService::AUDIT_ACTIONS_UPDATE,
            self::PERMISSION_DELETE => LookupService::AUDIT_ACTIONS_DELETE,
            default => 'unknown'
        };
    }

    /**
     * Whether the user holds a superuser role (`roles.is_superuser`).
     * Kept as {@see userHasAdminRole} for call-site stability; the check is
     * by flag, not by the role name "admin" (F10).
     */
    public function userHasAdminRole(int $userId): bool
    {
        return $this->userIsSuperuser($userId);
    }

    /**
     * Whether the user holds a role with `is_superuser` (F10).
     */
    public function userIsSuperuser(int $userId): bool
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getItem("user_is_superuser", function () use ($userId) {
                $qb = $this->entityManager->createQueryBuilder();
                $count = $qb->select('COUNT(r.id)')
                    ->from(User::class, 'u')
                    ->innerJoin('u.roles', 'r')
                    ->where('u.id = :userId')
                    ->andWhere('r.isSuperuser = :superuser')
                    ->setParameter('userId', $userId)
                    ->setParameter('superuser', true)
                    ->getQuery()
                    ->getSingleScalarResult();

                return (int) $count > 0;
            });
    }

    /**
     * Cache invalidation methods using CacheService entity scopes
     */
    public function invalidateUserPermissions(int $userId): void
    {
        // Clear all permission caches for a user using entity scope invalidation (O(1))
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    }

    public function invalidateRolePermissions(int $roleId): void
    {
        // Clear role permission caches using entity scope invalidation
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId);

        // Also invalidate user permissions for all users who have this role
        // since their permissions depend on role permissions
        $usersWithRole = $this->userRepository->findByRole($roleId);
        foreach ($usersWithRole as $user) {
            $this->invalidateUserPermissions((int) $user->getId());
        }

        // F250: a changed grant (a page, table or asset right) reaches the open admin of
        // every holder. One bump of the role's own version (the access stamp folds it in,
        // so holders notice on their next API reply) and one notice to the role topic,
        // not a write per holder. A plain UPDATE: it needs no entity and no flush, and
        // it belongs to whatever transaction the caller is in.
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE roles SET acl_version = :version WHERE id = :id',
            ['version' => bin2hex(random_bytes(16)), 'id' => $roleId],
        );
        $this->notices->roleAclChanged($roleId);
    }



    /**
     * Helper methods for audit logging
     */
    private function getHttpMethod(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        return $request ? $request->getMethod() : null;
    }

    private function getRequestBodyHash(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request) {
            return null;
        }

        $body = $request->getContent();
        return $body ? hash('sha256', $body) : null;
    }

    private function getClientIp(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request) {
            return null;
        }

        return $request->getClientIp();
    }

    private function getUserAgent(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        return $request ? $request->headers->get('User-Agent') : null;
    }

    /** The path without the query string, which may carry a secret (a guest key, a claim token). */
    private function getRequestUri(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        return $request ? $request->getBaseUrl() . $request->getPathInfo() : null;
    }

}
