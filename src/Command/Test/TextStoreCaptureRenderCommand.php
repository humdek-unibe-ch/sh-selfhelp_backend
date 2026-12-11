<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Test;

use App\Repository\LanguageRepository;
use App\Repository\PageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Frontend\PagePayloadBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Renders every page of the test database in every real language and writes one file per language locale, the
 * baseline of the render parity test of the text store (task `2026-12-04-text-store`, criterion P1-A3).
 *
 *   php bin/console app:text-store:capture-render --env=test --no-debug
 *   php bin/console app:text-store:capture-render --env=test --no-debug --out=/tmp/after
 *
 * Each file holds, per page keyword, the draft payload and, when the page has a published copy, the published
 * payload, both exactly as the page payload builder serves them to a guest (no ACL check, no per-user additions).
 * The files are keyed by the language **locale**, never by language id, because the id of a language changes when
 * the language-independent row goes (the baseline was captured before that).
 *
 * Test environment only: it reads the QA database and writes into `tests/fixtures/text-store/before/` by default.
 */
#[AsCommand(
    name: 'app:text-store:capture-render',
    description: 'Render every page in every real language and write one JSON file per locale (test env only).'
)]
final class TextStoreCaptureRenderCommand extends Command
{
    /** Cache categories that hold rendered pages, texts or the default language: dropped before the capture. */
    private const CACHE_CATEGORIES = [
        CacheService::CATEGORY_PAGES,
        CacheService::CATEGORY_SECTIONS,
        CacheService::CATEGORY_CMS_PREFERENCES,
        CacheService::CATEGORY_LANGUAGES,
        CacheService::CATEGORY_LOOKUPS,
        CacheService::CATEGORY_STYLES,
        CacheService::CATEGORY_DATA_TABLES,
        CacheService::CATEGORY_CONDITIONS,
        CacheService::CATEGORY_ASSETS,
    ];

    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly PagePayloadBuilder $payloads,
        private readonly CacheService $cache,
        #[Autowire('%kernel.environment%')]
        private readonly string $appEnv,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'out',
            null,
            InputOption::VALUE_REQUIRED,
            'Folder to write the files into (default: tests/fixtures/text-store/before).'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->appEnv !== 'test') {
            $io->error(sprintf('Refusing to capture: APP_ENV is "%s", not "test". Run with --env=test.', $this->appEnv));

            return Command::FAILURE;
        }

        $outOption = $input->getOption('out');
        $outDir = is_string($outOption) && $outOption !== ''
            ? $outOption
            : $this->projectDir . '/tests/fixtures/text-store/before';
        if (!is_dir($outDir) && !mkdir($outDir, 0o775, true) && !is_dir($outDir)) {
            $io->error(sprintf('Cannot create "%s".', $outDir));

            return Command::FAILURE;
        }

        foreach (self::CACHE_CATEGORIES as $category) {
            $this->cache->withCategory($category)->invalidateCategory();
        }

        $pages = $this->pageRepository->findBy([], ['id' => 'ASC']);
        $written = 0;
        foreach ($this->realLanguages() as $languageId => $locale) {
            $trees = [];
            foreach ($pages as $page) {
                $pageId = (int) $page->getId();
                $keyword = (string) $page->getKeyword();
                $entry = ['draft' => $this->payloads->serveDraftVersion($pageId, $languageId, $page), 'published' => null];
                if ($page->getPublishedSnapshot() !== null) {
                    $entry['published'] = $this->payloads->servePublishedVersion($pageId, $languageId);
                }
                $trees[$keyword] = $entry;
            }

            $file = $outDir . '/' . $locale . '.json';
            $json = json_encode(
                ['locale' => $locale, 'pages' => $trees],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
            file_put_contents($file, $json . "\n");
            ++$written;
            $io->writeln(sprintf('%s: %d pages -> %s', $locale, count($trees), $file));
        }

        $io->success(sprintf('%d locale file(s) written to %s.', $written, $outDir));

        return Command::SUCCESS;
    }

    /**
     * Every language of the install (all of them are real: the text store has no language-independent row), `id => locale`.
     *
     * @return array<int, string>
     */
    private function realLanguages(): array
    {
        $languages = [];
        foreach ($this->languageRepository->findBy([], ['id' => 'ASC']) as $language) {
            $languages[(int) $language->getId()] = (string) $language->getLocale();
        }

        return $languages;
    }
}
