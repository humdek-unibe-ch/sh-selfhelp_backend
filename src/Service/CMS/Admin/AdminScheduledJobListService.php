<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\ScheduledJob;
use App\Repository\ScheduledJobRepository;
use App\Service\Action\ActionBlinding;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;

/**
 * The list of scheduled jobs for the admin screens: all jobs at once (the calendar, exports) and one page with filters,
 * search and sorting.
 *
 * A list is cached per set of arguments and per search scope. The jobs of randomized actions are blinded for a caller who
 * may not see arms, after the cache read (C10, C19).
 */
class AdminScheduledJobListService extends BaseService
{
    public function __construct(
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly CacheService $cache,
        private readonly ActionBlinding $blinding,
        private readonly AdminScheduledJobFormatter $formatter,
    ) {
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
                    $jobs[] = $this->formatter->formatScheduledJobForList($job);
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
                    $jobs[] = $this->formatter->formatScheduledJobForList($job, $includeTransactions);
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
}
