<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation\Exchange;

use App\Service\CMS\Translation\Exchange\CsvFormulaGuard;
use App\Service\CMS\Translation\Exchange\CsvTranslationReader;
use App\Service\CMS\Translation\Exchange\CsvTranslationWriter;
use App\Service\CMS\Translation\Exchange\InlineMarkup;
use App\Service\CMS\Translation\Exchange\InlineMarkupCsv;
use App\Service\CMS\Translation\Exchange\TranslationExchangeLine;
use App\Service\CMS\Translation\TranslationUnitRow;
use PHPUnit\Framework\TestCase;

/**
 * CSV writer and reader (contract C11 / C12 format parts): round trip, BOM, formula guard, K2 tokens.
 */
final class CsvReaderWriterTest extends TestCase
{
    public function testRoundTripKeepsFormulaLeadingEquals(): void
    {
        $line = new TranslationExchangeLine(
            'page:12:field:title',
            'page',
            'home',
            'title',
            TranslationUnitRow::FORMAT_TEXT,
            '=SUM(A1)',
            '=1+1',
            hash('sha256', '=SUM(A1)'),
            hash('sha256', '=1+1'),
            'text',
        );
        $csv = (new CsvTranslationWriter())->write('de-CH', 'en-GB', [$line]);
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString("'=SUM(A1)", $csv);
        self::assertStringContainsString("'=1+1", $csv);

        $parsed = (new CsvTranslationReader())->read($csv);
        self::assertSame('csv', $parsed['format']);
        self::assertSame('de-CH', $parsed['source_locale']);
        self::assertSame('en-GB', $parsed['target_locale']);
        self::assertCount(1, $parsed['lines']);
        self::assertSame('=SUM(A1)', $parsed['lines'][0]->source);
        self::assertSame('=1+1', $parsed['lines'][0]->target);
    }

    public function testExportUsesCsvTokensForTagsAndVariables(): void
    {
        $html = '<p>Hi <strong>{{user.name}}</strong></p>';
        $line = new TranslationExchangeLine(
            'page:1:section:2:text',
            'page',
            'home',
            'ctx',
            TranslationUnitRow::FORMAT_HTML,
            $html,
            $html,
            hash('sha256', $html),
            hash('sha256', $html),
            'textarea',
        );
        $csv = (new CsvTranslationWriter())->write('de', 'en', [$line]);
        self::assertStringContainsString('{1}Hi {2}{{user.name}}{/2}{/1}', $csv);

        $parsed = (new CsvTranslationReader())->read($csv);
        $table = InlineMarkup::buildTable($html, $html);
        $tokens = InlineMarkupCsv::fromCsv($parsed['lines'][0]->target ?? '', $table);
        self::assertNotNull($tokens);
        self::assertSame($html, InlineMarkup::rebuild($tokens, $table, true));
    }

    public function testLiteralBraceIsEscapedInCsv(): void
    {
        $html = '<p>use {3} here</p>';
        $line = new TranslationExchangeLine(
            'page:1:field:text',
            'page',
            'home',
            'ctx',
            TranslationUnitRow::FORMAT_HTML,
            $html,
            $html,
            hash('sha256', $html),
            hash('sha256', $html),
            'textarea',
        );
        $csv = (new CsvTranslationWriter())->write('de', 'en', [$line]);
        self::assertStringContainsString('\{3}', $csv);
    }

    public function testFormulaGuardProtectAndUndo(): void
    {
        self::assertSame("'=x", CsvFormulaGuard::protect('=x'));
        self::assertSame("'+x", CsvFormulaGuard::protect('+x'));
        self::assertSame("'-x", CsvFormulaGuard::protect('-x'));
        self::assertSame("'@x", CsvFormulaGuard::protect('@x'));
        self::assertSame("hello", CsvFormulaGuard::protect('hello'));
        self::assertSame('=x', CsvFormulaGuard::undo("'=x"));
        self::assertSame("'safe", CsvFormulaGuard::undo("'safe"));
    }

    public function testExtraColumnsAreIgnored(): void
    {
        $csv = "unit_id,kind,source,target,source_locale,target_locale,extra\n"
            . "page:1:field:title,page,Hallo,Hello,de,en,ignored\n";
        $parsed = (new CsvTranslationReader())->read($csv);
        self::assertCount(1, $parsed['lines']);
        self::assertSame('page:1:field:title', $parsed['lines'][0]->unitId);
        self::assertSame('Hallo', $parsed['lines'][0]->source);
        self::assertSame('Hello', $parsed['lines'][0]->target);
    }
}
