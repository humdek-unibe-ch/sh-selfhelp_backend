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
                self::PRIMARY => ['content' => '', 'meta' => null], // empty: falls back
                self::DEFAULT => ['content' => 'Default Type', 'meta' => null],
            ],
            'label' => [
                self::PRIMARY => ['content' => 'Primary Label', 'meta' => null], // wins
                self::DEFAULT => ['content' => 'Default Label', 'meta' => null],
            ],
            'confirmation_title' => [
                self::DEFAULT => ['content' => 'Default Title', 'meta' => null], // only the default has it
            ],
            'confirmation_message' => [
                self::PRIMARY => ['content' => 'Primary Message', 'meta' => 'primary-meta'],
                self::DEFAULT => ['content' => 'Default Message', 'meta' => 'default-meta'],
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
        self::assertSame('primary-meta', $merged['confirmation_message']['meta'] ?? null, 'The meta of the winning row travels with its content.');
    }

    public function testWhitespaceOnlyAndEmptyHtmlContentIsMissing(): void
    {
        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);

        $whitespace = TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => '   ', 'meta' => null],
            self::DEFAULT => ['content' => 'Default Content', 'meta' => null],
        ], $chain);
        self::assertSame('Default Content', $whitespace['content'] ?? null);

        $emptyHtml = TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => '<p class="single-line-paragraph"></p>', 'meta' => null],
            self::DEFAULT => ['content' => 'Real default', 'meta' => null],
        ], $chain);
        self::assertSame('Real default', $emptyHtml['content'] ?? null);

        $valid = TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => 'Valid Content', 'meta' => null],
            self::DEFAULT => ['content' => 'Default Content 2', 'meta' => null],
        ], $chain);
        self::assertSame('Valid Content', $valid['content'] ?? null);
    }

    public function testAFieldWithNoValueAnywhereAlongTheChainIsLeftOut(): void
    {
        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);

        self::assertNull(TranslationResolver::pickEntryAlong([
            self::PRIMARY => ['content' => '', 'meta' => null],
            self::DEFAULT => ['content' => '<p></p>', 'meta' => null],
        ], $chain));
    }

    public function testALanguageOutsideTheChainIsNeverRead(): void
    {
        $chain = TranslationResolver::chainFor(self::PRIMARY, self::DEFAULT);

        self::assertNull(TranslationResolver::pickEntryAlong([
            9 => ['content' => 'Some other language', 'meta' => null],
        ], $chain));
    }
}
