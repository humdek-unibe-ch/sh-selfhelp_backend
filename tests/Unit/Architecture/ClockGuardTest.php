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
 * System time in `src/` comes only from the injected clock (D320). A direct
 * `time()`, `new DateTime()`, `date()` without a stamp, or a relative
 * `strtotime()` is a violation. The allowlist stays empty.
 */
final class ClockGuardTest extends TestCase
{
    /**
     * Files (relative to `src/`) that may still read the clock directly.
     *
     * @var array<string, string>
     */
    private const MAY_READ_TIME = [];

    public function testSrcReadsTimeOnlyThroughTheClock(): void
    {
        $violations = self::violations(self::sourcesOfSrc());

        self::assertSame([], $violations, "A file in src/ reads the clock directly:\n" . implode("\n", $violations));
    }

    public function testEveryAllowlistEntryStillMatches(): void
    {
        self::assertSame([], self::MAY_READ_TIME, 'D320: MAY_READ_TIME stays empty; no src file may read the clock directly.');
        self::assertNotSame([], self::sourcesOfSrc());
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
        yield 'new DateTimeImmutable empty' => [
            'Service/Planted/PlantedNow.php',
            '<?php final class PlantedNow { public function t(): mixed { return new \\DateTimeImmutable(); } }',
            'new_now',
        ];
        yield 'new DateTime now' => [
            'Service/Planted/PlantedNowString.php',
            "<?php final class PlantedNowString { public function t(): mixed { return new DateTime('now'); } }",
            'new_relative',
        ];
        yield 'new DateTimeImmutable relative' => [
            'Service/Planted/PlantedRelative.php',
            "<?php final class PlantedRelative { public function t(): mixed { return new \\DateTimeImmutable('+10 minutes'); } }",
            'new_relative',
        ];
        yield 'time()' => [
            'Service/Planted/PlantedTime.php',
            '<?php final class PlantedTime { public function t(): int { return time(); } }',
            'time',
        ];
        yield 'microtime' => [
            'Service/Planted/PlantedMicro.php',
            '<?php final class PlantedMicro { public function t(): mixed { return microtime(true); } }',
            'microtime',
        ];
        yield 'date format only' => [
            'Service/Planted/PlantedDate.php',
            "<?php final class PlantedDate { public function t(): string { return date('Y-m-d'); } }",
            'date_now',
        ];
        yield 'gmdate format only' => [
            'Service/Planted/PlantedGmdate.php',
            "<?php final class PlantedGmdate { public function t(): string { return gmdate('c'); } }",
            'date_now',
        ];
        yield 'strtotime' => [
            'Service/Planted/PlantedStrtotime.php',
            "<?php final class PlantedStrtotime { public function t(): mixed { return strtotime('-1 day'); } }",
            'strtotime',
        ];
    }

    #[DataProvider('allowedSources')]
    public function testAnAllowedSourceIsNotCaught(string $relativePath, string $source): void
    {
        self::assertSame([], self::violations([$relativePath => $source]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedSources(): iterable
    {
        yield 'timestamp constructor' => [
            'Service/Planted/AllowedStamp.php',
            '<?php final class AllowedStamp { public function t(int $ts): mixed { return new \\DateTimeImmutable(\'@\' . $ts); } }',
        ];
        yield 'value constructor' => [
            'Service/Planted/AllowedValue.php',
            '<?php final class AllowedValue { public function t(string $value): mixed { return new \\DateTimeImmutable($value); } }',
        ];
        yield 'injected clock' => [
            'Service/Planted/AllowedClock.php',
            '<?php final class AllowedClock { public function t(): mixed { return $this->clock->now(); } }',
        ];
        yield 'hrtime' => [
            'Service/Planted/AllowedHrtime.php',
            '<?php final class AllowedHrtime { public function t(): mixed { return hrtime(true); } }',
        ];
        yield 'date with stamp' => [
            'Service/Planted/AllowedDateStamp.php',
            "<?php final class AllowedDateStamp { public function t(int \$ts): string { return date('Y-m-d', \$ts); } }",
        ];
    }

    /**
     * @param array<string, string> $sources
     *
     * @return list<string>
     */
    private static function violations(array $sources): array
    {
        $patterns = [
            'new_now' => '/new\s+\\\\?DateTime(Immutable)?\(\s*\)/',
            'new_relative' => '/new\s+\\\\?DateTime(Immutable)?\(\s*[\'"](now|today|tomorrow|yesterday|midnight|[+-][^\'"]*)[\'"]/',
            'time' => '/(?<![\w>:$])time\(\s*\)/',
            'microtime' => '/(?<![\w>:$])microtime\(/',
            'date_now' => '/(?<![\w>:$])g?m?date\(\s*[\'"][^\'"]*[\'"]\s*\)/',
            'strtotime' => '/(?<![\w>:$])strtotime\(/',
            'mktime_now' => '/(?<![\w>:$])g?mktime\(\s*\)/',
        ];

        $violations = [];
        foreach ($sources as $relative => $source) {
            // D320: MAY_READ_TIME is empty, so every match is a violation.
            $lines = preg_split("/\r\n|\n|\r/", $source) ?: [];
            foreach ($lines as $index => $line) {
                $trimmed = ltrim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*')) {
                    continue;
                }
                foreach ($patterns as $name => $regex) {
                    if (preg_match($regex, $line) !== 1) {
                        continue;
                    }
                    $violations[] = $relative . ':' . ($index + 1) . ': ' . $name;
                }
            }
        }

        return $violations;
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
