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
 * One fallback rule for per-language text (contract C1, `TranslationResolver`): a reader never decides on its own
 * which language to use when the requested one has no text.
 *
 * - `CmsPreferenceService::getDefaultLanguageId()` is the raw CMS setting (null when unset). It is read only by the
 *   service that owns the setting, the admin service that writes it, and the resolver. A reader that passed it as
 *   "the fallback" read nothing at all when the setting was unset.
 * - `CmsPreferenceService::getEffectiveDefaultLanguageId()` is the default as a real language. A reader gets it from the
 *   resolver (`TranslationResolver::chain()`, `::effectiveDefaultLanguageId()`), not from the preferences service. The
 *   few remaining callers are listed below with the reason each one is allowed; an entry that is no longer needed fails,
 *   so the list cannot go stale.
 *
 * Comments are not code: a docblock may name either method.
 */
final class TranslationFallbackGuardTest extends TestCase
{
    /**
     * Files (relative to `src/`) that may call `getDefaultLanguageId(`.
     *
     * @var list<string>
     */
    private const MAY_READ_THE_CMS_SETTING = [
        'Service/CMS/CmsPreferenceService.php',
        'Service/CMS/Admin/AdminCmsPreferenceService.php',
        'Service/CMS/Translation/TranslationResolver.php',
    ];

    /**
     * Files (relative to `src/`) that may call `getEffectiveDefaultLanguageId(`, each with the reason. The first two own
     * it; the rest are readers that need a language, not a text fallback, or that a later part of the work moves onto the
     * resolver.
     *
     * @var array<string, string>
     */
    private const MAY_READ_THE_EFFECTIVE_DEFAULT = [
        'Service/CMS/Translation/TranslationResolver.php' => 'The resolver: the one place a reader gets the effective default from.',
        'Service/CMS/CmsPreferenceService.php' => 'Owns the setting; defines the method.',
        'Service/Core/ConditionService.php' => 'The language a condition is evaluated in when the caller gives none (actions, jobs, CLI): which value the `language` variable has, not a text read.',
        'Service/Auth/UserDataService.php' => 'The language record shown for a user who has none of their own: a language identity, not a text read.',
        'Service/CMS/LanguageService.php' => 'Marks the default row of the language lists with `isDefault` (D261): a language identity, not a text read.',
    ];

    public function testSrcReadsTheDefaultLanguageOnlyWhereItIsAllowed(): void
    {
        $violations = self::violations(self::sourcesOfSrc());

        self::assertSame([], $violations, "A reader decides its own language fallback:\n" . implode("\n", $violations));
    }

    public function testEveryAllowedCallerStillCallsWhatItIsAllowedFor(): void
    {
        $sources = self::sourcesOfSrc();

        foreach (self::MAY_READ_THE_CMS_SETTING as $relative) {
            self::assertArrayHasKey($relative, $sources, $relative . ' does not exist any more: remove it from MAY_READ_THE_CMS_SETTING.');
        }
        foreach (self::MAY_READ_THE_EFFECTIVE_DEFAULT as $relative => $reason) {
            self::assertNotSame('', trim($reason), $relative . ' needs a reason.');
            self::assertArrayHasKey($relative, $sources, $relative . ' does not exist any more: remove it from MAY_READ_THE_EFFECTIVE_DEFAULT.');
            $code = self::codeOnly($sources[$relative]);
            $mentions = self::callsMethod($code, 'getEffectiveDefaultLanguageId') || self::definesMethod($code, 'getEffectiveDefaultLanguageId');
            self::assertTrue($mentions, $relative . ' no longer uses getEffectiveDefaultLanguageId(): remove it from MAY_READ_THE_EFFECTIVE_DEFAULT.');
        }
    }

    /**
     * The guard catches the planted forms (a call to the raw setting from a reader, a reader that asks the preferences
     * service for the effective default).
     */
    #[DataProvider('plantedViolations')]
    public function testAPlantedViolationIsCaught(string $relativePath, string $source, string $expectedPart): void
    {
        $violations = self::violations([$relativePath => $source]);

        self::assertNotSame([], $violations, 'Not caught: ' . $source);
        self::assertStringContainsString($expectedPart, implode("\n", $violations));
    }

