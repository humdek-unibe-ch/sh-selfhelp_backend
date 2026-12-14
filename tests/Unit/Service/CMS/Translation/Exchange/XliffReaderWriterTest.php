<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation\Exchange;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\Exchange\InlineMarkup;
use App\Service\CMS\Translation\Exchange\InlineMarkupXliff;
use App\Service\CMS\Translation\Exchange\TranslationExchangeLine;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\Exchange\XliffTranslationWriter;
use App\Service\CMS\Translation\TranslationUnitRow;
use PHPUnit\Framework\TestCase;

/**
 * XLIFF 1.2 writer and reader (contract C11 / C12 format parts): inline markup, escape, DTD/entity refusal (F468).
 */
final class XliffReaderWriterTest extends TestCase
{
    public function testRoundTripRebuildsStoredHtmlFromSourceTags(): void
    {
        $source = '<p>Willkommen</p>';
        $target = '<p>Welcome</p>';
        $line = new TranslationExchangeLine(
            'page:12:section:45:text',
            'page',
            'home',
            'home › hero › Text',
            TranslationUnitRow::FORMAT_HTML,
            $source,
            $target,
            hash('sha256', $source),
            hash('sha256', $target),
            'textarea',
        );
        $xml = (new XliffTranslationWriter())->write('de-CH', 'en-GB', [$line]);
        self::assertStringContainsString('<g id="1">', $xml);
        self::assertStringContainsString('xmlns:sh="urn:tpfwb:xliff:1"', $xml);

        $parsed = (new XliffTranslationReader())->read($xml);
        self::assertSame('xliff', $parsed['format']);
        self::assertCount(1, $parsed['lines']);
        $back = $parsed['lines'][0];
        self::assertSame($line->unitId, $back->unitId);
        self::assertSame($line->sourceHash, $back->sourceHash);
        self::assertSame($line->targetHash, $back->targetHash);
        self::assertSame('textarea', $back->fieldType);

        $table = InlineMarkup::buildTable($source, $target);
        $targetTokens = InlineMarkupXliff::fromXliffInner($back->target ?? '', $table);
        self::assertNotNull($targetTokens);
        self::assertSame($target, InlineMarkup::rebuild($targetTokens, $table, true));
    }

    public function testExportUsesInlineTagsAndPhForVariables(): void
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
        $xml = (new XliffTranslationWriter())->write('de', 'en', [$line]);
        self::assertStringContainsString(
            '<source><g id="1">Hi <g id="2"><ph id="v1">{{user.name}}</ph></g></g></source>',
            $xml,
        );
    }

    public function testLineBreaksAndTabsSurviveTheRoundTripByteForByte(): void
    {
        $source = "<p>Zeile eins</p>\r\n<p>Zeile zwei</p>\r";
        $target = "<p>Line one</p>\r\n\t<p>Line two</p>\n";
        $line = new TranslationExchangeLine(
            'page:89:field:mail_body',
            'page',
            "tpfwb-mail-config\r\nsystem",
            "mail\tbody",
            TranslationUnitRow::FORMAT_HTML,
            $source,
            $target,
            hash('sha256', $source),
            hash('sha256', $target),
            'textarea',
        );
        $xml = (new XliffTranslationWriter())->write('de-CH', 'en-GB', [$line]);
        self::assertStringContainsString('&#13;&#10;', $xml);

        $back = (new XliffTranslationReader())->read($xml)['lines'][0];
        $table = InlineMarkup::buildTable($source, $target);
        $sourceTokens = InlineMarkupXliff::fromXliffInner($back->source ?? '', $table);
        $targetTokens = InlineMarkupXliff::fromXliffInner($back->target ?? '', $table);
        self::assertNotNull($sourceTokens);
        self::assertNotNull($targetTokens);
        self::assertTrue(InlineMarkup::sameTokenForm(
            InlineMarkup::tokenize($source, $target, $source, true, $table),
            $sourceTokens,
            decodeEntities: true,
        ));
        self::assertTrue(InlineMarkup::sameTokenForm(
            InlineMarkup::tokenize($source, $target, $target, true, $table),
            $targetTokens,
            decodeEntities: true,
        ));
        self::assertSame("tpfwb-mail-config\r\nsystem", $back->itemLabel);
        self::assertSame("mail\tbody", $back->context);
    }

    public function testEmptyTargetIsNeedsTranslation(): void
    {
        $line = new TranslationExchangeLine(
            'page:1:field:title',
            'page',
            'home',
            'title',
            TranslationUnitRow::FORMAT_TEXT,
            'Hallo',
            null,
            hash('sha256', 'Hallo'),
            '',
            'text',
        );
        $xml = (new XliffTranslationWriter())->write('de', 'en', [$line]);
        self::assertStringContainsString('state="needs-translation"', $xml);
        $parsed = (new XliffTranslationReader())->read($xml);
        self::assertSame('', $parsed['lines'][0]->target);
    }

    public function testDtdIsRefusedWithoutNetworkAccess(): void
    {
        $xml = '<?xml version="1.0"?>'
            . '<!DOCTYPE xliff [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<xliff version="1.2"><file source-language="de" target-language="en">'
            . '<body><trans-unit id="page:1:field:title"><source>&xxe;</source><target/></trans-unit></body>'
            . '</file></xliff>';

        $this->expectException(ServiceException::class);
        (new XliffTranslationReader())->read($xml);
    }

    public function testEntityDeclarationIsRefused(): void
    {
        $xml = '<?xml version="1.0"?>'
            . '<!ENTITY xxe SYSTEM "http://example.test/secret">'
            . '<xliff version="1.2"><file source-language="de" target-language="en"><body/></file></xliff>';

        $this->expectException(ServiceException::class);
        (new XliffTranslationReader())->read($xml);
    }

    public function testUtf16DoctypeIsRefusedAfterLoad(): void
    {
        // F468: a UTF-16 file bypasses the ASCII byte search for <!DOCTYPE; the parsed doctype must still be refused.
        $inner = '<!DOCTYPE xliff [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<xliff version="1.2"><file source-language="de" target-language="en">'
            . '<body><trans-unit id="page:1:field:title"><source>&xxe;</source><target>x</target></trans-unit></body>'
            . '</file></xliff>';
        $utf16 = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $inner, 'UTF-16', 'UTF-8');

        try {
            (new XliffTranslationReader())->read($utf16);
            self::fail('Expected ServiceException for a UTF-16 XLIFF with a doctype.');
        } catch (ServiceException $e) {
            $details = $e->getData();
            self::assertSame(XliffTranslationReader::ERROR_INVALID_FILE, is_array($details) ? ($details['code'] ?? null) : null);
            self::assertSame(XliffTranslationReader::ERROR_INVALID_FILE, $e->getMessage());
            self::assertStringContainsString('DTD', (string) $e->getText());
        }
    }
}
