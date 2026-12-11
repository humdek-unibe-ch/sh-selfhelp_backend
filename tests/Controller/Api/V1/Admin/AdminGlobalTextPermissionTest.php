<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\CMS\GlobalVariableService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Permission matrix of the global values routes (text store part 2, P2-A9): `GET /admin/texts/global` and
 * `GET /admin/texts/global/history` need `admin.text.read`, `PUT /admin/texts/global` needs `admin.text.update`.
 *
 * The seeded matrix (admin allowed; editor, user and guest 403; anonymous 401) is asserted for each route; real roles
 * with only the rights in question show the two halves: the reader reads and may not save, the updater saves, and the
 * update right alone does not open a read route (rule 4.13: a role that holds update also holds read, which the role
 * editor makes true, not the route).
 */
#[Group('security')]
final class AdminGlobalTextPermissionTest extends QaWebTestCase
{
    use InteractsWithActionPlanning;
    use PermissionMatrixProvider;

    private const API = '/cms-api/v1/admin/texts/global';
    private const GERMAN = 1;
    private const KEY = 'qa_gt_perm_value';

    protected EntityManagerInterface $em;

    /**
     * Read by the planning-job reader of {@see InteractsWithActionPlanning}, which this test does not use; a web test case has no
     * such property of its own (a {@see \App\Tests\Support\QaKernelTestCase} has).
     */
    protected int $jobsAtStart = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    public function testTheReadRoutesEnforceTheAdminOnlyMatrix(): void
    {
        $this->assertAdminOnlyMatrix('GET', self::API);
        $this->assertAdminOnlyMatrix('GET', self::API . '/history');
    }

    public function testTheSaveRouteIsForbiddenToEveryPersonaButTheAdminAndRefusesAnonymous(): void
    {
        // The negative half only: the success path writes, and OwnerTextsTest and the next tests cover it
        $this->assertForbiddenForNonAdmins('PUT', self::API, ['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN, 'content' => 'x', 'seen_hash' => '']]]);
    }

    public function testARoleWithOnlyTheTextReadRightReadsTheValuesAndTheHistoryAndMayNotSave(): void
    {
        $token = $this->tokenOf('gt_read', ['admin.access', 'admin.text.read']);

        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API, null, $token));
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/history', null, $token));
        $this->assertEnvelope403($this->jsonRequest('PUT', self::API, ['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN, 'content' => 'x', 'seen_hash' => '']]], $token));
        self::assertArrayNotHasKey(self::KEY, $this->service(GlobalVariableService::class)->getGlobalVariableValues(self::GERMAN), 'The refused save wrote nothing.');
    }

    public function testARoleWithTheTextUpdateRightSavesAGlobalValue(): void
    {
        $token = $this->tokenOf('gt_update', ['admin.access', 'admin.text.read', 'admin.text.update']);

        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, ['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN, 'content' => 'QA Wert', 'seen_hash' => '']]], $token));
        self::assertContains(self::KEY, array_map(static fn (mixed $entry): mixed => is_array($entry) ? ($entry['key'] ?? null) : null, self::asList($saved['entries'] ?? null)));
        self::assertSame('QA Wert', $this->service(GlobalVariableService::class)->getGlobalVariableValues(self::GERMAN)[self::KEY] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, ['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN, 'content' => null, 'seen_hash' => hash('sha256', 'QA Wert')]]], $token));
    }

    public function testTheTextUpdateRightAloneDoesNotOpenTheReadRoutes(): void
    {
        $token = $this->tokenOf('gt_update_only', ['admin.access', 'admin.text.update']);

        $this->assertEnvelope403($this->jsonRequest('GET', self::API, null, $token));
        $this->assertEnvelope403($this->jsonRequest('GET', self::API . '/history', null, $token));
    }

    /**
     * The token of a user whose only role holds the named route permissions.
     *
     * @param list<string> $permissions
     */
    private function tokenOf(string $slug, array $permissions): string
    {
        $persona = $this->persona($slug, $permissions);
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());

        return $this->loginAs(self::asString($persona['user']->getEmail()));
    }
}