    /**
     * The guard leaves the allowed forms alone.
     */
    #[DataProvider('allowedForms')]
    public function testAllowedFormsAreNotCaught(string $relativePath, string $source): void
    {
        self::assertSame([], self::violations([$relativePath => $source]), 'Wrongly caught: ' . $source);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function plantedViolations(): iterable
    {
        yield 'a reader passes the raw setting as the fallback' => [
            'Service/CMS/Planted/PlantedReader.php',
            '<?php final class PlantedReader { public function read(): ?string { return $this->pick($this->texts, $this->preferences->getDefaultLanguageId()); } }',
            'getDefaultLanguageId()',
        ];
        yield 'a reader reads the raw setting through a nullsafe call' => [
            'Service/Planted/NullsafeReader.php',
            '<?php final class NullsafeReader { public function id(): ?int { return $this->preferences?->getDefaultLanguageId(); } }',
            'getDefaultLanguageId()',
        ];
        yield 'the raw setting through a static call' => [
            'Service/Planted/StaticReader.php',
            '<?php final class StaticReader { public function id(): ?int { return Preferences::getDefaultLanguageId (); } }',
            'getDefaultLanguageId()',
        ];
        yield 'a reader asks the preferences service for the effective default' => [
            'Service/CMS/Planted/EffectiveReader.php',
            '<?php final class EffectiveReader { public function chain(): array { return [$this->preferences->getEffectiveDefaultLanguageId()]; } }',
            'getEffectiveDefaultLanguageId()',
        ];
        yield 'a call after a comment that names it does not hide it' => [
            'Service/Planted/CommentThenCall.php',
            "<?php final class CommentThenCall {\n    // getDefaultLanguageId() is fine to mention here\n    public function id(): ?int { return \$this->p->getDefaultLanguageId(); }\n}",
            'getDefaultLanguageId()',
        ];
        yield 'a file that is allowed for the effective default is not allowed for the raw setting' => [
            'Service/Core/ConditionService.php',
            '<?php final class ConditionService { public function id(): ?int { return $this->p->getDefaultLanguageId(); } }',
            'getDefaultLanguageId()',
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedForms(): iterable
    {
        yield 'the preferences service defines and uses both' => [
            'Service/CMS/CmsPreferenceService.php',
            '<?php class CmsPreferenceService { public function getDefaultLanguageId(): ?int { return null; } public function getEffectiveDefaultLanguageId(): int { $id = $this->getDefaultLanguageId(); return $id ?? 2; } }',
        ];
        yield 'the admin preferences service writes the setting' => [
            'Service/CMS/Admin/AdminCmsPreferenceService.php',
            '<?php final class AdminCmsPreferenceService { public function current(): ?int { return $this->cmsPreferenceService->getDefaultLanguageId(); } }',
        ];
        yield 'the language list marks the default' => [
            'Service/CMS/LanguageService.php',
            '<?php final class LanguageService { public function mark(): int { return $this->cmsPreferenceService->getEffectiveDefaultLanguageId(); } }',
        ];
        yield 'the resolver asks for the effective default' => [
            'Service/CMS/Translation/TranslationResolver.php',
            '<?php class TranslationResolver { public function effectiveDefaultLanguageId(): int { return $this->preferences->getEffectiveDefaultLanguageId(); } }',
        ];
        yield 'a recorded caller of the effective default' => [
            'Service/Core/ConditionService.php',
            '<?php final class ConditionService { public function language(): int { return $this->cmsPreferenceService->getEffectiveDefaultLanguageId(); } }',
        ];
        yield 'a reader uses the resolver' => [
            'Service/CMS/Planted/ResolverReader.php',
            '<?php final class ResolverReader { public function id(): int { return $this->translationResolver->effectiveDefaultLanguageId(); } }',
        ];
        yield 'a line comment names the raw setting' => [
            'Service/CMS/Planted/CommentOnly.php',
            "<?php final class CommentOnly {\n    // not getDefaultLanguageId() any more: the resolver decides\n    public function id(): int { return 1; }\n}",
        ];
        yield 'a docblock names both methods' => [
            'Service/CMS/Planted/DocblockOnly.php',
            "<?php /** @see CmsPreferenceService::getDefaultLanguageId() and CmsPreferenceService::getEffectiveDefaultLanguageId() */ final class DocblockOnly {}",
        ];
        yield 'a method of another name that ends alike' => [
            'Service/CMS/Planted/OtherName.php',
            '<?php final class OtherName { public function id(): int { return $this->x->getLastDefaultLanguageId() + $this->x->findDefaultLanguageId(); } }',
        ];
    }

    /**
     * @param array<string, string> $sources relative path (to `src/`, forward slashes) => PHP source
     *
     * @return list<string>
     */
    private static function violations(array $sources): array
    {
        $violations = [];
        foreach ($sources as $relative => $source) {
            $code = self::codeOnly($source);
            if (self::callsMethod($code, 'getDefaultLanguageId') && !in_array($relative, self::MAY_READ_THE_CMS_SETTING, true)) {
                $violations[] = $relative . ' calls getDefaultLanguageId(): read the language through TranslationResolver, or the CMS setting is not yours to read';
            }
            if (self::callsMethod($code, 'getEffectiveDefaultLanguageId') && !array_key_exists($relative, self::MAY_READ_THE_EFFECTIVE_DEFAULT)) {
                $violations[] = $relative . ' calls getEffectiveDefaultLanguageId(): use TranslationResolver::chain() or ::effectiveDefaultLanguageId(), or record the reason in MAY_READ_THE_EFFECTIVE_DEFAULT';
            }
        }

        return $violations;
    }

    /**
     * The PHP source without its comments and docblocks.
     */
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

    private static function callsMethod(string $code, string $method): bool
    {
        return preg_match('/(?:->|::)\s*' . preg_quote($method, '/') . '\s*\(/', $code) === 1;
    }

    private static function definesMethod(string $code, string $method): bool
    {
        return preg_match('/\bfunction\s+' . preg_quote($method, '/') . '\s*\(/', $code) === 1;
    }

    /**
     * @return array<string, string> relative path (to `src/`, forward slashes) => PHP source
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
