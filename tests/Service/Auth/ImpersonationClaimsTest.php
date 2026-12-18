<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Http\RequestContext;
use App\Security\JWTService;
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

        $minted = $jwt->createImpersonationToken($target, $admin);
        $payload = $jwt->verifyAndDecodeAccessToken($this->asString($minted['access_token']));

        self::assertTrue($jwt->isImpersonationPayload($payload));
        self::assertSame(['sub' => $admin->getPublicId()], $payload['act'] ?? null, '`act.sub` is the only claim that names the administrator.');
        self::assertArrayNotHasKey('impersonated_by', $payload);
        self::assertSame($admin->getPublicId(), $jwt->getImpersonatorPublicId($payload));
    }

    public function testTheRequestContextReadsTheImpersonatorAttribute(): void
    {
        $context = $this->service(UserContextService::class);
        $adminId = (int) $this->user(QaBaselineFixture::QA_ADMIN_EMAIL)->getId();

        $this->requests->push($this->requestWith(
            ['sub' => '3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00', 'impersonation' => true, 'act' => ['sub' => '4a2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b01']],
            $adminId,
        ));
        self::assertTrue($context->isImpersonating());
        self::assertSame($adminId, $context->getImpersonatedByUserId());
        $this->requests->pop();

        // Impersonation flag without the attribute the authenticator sets: nobody is named.
        foreach ([
            ['sub' => '3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00', 'impersonation' => true, 'impersonated_by' => 9],
            ['sub' => '3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00', 'impersonation' => true, 'act' => ['id_users' => 9]],
        ] as $payload) {
            $this->requests->push($this->requestWith($payload));
            self::assertNull($context->getImpersonatedByUserId(), 'Without the authenticator attribute the administrator is not named.');
            $this->requests->pop();
        }

        // A token with only `impersonated_by` and no impersonation flag is an ordinary token.
        $this->requests->push($this->requestWith(['sub' => '3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00', 'impersonated_by' => 9]));
        self::assertFalse($context->isImpersonating());
        self::assertNull($context->getImpersonatedByUserId());
        $this->requests->pop();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requestWith(array $payload, ?int $impersonatorId = null): Request
    {
        $request = Request::create('/qa/impersonation-claims', 'GET');
        $request->attributes->set(RequestContext::TOKEN_PAYLOAD_ATTRIBUTE, $payload);
        if ($impersonatorId !== null) {
            $request->attributes->set(RequestContext::IMPERSONATOR_ID_ATTRIBUTE, $impersonatorId);
        }

        return $request;
    }

    private function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, "{$email} must be seeded. Run: composer test:reset-db");

        return $user;
    }
}
