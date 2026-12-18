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
 * Permission matrix for the admin activity API (rule 4.1).
 */
#[Group('security')]
final class AdminActivityPermissionTest extends QaWebTestCase
{
    use PermissionMatrixProvider;

    public function testSettingsGetEnforcesAdminOnlyMatrix(): void
    {
        $this->assertAdminOnlyMatrix('GET', '/cms-api/v1/admin/activity/settings');
    }

    public function testSettingsPutIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('PUT', '/cms-api/v1/admin/activity/settings', [
            'activity_enabled' => true,
        ]);
    }

    public function testEventsListIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('GET', '/cms-api/v1/admin/activity/events');
    }

    public function testExportIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('GET', '/cms-api/v1/admin/activity/export');
    }

    public function testSettingsHistoryIsForbiddenForNonAdmins(): void
    {
        $this->assertForbiddenForNonAdmins('GET', '/cms-api/v1/admin/activity/settings/history');
    }
}
