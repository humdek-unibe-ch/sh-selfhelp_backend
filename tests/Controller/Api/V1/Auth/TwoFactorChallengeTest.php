<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Service\Core\PublicId;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Component\Mime\Email;

/**
 * Two-factor login uses an opaque challenge (D313).
 */
#[TestGroup('security')]
final class TwoFactorChallengeTest extends QaWebTestCase
{
    public function testLoginAnswersAChallenge(): void
    {
        $this->optUserIntoTwoFactor();
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => QaBaselineFixture::QA_USER_EMAIL,
            'password' => QaBaselineFixture::QA_PASSWORD,
        ]));

        self::assertTrue($data['requires_2fa'] ?? false);
        $challenge = $data['challenge'] ?? null;
        self::assertIsString($challenge);
        self::assertTrue(PublicId::isValid($challenge));
        self::assertArrayNotHasKey('id_users', $data);
    }

    public function testTheChallengeVerifies(): void
    {
        $this->client->disableReboot();
        $this->optUserIntoTwoFactor();
        $login = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => QaBaselineFixture::QA_USER_EMAIL,
            'password' => QaBaselineFixture::QA_PASSWORD,
        ]));
        $challenge = $login['challenge'] ?? null;
        self::assertIsString($challenge);
        $code = $this->mailedTwoFactorCode();

        $verify = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/two-factor-verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]));
        self::assertArrayHasKey('access_token', $verify);
        $accessToken = $verify['access_token'];
        self::assertIsString($accessToken);
        self::assertNotSame('', $accessToken);

        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        self::assertIsArray($verify['user'] ?? null);
        self::assertSame($user->getPublicId(), $verify['user']['id'] ?? null);
    }

    public function testAUsedChallengeIs401(): void
    {
        $this->client->disableReboot();
        $this->optUserIntoTwoFactor();
        $login = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => QaBaselineFixture::QA_USER_EMAIL,
            'password' => QaBaselineFixture::QA_PASSWORD,
        ]));
        $challenge = $login['challenge'] ?? null;
        self::assertIsString($challenge);
        $code = $this->mailedTwoFactorCode();

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/two-factor-verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]));

        $again = $this->jsonRequest('POST', '/cms-api/v1/auth/two-factor-verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]);
        $this->assertEnvelope401($again);
        self::assertSame('two_factor_invalid', $again['error'] ?? null);
    }

    private function optUserIntoTwoFactor(): void
    {
        $em = $this->em();
        $user = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $group = new Group();
        $group->setName('qa_public_id_2fa');
        $group->setDescription('QA two-factor group');
        $group->setRequires2fa(true);
        $em->persist($group);
        $membership = new UsersGroup();
        $membership->setUser($user);
        $membership->setGroup($group);
        $em->persist($membership);
        $em->flush();
    }

    private function mailedTwoFactorCode(): string
    {
        foreach (array_reverse(self::getMailerMessages()) as $message) {
            if (!$message instanceof Email) {
                continue;
            }
            $body = (string) ($message->getHtmlBody() ?: $message->getTextBody() ?: '');
            if (preg_match('/class="email-code"[^>]*>([0-9]{6})</', $body, $match) === 1) {
                return $match[1];
            }
        }

        self::fail('The mailed two-factor code was not found.');
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }
}
