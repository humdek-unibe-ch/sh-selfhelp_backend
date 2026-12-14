<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Service\CMS\Admin\AdminAuditService;
use App\Service\CMS\Admin\DataAccessAuditFilter;
use App\Service\Core\ApiResponseFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin Audit Controller
 *
 * Handles audit log management for data access security monitoring
 * Provides APIs for viewing and analyzing security audit trails
 */
class AdminAuditController extends AbstractController
{
    public function __construct(
        private readonly AdminAuditService $adminAuditService,
        private readonly ApiResponseFormatter $responseFormatter
    ) {
    }

    /**
     * Get data access audit logs with filtering and pagination
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function getDataAccessLogs(Request $request): JsonResponse
    {
        try {
            $result = $this->adminAuditService->getDataAccessLogs($this->logFilter($request));

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/audit/data_access_logs');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatError(
                'failed_retrieve_audit_logs',
                Response::HTTP_INTERNAL_SERVER_ERROR,
                message: 'Failed to retrieve audit logs: ' . $e->getMessage(),
            );
        }
    }

    /**
     * Get specific audit log details
     *
     * @route GET /admin/audit/data-access/{id}
     */
    public function getDataAccessLog(int $id): JsonResponse
    {
        try {
            $auditLog = $this->adminAuditService->getDataAccessLog($id);

            if (!$auditLog) {
                return $this->responseFormatter->formatError(
                    'audit_log_not_found',
                    Response::HTTP_NOT_FOUND,
                    message: 'Audit log not found',
                );
            }

            return $this->responseFormatter->formatSuccess($auditLog, 'responses/admin/audit/data_access_log');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatError(
                'failed_retrieve_audit_log',
                Response::HTTP_INTERNAL_SERVER_ERROR,
                message: 'Failed to retrieve audit log: ' . $e->getMessage(),
            );
        }
    }

    /**
     * Get audit statistics and summaries
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function getDataAccessStats(Request $request): JsonResponse
    {
        try {
            $stats = $this->adminAuditService->getDataAccessStats($this->statsFilter($request));

            return $this->responseFormatter->formatSuccess($stats, 'responses/admin/audit/data_access_stats');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatError(
                'failed_retrieve_audit_statistics',
                Response::HTTP_INTERNAL_SERVER_ERROR,
                message: 'Failed to retrieve audit statistics: ' . $e->getMessage(),
            );
        }
    }

    /**
     * The filter of the log list, read from the query string. The service validates the dates and clamps the
     * page and page size.
     */
    private function logFilter(Request $request): DataAccessAuditFilter
    {
        $query = $request->query;
        $userId = $query->get('user_id');

        return new DataAccessAuditFilter(
            userId: $userId ? (int) $userId : null,
            resourceType: $this->stringOrNull($query->get('resource_type')),
            action: $this->stringOrNull($query->get('action')),
            permissionResult: $this->stringOrNull($query->get('permission_result')),
            dateFrom: $this->stringOrNull($query->get('date_from')),
            dateTo: $this->stringOrNull($query->get('date_to')),
            httpMethod: $this->stringOrNull($query->get('http_method')),
            page: (int) $query->get('page', 1),
            pageSize: (int) $query->get('pageSize', 20),
        );
    }

    /** The filter of the statistics: the two dates only. */
    private function statsFilter(Request $request): DataAccessAuditFilter
    {
        $query = $request->query;

        return new DataAccessAuditFilter(
            dateFrom: $this->stringOrNull($query->get('date_from')),
            dateTo: $this->stringOrNull($query->get('date_to')),
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
