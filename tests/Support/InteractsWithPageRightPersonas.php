<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Role;
use App\Entity\User;
use App\Service\Security\DataAccessSecurityService;

/**
 * People with rights on pages, for a {@see QaWebTestCase} that also uses {@see InteractsWithActionPlanning}
 * (`persona()` and `grants()`): the Translations screen tests that read and write the texts of a section shown on two pages.
 */
trait InteractsWithPageRightPersonas
{
    /**
     * A person who may read pages A and B of a {@see InteractsWithTranslations::sharedSectionWorld()}; with `$mayUpdate`
     * also the permission to update pages and the right to update page B (never page A).
     *
     * @param array{pageAId: int, pageBId: int} $world
     * @return array{token: string, role: Role, user: User}
     */
    protected function sharedEditor(string $slug, array $world, bool $mayUpdate = true): array
    {
        return $this->personaWithPageRights(
            $slug,
            $mayUpdate ? ['admin.access', 'admin.language.read', 'admin.page.read', 'admin.page.update'] : ['admin.access', 'admin.language.read', 'admin.page.read'],
            [
                $world['pageAId'] => DataAccessSecurityService::PERMISSION_READ,
                $world['pageBId'] => DataAccessSecurityService::PERMISSION_READ | ($mayUpdate ? DataAccessSecurityService::PERMISSION_UPDATE : 0),
            ],
        );
    }

    /**
     * A person with the given permissions and rights on pages. The role and its grants are made before the person logs
     * in: a request reboots the kernel, and a role made before it is no longer managed by the entity manager of the factory.
     *
     * @param list<string> $permissions
     * @param array<int, int> $pageRights page id => rights
     * @return array{token: string, role: Role, user: User}
     */
    protected function personaWithPageRights(string $slug, array $permissions, array $pageRights): array
    {
        $persona = $this->persona('tf_http_' . $slug, $permissions);
        foreach ($pageRights as $pageId => $rights) {
            $this->grants()->grantPageAccess($persona['role'], $pageId, $rights);
        }
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());

        $email = $persona['user']->getEmail();
        self::assertIsString($email);

        return ['token' => $this->loginAs($email), 'role' => $persona['role'], 'user' => $persona['user']];
    }
}
