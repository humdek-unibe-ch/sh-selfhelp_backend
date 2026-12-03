<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation;

use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitRow;
use PHPUnit\Framework\TestCase;

/**
 * Contract C2 and C3: what a unit holds, what counts as missing, and the hash of the text the screen shows.
 */
final class TranslationUnitRowTest extends TestCase
{
    /**
     * @param array<int, string> $values
     */
    private function row(array $values): TranslationUnitRow
    {
        return new TranslationUnitRow('page:1:field:title', TranslationKind::PAGE, 1, 'Item', 'Context', TranslationUnitRow::FORMAT_TEXT, $values, true, true);
    }

    public function testAStoredValueIsReturnedAsItIs(): void
    {
        $row = $this->row([2 => 'Hallo', 3 => '']);

        self::assertSame('Hallo', $row->valueIn(2));
        self::assertSame('', $row->valueIn(3), 'A stored empty string is returned as it is: the screen tells it from no row.');
        self::assertNull($row->valueIn(4));
    }

    public function testAMissingValueIsAbsentEmptyOrAnEmptyRichText(): void
    {
        $row = $this->row([2 => 'Hallo', 3 => '', 4 => '<p></p>', 5 => "<p>\u{a0}</p>", 6 => '   ']);

        self::assertSame('Hallo', $row->shownIn(2));
        self::assertNull($row->shownIn(3));
        self::assertNull($row->shownIn(4), 'An empty rich text is missing.');
        self::assertNull($row->shownIn(5));
        self::assertNull($row->shownIn(6), 'Blanks are missing.');
        self::assertNull($row->shownIn(9), 'A language with no row is missing.');
    }

    public function testAUnitExistsWhenAnyLanguageHoldsAText(): void
    {
        self::assertTrue($this->row([3 => 'Hello'])->exists(), 'A text in a target language alone makes the unit exist.');
        self::assertTrue($this->row([2 => 'Hallo', 3 => ''])->exists());
        self::assertFalse($this->row([2 => '', 3 => '<p></p>'])->exists(), 'A unit with only missing texts does not exist.');
        self::assertFalse($this->row([])->exists());
    }

    public function testTheHashIsTheSha256OfTheExactTextAndEmptyForAMissingOne(): void
    {
        self::assertSame(hash('sha256', 'Hallo'), TranslationUnitRow::hashOf('Hallo'));
        self::assertSame(hash('sha256', "Zürich <b>fett</b>\n"), TranslationUnitRow::hashOf("Zürich <b>fett</b>\n"), 'The bytes of the stored UTF-8 text, not a normalised form.');
        self::assertSame('', TranslationUnitRow::hashOf(null));
        self::assertNotSame(TranslationUnitRow::hashOf('Hallo'), TranslationUnitRow::hashOf('hallo'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', TranslationUnitRow::hashOf('x'));
    }
}
