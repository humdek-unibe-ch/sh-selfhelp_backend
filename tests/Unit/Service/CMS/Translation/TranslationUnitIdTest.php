<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation;

use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract C2: the id of a translation unit is built and taken apart in one place. The ids are the only key of the
 * export and import files, so what a builder writes the parser reads back, and a text that is no id is refused.
 */
final class TranslationUnitIdTest extends TestCase
{
    public function testAPageFieldRoundTrips(): void
    {
        $id = TranslationUnitId::pageField(12, 'title');
        self::assertSame('page:12:field:title', $id);

        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame($id, $parsed->unitId);
        self::assertSame(TranslationKind::PAGE, $parsed->kind);
        self::assertSame(12, $parsed->itemId);
        self::assertSame(TranslationUnitId::PART_FIELD, $parsed->part);
        self::assertSame('title', $parsed->name);
        self::assertSame(0, $parsed->sectionId);
        self::assertSame('page:12', $parsed->itemKey());
    }

    public function testASectionFieldRoundTripsAndBelongsToItsPage(): void
    {
        $id = TranslationUnitId::sectionField(12, 345, 'text');
        self::assertSame('page:12:section:345:text', $id);

        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::PAGE, $parsed->kind);
        self::assertSame(12, $parsed->itemId, 'The item is the page, whose lock guards the text.');
        self::assertSame(TranslationUnitId::PART_SECTION, $parsed->part);
        self::assertSame(345, $parsed->sectionId);
        self::assertSame('text', $parsed->name);
        self::assertSame('page:12', $parsed->itemKey(), 'The texts of one page are written together.');
    }

    public function testAGlobalValueRoundTripsAndKeepsColonsOfItsName(): void
    {
        $parsed = TranslationUnitId::parse(TranslationUnitId::globalValue(7, 'footer_text'));
        self::assertNotNull($parsed);
        self::assertSame(TranslationUnitId::PART_GLOBAL, $parsed->part);
        self::assertSame('footer_text', $parsed->name);
        self::assertSame(7, $parsed->itemId);
    }

    public function testAnActionTextKeepsTheWholeKeyEvenWhenItHoldsColons(): void
    {
        $parsed = TranslationUnitId::parse(TranslationUnitId::action(31, 'block:job:subject'));
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::ACTION, $parsed->kind);
        self::assertSame(31, $parsed->itemId);
        self::assertSame('block:job:subject', $parsed->name, 'The key is everything after the action id.');
        self::assertSame('action:31', $parsed->itemKey());
    }

    public function testAMenuItemTextRoundTripsForEveryText(): void
    {
        foreach (TranslationUnitId::MENU_TEXTS as $text) {
            $parsed = TranslationUnitId::parse(TranslationUnitId::menuItem(5, $text));
            self::assertNotNull($parsed, $text);
            self::assertSame(TranslationKind::NAVIGATION_ITEM, $parsed->kind);
            self::assertSame(5, $parsed->itemId);
            self::assertSame($text, $parsed->name);
            self::assertSame('navigation_item:5', $parsed->itemKey());
        }
    }

    public function testARecordCellRoundTripsAndIsKeyedByTableAndRow(): void
    {
        $id = TranslationUnitId::record(9, 120, 'section_44');
        self::assertSame('record:9:120:section_44', $id);

        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::RECORD, $parsed->kind);
        self::assertSame(120, $parsed->itemId, 'The item of a record cell is the row.');
        self::assertSame(9, $parsed->tableId);
        self::assertSame('section_44', $parsed->name);
        self::assertSame('record:9:120', $parsed->itemKey(), 'Two rows of one table are two items: each is written in its own transaction.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notIds(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => ['page:1:field:' . str_repeat('a', 600)];
        yield 'unknown kind' => ['user:1:name'];
        yield 'no kind' => ['12'];
        yield 'page: no part' => ['page:1'];
        yield 'page: unknown part' => ['page:1:what:title'];
        yield 'page: zero id' => ['page:0:field:title'];
        yield 'page: id is no number' => ['page:abc:field:title'];
        yield 'page: negative id' => ['page:-3:field:title'];
        yield 'page: id too big' => ['page:12345678901:field:title'];
        yield 'page: empty field name' => ['page:1:field:'];
        yield 'page: colon in a field name' => ['page:1:field:a:b'];
        yield 'page: control character in a name' => ["page:1:field:ti\ttle"];
        yield 'section: no field' => ['page:1:section:3:'];
        yield 'section: no section id' => ['page:1:section:x:text'];
        yield 'section: zero section id' => ['page:1:section:0:text'];
        yield 'section: colon in the field name' => ['page:1:section:3:a:b'];
        yield 'global: empty variable' => ['page:1:global:'];
        yield 'action: no key' => ['action:1:'];
        yield 'action: zero id' => ['action:0:key'];
        yield 'action: no id' => ['action::key'];
        yield 'menu: unknown text' => ['navigation_item:1:title'];
        yield 'menu: no item' => ['navigation_item:x:label'];
        yield 'record: no column' => ['record:1:2:'];
        yield 'record: zero row' => ['record:1:0:col'];
        yield 'record: zero table' => ['record:0:1:col'];
        yield 'record: no row' => ['record:1'];
    }

    #[DataProvider('notIds')]
    public function testATextThatIsNoIdIsRefused(string $text): void
    {
        self::assertNull(TranslationUnitId::parse($text));
    }

    public function testNothingThatAnyBuilderWritesIsRefused(): void
    {
        $ids = [
            TranslationUnitId::pageField(1, 'description'),
            TranslationUnitId::sectionField(1, 2, 'label'),
            TranslationUnitId::globalValue(1, 'x'),
            TranslationUnitId::action(1, 'k'),
            TranslationUnitId::menuItem(1, 'aria_label'),
            TranslationUnitId::record(1, 2, 'section_3'),
        ];
        foreach ($ids as $id) {
            self::assertNotNull(TranslationUnitId::parse($id), $id);
        }
    }
}
