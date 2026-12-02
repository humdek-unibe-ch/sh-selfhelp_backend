<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Access;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\RoleDataAccess;
use App\Entity\User;
use App\Service\CMS\Admin\AdminDataAccessService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * F80: a grant made in this request and not reloaded. `RoleDataAccess::getIdRoles()` and `getIdResourceTypes()` read the
 * associations, so the grant can be updated and deleted in the same entity manager without a database read in between
 * (the scalar mirror fields are filled by a database read only and are uninitialized on a new grant).
 */
#[PhpUnitGroup('security')]
final class RoleDataAccessSameRequestTest extends QaKernelTestCase
{
    public function testAGrantMadeInThisRequestCanBeReadAndDeleted(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $service = $this->service(AdminDataAccessService::class);
        $admin = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $page = $em->getRepository(Page::class)->findOneBy(['keyword' => 'home']);
        self::assertInstanceOf(Page::class, $page);
        $typeId = $this->service(LookupService::class)->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_PAGES);
        self::assertIsInt($typeId);

        $role = (new RoleFactory($em))->createRole('qa_f80_role');
        $callerId = (int) $admin->getId();
        $roleId = (int) $role->getId();

        $grant = $service->addRolePermission($callerId, $roleId, (object) [
            'resource_type_id' => $typeId,
            'resource_id' => (int) $page->getId(),
            'crud_permissions' => 2,
        ], false);

        // No reload: the getters answer from the associations.
        self::assertSame($roleId, $grant->getIdRoles());
        self::assertSame($typeId, $grant->getIdResourceTypes());

        $service->deleteRolePermission($callerId, $roleId, (int) $grant->getId());
        self::assertNull($em->getRepository(RoleDataAccess::class)->find((int) $grant->getId()), 'The grant is gone.');
    }
}
