<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation\Exchange;

use App\Service\CMS\Translation\Exchange\InlineMarkup;
use App\Service\CMS\Translation\Exchange\InlineMarkupCsv;
use App\Service\CMS\Translation\Exchange\InlineMarkupXliff;
use App\Service\CMS\Translation\TranslationRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * K2 tokenizer: byte-exact rebuild, XLIFF/CSV forms, and import checks.
 */
final class InlineMarkupTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function editorOutputs(): iterable
    {
        yield 'plain paragraph' => ['<p>Hello</p>'];
        yield 'single-line-paragraph' => ['<p class="single-line-paragraph">Last Name</p>'];
        yield 'bold italic underline' => ['<p><strong>a</strong><em>b</em><u>c</u></p>'];
        yield 'link' => ['<p><a href="https://example.test" target="_blank">Go</a></p>'];
        yield 'nested list' => ['<ul><li>one<ul><li>two</li></ul></li></ul>'];
        yield 'heading' => ['<h2>Title</h2>'];
        yield 'br' => ['<p>line<br>break</p>'];
        yield 'nbsp and amp' => ['<p>A&nbsp;B &amp; C</p>'];
        yield 'email style span' => ['<p><span style="color: #111111; font-family: Arial;">Hi</span></p>'];
        yield 'variable inside tags' => ['<p>Hi <strong>{{user.name}}</strong></p>'];
        yield 'variable between tags' => ['<p>{{greeting}}</p><p>body</p>'];
        yield 'cr lf' => ["<p>Zeile eins</p>\r\n<p>Zeile zwei</p>"];
    }

    #[DataProvider('editorOutputs')]
    public function testRebuildOfTokenizeIsByteExact(string $html): void
    {
        $table = InlineMarkup::buildTable($html, null);
        $tokens = InlineMarkup::tokenize($html, null, $html, true, $table);

        self::assertSame($html, InlineMarkup::rebuild($tokens, $table));
    }

    public function testXliffAndCsvFormsOfNestedTagsAndVariable(): void
    {
        $html = '<p>Hi <strong>{{user.name}}</strong></p>';
        $table = InlineMarkup::buildTable($html, null);
        $tokens = InlineMarkup::tokenize($html, null, $html, true, $table);

        self::assertSame(
            '<g id="1">Hi <g id="2"><ph id="v1">{{user.name}}</ph></g></g>',
            InlineMarkupXliff::toXliff($tokens),
        );
        self::assertSame(
            '{1}Hi {2}{{user.name}}{/2}{/1}',
            InlineMarkupCsv::toCsv($tokens),
        );
    }

    public function testLiteralBraceInCsvIsEscapedAndReadsBack(): void
    {
        $html = '<p>use {3} here</p>';
        $table = InlineMarkup::buildTable($html, null);
        $tokens = InlineMarkup::tokenize($html, null, $html, true, $table);
        $csv = InlineMarkupCsv::toCsv($tokens);
        self::assertStringContainsString('\{3}', $csv);

        $back = InlineMarkupCsv::fromCsv($csv, $table);
        self::assertNotNull($back);
        self::assertSame($html, InlineMarkup::rebuild($back, $table, true));
    }

    public function testHtmlImportEscapesRawTagsInTextAndCsvExportDecodesEntities(): void
    {
        $source = '<p>A&amp;B&nbsp;C</p>';
        $table = InlineMarkup::buildTable($source, null);
        $tokens = InlineMarkup::tokenize($source, null, $source, true, $table);
        $csv = InlineMarkupCsv::toCsv($tokens, true);
        self::assertSame('{1}A&B' . "\u{a0}" . 'C{/1}', $csv);

        $injected = InlineMarkupCsv::fromCsv('{1}Hi <img src=x onerror=alert(1)>{/1}', $table);
        self::assertNotNull($injected);
        $rebuilt = InlineMarkup::rebuild($injected, $table, true);
        self::assertStringNotContainsString('<img', $rebuilt);
        self::assertStringContainsString('&lt;img', $rebuilt);

        // File text `Tom & Jerry <b>x</b>` → stored TipTap-style entities (no raw tag).
        $tom = InlineMarkupCsv::fromCsv('{1}Tom & Jerry <b>x</b>{/1}', $table);
        self::assertNotNull($tom);
        self::assertSame(
            '<p>Tom &amp; Jerry &lt;b&gt;x&lt;/b&gt;</p>',
            InlineMarkup::rebuild($tom, $table, true),
        );
    }

    public function testProtectTagsFollowsFormatNotFieldType(): void
    {
        self::assertTrue(InlineMarkup::protectTags('html', 'textarea'));
        self::assertTrue(InlineMarkup::protectTags('html', 'text'));
        self::assertFalse(InlineMarkup::protectTags('text', 'textarea'));
        self::assertFalse(InlineMarkup::protectTags('markdown', 'markdown'));
        self::assertFalse(InlineMarkup::protectTags('text', 'code'));
        self::assertFalse(InlineMarkup::protectTags('html', 'code'));
    }

    public function testPlainExportDoesNotDecodeLiteralEntities(): void
    {
        $plain = 'Q&amp;A';
        $tokens = InlineMarkup::tokenize($plain, null, $plain, false);
        self::assertSame('Q&amp;amp;A', InlineMarkupXliff::toXliff($tokens, false));
        self::assertSame('Q&amp;A', InlineMarkupCsv::toCsv($tokens, false));
    }

    public function testCheckRefusesMissingUnknownAndCrossedTagsAndVariableSetChanges(): void
    {
        $source = '<p>Hi <strong>{{user.name}}</strong></p>';
        $table = InlineMarkup::buildTable($source, null);
        $sourceTokens = InlineMarkup::tokenize($source, null, $source, true, $table);

        $missingStrong = InlineMarkup::tokenize($source, null, '<p>Hi {{user.name}}</p>', true, $table);
        // The strong tags are absent from the target HTML, so their ids are missing.
        self::assertSame(TranslationRefusal::TAGS_MISMATCH, InlineMarkup::check($sourceTokens, $missingStrong));

        $withUnknown = $sourceTokens;
        $withUnknown[] = ['type' => 'single', 'id' => '9'];
        self::assertSame(TranslationRefusal::TAGS_MISMATCH, InlineMarkup::check($sourceTokens, $withUnknown));

        // Crossed: close p before close strong.
        $crossed = [
            ['type' => 'open', 'id' => '1'],
            ['type' => 'text', 'text' => 'Hi '],
            ['type' => 'open', 'id' => '2'],
            ['type' => 'variable', 'id' => 'v1', 'raw' => '{{user.name}}'],
            ['type' => 'close', 'id' => '1'],
            ['type' => 'close', 'id' => '2'],
        ];
        self::assertSame(TranslationRefusal::TAGS_MISMATCH, InlineMarkup::check($sourceTokens, $crossed));

        $noVar = InlineMarkup::tokenize($source, null, '<p>Hi <strong>x</strong></p>', true, $table);
        self::assertSame(TranslationRefusal::VARIABLES_MISMATCH, InlineMarkup::check($sourceTokens, $noVar));

        $extraVar = InlineMarkup::tokenize($source, null, '<p>Hi <strong>{{user.name}}{{x}}</strong></p>', true, $table);
        self::assertSame(TranslationRefusal::VARIABLES_MISMATCH, InlineMarkup::check($sourceTokens, $extraVar));
    }

    public function testMovedPairIsAccepted(): void
    {
        $source = '<p>Hi <strong>there</strong></p>';
        $table = InlineMarkup::buildTable($source, null);
        $sourceTokens = InlineMarkup::tokenize($source, null, $source, true, $table);
        // Move strong outside: <strong><p>Hi there</p></strong> — still both ids, properly nested.
        $moved = [
            ['type' => 'open', 'id' => '2'],
            ['type' => 'open', 'id' => '1'],
            ['type' => 'text', 'text' => 'Hi there'],
            ['type' => 'close', 'id' => '1'],
            ['type' => 'close', 'id' => '2'],
        ];
        self::assertNull(InlineMarkup::check($sourceTokens, $moved));
        self::assertSame(
            '<strong><p>Hi there</p></strong>',
            InlineMarkup::rebuild($moved, $table),
        );
    }

    public function testMarkdownProtectsOnlyVariables(): void
    {
        $md = "Hello {{user.name}}\n\n* list";
        $tokens = InlineMarkup::tokenize($md, null, $md, false);
        self::assertSame(
            'Hello <ph id="v1">{{user.name}}</ph>&#10;&#10;* list',
            InlineMarkupXliff::toXliff($tokens),
        );
        self::assertSame($md, InlineMarkup::rebuild($tokens, InlineMarkup::buildTable('', null), false));
    }
}
