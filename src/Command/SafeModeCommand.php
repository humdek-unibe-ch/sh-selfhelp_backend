<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Command;

use App\Plugin\Service\PluginAdminService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Canonical system safe-mode toggle.
 *
 * Safe mode boots TPF Workbench with core bundles only — no plugin bundles, event
 * subscribers, scheduled-job handlers or routes load. It is the recovery switch
 * for a broken/incompatible plugin after an update.
 *
 * Safe mode is driven by {@see PluginAdminService} ->
 * {@see \App\Plugin\Lifecycle\PluginSafeMode}, which writes
 * `var/plugin_safe_mode.lock` so the gate survives restarts.
 */
#[AsCommand(
    name: 'tpfwb:safe-mode',
    description: 'Enable/disable system safe mode (boots TPF Workbench with core bundles only — no plugins).',
)]
final class SafeModeCommand extends Command
{
    public function __construct(
        private readonly PluginAdminService $pluginAdminService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('enable', null, InputOption::VALUE_NONE, 'Enable safe mode (creates var/plugin_safe_mode.lock).');
        $this->addOption('disable', null, InputOption::VALUE_NONE, 'Disable safe mode and regenerate the plugin bundles file.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $enable = (bool) $input->getOption('enable');
        $disable = (bool) $input->getOption('disable');

        if (!$enable && !$disable) {
            $io->info(sprintf(
                'Safe mode is currently %s.',
                $this->pluginAdminService->isSafeModeOn() ? 'ENABLED' : 'disabled',
            ));

            return Command::SUCCESS;
        }
        if ($enable && $disable) {
            $io->error('Pass only one of --enable / --disable.');

            return Command::FAILURE;
        }

        if ($enable) {
            $this->pluginAdminService->safeModeEnable();
            $io->success('System safe mode enabled. Plugins will not load on next boot.');

            return Command::SUCCESS;
        }

        $this->pluginAdminService->safeModeDisable();
        $io->success('System safe mode disabled. Plugin bundles file regenerated.');

        return Command::SUCCESS;
    }
}
