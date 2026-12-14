<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Core\VariableResolverService;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Behavioural coverage for {@see VariableResolverService::getAllVariables()} —
 * the variable set used by conditions and content interpolation (plan Phase 8:
 * platform/language/time variables).
 *
 * `includeGlobalVars: false` keeps the assertions independent of the optional
 * tpfwb-global-values page so the system-variable contract is what is verified.
 */
final class VariableResolverServiceTest extends QaKernelTestCase
{
    private VariableResolverService $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = $this->service(VariableResolverService::class);
    }

    public function testAnonymousContextHasSafeDefaults(): void
    {
        $vars = $this->resolver->getAllVariables(null, 7, false);

        self::assertSame([], $vars['user_group'], 'Anonymous user_group must be empty.');
        self::assertSame(7, $vars['language'], 'language must echo the supplied id for anonymous callers.');
        self::assertSame('', $vars['last_login']);
        self::assertSame('web', $vars['platform'], 'No request => web platform.');
        self::assertSame('TPF Workbench', $vars['project_name']);
        self::assertSame('', $vars['user_name']);
        self::assertSame('', $vars['user_email']);
    }

    public function testMaintenanceMessageFallsBackToDefaultWhenNotInMaintenance(): void
    {
        // With no maintenance lock file / env switch the operator note is empty,
        // so the seeded `maintenance` page never renders a blank placeholder.
        $vars = $this->resolver->getAllVariables(null, 1, false);

        self::assertArrayHasKey('maintenance_message', $vars);
        self::assertSame(
            VariableResolverService::DEFAULT_MAINTENANCE_MESSAGE,
            $vars['maintenance_message'],
        );
    }

    public function testTimeVariablesAreCurrentAndWellFormed(): void
    {
        $vars = $this->resolver->getAllVariables(null, 1, false);

        self::assertSame(date('Y-m-d'), $vars['current_date']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $this->coerceString($vars['current_datetime']));
        self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $this->coerceString($vars['current_time']));
    }

    public function testAuthenticatedUserExposesGroupMembership(): void
    {
        $userId = $this->userId(QaBaselineFixture::QA_USER_EMAIL);

        $vars = $this->resolver->getAllVariables($userId, 1, false);

        self::assertIsArray($vars['user_group']);
        self::assertContains('subject', $vars['user_group'], 'qa.user belongs to the subject group.');
    }

    /**
     * F04: a visitor controls every query and body parameter, so none of them may
     * become a condition or interpolation variable. Only values the server
     * defines are variables; route parameters travel separately as `{{route.*}}`.
     */
    public function testRequestParametersAreNeverExposedAsVariables(): void
    {
        $stack = $this->service(RequestStack::class);
        $stack->push(new Request(
            ['injected_query' => 'evil', 'language' => '99', 'user_name' => 'spoofed'],
            ['injected_body' => 'evil'],
        ));

        try {
            $vars = $this->resolver->getAllVariables(null, 1, false);
        } finally {
            $stack->pop();
        }

        self::assertArrayNotHasKey('injected_query', $vars, 'A query parameter must not become a variable.');
        self::assertArrayNotHasKey('injected_body', $vars, 'A body parameter must not become a variable.');
        self::assertSame(1, $vars['language'], 'A request parameter must never shadow a system variable.');
        self::assertSame('', $vars['user_name'], 'A request parameter must never shadow a system variable.');
    }

    public function testPlatformComesFromClientTypeHeaderOnly(): void
    {
        $stack = $this->service(RequestStack::class);

        // Query/body `platform` alone must not set the variable (distinct language id
        // so the per-request memo of getAllVariables does not hide this case).
        $queryOnly = Request::create('/cms-api/v1/pages', 'GET', ['platform' => 'mobile']);
        $queryOnly->headers->remove('X-Client-Type');
        $stack->push($queryOnly);
        try {
            self::assertSame(
                'web',
                $this->resolver->getAllVariables(null, 1, false)['platform'],
                'A platform query or body value must not set the platform variable.',
            );
        } finally {
            $stack->pop();
        }

        $mobile = Request::create('/cms-api/v1/pages');
        $mobile->headers->set('X-Client-Type', 'mobile');
        $stack->push($mobile);
        try {
            self::assertSame('mobile', $this->resolver->getAllVariables(null, 2, false)['platform']);
        } finally {
            $stack->pop();
        }
    }

    private function userId(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, "{$email} must be seeded. Run: composer test:reset-db");

        return (int) $user->getId();
    }
}
