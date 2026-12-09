<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The frame every write on a user account shares: it runs in one database transaction, and it leaves its row in the
 * transaction log. The rights are checked before the frame opens (rule 4.6d), so a refusal is audited and not rolled back.
 */
class AdminUserWriteRunner
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
    ) {
    }

    /**
     * Execute operation within a database transaction
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        $this->entityManager->beginTransaction();

        try {
            $result = $operation();
            $this->entityManager->commit();
            return $result;
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Log user transaction
     */
    public function log(string $transactionType, User $user, string $message, string $table = 'users'): void
    {
        $this->transactionService->logTransaction(
            $transactionType,
            LookupService::TRANSACTION_BY_BY_USER,
            $table,
            $user->getId(),
            $table === 'users' ? $user : false,
            $message
        );
    }
}
