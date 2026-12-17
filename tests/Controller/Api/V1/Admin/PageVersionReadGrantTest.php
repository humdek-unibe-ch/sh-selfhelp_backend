<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Lookup;
use App\Entity\Role;
use App\Entity\RoleDataAccess;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Reading a page's versions shows the page's content, so every version read route needs the read grant on the page
 * besides its route permission (rule 4), like the version writes already do (F234, F235). Without it, a caller with
 * only `admin.page_version.read` / `admin.page_version.compare` read the whole structure of any page, and
 * `include_page_json` handed it out in full.
 */
#[PhpUnitGroup('security')]
final class PageVersionReadGrantTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const READER_EMAIL = 'qa.page.version.reader@tpfwb.test';
    private const READER_ROLE = 'qa_page_version_reader_role';

    private const READER_PERMISSIONS = [
        'admin.access',
        'admin.page.read',
        'admin.page_version.read',
        'admin.page_version.compare',
    ];

    private EntityManagerInterface $em;
    private Role $readerRole;
    private string $readerToken;

    protected function setUp(): void
    {
        parent::setUp();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;

        $roles = new RoleFactory($this->em);
        $users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );

        $this->readerRole = $roles->createRole(self::READER_ROLE);
        foreach (self::READER_PERMISSIONS as $permission) {
            $roles->grantPermission($this->readerRole, $permission);
        }
        $users->createUser(self::READER_EMAIL, 'QA Page Version Reader', roles: [$this->readerRole]);
        $this->readerToken = $this->loginAs(self::READER_EMAIL);
    }

    public function testEveryVersionReadOfAPageTheCallerMayNotSeeIsRefused(): void
    {
        [$pageId, $olderVersionId, $newerVersionId] = $this->pageWithTwoVersions('qa_version_read_foreign');

        foreach ($this->readRoutes($pageId, $olderVersionId, $newerVersionId) as $label => $uri) {
            $this->jsonRequest('GET', $uri, null, $this->readerToken);
            self::assertSame(
                Response::HTTP_FORBIDDEN,
                $this->client->getResponse()->getStatusCode(),
                "$label: the route permission alone must not read the versions of a page the caller may not see.",
            );
        }
    }

    public function testTheReadGrantOnThePageOpensEveryVersionRead(): void
    {
        [$pageId, $olderVersionId, $newerVersionId] = $this->pageWithTwoVersions('qa_version_read_granted');
        $this->grantOnPage($this->readerRole, $pageId, DataAccessSecurityService::PERMISSION_READ);

        foreach ($this->readRoutes($pageId, $olderVersionId, $newerVersionId) as $label => $uri) {
            $this->jsonRequest('GET', $uri, null, $this->readerToken);
            self::assertSame(
                Response::HTTP_OK,
                $this->client->getResponse()->getStatusCode(),
                "$label: the read grant on the page is enough to read its versions.",
            );
        }
    }

    public function testComparingTwoVersionsWithThePageJsonReturnsBothStructuresAndTheFieldInfo(): void
    {
        [$pageId, $olderVersionId, $newerVersionId] = $this->pageWithTwoVersions('qa_version_read_compare');
        $this->grantOnPage($this->readerRole, $pageId, DataAccessSecurityService::PERMISSION_READ);
        $uri = sprintf('/cms-api/v1/admin/pages/%d/versions/compare/%d/%d', $pageId, $olderVersionId, $newerVersionId);

        $plain = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $this->readerToken));
        $this->assertLastResponseMatchesSchema('responses/admin/page_versions_comparison');
        self::assertArrayNotHasKey('field_info', $plain, 'Without the flag the response keeps its old shape.');
        self::assertArrayNotHasKey('page_json', self::asArray($plain['version1'] ?? null));

        $readable = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri . '?include_page_json=true', null, $this->readerToken));
        $this->assertLastResponseMatchesSchema('responses/admin/page_versions_comparison');
        foreach (['version1', 'version2'] as $side) {
            $pageJson = self::asArray(self::asArray($readable[$side] ?? null)['page_json'] ?? null, "$side carries page_json");
            self::assertSame(
                'qa_version_read_compare',
                self::asArray($pageJson['page'] ?? null)['keyword'] ?? null,
                "$side page_json holds the page structure of that version.",
            );
        }
        self::assertArrayHasKey('field_info', $readable, 'include_page_json adds the field info of the styles the page uses.');
    }

    /**
     * Every caller-facing read of a page's versions, by a label for the failure message.
     *
     * @return array<string, string>
     */
    private function readRoutes(int $pageId, int $olderVersionId, int $newerVersionId): array
    {
        $base = '/cms-api/v1/admin/pages/' . $pageId . '/versions';

        return [
            'list' => $base,
            'one version' => $base . '/' . $olderVersionId . '?include_page_json=true',
            'has changes' => $base . '/has-changes',
            'compare' => $base . '/compare/' . $olderVersionId . '/' . $newerVersionId . '?include_page_json=true',
            'compare with draft' => $base . '/compare-draft/' . $olderVersionId . '?include_page_json=true',
        ];
    }

    /**
     * A page the superuser created (the reader's role holds no grant on it) and published twice.
     *
     * @return array{int, int, int} page id, older version id, newer version id
     */
    private function pageWithTwoVersions(string $keyword): array
    {
        $adminToken = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
                'keyword' => $keyword,
                'pageAccessTypeCode' => 'web',
                'url' => '/' . $keyword,
            ], $adminToken),
            Response::HTTP_CREATED,
        );
        $pageId = self::asInt($created['id'] ?? null);
        self::assertGreaterThan(0, $pageId);

        $older = $this->publish($pageId, $adminToken);
        $newer = $this->publish($pageId, $adminToken);

        return [$pageId, $older, $newer];
    }

    private function publish(int $pageId, string $token): int
    {
        $published = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/pages/' . $pageId . '/versions/publish', [], $token),
            Response::HTTP_CREATED,
        );
        $versionId = self::asInt($published['version_id'] ?? null);
        self::assertGreaterThan(0, $versionId);

        return $versionId;
    }

    private function grantOnPage(Role $role, int $pageId, int $crud): void
    {
        $typeId = $this->service(LookupService::class)->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_PAGES,
        );
        self::assertNotNull($typeId);
        $type = $this->em->find(Lookup::class, $typeId);
        self::assertInstanceOf(Lookup::class, $type);
        // The requests in between cleared the entity manager: load the role again.
        $managedRole = $this->em->find(Role::class, $role->getId());
        self::assertInstanceOf(Role::class, $managedRole);

        $grant = (new RoleDataAccess(new \DateTimeImmutable('now')))
            ->setRole($managedRole)
            ->setResourceType($type)
            ->setResourceId($pageId)
            ->setCrudPermissions($crud);
        $this->em->persist($grant);
        $this->em->flush();

        $this->service(DataAccessSecurityService::class)->invalidateRolePermissions((int) $role->getId());
    }
}
