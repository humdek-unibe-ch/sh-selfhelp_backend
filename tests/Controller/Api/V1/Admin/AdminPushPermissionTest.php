<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Permission matrix for the admin Firebase apps API (P6, rule 4.1).
 *
 * The list route asserts the full admin-only matrix (qa.admin → 200, non-admins
 * → 403, anonymous → 401). The write routes assert the negative half so the
 * matrix never stores a key. History of a missing id is the same matrix on a
 * read that answers 404 for qa.admin.
 */
#[Group('security')]
final class AdminPushPermissionTest extends QaWebTestCase
{
    use PermissionMatrixProvider;

    private const APPS = '/cms-api/v1/admin/push/apps';

    public function testAppsListEnforcesAdminOnlyMatrix(): void
    {
        $this->assertAdminOnlyMatrix('GET', self::APPS);
    }

    public function testAppCreateIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('POST', self::APPS, [
            'app_id' => 'qa.app.perm',
            'label' => 'qa_perm_probe_should_not_create',
            'service_account' => '{"project_id":"qa"}',
        ]);
    }

    public function testAppUpdateIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('PUT', self::APPS . '/2147483600', [
            'label' => 'qa_perm_probe_should_not_update',
        ]);
    }

    public function testAppDeleteIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('DELETE', self::APPS . '/2147483600');
    }

    public function testAppRestoreIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('POST', self::APPS . '/2147483600/restore');
    }

    public function testAppHistoryIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('GET', self::APPS . '/2147483600/history');
    }
}
