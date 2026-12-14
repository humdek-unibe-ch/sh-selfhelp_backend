<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\ScheduledJob;
use App\Exception\ServiceException;
use App\Plugin\Event\ScheduledJobTypeEvent;
use App\Repository\ScheduledJobRepository;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionBlinding;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Core\ScheduledJobStatusService;
use App\Service\Security\DataAccessSecurityService;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin side of single scheduled jobs: the catalog of job types, the status tiles, the detail of one job, and
 * cancelling, executing, resolving the delivery of and deleting it.
 *
 * The list is {@see AdminScheduledJobListService}'s work, the shape of a job on screen is
 * {@see AdminScheduledJobFormatter}'s, and the audit log of a job is {@see AdminScheduledJobTransactionService}'s.
 */
class AdminScheduledJobService extends BaseService
{
    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly LookupService $lookupService,
        private readonly ScheduledJobExecutor $executor,
        private readonly ScheduledJobStatusService $statuses,
        private readonly CacheService $cache,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly ActionBlinding $blinding,
        private readonly ActionAccessService $actionAccess,
        private readonly AdminScheduledJobFormatter $formatter,
        private readonly AdminScheduledJobTransactionService $transactions,
    ) {
    }

    /**
     * Build the catalog of all known scheduled-job types (core lookups
     * + plugin contributions). Plugins register their own types by
     * subscribing to `ScheduledJobTypeEvent`; the contributions are
     * tagged with the plugin id so the admin UI can show a "from plugin"
     * badge in the job-type picker.
     *
     * @return array<int, array{
     *   type: string,
     *   description: string,
     *   handlerServiceId: string|null,
     *   pluginId: string|null,
     *   configSchemaPath: string|null,
     * }>
     */
    public function getJobTypeCatalog(): array
    {
        $catalog = [];
        foreach ($this->lookupService->getLookups(LookupService::JOB_TYPES) as $lookup) {
            $catalog[] = [
                'type' => (string) ($lookup->getLookupCode() ?? ''),
                'description' => (string) ($lookup->getLookupValue() ?? ''),
                'handlerServiceId' => null,
                'pluginId' => null,
                'configSchemaPath' => null,
            ];
        }

        $event = new ScheduledJobTypeEvent();
        $this->eventDispatcher->dispatch($event);
        foreach ($event->getJobTypes() as $contribution) {
            $catalog[] = [
                'type' => $contribution['type'],
                'description' => $contribution['description'],
                'handlerServiceId' => $contribution['handlerServiceId'],
                'pluginId' => $contribution['pluginId'],
                'configSchemaPath' => $contribution['configSchemaPath'],
            ];
        }

        return $catalog;
    }

    /**
     * Global scheduled-job status breakdown for the admin stats tiles.
     *
     * Unfiltered by design: it describes the whole set of scheduled jobs (no
     * date/search/status/type filtering), returned from a single grouped
     * aggregate. `queued`/`done`/`failed`/`deleted` map to the
     * `scheduledJobsStatus` lookup codes; `total` counts all jobs and the four
     * status counts are independent (deleted jobs still count toward total), so
     * they are not required to sum to `total`.
     *
     * @return array{total: int, queued: int, done: int, failed: int, deleted: int}
     */
    public function getStats(): array
    {
        return $this->scheduledJobRepository->getStatusStats();
    }

    /**
     * Cancel a scheduled job
     *
     * @param int $jobId Job ID to cancel
     * @return array<string, mixed>|null Job data if successful, null on failure
     */
    public function cancelScheduledJob(int $jobId): ?array
    {
        try {
            $user = $this->userContextService->getCurrentUser();
            $userId = $user ? $user->getId() : null;

            $result = $this->statuses->cancelJob($jobId, (string) ($userId ?: $this->lookupService::TRANSACTION_BY_BY_SYSTEM));

            if ($result) {
                return $this->getScheduledJobById($jobId);
            }

            return null;
        } catch (\Exception $e) {
            $this->logger->error('Failed to cancel scheduled job', [
                'jobId' => $jobId,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Get a scheduled job by id, including display-ready config and metadata.
     *
     * @param int $jobId
     *   The scheduled job id.
     *
     * @return array<string, mixed>
     *   The formatted scheduled-job detail payload.
     */
    public function getScheduledJobById(int $jobId): array
    {
        $cacheKey = "scheduled_job_{$jobId}";
        // The cached payload is the full one; a blinded caller's copy is made after the cache read (rule 3.8).
        return $this->blinding->blindJobPayload($this->asAssocArray($this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_SCHEDULED_JOB, $jobId)
            ->getItem($cacheKey, function () use ($jobId) {
                $job = $this->scheduledJobRepository->findScheduledJobById($jobId);

                if (!$job) {
                    throw ServiceException::withText('scheduled_job_not_found', 'Scheduled job not found', Response::HTTP_NOT_FOUND);
                }

                return $this->formatter->formatScheduledJobForDetail($job);
            })));
    }

    /**
     * Execute a scheduled job immediately from the admin UI.
     *
     * @param int $jobId
     *   The scheduled job id to execute.
     *
     * @return array<string, mixed>|false
     *   The refreshed job detail payload after execution, or `false` on failure.
     */
    public function executeScheduledJob(int $jobId): array|false
    {
        $job = $this->executor->executeJob($jobId, LookupService::TRANSACTION_BY_BY_USER);
        return $job ? $this->blinding->blindJobPayload($this->formatter->formatScheduledJobForDetail($job)) : false;
    }

    /**
     * Say what became of a job whose delivery is unknown (C18): `sent` (somebody checked, it was delivered) or `resend`
     * (it queues again as the next attempt). Needs `admin.scheduled_job.manage` (the route) and, for a job that comes
     * from an action, the view grant on that action; a job without an action (a plugin-queued send) needs the permission
     * only.
     *
     * @return array<string, mixed> the job detail
     * @throws ServiceException 403, 404, 409 `not_delivery_unknown` / `job_redacted`, 400 `invalid_outcome`
     */
    public function resolveDelivery(int $jobId, string $outcome, string $note): array
    {
        $job = $this->scheduledJobRepository->find($jobId);
        if (!$job instanceof ScheduledJob) {
            throw ServiceException::withText('scheduled_job_not_found', 'Scheduled job not found', Response::HTTP_NOT_FOUND);
        }
        $actionId = $job->getAction()?->getId();
        if ($actionId !== null) {
            $this->actionAccess->assertCan($actionId, DataAccessSecurityService::PERMISSION_READ);
        }

        $this->statuses->resolveDelivery(
            $jobId,
            $outcome,
            $note,
            $this->actionAccess->callerId(),
            LookupService::TRANSACTION_BY_BY_USER,
        );

        $detail = $this->getScheduledJobById($jobId);
        $detail['transactions'] = $this->transactions->getJobTransactions($jobId);

        return $detail;
    }

    /**
     * Mark a scheduled job as deleted.
     *
     * @param int $jobId
     *   The scheduled job id to mark deleted.
     *
     * @return bool
     *   `true` when the operation succeeded, otherwise `false`.
     */
    public function deleteScheduledJob(int $jobId): bool
    {
        return $this->statuses->deleteJob($jobId, LookupService::TRANSACTION_BY_BY_USER);
    }
}
