<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;

use App\Plugin\Event\ScheduledJobTypeEvent;
use App\Repository\ScheduledJobRepository;
use App\Repository\TransactionRepository;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionBlinding;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Admin\AdminActionTranslationService;
use App\Service\Core\LookupService;
use App\Service\Core\BaseService;
use App\Service\Security\DataAccessSecurityService;

use App\Service\Auth\UserContextService;
use App\Exception\ServiceException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use App\Service\Core\JobSchedulerService;
use Psr\Log\LoggerInterface;

/**
 * Provides admin-facing scheduled-job list, detail, execution, and audit operations.
 *
 * Display formatting in this service resolves action translation keys using the
 * CMS default language so list and detail views show human-readable content.
 */
class AdminScheduledJobService extends BaseService
{
    /** What a job whose participant was erased shows instead of its content (C20). */
    public const REDACTED_TEXT = "Content removed: the participant's data was erased";

    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly TransactionRepository $transactionRepository,
        private readonly LookupService $lookupService,
        private readonly JobSchedulerService $jobSchedulerService,
        private readonly CacheService $cache,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly AdminActionTranslationService $adminActionTranslationService,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly ActionBlinding $blinding,
        private readonly ActionAccessService $actionAccess,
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
     * Get ALL scheduled jobs without pagination (used for calendar view, export, etc.)
     * 
     * Returns the same formatted structure as the list view for consistency.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getAllScheduledJobs(
        array $filters = [],
        string $sort = 'adjusted_execution_time',
        string $sortDirection = 'asc'
    ): array {
        $cacheKey = "scheduled_jobs_all_" . md5(
            json_encode($filters) . $sort . $sortDirection . $this->searchScope()
        );

        return $this->blindList($this->asAssocArray($this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->getList($cacheKey, function () use ($filters, $sort, $sortDirection) {
                $qb = $this->scheduledJobRepository->createQueryBuilder('sj');

                $qb->leftJoin('sj.user', 'u')
                    ->innerJoin('sj.jobType', 'jt')
                    ->innerJoin('sj.status', 'js')
                    ->leftJoin('sj.action', 'a')
                    ->leftJoin('sj.dataTable', 'dt')
                    ->leftJoin('u.timezone', 'user_tz');

                // Filter and sorting logic
                $this->applyScheduledJobsFilters($qb, $filters);
                $this->applyScheduledJobsSorting($qb, $sort, $sortDirection);

                // Safety limit to prevent memory / performance issues
                $qb->setMaxResults(5000);   // Expected max TODO: @Stefan check here

                $qb->select('sj');

                /** @var list<ScheduledJob> $jobsEntities */
                $jobsEntities = $qb->getQuery()->getResult();

                $jobs = [];
                foreach ($jobsEntities as $job) {
                    $jobs[] = $this->formatScheduledJobForList($job);
                }

                return [
                    'scheduledJobs' => $jobs,
                    'totalCount' => count($jobs),
                ];
            })));
    }

