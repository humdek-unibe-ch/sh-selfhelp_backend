<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Auth\JWTService;
use App\Service\Auth\UserContextService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The claims of an impersonation token (RFC 8693): the target is the subject, the administrator behind the session is
 * `act.sub`, and nothing else names them. The retired `impersonated_by` claim and `act.id_users` are neither written nor
 * read, so a token that carries only those is no impersonation of anybody.
 */
#[Group('security')]
final class ImpersonationClaimsTest extends QaKernelTestCase
{
    private RequestStack $requests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requests = $this->service(RequestStack::class);
        while ($this->requests->getCurrentRequest() !== null) {
            $this->requests->pop();
        }
    }

    protected function tearDown(): void
    {
        while ($this->requests->getCurrentRequest() !== null) {
            $this->requests->pop();
        }
        parent::tearDown();
    }

    public function testAMintedImpersonationTokenNamesTheAdministratorByActSubOnly(): void
    {
        $jwt = $this->service(JWTService::class);
        $admin = $this->user(QaBaselineFixture::QA_ADMIN_EMAIL);
        $target = $this->user(QaBaselineFixture::QA_USER_EMAIL);

        $minted = $jwt->createImpersonationToken($target, (int) $admin->getId());
        $payload = $jwt->verifyAndDecodeAccessToken($this->asString($minted['access_token']));

        self::assertTrue($jwt->isImpersonationPayload($payload));
        self::assertSame(['sub' => (string) $admin->getId()], $payload['act'] ?? null, '`act.sub` is the only claim that names the administrator.');
        self::assertArrayNotHasKey('impersonated_by', $payload);
        self::assertSame((int) $admin->getId(), $jwt->getImpersonatorUserId($payload));
    }

    public function testTheRequestContextReadsActSubAndNothingElse(): void
    {
        $context = $this->service(UserContextService::class);

        $this->requests->push($this->requestWith(['sub' => '5', 'id_users' => 5, 'impersonation' => true, 'act' => ['sub' => '9']]));
        self::assertTrue($context->isImpersonating());
        self::assertSame(9, $context->getImpersonatedByUserId());
        $this->requests->pop();

        // Only the retired claims: the administrator is not named, whatever else the token says.
        foreach ([
            ['sub' => '5', 'id_users' => 5, 'impersonation' => true, 'impersonated_by' => 9],
            ['sub' => '5', 'id_users' => 5, 'impersonation' => true, 'act' => ['id_users' => 9]],
        ] as $payload) {
            $this->requests->push($this->requestWith($payload));
            self::assertNull($context->getImpersonatedByUserId(), 'A retired claim does not name the administrator.');
            $this->requests->pop();
        }

        // A token with only `impersonated_by` and no impersonation flag is an ordinary token.
        $this->requests->push($this->requestWith(['sub' => '5', 'id_users' => 5, 'impersonated_by' => 9]));
        self::assertFalse($context->isImpersonating());
        self::assertNull($context->getImpersonatedByUserId());
        $this->requests->pop();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requestWith(array $payload): Request
    {
        $request = Request::create('/qa/impersonation-claims', 'GET');
        $request->attributes->set('_jwt_payload', $payload);

        return $request;
    }

    private function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, "{$email} must be seeded. Run: composer test:reset-db");

        return $user;
    }
}
