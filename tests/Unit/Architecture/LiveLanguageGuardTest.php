<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

/**
 * Live languages only (D267): a reader that lists or looks up a language for a choice must not see a marked one.
 * Identity of stored data (cells of a marked language, restore, export by id) may still name every row.
 */
final class LiveLanguageGuardTest extends TestCase
{
    /**
     * Files (relative to `src/`) that may call `findAllLanguages(` or list every language row.
     *
     * @var array<string, string>
     */
    private const MAY_LIST_ALL_LANGUAGES = [
        'Repository/LanguageRepository.php' => 'Owns the queries.',
        'Service/CMS/LanguageService.php' => 'Admin list with deleted=include|only and mark/restore need every row.',
        'Service/CMS/Admin/SectionVersionRestorer.php' => 'Restoring a section must rewrite texts of a marked language too.',
        'Service/CMS/DataRevision/DataRestoreService.php' => 'Restoring a record must restore cells of a marked language too.',
        'Service/CMS/FormList/FormListContextResolver.php' => 'Locale by id after the language was resolved.',
        'Service/CMS/Translation/Exchange/TranslationExportService.php' => 'Locale by id after the language was resolved.',
        'DataFixtures/Test/QaAccessPersonaFixture.php' => 'Test fixture seeds; not a product reader.',
        'Service/Revision/Kind/LanguageRevisionAdapter.php' => 'The language journal records a marked row too; identity of stored data names every row (D267).',
    ];

    /**
     * Files that may call `languageRepository->find(` / `getRepository(Language::class)->find(` (marked included).
     *
     * @var array<string, string>
     */
    private const MAY_FIND_ANY_LANGUAGE = [
        'Repository/LanguageRepository.php' => 'Owns find().',
        'Service/CMS/LanguageService.php' => 'Mark, restore and 404-on-marked need the row including marked.',
        'Service/CMS/Admin/CmsAppWizardPlan.php' => 'Loads the effective default entity (already live).',
    ];

    public function testSrcListsLanguagesOnlyWhereItIsAllowed(): void
    {
        $violations = self::violations(self::sourcesOfSrc());

        self::assertSame([], $violations, "A reader lists or finds languages outside the allowlist:\n" . implode("\n", $violations));
    }

    public function testEveryAllowlistEntryStillMatches(): void
    {
        $sources = self::sourcesOfSrc();
        foreach (self::MAY_LIST_ALL_LANGUAGES as $relative => $reason) {
            self::assertNotSame('', trim($reason), $relative . ' needs a reason.');
            self::assertArrayHasKey($relative, $sources, $relative . ' does not exist: remove it from MAY_LIST_ALL_LANGUAGES.');
        }
        foreach (self::MAY_FIND_ANY_LANGUAGE as $relative => $reason) {
            self::assertNotSame('', trim($reason), $relative . ' needs a reason.');
            self::assertArrayHasKey($relative, $sources, $relative . ' does not exist: remove it from MAY_FIND_ANY_LANGUAGE.');
        }
    }

    #[DataProvider('plantedViolations')]
    public function testAPlantedViolationIsCaught(string $relativePath, string $source, string $expectedPart): void
    {
        $violations = self::violations([$relativePath => $source]);

        self::assertNotSame([], $violations, 'Not caught: ' . $source);
        self::assertStringContainsString($expectedPart, implode("\n", $violations));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function plantedViolations(): iterable
    {
        yield 'findAllLanguages in a service' => [
            'Service/CMS/Planted/PlantedList.php',
            '<?php final class PlantedList { public function all(): array { return $this->languages->findAllLanguages(); } }',
            'findAllLanguages(',
        ];
        yield 'findAll on the language repository' => [
            'Service/CMS/Planted/PlantedFindAll.php',
            '<?php final class PlantedFindAll { public function all(): array { return $this->languageRepository->findAll(); } }',
            'languageRepository->findAll(',
        ];
        yield 'getRepository Language findAll' => [
            'Service/CMS/Planted/PlantedRepoAll.php',
            '<?php final class PlantedRepoAll { public function all(): array { return $this->em->getRepository(Language::class)->findAll(); } }',
            'getRepository(Language::class)->findAll(',
        ];
        yield 'getRepository Language find' => [
            'Service/CMS/Planted/PlantedRepoFind.php',
            '<?php final class PlantedRepoFind { public function one(int $id): mixed { return $this->em->getRepository(Language::class)->find($id); } }',
            'getRepository(Language::class)->find(',
        ];
        yield 'FROM languages without deleted_at' => [
            'Service/CMS/Planted/PlantedSql.php',
            '<?php final class PlantedSql { public function q(): string { return "SELECT id FROM languages WHERE locale = :l"; } }',
            'FROM languages',
        ];
    }

    /**
     * @param array<string, string> $sources
     *
     * @return list<string>
     */
    private static function violations(array $sources): array
    {
        $violations = [];
        foreach ($sources as $relative => $source) {
            $code = self::codeOnly($source);

            if (str_contains($code, 'findAllLanguages(') && !array_key_exists($relative, self::MAY_LIST_ALL_LANGUAGES)) {
                $violations[] = $relative . ' calls findAllLanguages(: use findLiveLanguages(), or record the reason in MAY_LIST_ALL_LANGUAGES';
            }
            if (preg_match('/languageRepository\s*->\s*findAll\s*\(/', $code) === 1
                && !array_key_exists($relative, self::MAY_LIST_ALL_LANGUAGES)) {
                $violations[] = $relative . ' calls languageRepository->findAll(: use findLiveLanguages()';
            }
            if (preg_match('/getRepository\s*\(\s*Language::class\s*\)\s*->\s*findAll\s*\(/', $code) === 1
                && !array_key_exists($relative, self::MAY_LIST_ALL_LANGUAGES)) {
                $violations[] = $relative . ' calls getRepository(Language::class)->findAll(: use findLiveLanguages()';
            }
            if (preg_match('/getRepository\s*\(\s*Language::class\s*\)\s*->\s*find\s*\(/', $code) === 1
                && !array_key_exists($relative, self::MAY_FIND_ANY_LANGUAGE)) {
                $violations[] = $relative . ' calls getRepository(Language::class)->find(: use findLive(), or record the reason in MAY_FIND_ANY_LANGUAGE';
            }
            if (preg_match('/languageRepository\s*->\s*find\s*\(/', $code) === 1
                && !array_key_exists($relative, self::MAY_FIND_ANY_LANGUAGE)) {
                $violations[] = $relative . ' calls languageRepository->find(: use findLive(), or record the reason in MAY_FIND_ANY_LANGUAGE';
            }
            if (preg_match('/FROM\s+languages\b/i', $code) === 1) {
                $statements = preg_split('/;\s*/', $code) ?: [$code];
                foreach ($statements as $statement) {
                    if (preg_match('/FROM\s+languages\b/i', $statement) !== 1) {
                        continue;
                    }
                    if (stripos($statement, 'deleted_at') !== false) {
                        continue;
                    }
                    if (array_key_exists($relative, self::MAY_LIST_ALL_LANGUAGES)) {
                        continue;
                    }
                    $violations[] = $relative . ' holds SQL FROM languages without deleted_at on the same statement';
                }
            }
        }

        return $violations;
    }

    private static function codeOnly(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }

        return $code;
    }

    /**
     * @return array<string, string>
     */
    private static function sourcesOfSrc(): array
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src';
        self::assertDirectoryExists($root);

        $sources = [];
        $iterator = new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)),
            '/\.php$/i'
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            $sources[$relative] = (string) file_get_contents($file->getPathname());
        }
        ksort($sources);

        return $sources;
    }
}
