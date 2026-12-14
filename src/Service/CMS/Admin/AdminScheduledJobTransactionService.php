<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\ScheduledJobRepository;
use App\Repository\TransactionRepository;
use App\Service\Action\ActionBlinding;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\BaseService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The audit log of one scheduled job: its transactions, newest first, in the CMS timezone.
 *
 * The full log is cached per job; for a caller who may not see arms the group a randomized block's task job touched is
 * hidden after the cache read.
 */
class AdminScheduledJobTransactionService extends BaseService
{
    public function __construct(
        private readonly CacheService $cache,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly TransactionRepository $transactionRepository,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly ActionBlinding $blinding,
    ) {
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
                    throw ServiceException::withText('scheduled_job_not_found', 'Scheduled job not found', Response::HTTP_NOT_FOUND);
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
}
