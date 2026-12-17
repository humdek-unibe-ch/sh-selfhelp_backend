<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

/**
 * `TextStore` is the only writer of the `texts` table (brief 3.2, P1-A2). The guard checks both boundaries of the
 * runtime source (`src/`; the migrations and the seed installation are the installation, not runtime code):
 *
 * - only the text repository mutates the table: no other file holds SQL that inserts, updates, replaces, deletes
 *   from or truncates `texts`, and none persists the `Text` entity;
 * - only `TextStore` calls the mutation methods of the repository: no other file names `TextRepository`, so none can
 *   inject it, call it or fetch it from the container.
 *
 * The old field translation tables must not come back, and the Deptrac baseline stays empty. Comments are not code: a
 * docblock may name any of these.
 */
final class TextStoreOnlyWriterGuardTest extends TestCase
{
    /** The class that is the single application-level write entry (relative to `src/`). */
    private const TEXT_STORE = 'Service/Text/TextStore.php';

    /** The class whose SQL mutates the table. */
    private const TEXT_REPOSITORY = 'Repository/TextRepository.php';

    /** The entity that maps the table: Doctrine needs it for the schema, nothing writes through it. */
    private const TEXT_ENTITY = 'Entity/Text.php';

    /**
     * What writes `texts` in SQL or through the query builder.
     *
     * @var list<string>
     */
    private const WRITE_PATTERNS = [
        '/\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?texts`?(?![\w])/i',
        '/\bUPDATE\s+(?:IGNORE\s+)?`?texts`?(?![\w])/i',
        '/\bDELETE\s+(?:\w+\s+)?FROM\s+`?texts`?(?![\w])/i',
        '/\bTRUNCATE\s+(?:TABLE\s+)?`?texts`?(?![\w])/i',
        '/->\s*(?:insert|update|delete)\s*\(\s*[\'"]`?texts`?[\'"]/i',
    ];

    public function testNoClassOtherThanTheTextRepositoryWritesTheTextsTable(): void
    {
        $violations = self::writerViolations(self::sourcesOfSrc());

        self::assertSame([], $violations, "Something other than the text repository writes `texts`:\n" . implode("\n", $violations));
    }

    public function testNoClassOtherThanTheTextStoreReachesTheTextRepository(): void
    {
        $violations = self::repositoryViolations(self::sourcesOfSrc());

        self::assertSame([], $violations, "The text repository is reached from outside TextStore:\n" . implode("\n", $violations));
    }

    public function testTheTwoAllowedFilesStillDoWhatTheyAreAllowedFor(): void
    {
        $sources = self::sourcesOfSrc();

        self::assertArrayHasKey(self::TEXT_REPOSITORY, $sources);
        self::assertArrayHasKey(self::TEXT_STORE, $sources);
        self::assertArrayHasKey(self::TEXT_ENTITY, $sources);
        self::assertNotSame([], self::writes(self::codeOnly($sources[self::TEXT_REPOSITORY])), 'The repository no longer writes `texts`: the rule names a class that does nothing.');
        self::assertStringContainsString('TextRepository', self::codeOnly($sources[self::TEXT_STORE]), 'TextStore no longer uses the repository.');
        self::assertSame(
            [],
            self::writes(self::codeOnly($sources[self::TEXT_STORE])),
            'TextStore holds no SQL of its own: it calls the repository.',
        );
    }

    /** The guard catches the planted forms. */
    #[DataProvider('plantedViolations')]
    public function testAPlantedViolationIsCaught(string $relativePath, string $source, string $expectedPart): void
    {
        $violations = array_merge(
            self::writerViolations([$relativePath => $source]),
            self::repositoryViolations([$relativePath => $source]),
        );

        self::assertNotSame([], $violations, 'Not caught: ' . $source);
        self::assertStringContainsString($expectedPart, implode("\n", $violations));
    }

    /** The guard leaves the allowed forms alone. */
    #[DataProvider('allowedForms')]
    public function testAllowedFormsAreNotCaught(string $relativePath, string $source): void
    {
        $violations = array_merge(
            self::writerViolations([$relativePath => $source]),
            self::repositoryViolations([$relativePath => $source]),
        );

        self::assertSame([], $violations, 'Wrongly caught: ' . $source);
    }

