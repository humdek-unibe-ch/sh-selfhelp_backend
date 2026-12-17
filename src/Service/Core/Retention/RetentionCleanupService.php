<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core\Retention;

use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Runs every tagged retention policy and writes one operations line with the counts (D317).
 */
final class RetentionCleanupService
{
    /**
     * @param iterable<RetentionPolicyInterface> $policies
     */
    public function __construct(
        #[AutowireIterator('tpfwb.retention_policy')]
        private readonly iterable $policies,
        private readonly TransactionService $transactions,
    ) {
    }

    /**
     * @return array<string, int> policy name => rows deleted
     */
    public function run(\DateTimeImmutable $now): array
    {
        $counts = [];
        foreach ($this->policies as $policy) {
            $counts[$policy->name()] = $policy->purge($now);
        }

        $parts = [];
        foreach ($counts as $name => $count) {
            $parts[] = $name . '=' . $count;
        }
        $this->transactions->logTransaction(
            LookupService::TRANSACTION_TYPES_DELETE,
            LookupService::TRANSACTION_BY_BY_CRON_JOB,
            'retention_cleanup',
            null,
            false,
            'retention_cleanup ' . implode(' ', $parts),
        );

        return $counts;
    }
}
