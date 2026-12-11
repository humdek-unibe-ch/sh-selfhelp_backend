<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Command\Plugin;

use App\Exception\ServiceException;
use App\Plugin\Manifest\PluginManifestLoader;
use App\Plugin\Service\PluginAdminService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `selfhelp:plugin:install <manifestPath>` — install a plugin from a
 * local plugin.json file. In development / trusted modes the same
 * command also finalizes the install in-process; in managed mode it
 * only records the operation and prints the next CLI step.
 */
#[AsCommand(
    name: 'selfhelp:plugin:install',
    description: 'Install a plugin from a plugin.json manifest path.',
)]
final class PluginInstallCommand extends Command
{
    public function __construct(
        private readonly PluginManifestLoader $manifestLoader,
        private readonly PluginAdminService $pluginAdminService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('manifest', InputArgument::REQUIRED, 'Absolute path to plugin.json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pathArg = $input->getArgument('manifest');
        $path = is_string($pathArg) ? $pathArg : '';
        try {
            $manifest = $this->manifestLoader->loadFromFile($path);
        } catch (\Throwable $e) {
            $io->error('Manifest load failed: ' . ($e instanceof ServiceException ? $e->displayText() : $e->getMessage()));
            return Command::FAILURE;
        }

        try {
            $operation = $this->pluginAdminService->install([
                'source' => 'paste',
                'manifest' => $manifest->toArray(),
                'registryEntry' => $this->loadAdjacentSignature($path),
            ]);
        } catch (\Throwable $e) {
            $io->error($e instanceof ServiceException ? $e->displayText() : $e->getMessage());
            return Command::FAILURE;
        }

        $operationId = is_numeric($operation['id'] ?? null) ? (int) $operation['id'] : 0;
        $installMode = is_string($operation['installMode'] ?? null) ? $operation['installMode'] : '';

        $io->success(sprintf(
            'Install requested for "%s" v%s. Operation #%d (mode=%s) dispatched to the Messenger worker.',
            $manifest->getPluginId(),
            $manifest->getVersion(),
            $operationId,
            $installMode,
        ));

        if ($installMode === 'managed') {
            $io->note(sprintf(
                'Managed mode: the worker recorded a runbook. Run composer + migrations from the runbook, then call selfhelp:plugin:run-operation %d.',
                $operationId,
            ));
        } else {
            $io->note(sprintf(
                'The Messenger worker is now running composer + finalize for operation #%d. Monitor with `selfhelp:plugin:status` or the Mercure stream.',
                $operationId,
            ));
        }

        return Command::SUCCESS;
    }

    /**
     * Local development installs may stage a `signature.json` beside the
     * temporary manifest so the normal paste resolver can verify the
     * same canonical payload shape used by registry installs.
     *
     * @return array<array-key,mixed>|null
     */
    private function loadAdjacentSignature(string $manifestPath): ?array
    {
        $signaturePath = dirname($manifestPath) . DIRECTORY_SEPARATOR . 'signature.json';
        if (!is_file($signaturePath)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($signaturePath), true);
        return is_array($decoded) ? $decoded : null;
    }
}
