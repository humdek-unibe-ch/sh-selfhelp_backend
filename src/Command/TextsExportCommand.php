<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command;

use App\Service\Text\SystemTextCatalogue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes (or with --check verifies) `docs/reference/system-texts.json`: the core entries of the system text catalogue
 * (`config/texts/*.yaml`, no plugin entries), sorted by key, for the clients and the docs. Usage:
 *
 *   php bin/console app:texts:export [--check]
 */
#[AsCommand(
    name: 'app:texts:export',
    description: 'Write or check the generated list of the core system texts.'
)]
final class TextsExportCommand extends Command
{
    public const FILE = 'docs/reference/system-texts.json';

    public function __construct(
        private readonly SystemTextCatalogue $catalogue,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Write nothing; exit 1 when the file is stale.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $this->projectDir . '/' . self::FILE;
        $generated = $this->render();

        if ((bool) $input->getOption('check')) {
            $current = is_file($path) ? file_get_contents($path) : false;
            if ($current === false || str_replace("\r\n", "\n", $current) !== $generated) {
                $io->error(sprintf('%s is stale: run php bin/console app:texts:export', self::FILE));

                return Command::FAILURE;
            }
            $io->success('The system texts file is up to date.');

            return Command::SUCCESS;
        }

        if (file_put_contents($path, $generated) === false) {
            $io->error(sprintf('Cannot write %s', $path));

            return Command::FAILURE;
        }
        $io->success(sprintf('Wrote %s', self::FILE));

        return Command::SUCCESS;
    }

    private function render(): string
    {
        $entries = $this->catalogue->coreEntries();
        usort($entries, static fn ($a, $b): int => strcmp($a->key, $b->key));
        $texts = array_map(static fn ($entry): array => [
            'key' => $entry->key,
            'format' => $entry->format,
            'audience' => $entry->audience,
            'group' => $entry->group,
            'placeholders' => $entry->placeholders,
            'required_placeholders' => $entry->requiredPlaceholders,
            'defaults' => $entry->defaults,
        ], $entries);

        return json_encode(['version' => 1, 'texts' => $texts], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
