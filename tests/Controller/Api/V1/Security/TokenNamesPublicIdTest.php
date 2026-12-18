<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Security;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Security\JWTService;
use App\Service\Core\PublicId;
use App\Service\Sync\RealtimeEventNames;
use App\Tests\Support\MercureTestRecorder;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in person is named by public id in tokens and impersonation events (D329).
 */
#[Group('security')]
final class TokenNamesPublicIdTest extends QaWebTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    public function testTheAccessTokenNamesThePersonByPublicIdOnly(): void
    {
        $user = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $jwt = $this->service(JWTService::class);

        $loginPayload = $jwt->verifyAndDecodeAccessToken($jwt->createToken($user));
        self::assertSame($user->getPublicId(), $loginPayload['sub'] ?? null);
        self::assertArrayNotHasKey('id_users', $loginPayload);

        $preview = $jwt->createMobilePreviewToken($user);
        $previewPayload = $jwt->verifyAndDecodeAccessToken($this->asString($preview['access_token']));
        self::assertSame($user->getPublicId(), $previewPayload['sub'] ?? null);
        self::assertArrayNotHasKey('id_users', $previewPayload);
    }

    public function testATokenOfTheOldShapeIsRefused(): void
    {
        $user = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $tokens = $this->service(JWTTokenManagerInterface::class);

        $oldIdUsers = $tokens->createFromPayload($user, ['id_users' => (int) $user->getId()]);
        $oldNumericSub = $tokens->createFromPayload($user, ['sub' => (string) $user->getId()]);

        foreach ([$oldIdUsers, $oldNumericSub] as $token) {
            $envelope = $this->jsonRequest('GET', '/cms-api/v1/auth/user-data', null, $token);
            self::assertSame(Response::HTTP_UNAUTHORIZED, $envelope['status'] ?? null);
        }
    }

    public function testAnImpersonationTokenOfAnUnknownAdministratorIsRefused(): void
    {
        $target = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $tokens = $this->service(JWTTokenManagerInterface::class);

        $token = $tokens->createFromPayload($target, [
            'sub' => $target->getPublicId(),
            'impersonation' => true,
            'act' => ['sub' => PublicId::generate()],
        ]);

        $envelope = $this->jsonRequest('GET', '/cms-api/v1/auth/user-data', null, $token);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $envelope['status'] ?? null);
    }

    public function testTheImpersonationEventNamesNobodyById(): void
    {
        $this->client->disableReboot();
        $hub = $this->service(MercureTestRecorder::class);
        self::assertInstanceOf(MercureTestRecorder::class, $hub);
        $hub->reset();

        $target = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $adminToken = $this->loginAsQaAdmin();

        $start = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/users/%d/impersonate', (int) $target->getId()),
            null,
            $adminToken,
        ));
        $impersonationToken = $this->asString($start['impersonation_token'] ?? '');

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/users/stop-impersonate',
            null,
            $impersonationToken,
        ));

        $statusUpdates = array_values(array_filter(
            $hub->getUpdates(),
            static fn ($update): bool => $update->getType() === RealtimeEventNames::IMPERSONATION_STATUS,
        ));
        self::assertCount(2, $statusUpdates);

        $expectedTopicSuffix = '/users/' . $target->getPublicId() . '/impersonation';
        foreach ($statusUpdates as $update) {
            $topics = $update->getTopics();
            self::assertCount(1, $topics);
            self::assertStringEndsWith($expectedTopicSuffix, $this->asString($topics[0]));
        }

        $startPayload = json_decode($statusUpdates[0]->getData(), true);
        self::assertIsArray($startPayload);
        self::assertSame(['active', 'targetEmail', 'expiresAt', 'expiresIn'], array_keys($startPayload));

        $stopPayload = json_decode($statusUpdates[1]->getData(), true);
        self::assertSame(['active' => false], $stopPayload);
    }

    private function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, "{$email} must be seeded. Run: composer test:reset-db");

        return $user;
    }
}
