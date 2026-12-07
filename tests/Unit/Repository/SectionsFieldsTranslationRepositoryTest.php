<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Service\CMS\Translation\TranslationResolver;
use PHPUnit\Framework\TestCase;

/**
 * The field-level merge that {@see \App\Repository\SectionsFieldsTranslationRepository::fetchTranslationsForSectionsWithFallback()}
 * applies to the rows it reads: per field, the first language of the chain whose
 * content is not missing wins. The repository calls
 * {@see TranslationResolver::pickEntryAlong()} for every field, so the cases are
 * run against that real code (not a copy of it). The database side (one query
 * for all languages of the chain) is covered by `TranslationFallbackRenderTest`.
 */
final class SectionsFieldsTranslationRepositoryTest extends TestCase
{
    private const PRIMARY = 3;
    private const DEFAULT = 2;

    public function testFieldLevelMergingLogic(): void
    {
        // Rows as the repository groups them: field => language id => entry.
        $rows = [
            'type' => [
                self::PRIMARY => ['content' => ''], // empty: falls back
                self::DEFAULT => ['content' => 'Default Type'],
            ],
            'label' => [
                self::PRIMARY => ['content' => 'Primary Label'], // wins
                self::DEFAULT => ['content' => 'Default Label'],
            ],
            'confirmation_title' => [
                self::DEFAULT => ['content' => 'Default Title'], // only the default has it
            ],
            'confirmation_message' => [
                self::PRIMARY => ['content' => 'Primary Message'],
                self::DEFAULT => ['content' => 'Default Message'],
            ],
        ];

        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);
        $merged = [];
        foreach ($rows as $field => $entriesByLanguage) {
            $merged[$field] = TranslationResolver::pickEntryAlong($entriesByLanguage, $chain);
        }

        self::assertSame('Default Type', $merged['type']['content'] ?? null, 'An empty primary value falls back to the default.');
        self::assertSame('Primary Label', $merged['label']['content'] ?? null, 'A value in the requested language wins.');
        self::assertSame('Default Title', $merged['confirmation_title']['content'] ?? null, 'A field only the default has is kept.');
        self::assertSame('Primary Message', $merged['confirmation_message']['content'] ?? null);
    }

    public function testWhitespaceOnlyAndEmptyHtmlContentIsMissing(): void
    {
        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);

        $whitespace = TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => '   '],
            self::DEFAULT => ['content' => 'Default Content'],
        ], $chain);
        self::assertSame('Default Content', $whitespace['content'] ?? null);

        $emptyHtml = TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => '<p class="single-line-paragraph"></p>'],
            self::DEFAULT => ['content' => 'Real default'],
        ], $chain);
        self::assertSame('Real default', $emptyHtml['content'] ?? null);

        $valid = TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => 'Valid Content'],
            self::DEFAULT => ['content' => 'Default Content 2'],
        ], $chain);
        self::assertSame('Valid Content', $valid['content'] ?? null);
    }

    public function testAFieldWithNoValueAnywhereAlongTheChainIsLeftOut(): void
    {
        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);

        self::assertNull(TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => ''],
            self::DEFAULT => ['content' => '<p></p>'],
        ], $chain));
    }

    public function testALanguageOutsideTheChainIsNeverRead(): void
    {
        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);

        self::assertNull(TranslationResolver::pickEntryAlong([
            9 => ['content' => 'Some other language'],
        ], $chain));
    }
}
