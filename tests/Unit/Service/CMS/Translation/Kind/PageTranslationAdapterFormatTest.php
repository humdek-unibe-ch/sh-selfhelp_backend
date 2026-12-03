<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation\Kind;

use App\Service\CMS\Translation\Kind\PageTranslationAdapter;
use App\Service\CMS\Translation\TranslationUnitRow;
use PHPUnit\Framework\TestCase;

/**
 * K1a: storage format from CMS field type and name (mirrors FieldRenderer.tsx).
 */
final class PageTranslationAdapterFormatTest extends TestCase
{
    public function testStorageFormatMatchesFieldRendererRules(): void
    {
        self::assertSame(TranslationUnitRow::FORMAT_HTML, PageTranslationAdapter::storageFormat('textarea', 'text'));
        self::assertSame(TranslationUnitRow::FORMAT_TEXT, PageTranslationAdapter::storageFormat('textarea', 'name'));
        self::assertSame(TranslationUnitRow::FORMAT_HTML, PageTranslationAdapter::storageFormat('markdown-inline', 'label'));
        self::assertSame(TranslationUnitRow::FORMAT_TEXT, PageTranslationAdapter::storageFormat('markdown-inline', 'title'));
        self::assertSame(TranslationUnitRow::FORMAT_HTML, PageTranslationAdapter::storageFormat('text', 'subtitle'));
        self::assertSame(TranslationUnitRow::FORMAT_TEXT, PageTranslationAdapter::storageFormat('text', 'title'));
        self::assertSame(TranslationUnitRow::FORMAT_MARKDOWN, PageTranslationAdapter::storageFormat('markdown', 'body'));
        self::assertSame(TranslationUnitRow::FORMAT_TEXT, PageTranslationAdapter::storageFormat('code', 'script'));
        self::assertSame(TranslationUnitRow::FORMAT_TEXT, PageTranslationAdapter::storageFormat('email', 'from'));
    }
}
