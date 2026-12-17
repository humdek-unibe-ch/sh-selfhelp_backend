<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\System;

use App\Tests\Support\QaWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

/**
 * Maintenance and plugin safe mode are their lock files only (D316, P4-A1).
 */
final class MaintenanceAndSafeModeSourceTest extends QaWebTestCase
{
    public function testLockFileEnablesMaintenance(): void
    {
        $lock = $this->maintenanceLock();
        $backup = is_file($lock) ? (string) file_get_contents($lock) : null;
        try {
            file_put_contents($lock, "{\"message\":\"qa\",\"since\":\"2027-03-01T00:00:00+00:00\",\"updated_by\":\"qa\"}\n");
            $this->assertEnvelopeError(
                $this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/home'),
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } finally {
            $this->restoreLock($lock, $backup);
        }
    }

    public function testStateHasFourKeys(): void
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('tpfwb:maintenance'));
        $tester->execute(['--format' => 'json']);
        $state = json_decode(trim($tester->getDisplay()), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame(['enabled', 'message', 'since', 'updated_by'], array_keys($state));
    }

    public function testSafeModeLockIsReportedEverywhere(): void
    {
        $lock = $this->safeModeLock();
        $backup = is_file($lock) ? (string) file_get_contents($lock) : null;
        try {
            @mkdir(dirname($lock), 0o775, true);
            file_put_contents($lock, "safe-mode\n");
            $token = $this->loginAsQaAdmin();
            $maintenance = $this->assertEnvelopeSuccess(
                $this->jsonRequest('GET', '/cms-api/v1/admin/system/maintenance', null, $token),
            );
            self::assertTrue($maintenance['safe_mode']);
            $plugins = $this->assertEnvelopeSuccess(
                $this->jsonRequest('GET', '/cms-api/v1/admin/plugins', null, $token),
            );
            self::assertTrue($plugins['safeMode']);
        } finally {
            $this->restoreLock($lock, $backup);
        }
    }

    private function maintenanceLock(): string
    {
        $dir = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($dir);

        return $dir . '/var/maintenance_mode.lock';
    }

    private function safeModeLock(): string
    {
        $dir = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($dir);

        return $dir . '/var/plugin_safe_mode.lock';
    }

    private function restoreLock(string $path, ?string $backup): void
    {
        if ($backup === null) {
            if (is_file($path)) {
                unlink($path);
            }

            return;
        }
        file_put_contents($path, $backup);
    }
}
