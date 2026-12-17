<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Lookup;
use App\Entity\User;
use App\EventListener\ApiRequestLoggerService;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Secrets stay out of the request log (F696, F697, P4-A11).
 */
final class ApiRequestLogSecretsTest extends QaWebTestCase
{
    private const TOKEN = 'abcdef0123456789abcdef0123456789';
    private const UNKNOWN = '0123456789abcdef0123456789abcdef';

    public function testValidationTokenIsNotStored(): void
    {
        $this->seedTokenOnGuest();

        $this->jsonRequest('GET', '/cms-api/v1/validate/' . self::TOKEN, null, null);
        $this->jsonRequest('GET', '/cms-api/v1/validate/' . self::UNKNOWN, null, null);

        /** @var Connection $db */
        $db = self::getContainer()->get(Connection::class);
        $rows = $db->fetchAllAssociative('SELECT path, request_params, response_data FROM api_request_logs');
        foreach ($rows as $row) {
            foreach (['path', 'request_params', 'response_data'] as $column) {
                $value = self::coerceString($row[$column] ?? '');
                self::assertStringNotContainsString(self::TOKEN, $value);
                self::assertStringNotContainsString(self::UNKNOWN, $value);
            }
        }

        $stored = $db->fetchOne(
            "SELECT path FROM api_request_logs WHERE path = '/cms-api/v1/validate/********' ORDER BY id DESC",
        );
        self::assertSame('/cms-api/v1/validate/********', $stored);
    }

    public function testServiceAccountIsMasked(): void
    {
        self::assertSame(
            ['service_account' => '********'],
            ApiRequestLoggerService::maskSecrets(['service_account' => '{"private_key":"qa"}']),
        );
    }

    private function seedTokenOnGuest(): void
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_GUEST_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $user->setToken(hash('sha256', self::TOKEN));
        $invited = $em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::USER_STATUS,
            'lookupCode' => LookupService::USER_STATUS_INVITED,
        ]);
        self::assertInstanceOf(Lookup::class, $invited);
        $user->setStatus($invited);
        $em->flush();
    }
}