    public function testTheTwoFieldTranslationTablesAreGoneFromTheSource(): void
    {
        $found = [];
        foreach (self::sourcesOfSrc() as $relative => $source) {
            if (preg_match('/sections_fields_translation|pages_fields_translation|SectionsFieldsTranslation|PagesFieldsTranslation/', $source) === 1) {
                $found[] = $relative;
            }
        }

        self::assertSame([], $found, "The old field translation tables are named in:\n" . implode("\n", $found));
    }

    public function testTheDeptracBaselineListsNoClass(): void
    {
        $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'deptrac.baseline.yaml';
        self::assertFileExists($path);

        self::assertSame(0, preg_match('/App\\\\/', (string) file_get_contents($path)), 'deptrac.baseline.yaml must stay empty: fix the violation instead of recording it.');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function plantedViolations(): iterable
    {
        yield 'a service inserts into texts' => [
            'Service/CMS/Planted/InsertWriter.php',
            '<?php final class InsertWriter { public function w(): void { $this->connection->executeStatement("INSERT INTO texts (owner_kind) VALUES (\'section\')"); } }',
            'Service/CMS/Planted/InsertWriter.php',
        ];
        yield 'a service replaces into texts' => [
            'Service/Planted/ReplaceWriter.php',
            '<?php final class ReplaceWriter { public function w(): void { $this->c->executeStatement(\'REPLACE INTO `texts` (content) VALUES (1)\'); } }',
            'Service/Planted/ReplaceWriter.php',
        ];
        yield 'an insert ignore into texts' => [
            'Service/Planted/IgnoreWriter.php',
            '<?php final class IgnoreWriter { public function w(): void { $this->c->executeStatement("insert ignore into texts select * from other"); } }',
            'Service/Planted/IgnoreWriter.php',
        ];
        yield 'a service updates texts' => [
            'Service/Planted/UpdateWriter.php',
            '<?php final class UpdateWriter { public function w(): void { $this->c->executeStatement("UPDATE texts SET content = \'x\' WHERE id = 1"); } }',
            'Service/Planted/UpdateWriter.php',
        ];
        yield 'a service deletes from texts' => [
            'Service/Planted/DeleteWriter.php',
            '<?php final class DeleteWriter { public function w(): void { $this->c->executeStatement("DELETE FROM texts WHERE owner_id = 1"); } }',
            'Service/Planted/DeleteWriter.php',
        ];
        yield 'a service deletes from texts with an alias' => [
            'Service/Planted/AliasDeleteWriter.php',
            '<?php final class AliasDeleteWriter { public function w(): void { $this->c->executeStatement("DELETE t FROM texts t JOIN sections s ON s.id = t.owner_id"); } }',
            'Service/Planted/AliasDeleteWriter.php',
        ];
        yield 'a service truncates texts' => [
            'Service/Planted/TruncateWriter.php',
            '<?php final class TruncateWriter { public function w(): void { $this->c->executeStatement("TRUNCATE TABLE texts"); } }',
            'Service/Planted/TruncateWriter.php',
        ];
        yield 'the query builder deletes from texts' => [
            'Service/Planted/BuilderWriter.php',
            '<?php final class BuilderWriter { public function w(): void { $this->c->createQueryBuilder()->delete( \'texts\' )->where(\'1 = 1\')->executeStatement(); } }',
            'Service/Planted/BuilderWriter.php',
        ];
        yield 'a write after a comment that names it does not hide it' => [
            'Service/Planted/CommentThenWrite.php',
            "<?php final class CommentThenWrite {\n    // INSERT INTO texts is TextStore's job\n    public function w(): void { \$this->c->executeStatement('DELETE FROM texts'); }\n}",
            'Service/Planted/CommentThenWrite.php',
        ];
        yield 'a service takes the text repository' => [
            'Service/Planted/RepositoryUser.php',
            '<?php use App\Repository\TextRepository; final class RepositoryUser { public function __construct(private readonly TextRepository $texts) {} }',
            'Service/Planted/RepositoryUser.php names TextRepository',
        ];
        yield 'a service fetches the text repository from the container' => [
            'Service/Planted/ContainerUser.php',
            '<?php final class ContainerUser { public function r(): object { return $this->container->get(\App\Repository\TextRepository::class); } }',
            'Service/Planted/ContainerUser.php names TextRepository',
        ];
        yield 'a fixture persists the text entity' => [
            'DataFixtures/Test/PlantedFixture.php',
            '<?php use App\Entity\Text; final class PlantedFixture { public function l(): void { $row = new Text(new \DateTimeImmutable("now")); $this->em->persist($row); } }',
            'DataFixtures/Test/PlantedFixture.php names the Text entity',
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedForms(): iterable
    {
        yield 'the text store uses the repository' => [
            'Service/Text/TextStore.php',
            '<?php use App\Repository\TextRepository; final class TextStore { public function __construct(private readonly TextRepository $texts) {} public function write(): void { $this->texts->upsert(); } }',
        ];
        yield 'the repository holds the SQL' => [
            'Repository/TextRepository.php',
            '<?php class TextRepository { public function upsert(): void { $this->c()->executeStatement("INSERT INTO texts (owner_kind) VALUES (1)"); $this->c()->executeStatement("DELETE FROM texts WHERE owner_id = 1"); } }',
        ];
        yield 'the entity names its repository' => [
            'Entity/Text.php',
            '<?php use App\Repository\TextRepository; #[ORM\Entity(repositoryClass: TextRepository::class)] class Text {}',
        ];
        yield 'a service writes through the text store' => [
            'Service/CMS/Planted/StoreWriter.php',
            '<?php final class StoreWriter { public function w(): void { $this->texts->write(TextStore::OWNER_SECTION, 1, \'text\', 1, \'Hallo\'); $this->texts->deleteOwner(TextStore::OWNER_SECTION, 1); } }',
        ];
        yield 'a service reads texts in SQL' => [
            'Service/Planted/Reader.php',
            '<?php final class Reader { public function r(): array { return $this->c->fetchAllAssociative("SELECT content FROM texts WHERE owner_id = 1"); } }',
        ];
        yield 'a service updates another table that has texts in its name' => [
            'Service/Planted/OtherTable.php',
            '<?php final class OtherTable { public function w(): void { $this->c->executeStatement("UPDATE navigation_menu_item_texts SET label = 1"); $this->c->executeStatement("INSERT INTO texts_archive (a) VALUES (1)"); } }',
        ];
        yield 'a docblock names the SQL and the repository' => [
            'Service/Planted/DocblockOnly.php',
            "<?php /** INSERT INTO texts through TextRepository is TextStore's job */ final class DocblockOnly {}",
        ];
        yield 'a line comment names the SQL' => [
            'Service/Planted/CommentOnly.php',
            "<?php final class CommentOnly {\n    // DELETE FROM texts is not done here any more\n    public function id(): int { return 1; }\n}",
        ];
        yield 'a class of a similar name' => [
            'Service/Planted/SimilarName.php',
            '<?php use App\Repository\TextTemplateRepository; final class SimilarName { public function __construct(private readonly TextTemplateRepository $t) {} }',
        ];
    }

    /**
     * @param array<string, string> $sources relative path (to `src/`, forward slashes) => PHP source
     *
     * @return list<string>
     */
    private static function writerViolations(array $sources): array
    {
        $violations = [];
        foreach ($sources as $relative => $source) {
            if ($relative === self::TEXT_REPOSITORY) {
                continue;
            }
            $code = self::codeOnly($source);
            if (self::writes($code) !== []) {
                $violations[] = $relative . ' writes the `texts` table: only the text repository does; call TextStore';
            }
            if ($relative !== self::TEXT_ENTITY && preg_match('/\bApp\\\\Entity\\\\Text\b(?!\w)/', $code) === 1) {
                $violations[] = $relative . ' names the Text entity: nothing persists it; write through TextStore';
            }
        }

        return $violations;
    }

    /**
     * @param array<string, string> $sources relative path (to `src/`, forward slashes) => PHP source
     *
     * @return list<string>
     */
    private static function repositoryViolations(array $sources): array
    {
        $violations = [];
        foreach ($sources as $relative => $source) {
            if (in_array($relative, [self::TEXT_STORE, self::TEXT_REPOSITORY, self::TEXT_ENTITY], true)) {
                continue;
            }
            if (preg_match('/\bTextRepository\b/', self::codeOnly($source)) === 1) {
                $violations[] = $relative . ' names TextRepository: only TextStore calls it';
            }
        }

        return $violations;
    }

    /**
     * @return list<string> the patterns of {@see WRITE_PATTERNS} the code matches
     */
    private static function writes(string $code): array
    {
        return array_values(array_filter(self::WRITE_PATTERNS, static fn (string $pattern): bool => preg_match($pattern, $code) === 1));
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
