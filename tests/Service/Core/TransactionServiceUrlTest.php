<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The transaction log names the request a signed-in user's change came from by its path, never with the query
 * string: a plugin may carry a guest secret there (the SurveyJS guest key and claim token in the app's browser shell).
 */
#[Group('security')]
final class TransactionServiceUrlTest extends QaKernelTestCase
{
    public function testTheTransactionLogKeepsThePathWithoutTheQuery(): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $requests = $this->service(RequestStack::class);
        $requests->push(Request::create('/cms-api/v1/plugins/qa-plugin/published/SV_1/submit?page_id=494&guest_key=qa-secret-guest&claim_token=qa-secret-claim', 'POST'));

        try {
            $transaction = $this->service(TransactionService::class)->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'qa_transactions_url',
                1,
            );
        } finally {
            $requests->pop();
        }

        $log = json_decode((string) $transaction->getTransactionLog(), true);
        self::assertIsArray($log);
        self::assertSame('/cms-api/v1/plugins/qa-plugin/published/SV_1/submit', $log['url']);
        self::assertStringNotContainsString('qa-secret', (string) $transaction->getTransactionLog());
    }
}
