<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every table a core migration creates names `ENGINE = InnoDB` (D302, F685). Without it the table takes the server's
 * default engine; on a MyISAM server MySQL drops its foreign keys without a word and the schema is out of sync after
 * a fresh install, while CI (InnoDB by default) stays green. A temporary table is exempt.
 */
final class MigrationEngineGuardTest extends TestCase
{
    public function testEveryCreatedTableNamesInnoDb(): void
    {
        $files = glob(\dirname(__DIR__, 3) . '/migrations/*.php');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        $offenders = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            foreach (self::createTableStatements($source) as $statement) {
                if (preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $statement) !== 1) {
                    $offenders[] = basename($file) . ': ' . self::firstLine($statement);
                }
            }
        }

        self::assertSame([], $offenders, 'A CREATE TABLE without ENGINE = InnoDB (D302).');
    }

    public function testTheGuardSeesAMissingEngine(): void
    {
        $source = "\$this->addSql('CREATE TABLE a (id INT) DEFAULT CHARACTER SET utf8mb4');\n"
            . "\$this->addSql(<<<'SQL'\n    CREATE TABLE IF NOT EXISTS b (\n      id INT\n    ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB\nSQL);\n"
            . "\$this->addSql('CREATE TEMPORARY TABLE c (id INT)');\n"
            . "// CREATE TABLE in a comment is not a statement\n";

        $statements = self::createTableStatements($source);

        self::assertCount(2, $statements);
        self::assertSame(0, preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $statements[0]));
        self::assertSame(1, preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $statements[1]));
    }

    /**
     * The text from each `CREATE TABLE` (not `CREATE TEMPORARY TABLE`) that opens an SQL string or a heredoc line (a
     * comment is skipped) to the end of its statement: the closing quote of a one-line `addSql('...')` or the end of a
     * heredoc (`SQL);`).
     *
     * @return list<string>
     */
    private static function createTableStatements(string $source): array
    {
        preg_match_all('/(?:[\'"]|^[ \t]*)CREATE\s+TABLE\b.*?(?:\'\s*\)|\bSQL\s*\))/ism', $source, $matches);

        return $matches[0];
    }

    private static function firstLine(string $statement): string
    {
        return strtok($statement, "\n") ?: $statement;
    }
}
