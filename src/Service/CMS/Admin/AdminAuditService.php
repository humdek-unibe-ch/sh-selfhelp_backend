<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Repository\DataAccessAuditRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\BaseService;
use Symfony\Component\HttpFoundation\Request;

/**
 * Service for handling audit-related operations in the admin panel
 * ENTITY RULE
 */
class AdminAuditService extends BaseService
{
    public function __construct(
        private readonly DataAccessAuditRepository $auditRepository,
        private readonly CmsPreferenceService $cmsPreferenceService
    ) {
    }

    /**
     * Get data access audit logs with filtering and pagination
     * Processes array results from repository for memory efficiency
     *
     * @return array<string, mixed>
     */
    public function getDataAccessLogs(Request $request): array
    {
        $userId = $request->query->get('user_id') ? (int)$request->query->get('user_id') : null;
        $resourceType = $request->query->get('resource_type');
        $action = $request->query->get('action');
        $permissionResult = $request->query->get('permission_result');
        $dateFrom = $this->normalizeDateFilter($request->query->get('date_from'), 'date_from');
        $dateTo = $this->normalizeDateFilter($request->query->get('date_to'), 'date_to');
        $httpMethod = $request->query->get('http_method');
        $page = max(1, (int)$request->query->get('page', 1));
        $pageSize = min(100, max(1, (int)$request->query->get('pageSize', 20)));

        $result = $this->auditRepository->findAuditLogs(
            $userId,
            $resourceType,
            $action,
            $permissionResult,
            $dateFrom,
            $dateTo,
            $httpMethod,
            $page,
            $pageSize,
            $this->cmsPreferenceService->getDefaultTimezoneCode()
        );

        // Format the array results for API response
        $result['data'] = array_map(function ($auditLog) {
            return $this->formatAuditLogForApi($auditLog);
        }, $result['data']);

        return $result;
    }

    /**
     * Get specific audit log details by ID
     *
     * @return array<string, mixed>|null
     */
    public function getDataAccessLog(int $id): ?array
    {
        $auditLog = $this->auditRepository->findAuditLogById($id, $this->cmsPreferenceService->getDefaultTimezoneCode());

        if (!$auditLog) {
            return null;
        }

        return $this->formatAuditLogForApi($auditLog);
    }

    /**
     * Get audit statistics and summaries
     *
     * @return array<string, mixed>
     */
    public function getDataAccessStats(Request $request): array
    {
        $dateFrom = $this->normalizeDateFilter($request->query->get('date_from'), 'date_from');
        $dateTo = $this->normalizeDateFilter($request->query->get('date_to'), 'date_to');

        $stats = $this->auditRepository->getAuditStatistics(
            $dateFrom,
            $dateTo,
            $this->cmsPreferenceService->getDefaultTimezoneCode()
        );

        return $stats;
    }

    /**
     * Validate an optional date filter coming from the request query string.
     *
     * The repository feeds these straight into `new \DateTime(...)`, so an
     * unparseable value would otherwise surface as an uncaught 500. A null
     * value means "no filter" (unchanged); any non-null value must be a
     * parseable date or the request is rejected with a 400.
     */
    private function normalizeDateFilter(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        $stringValue = $this->asStringOrNull($value);
        if ($stringValue === null) {
            $this->throwBadRequest("Invalid {$field} filter");
        }

        try {
            new \DateTimeImmutable($stringValue);
        } catch (\Exception) {
            $this->throwBadRequest("Invalid {$field} filter");
        }

        return $stringValue;
    }

    /**
     * Format audit log array data for API response
     * Timezone conversion is now handled in PHP loops
     *
     * @param array<string, mixed> $auditLog
     * @return array<string, mixed>
     */
    private function formatAuditLogForApi(array $auditLog): array
    {
        // Format createdAt DateTime to ISO string if it's a DateTime object
        $createdAt = $auditLog['createdAt'];
        if ($createdAt instanceof \DateTimeInterface) {
            $createdAt = $createdAt->format('c');
        }

        return [
            // Raw database fields as required by schema
            'id' => $auditLog['id'],
            'idUsers' => $auditLog['idUsers'],
            'idResourceTypes' => $auditLog['idResourceTypes'],
            'resourceId' => $auditLog['resourceId'],
            'idActions' => $auditLog['idActions'],
            'idPermissionResults' => $auditLog['idPermissionResults'],
            'crudPermission' => $auditLog['crudPermission'],
            'httpMethod' => $auditLog['httpMethod'],
            'requestBodyHash' => $auditLog['requestBodyHash'],
            'ipAddress' => $auditLog['ipAddress'],
            'userAgent' => $auditLog['userAgent'],
            'requestUri' => $auditLog['requestUri'],
            'notes' => $auditLog['notes'],
            'recordRef' => $auditLog['recordRef'] ?? null,
            'createdAt' => $createdAt,

            // Formatted nested objects as required by schema
            'user' => [
                'id' => $auditLog['idUsers'],
                'username' => $auditLog['username'] ?? null,
                'email' => $auditLog['email'] ?? null,
            ],
            'resourceType' => [
                'id' => $auditLog['idResourceTypes'],
                'lookupCode' => $auditLog['resourceTypeCode'] ?? null,
                'lookupValue' => $auditLog['resourceTypeName'] ?? null,
                'code' => $auditLog['resourceTypeCode'] ?? null,  // User-friendly alias
                'name' => $auditLog['resourceTypeName'] ?? null,  // User-friendly alias
            ],
            'action' => [
                'id' => $auditLog['idActions'],
                'lookupCode' => $auditLog['actionCode'] ?? null,
                'lookupValue' => $auditLog['actionName'] ?? null,
                'code' => $auditLog['actionCode'] ?? null,  // User-friendly alias
                'name' => $auditLog['actionName'] ?? null,  // User-friendly alias
            ],
            'permissionResult' => [
                'id' => $auditLog['idPermissionResults'],
                'lookupCode' => $auditLog['permissionResultCode'] ?? null,
                'lookupValue' => $auditLog['permissionResultName'] ?? null,
                'code' => $auditLog['permissionResultCode'] ?? null,  // User-friendly alias
                'name' => $auditLog['permissionResultName'] ?? null,  // User-friendly alias
            ],
        ];
    }
}
