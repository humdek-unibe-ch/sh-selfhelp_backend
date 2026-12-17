<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Coverage for the canonical `tpfwb:safe-mode` command: it must be DI-wired,
 * report the lock-file state, and refuse contradictory flags.
 *
 * These assertions are deliberately side-effect-free: they exercise the status
 * (no-flag) path and the mutual-exclusion guard — none of which write the
 * safe-mode lock or regenerate the plugin bundles file.
 */
final class SafeModeCommandTest extends KernelTestCase
{
    private Application $application;

    protected function setUp(): void
    {
        $this->application = new Application(self::bootKernel());
        $this->application->setAutoExit(false);
    }

    /**
     * @param array<string, string|bool> $input
     */
    private function runConsole(array $input = []): CommandTester
    {
        $tester = new CommandTester($this->application->find('tpfwb:safe-mode'));
        $tester->execute($input);

        return $tester;
    }

    public function testStatusPathReportsStateWithoutMutating(): void
    {
        $tester = $this->runConsole();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Safe mode is currently', $tester->getDisplay());
    }

    public function testContradictoryFlagsAreRefusedBeforeAnyMutation(): void
    {
        $tester = $this->runConsole(['--enable' => true, '--disable' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Pass only one of --enable / --disable.', $tester->getDisplay());
    }
}
