<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\CMS\Admin\AdminScheduledJobListService;
use App\Service\CMS\Admin\AdminScheduledJobService;
use App\Service\CMS\Admin\AdminScheduledJobTransactionService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin Scheduled Job Controller
 * 
 * Handles all scheduled job management operations for admin interface
 */
class AdminScheduledJobController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminScheduledJobService $adminScheduledJobService,
        private readonly AdminScheduledJobListService $adminScheduledJobListService,
        private readonly AdminScheduledJobTransactionService $adminScheduledJobTransactionService,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    /**
     * Get scheduled jobs with pagination, search, and filtering
     * 
     * @route /admin/scheduled-jobs
     * @method GET
     * Query params: page, pageSize, search, status, jobType, dateFrom, dateTo, dateType, sort, sortDirection
     */
    public function getScheduledJobs(Request $request): JsonResponse
    {
        try {

            $page = $request->query->get('page');
            $pageSize = (int)$request->query->get('pageSize', 20);
            $search = $request->query->get('search');
            $status = $request->query->get('status');
            $jobType = $request->query->get('jobType');
            $dateFrom = $request->query->get('dateFrom');
            $dateTo = $request->query->get('dateTo');
            $dateType = $request->query->get('dateType', 'date_to_be_executed');
            $sort = $request->query->get('sort');
            $sortDirection = $request->query->get('sortDirection', 'asc');
            $userId = $request->query->get('userId');
            $actionId = $request->query->get('actionId');

            // Build filters array
            $filters = [
                'search' => $search,
                'status' => $status,
                'job_type' => $jobType,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'date_type' => $dateType,
                'userId' => $userId,
                'actionId' => $actionId
            ];

            // No page is provided (or page=0), return ALL jobs without pagination for calendar
            if ($page === null || $page === '' || (int)$page <= 0) {
                $result = $this->adminScheduledJobListService->getAllScheduledJobs($filters, $sort ?: 'adjusted_execution_time', $sortDirection);
            } else {
                $page = (int)$page;
                $result = $this->adminScheduledJobListService->getScheduledJobs(
                    $filters,
                    $page,
                    $pageSize,
                    $sort ?: 'adjusted_execution_time',
                    $sortDirection
                );
            }

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/scheduled_jobs/scheduled_jobs');
        } catch (\Exception $e) {
            // Ensure we only use valid HTTP status codes
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }

    /**
     * Get the catalog of available scheduled-job types.
     *
     * Lists the core job-type lookups plus any types contributed by plugins via
     * the `ScheduledJobTypeEvent` extension point, so admin UIs can present the
     * available types (and their config schemas) without hardcoding them.
     *
     * @route /admin/scheduled-jobs/types
     * @method GET
     */
    public function getJobTypes(): JsonResponse
    {
        try {
            $types = $this->adminScheduledJobService->getJobTypeCatalog();

            return $this->responseFormatter->formatSuccess(
                ['types' => $types],
                'responses/admin/scheduled_jobs/job_types'
            );
        } catch (\Exception $e) {
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }

    /**
     * Global scheduled-job status breakdown for the admin page tiles.
     *
     * Unfiltered by design: it describes the whole set of scheduled jobs
     * (ignores date/search/status/type), returned from a single grouped
     * aggregate. `queued`/`done`/`failed`/`deleted` map to the
     * `scheduledJobsStatus` lookup codes; the four are independent counts, not a
     * partition, so they need not sum to `total`.
     *
     * Registered before `/{jobId}` so `stats` is not captured as a job id.
     *
     * @route /admin/scheduled-jobs/stats
     * @method GET
     */
    public function stats(): JsonResponse
    {
        try {
            $stats = $this->adminScheduledJobService->getStats();

            return $this->responseFormatter->formatSuccess($stats, 'responses/admin/scheduled_jobs/stats');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get single scheduled job by ID
     *
     * @route /admin/scheduled-jobs/{jobId}
     * @method GET
     */
    public function getScheduledJobById(int $jobId): JsonResponse
    {
        try {
            $job = $this->adminScheduledJobService->getScheduledJobById($jobId);
            
            // Add transactions to the job detail
            $job['transactions'] = $this->adminScheduledJobTransactionService->getJobTransactions($jobId);
            
            return $this->responseFormatter->formatSuccess($job, 'responses/admin/scheduled_jobs/scheduled_job');
        } catch (\Exception $e) {
            // Ensure we only use valid HTTP status codes
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }

    /**
     * Execute a scheduled job
     * 
     * @route /admin/scheduled-jobs/{jobId}/execute
     * @method POST
     */
    public function executeScheduledJob(int $jobId): JsonResponse
    {
        try {
            $result = $this->adminScheduledJobService->executeScheduledJob($jobId);

            if ($result) {
                $result['transactions'] = $this->adminScheduledJobTransactionService->getJobTransactions($jobId);
            }

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/scheduled_jobs/scheduled_job');
        } catch (\Exception $e) {
            // Ensure we only use valid HTTP status codes
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }

    /**
     * Say what became of a job whose delivery is unknown: it was sent, or it is sent again as the next attempt (C18)
     *
     * @route /admin/scheduled-jobs/{jobId}/resolve-delivery
     * @method POST
     */
    public function resolveDelivery(Request $request, int $jobId): JsonResponse
    {
        // Validate outside the try/catch so a schema error answers 400 through the exception listener.
        $data = $this->validateRequest($request, 'requests/admin/resolve_delivery', $this->jsonSchemaValidationService);

        try {
            $result = $this->adminScheduledJobService->resolveDelivery(
                $jobId,
                $this->asStringField($data, 'outcome'),
                $this->asStringField($data, 'note'),
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/scheduled_jobs/delivery_resolved');
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Cancel a scheduled job
     *
     * @route /admin/scheduled-jobs/{jobId}/cancel
     * @method POST
     */
    public function cancelScheduledJob(int $jobId): JsonResponse
    {
        try {
            $result = $this->adminScheduledJobService->cancelScheduledJob($jobId);

            if ($result) {
                $result['transactions'] = $this->adminScheduledJobTransactionService->getJobTransactions($jobId);
            }

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/scheduled_jobs/scheduled_job');
        } catch (\Exception $e) {
            // Ensure we only use valid HTTP status codes
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }

    /**
     * Delete a scheduled job (change status to deleted)
     *
     * @route /admin/scheduled-jobs/{jobId}
     * @method DELETE
     */
    public function deleteScheduledJob(int $jobId): JsonResponse
    {
        try {
            $res = $this->adminScheduledJobService->deleteScheduledJob($jobId);
            return $this->responseFormatter->formatSuccess($res, null, $res ? Response::HTTP_OK : Response::HTTP_NOT_FOUND);
        } catch (\Exception $e) {
            // Ensure we only use valid HTTP status codes
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }

    /**
     * Get transactions related to a scheduled job
     * 
     * @route /admin/scheduled-jobs/{jobId}/transactions
     * @method GET
     */
    public function getJobTransactions(int $jobId): JsonResponse
    {
        try {
            $transactions = $this->adminScheduledJobTransactionService->getJobTransactions($jobId);
            
            return $this->responseFormatter->formatSuccess($transactions,  'responses/admin/scheduled_jobs/job_transactions');
        } catch (\Exception $e) {
            // Ensure we only use valid HTTP status codes
            $statusCode = $e->getCode();
            if ($statusCode < 100 || $statusCode > 599) {
                $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                $statusCode
            );
        }
    }
} 