    /**
     * Get paginated scheduled jobs formatted for the admin list view.
     *
     * @param array<string, mixed> $filters
     *   Search, status, type, and date filters from the admin UI.
     * @param int $page
     *   The requested page number.
     * @param int $perPage
     *   The requested page size.
     * @param string $sort
     *   The requested sort key.
     * @param string $order
     *   The sort direction.
     * @param string $order
     *   The sort direction.
     *
     * @return array<string, mixed>
     *   Paginated scheduled-job data for the admin table.
     */
    public function getScheduledJobs(
        array $filters = [],
        ?int $page = 1,
        ?int $perPage = 20,
        string $sort = 'adjusted_execution_time',
        string $order = 'asc',
        bool $includeTransactions = false,
    ): array {
        $cacheKey = "scheduled_jobs_timezone_aware_{$page}_{$perPage}_" . md5(
            json_encode($filters) . $sort . $order . $this->searchScope()
        );

        return $this->blindList($this->asAssocArray($this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->getList($cacheKey, function () use ($filters, $page, $perPage, $sort, $order, $includeTransactions) {
                $qb = $this->scheduledJobRepository->createQueryBuilder('sj');

                // Add JOINs for filtering and selection
                $qb->leftJoin('sj.user', 'u')
                    ->innerJoin('sj.jobType', 'jt')
                    ->innerJoin('sj.status', 'js')
                    ->leftJoin('sj.action', 'a')
                    ->leftJoin('sj.dataTable', 'dt')
                    ->leftJoin('u.timezone', 'user_tz');

                // Add WHERE conditions
                $this->applyScheduledJobsFilters($qb, $filters);

                // Add sorting
                $this->applyScheduledJobsSorting($qb, $sort, $order);

                // Get total count
                $countQb = clone $qb;
                $countQb->select('COUNT(sj.id)');
                $totalItems = (int) $countQb->getQuery()->getSingleScalarResult();

                // Add pagination
                $qb->setFirstResult(($page - 1) * $perPage)
                    ->setMaxResults($perPage);

                // Select only the main entity (relationships will be loaded)
                $qb->select('sj');

                /** @var list<ScheduledJob> $jobsEntities */
                $jobsEntities = $qb->getQuery()->getResult();
                $jobs = [];

                foreach ($jobsEntities as $job) {
                    $jobs[] = $this->formatScheduledJobForList($job, $includeTransactions);
                }

                return [
                    'scheduledJobs' => $jobs,
                    'totalCount' => $totalItems,
                    'page' => $page,
                    'pageSize' => $perPage,
                    'totalPages' => (int) ceil($totalItems / $perPage)
                ];
            })));
    }

    /**
     * Whether the text search of the list may look into the texts of jobs of randomized actions. A blinded caller's search
     * must not tell which arm holds a word, so such a caller never matches on them; the answer of a list depends on this,
     * so it is part of the cache key (the payload itself is blinded after the cache read).
     */
    private function searchScope(): string
    {
        return $this->blinding->applies() ? 'blind' : 'open';
    }

