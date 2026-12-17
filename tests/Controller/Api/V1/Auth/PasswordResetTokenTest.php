<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Password reset by the mailed token only (D313).
 */
#[Group('security')]
final class PasswordResetTokenTest extends QaWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $factory = self::getContainer()->get('limiter.auth_forgot_password');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $factory->create('forgot:' . QaBaselineFixture::QA_USER_EMAIL)->reset();
    }

    public function testTheMailedTokenResets(): void
    {
        $this->client->disableReboot();
        $token = $this->requestResetAndReadToken();
        $newPassword = 'QaResetPassw0rd!2026';

        $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/auth/reset-password', [
                'token' => $token,
                'password' => $newPassword,
            ], null)
        );

        $login = $this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => QaBaselineFixture::QA_USER_EMAIL,
            'password' => $newPassword,
        ], null);
        $this->assertEnvelopeSuccess($login);
    }

    public function testIdUsersIsRefused(): void
    {
        $this->client->disableReboot();
        $token = $this->requestResetAndReadToken();
        $user = $this->qaUser();

        $envelope = $this->jsonRequest('POST', '/cms-api/v1/auth/reset-password', [
            'token' => $token,
            'password' => 'QaResetPassw0rd!2026',
            'id_users' => $user->getId(),
        ], null);
        $this->assertEnvelope400($envelope);
        self::assertSame('request_invalid', $envelope['error'] ?? null);
    }

    public function testTheTokenIsStoredHashed(): void
    {
        $this->client->disableReboot();
        $token = $this->requestResetAndReadToken();

        $this->em()->clear();
        $user = $this->qaUser();
        self::assertSame(hash('sha256', $token), $user->getPasswordResetToken());
    }

    private function requestResetAndReadToken(): string
    {
        $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/auth/forgot-password', [
                'email' => QaBaselineFixture::QA_USER_EMAIL,
            ], null)
        );

        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'Forgot-password must send a recovery email.');
        foreach (array_reverse($messages) as $message) {
            if (!$message instanceof Email) {
                continue;
            }
            $body = (string) ($message->getHtmlBody() ?: $message->getTextBody() ?: '');
            if (preg_match('#/reset/([a-f0-9]{64})#', $body, $match) === 1) {
                return $match[1];
            }
        }

        self::fail('The mailed reset token was not found.');
    }

    private function qaUser(): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }
}
