<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Cache\Command;

use App\Service\Cache\ApiRouteCacheRefresh;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'cache:clear-api-routes',
    description: 'Clear API routes cache and the compiled router after adding new routes to the database'
)]
class ClearApiRoutesCacheCommand extends Command
{
    public function __construct(
        private ApiRouteCacheRefresh $refresh,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->title('Clearing API Routes Cache');

        try {
            $removed = $this->refresh->clear();

            $io->success('API routes cache and the compiled router were cleared.');
            if ($removed !== []) {
                $io->text('Removed compiled router files: ' . implode(', ', $removed) . '.');
            }
            $io->text('New routes from the database will be loaded on the next request (no full cache:clear needed).');

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error('Error clearing API routes cache: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }
}