    /**
     * A list of jobs as the caller may see it: the jobs of randomized actions are blinded for a caller without
     * `admin.action.arms.read` (C10, C19), after the cache read.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function blindList(array $result): array
    {
        if (!$this->blinding->applies()) {
            return $result;
        }

        $rows = [];
        foreach ($this->asArray($result['scheduledJobs'] ?? []) as $row) {
            $rows[] = $this->blinding->blindJobPayload($this->asAssocArray($row));
        }
        $result['scheduledJobs'] = $rows;

        return $result;
    }

    /**
     * Apply admin list filters to the scheduled-jobs query.
     *
     * @param \Doctrine\ORM\QueryBuilder $qb
     *   The query builder being prepared for execution.
     * @param array<string, mixed> $filters
     *   Raw filter values from the admin UI.
     */
    private function applyScheduledJobsFilters(\Doctrine\ORM\QueryBuilder $qb, array $filters): void
    {
        if (!empty($filters['status'])) {
            $qb->andWhere('js.lookupCode = :status')
                ->setParameter('status', $filters['status']);
        }

        if (!empty($filters['job_type'])) {
            $qb->andWhere('jt.lookupCode = :job_type')
                ->setParameter('job_type', $filters['job_type']);
        }

        if (!empty($filters['actionId'])) {
        $qb->andWhere('a.id = :actionId')
            ->setParameter('actionId', $filters['actionId']);
        }

        if (!empty($filters['userId'])) {
            $qb->andWhere('u.id = :user_id')
                ->setParameter('user_id', $filters['userId']);
        }

        if (!empty($filters['search'])) {
            $searchTerm = '%' . $this->asString($filters['search']) . '%';
            // The texts of a job of a randomized action name its arm: a blinded caller's search never matches on them.
            $texts = $qb->expr()->orX(
                $qb->expr()->like('sj.description', ':search'),
                $qb->expr()->like('sj.config', ':search')
            );
            $qb->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->like('sj.id', ':search'),
                    $qb->expr()->like('u.id', ':search'),
                    $qb->expr()->like('u.email', ':search'),
                    $qb->expr()->like('a.name', ':search'),
                    $qb->expr()->like('dt.displayName', ':search'),
                    $qb->expr()->like('jt.lookupValue', ':search'),
                    $qb->expr()->like('js.lookupValue', ':search'),
                    $this->blinding->applies() ? $qb->expr()->andX('sj.arm IS NULL', $texts) : $texts
                )
            )->setParameter('search', $searchTerm);
        }

        // Determine which date column to filter on
        $dateField = match($filters['date_type'] ?? 'date_to_be_executed') {
            'date_create' => 'sj.dateCreate',
            'date_to_be_executed' => 'sj.dateToBeExecuted',
            'date_executed' => 'sj.dateExecuted',
            default => 'sj.dateToBeExecuted'
        };

        if (!empty($filters['date_from'])) {
            $dateFromObj = $this->parseFilterDate($this->asString($filters['date_from']), 'date_from');
            $qb->andWhere("{$dateField} >= :date_from_start")
                ->setParameter('date_from_start', $dateFromObj->format('Y-m-d 00:00:00'));
        }

        if (!empty($filters['date_to'])) {
            $dateToObj = $this->parseFilterDate($this->asString($filters['date_to']), 'date_to');
            $qb->andWhere("{$dateField} <= :date_to_end")
                ->setParameter('date_to_end', $dateToObj->format('Y-m-d 23:59:59'));
        }
    }

    /**
     * Parse a user-supplied list filter date, rejecting unparseable input with
     * a 400 instead of letting `new \DateTime()` raise an uncaught 500.
     */
    private function parseFilterDate(string $value, string $field): \DateTime
    {
        try {
            return new \DateTime($value);
        } catch (\Exception) {
            $this->throwBadRequest("Invalid {$field} filter");
        }
    }

    /**
     * Apply admin list sorting to the scheduled-jobs query.
     *
     * @param \Doctrine\ORM\QueryBuilder $qb
     *   The query builder being prepared for execution.
     * @param string $sort
     *   The requested sort key.
     * @param string $order
     *   The sort direction.
     */
    private function applyScheduledJobsSorting(\Doctrine\ORM\QueryBuilder $qb, string $sort, string $order): void
    {
        $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';

        $orderBy = match($sort) {
            'id' => 'sj.id',
            'adjusted_execution_time', 'date_to_be_executed' => 'sj.dateToBeExecuted',
            'date_create', 'date_created' => 'sj.dateCreate',
            'date_executed' => 'sj.dateExecuted',
            'description' => 'sj.description',
            default => 'sj.dateToBeExecuted'
        };

        $qb->orderBy($orderBy, $direction);

        // Deterministic tie-breaker so rows with equal primary values keep a
        // stable order across pages.
        if ($orderBy !== 'sj.id') {
            $qb->addOrderBy('sj.id', $direction);
        }
    }

    /**
     * Format a scheduled job for the admin list view.
     *
     * @param ScheduledJob $job
     *   The scheduled job entity to format.
     *
     * @return array<string, mixed>
     *   The lightweight scheduled-job payload returned to the list endpoint.
     */
    private function formatScheduledJobForList(ScheduledJob $job, bool $includeTransactions = false): array
    {
        // Convert timezone for datetime fields
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $displayConfig = $this->resolveConfigForDisplay($job);

        $dateCreate = \DateTime::createFromInterface($job->getDateCreate())->setTimezone($cmsTimezone);
        $dateToBeExecuted = \DateTime::createFromInterface($job->getDateToBeExecuted())->setTimezone($cmsTimezone);

        $dateExecuted = $job->getDateExecuted();
        if ($dateExecuted) {
            $dateExecuted = \DateTime::createFromInterface($dateExecuted)->setTimezone($cmsTimezone);
        }

        $jobTransactions = $includeTransactions ? $this->getJobTransactions((int) $job->getId()) : [];
        $recipientInfo = $this->extractPrimaryRecipientInfo($job);

        return [
            'id' => $job->getId(),
            'id_users' => $job->getUser()?->getId(),
            'user_email' => $job->getUser()?->getEmail(),
            'action_name' => $job->getAction()?->getName(),
            'data_table_name' => $job->getDataTable()?->getDisplayName(),
            'data_row' => $job->getDataRow()?->getId(),
            'record_ref' => $job->getRecordRef(),
            'action_ref' => $job->getActionRef(),
            'position' => $job->getPosition(),
            'arm' => $job->getArm(),
            'arm_hidden' => false,
            'attempt' => $job->getAttempt(),
            'reason' => $job->getReason(),
            'trigger_log_id' => $job->getTriggerLog()?->getId(),
            'subject_user_id' => $job->getSubjectUser()?->getId(),
            'redacted_at' => $job->getRedactedAt()?->format(\DateTimeInterface::ATOM),
            'job_types' => $job->getJobType()->getLookupValue(),
            'status' => $job->getStatus()->getLookupValue(),
            'status_code' => $job->getStatus()->getLookupCode(),
            'recipient_email' => $recipientInfo['recipient_email'],
            'recipient_user_id' => $recipientInfo['recipient_user_id'],
            'recipient_is_external' => $recipientInfo['recipient_is_external'],
            'delivery_policy' => $recipientInfo['delivery_policy'],
            'description' => $job->getDescription(),
            'user_timezone' => $job->getUser()?->getTimezone()?->getLookupCode() ?? 'Europe/Zurich',
            'date_scheduled' => $dateToBeExecuted->format('Y-m-d H:i:s'),
            'date_created' => $dateCreate->format('Y-m-d H:i:s'),
            'date_to_be_executed' => $dateToBeExecuted->format('Y-m-d H:i:s'),
            'date_executed' => $dateExecuted?->format('Y-m-d H:i:s'),
            'email_subject' => $this->extractEmailSubjectForList($displayConfig),
            'schedule' => $this->extractScheduleMetadata($job, $displayConfig),
            'config' => $displayConfig,
            'transactions' => $jobTransactions
        ];
    }

    /**
     * Surface the timezone-aware schedule intent for a job so the admin UI can
     * show, per job, the timezone it was calculated in and the intended local
     * ("wall-clock") execution time alongside the UTC-derived
     * `date_to_be_executed`. The data is sourced from the persisted
     * `config.schedule` written by the action scheduler; for legacy/system jobs
     * with no stored intent it is derived from the UTC execution instant.
     *
     * @param array<string, mixed>|null $config
     *   The display-ready job config (already decoded), or null when absent.
     *
     * @return array{timezone: string, timezone_source: ?string, local_datetime: ?string, is_wall_clock: bool}
     */
    private function extractScheduleMetadata(ScheduledJob $job, ?array $config): array
    {
        $schedule = is_array($config) && isset($config['schedule']) && is_array($config['schedule']) ? $config['schedule'] : [];

        $storedTimezone = $schedule['timezone'] ?? null;
        $timezone = is_string($storedTimezone) && $storedTimezone !== ''
            ? $storedTimezone
            : ($job->getUser()?->getTimezone()?->getLookupCode() ?? $this->cmsPreferenceService->getDefaultTimezoneCode());

        $storedLocal = $schedule['local_datetime'] ?? null;
        $localDatetime = is_string($storedLocal) && $storedLocal !== '' ? $storedLocal : null;
        if ($localDatetime === null) {
            try {
                $localDatetime = \DateTime::createFromInterface($job->getDateToBeExecuted())
                    ->setTimezone(new \DateTimeZone($timezone))
                    ->format('Y-m-d\TH:i:s');
            } catch (\Throwable) {
                $localDatetime = null;
            }
        }

        $timezoneSource = $schedule['timezone_source'] ?? null;

        return [
            'timezone' => $timezone,
            'timezone_source' => is_string($timezoneSource) ? $timezoneSource : null,
            'local_datetime' => $localDatetime,
            'is_wall_clock' => ($schedule['wall_clock'] ?? false) === true,
        ];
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

            $result = $this->jobSchedulerService->cancelJob($jobId, (string) ($userId ?: $this->lookupService::TRANSACTION_BY_BY_SYSTEM));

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
                    throw new ServiceException('Scheduled job not found', Response::HTTP_NOT_FOUND);
                }

                return $this->formatScheduledJobForDetail($job);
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
        $job = $this->jobSchedulerService->executeJob($jobId, LookupService::TRANSACTION_BY_BY_USER);
        return $job ? $this->blinding->blindJobPayload($this->formatScheduledJobForDetail($job)) : false;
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
            throw new ServiceException('Scheduled job not found', Response::HTTP_NOT_FOUND);
        }
        $actionId = $job->getAction()?->getId();
        if ($actionId !== null) {
            $this->actionAccess->assertCan($actionId, DataAccessSecurityService::PERMISSION_READ);
        }

        $this->jobSchedulerService->resolveDelivery(
            $jobId,
            $outcome,
            $note,
            $this->actionAccess->callerId(),
            LookupService::TRANSACTION_BY_BY_USER,
        );

        $detail = $this->getScheduledJobById($jobId);
        $detail['transactions'] = $this->getJobTransactions($jobId);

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
        return $this->jobSchedulerService->deleteJob($jobId, LookupService::TRANSACTION_BY_BY_USER);
    }

    /**
     * Get transactions related to a scheduled job.
     *
     * @param int $jobId
     *   The scheduled job id whose transaction log should be returned.
     *
     * @return array<int, array<string, mixed>>
     *   Formatted transaction entries for the job.
     */
    public function getJobTransactions(int $jobId): array
    {
        $cacheKey = "scheduled_job_transactions_{$jobId}";
        // The cached log is the full one; the group a randomized block's task job touched is hidden after the cache read.
        $transactions = $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_SCHEDULED_JOB, $jobId)
            ->getItem($cacheKey, function () use ($jobId) {
                $job = $this->scheduledJobRepository->find($jobId);

                if (!$job) {
                    throw new ServiceException('Scheduled job not found', Response::HTTP_NOT_FOUND);
                }

                /** @var list<\App\Entity\Transaction> $transactions */
                $transactions = $this->transactionRepository->createQueryBuilder('t')
                    ->where('t.tableName = :tableName')
                    ->andWhere('t.idTableName = :idTableName')
                    ->setParameter('tableName', 'scheduled_jobs')
                    ->setParameter('idTableName', $jobId)
                    ->orderBy('t.transactionTime', 'desc')
                    ->getQuery()
                    ->getResult();

                // Convert timezone for datetime fields
                $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());

                $formattedTransactions = [];
                foreach ($transactions as $transaction) {
                    $transactionTime = $transaction->getTransactionTime()->setTimezone($cmsTimezone);

                    $formattedTransactions[] = [
                        'transaction_id' => $transaction->getId(),
                        'transaction_time' => $transactionTime->format('Y-m-d H:i:s'),
                        'transaction_type' => $transaction->getTransactionType()?->getLookupValue(),
                        'transaction_type_code' => $transaction->getTransactionType()?->getLookupCode(),
                        'transaction_verbal_log' => $transaction->getTransactionLog(),
                        'user' => $transaction->getUser()?->getName()
                    ];
                }

                return $formattedTransactions;
            });

        $list = [];
        foreach ($this->asArray($transactions) as $transaction) {
            $list[] = $this->asAssocArray($transaction);
        }

        return $this->blinding->blindJobTransactions($jobId, $list);
    }


    /**
     * Format a scheduled job for the admin detail view.
     *
     * @param ScheduledJob $job
     *   The scheduled job entity to format.
     *
     * @return array<string, mixed>
     *   The full scheduled-job detail payload.
     */
    private function formatScheduledJobForDetail(ScheduledJob $job): array
    {
        // Convert timezone for datetime fields
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $displayConfig = $this->resolveConfigForDisplay($job);

        $dateCreate = \DateTime::createFromInterface($job->getDateCreate())->setTimezone($cmsTimezone);
        $dateToBeExecuted = \DateTime::createFromInterface($job->getDateToBeExecuted())->setTimezone($cmsTimezone);

        $dateExecuted = $job->getDateExecuted();
        if ($dateExecuted) {
            $dateExecuted = \DateTime::createFromInterface($dateExecuted)->setTimezone($cmsTimezone);
        }

        return [
            'id' => $job->getId(),
            'user' => [
                'id' => $job->getUser()?->getId(),
                'email' => $job->getUser()?->getEmail(),
            ],
            'action' => [
                'id' => $job->getAction()?->getId(),
                'name' => $job->getAction()?->getName(),
            ],
            'source' => [
                'data_table_id' => $job->getDataTable()?->getId(),
                'data_table_name' => $job->getDataTable()?->getName(),
                'data_row_id' => $job->getDataRow()?->getId(),
            ],
            'record_ref' => $job->getRecordRef(),
            'action_ref' => $job->getActionRef(),
            'position' => $job->getPosition(),
            'arm' => $job->getArm(),
            'arm_hidden' => false,
            'attempt' => $job->getAttempt(),
            'reason' => $job->getReason(),
            'trigger_log_id' => $job->getTriggerLog()?->getId(),
            'subject_user_id' => $job->getSubjectUser()?->getId(),
            'redacted_at' => $job->getRedactedAt()?->format(\DateTimeInterface::ATOM),
            'parent_job_id' => $job->getReminderMetadata()?->getParentJob()?->getId(),
            'reminder_data_table_id' => $job->getReminderMetadata()?->getReminderDataTable()?->getId(),
            'reminder_session_start_date' => $job->getReminderMetadata()?->getSessionStartDate()?->format('Y-m-d H:i:s'),
            'reminder_session_end_date' => $job->getReminderMetadata()?->getSessionEndDate()?->format('Y-m-d H:i:s'),
            'status' => [
                'id' => $job->getStatus()->getId(),
                'value' => $job->getStatus()->getLookupValue(),
                'code' => $job->getStatus()->getLookupCode()
            ],
            'job_type' => [
                'id' => $job->getJobType()->getId(),
                'value' => $job->getJobType()->getLookupValue(),
                'code' => $job->getJobType()->getLookupCode()
            ],
            'description' => $job->getDescription(),
            'date_create' => $dateCreate->format('Y-m-d H:i:s'),
            'date_to_be_executed' => $dateToBeExecuted->format('Y-m-d H:i:s'),
            'date_executed' => $dateExecuted?->format('Y-m-d H:i:s'),
            'user_timezone' => $job->getUser()?->getTimezone()?->getLookupCode() ?? $this->cmsPreferenceService->getDefaultTimezoneCode(),
            'schedule' => $this->extractScheduleMetadata($job, $displayConfig),
            'recipients' => $this->formatRecipientsForDetail($job),
            'config' => $displayConfig
        ];
    }

    /**
     * Build the recipient-info summary for the primary email recipient of a job.
     *
     * Prefers the first persisted email recipient snapshot. Falls back to the
     * job's linked user for legacy rows that have no snapshot.
     *
     * @return array{recipient_email: ?string, recipient_user_id: ?int, recipient_is_external: bool, delivery_policy: ?string}
     */
    private function extractPrimaryRecipientInfo(ScheduledJob $job): array
    {
        foreach ($job->getRecipients() as $recipient) {
            if ($recipient->getChannel() !== ScheduledJobRecipient::CHANNEL_EMAIL) {
                continue;
            }

            $linkedUser = $recipient->getUser();

            return [
                'recipient_email' => $recipient->getRecipientEmail() ?? $linkedUser?->getEmail(),
                'recipient_user_id' => $linkedUser?->getId(),
                'recipient_is_external' => $linkedUser === null,
                'delivery_policy' => $recipient->getDeliveryPolicy(),
            ];
        }

        $user = $job->getUser();

        return [
            'recipient_email' => $user?->getEmail(),
            'recipient_user_id' => $user?->getId(),
            'recipient_is_external' => false,
            'delivery_policy' => null,
        ];
    }

    /**
     * Build the full recipients array for the job detail payload.
     *
     * @return list<array{id: ?int, channel: string, recipient_type: string, recipient_email: ?string, id_users: ?int, delivery_policy: string, resolved_from: ?string}>
     */
    private function formatRecipientsForDetail(ScheduledJob $job): array
    {
        $recipients = [];
        foreach ($job->getRecipients() as $recipient) {
            $recipients[] = [
                'id' => $recipient->getId(),
                'channel' => $recipient->getChannel(),
                'recipient_type' => $recipient->getRecipientType(),
                'recipient_email' => $recipient->getRecipientEmail(),
                'id_users' => $recipient->getUser()?->getId(),
                'delivery_policy' => $recipient->getDeliveryPolicy(),
                'resolved_from' => $recipient->getResolvedFrom(),
            ];
        }

        return $recipients;
    }

    /**
     * Build a display-only scheduled-job config with translated content.
     *
     * The persisted config stored on the job remains unchanged; this method returns
     * a translated copy for admin list/detail rendering.
     *
     * @param ScheduledJob $job
     *   The scheduled job whose config should be resolved for display.
     *
     * @return array<string, mixed>|null
     *   The translated display config, or the original non-array payload.
     */
    private function resolveConfigForDisplay(ScheduledJob $job): ?array
    {
        $config = $job->getConfig();
        if ($job->getRedactedAt() !== null) {
            // The participant's data was erased (C20): the job shows that it existed, not what it said.
            $redacted = ['redacted' => true, 'message' => self::REDACTED_TEXT];
            if (is_array($config) && is_array($config['schedule'] ?? null)) {
                $redacted['schedule'] = $config['schedule'];
            }

            return $redacted;
        }
        if (!is_array($config)) {
            return $config;
        }

        $actionId = $job->getAction()?->getId();
        if (!$actionId) {
            return $config;
        }

        if (isset($config['email']) && is_array($config['email'])) {
            $config['email'] = $this->resolveTranslatedConfigFields(
                $actionId,
                $config['email'],
                ['subject', 'body', 'from_name', 'from_email']
            );
        }

        if (isset($config['notification']) && is_array($config['notification'])) {
            $config['notification'] = $this->resolveTranslatedConfigFields(
                $actionId,
                $config['notification'],
                ['subject', 'body']
            );
        }

        return $config;
    }

    /**
     * Resolve configured translation keys for the specified config fields.
     *
     * @param array<array-key, mixed> $config
     *   The config subsection containing translatable fields.
     * @param string[] $fields
     *   The field names that should be translated when present.
     *
     * @return array<array-key, mixed>
     *   The config subsection with translated field values.
     */
    private function resolveTranslatedConfigFields(int $actionId, array $config, array $fields): array
    {
        foreach ($fields as $field) {
            if (!isset($config[$field]) || !is_string($config[$field]) || trim($config[$field]) === '') {
                continue;
            }

            $config[$field] = $this->adminActionTranslationService->resolveTranslationForDefaultLanguage(
                $actionId,
                $config[$field]
            );
        }

        return $config;
    }

    /**
     * Extract the translated subject used by the scheduled-jobs list view.
     *
     * @param array<string, mixed>|null $config
     *   The display-ready scheduled-job config.
     *
     * @return string|null
     *   The translated email or notification subject, or `null` when unavailable.
     */
    private function extractEmailSubjectForList(?array $config): ?string
    {
        if (!is_array($config)) {
            return null;
        }
        if (($config['redacted'] ?? false) === true) {
            return self::REDACTED_TEXT;
        }

        $email = $config['email'] ?? null;
        $emailSubject = is_array($email) ? ($email['subject'] ?? null) : null;
        if (is_string($emailSubject) && trim($emailSubject) !== '') {
            return $emailSubject;
        }

        $notification = $config['notification'] ?? null;
        $notificationSubject = is_array($notification) ? ($notification['subject'] ?? null) : null;
        if (is_string($notificationSubject) && trim($notificationSubject) !== '') {
            return $notificationSubject;
        }

        return null;
    }

}
