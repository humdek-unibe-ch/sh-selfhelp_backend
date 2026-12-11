<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation;

use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Text\TextKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract C2: the id of a translation unit is built and taken apart in one place. The ids are the only key of the
 * export and import files, so what a builder writes the parser reads back, and a text that is no id is refused.
 */
final class TranslationUnitIdTest extends TestCase
{
    public function testAPageTextRoundTrips(): void
    {
        $id = TranslationUnitId::text(TranslationKind::PAGE, 12, 'title');
        self::assertSame('text:page:12:title', $id);

        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame($id, $parsed->unitId);
        self::assertSame(TranslationKind::PAGE, $parsed->kind);
        self::assertSame(12, $parsed->itemId);
        self::assertSame(TranslationUnitId::PART_TEXT, $parsed->part);
        self::assertSame('title', $parsed->name);
        self::assertSame('page:12', $parsed->itemKey());
    }

    public function testASectionTextRoundTripsAndBelongsToItsSection(): void
    {
        $id = TranslationUnitId::text(TranslationKind::SECTION, 345, 'text');
        self::assertSame('text:section:345:text', $id);

        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::SECTION, $parsed->kind);
        self::assertSame(345, $parsed->itemId, 'The item is the section that owns the text, never a page that shows it.');
        self::assertSame(TranslationUnitId::PART_TEXT, $parsed->part);
        self::assertSame('text', $parsed->name);
        self::assertSame('section:345', $parsed->itemKey(), 'The texts of one section are written together.');
    }

    public function testTheTextOfAnItemOfAStructuredPropertyKeepsItsKey(): void
    {
        $key = TextKey::item('options', 'Ja/Nein', 'hint');
        self::assertSame('options.Ja%2FNein.hint', $key);

        $id = TranslationUnitId::text(TranslationKind::SECTION, 5, $key);
        self::assertSame('text:section:5:options.Ja%2FNein.hint', $id);

        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame($key, $parsed->name, 'The key is everything after the owner id, the percent signs and dots included.');
    }

    public function testTheOwnersWithOneSetOfTextsRoundTripWithTheOwnerZero(): void
    {
        foreach ([[TranslationKind::GLOBAL, 'footer_text'], [TranslationKind::NAVIGATION_SETTINGS, 'logo_alt']] as [$kind, $key]) {
            $id = TranslationUnitId::text($kind, 0, $key);
            self::assertSame('text:' . $kind . ':0:' . $key, $id);
            $parsed = TranslationUnitId::parse($id);
            self::assertNotNull($parsed, $id);
            self::assertSame($kind, $parsed->kind);
            self::assertSame(0, $parsed->itemId);
            self::assertSame($key, $parsed->name);
        }
        self::assertNull(TranslationUnitId::parse('text:global:1:footer_text'), 'The global values have no other owner than 0.');
    }

    public function testAnAssetAltRoundTrips(): void
    {
        $parsed = TranslationUnitId::parse(TranslationUnitId::text(TranslationKind::ASSET, 12, 'alt'));
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::ASSET, $parsed->kind);
        self::assertSame(12, $parsed->itemId);
    }

    public function testAnActionTextKeepsTheWholeKey(): void
    {
        $id = TranslationUnitId::action(31, 'block_a1.job_b2.notification.subject');
        self::assertSame('text:action:31:block_a1.job_b2.notification.subject', $id);
        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::ACTION, $parsed->kind);
        self::assertSame(31, $parsed->itemId);
        self::assertSame('block_a1.job_b2.notification.subject', $parsed->name, 'The key is everything after the action id.');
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

    public function testASystemTextAndAPluginItemTextRoundTrip(): void
    {
        $system = TranslationUnitId::parse(TranslationUnitId::text(TranslationKind::SYSTEM, 0, 'mail.confirm.subject'));
        self::assertNotNull($system);
        self::assertSame(TranslationKind::SYSTEM, $system->kind);
        self::assertSame('mail.confirm.subject', $system->name);

        $id = TranslationUnitId::resource('qa_item', 7, 'title');
        self::assertSame('text:res:qa_item:7:title', $id);
        $parsed = TranslationUnitId::parse($id);
        self::assertNotNull($parsed);
        self::assertSame(TranslationKind::RESOURCE, $parsed->kind);
        self::assertSame(7, $parsed->itemId);
        self::assertSame('qa_item', $parsed->resourceType);
        self::assertSame('title', $parsed->name);
        self::assertSame('resource:qa_item:7', $parsed->itemKey(), 'Items of two types with the same id are two items.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notIds(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => ['text:page:1:' . str_repeat('a', 600)];
        yield 'unknown kind' => ['user:1:name'];
        yield 'no kind' => ['12'];
        yield 'text: no owner kind' => ['text:1:title'];
        yield 'text: unknown owner kind' => ['text:user:1:title'];
        yield 'text: a menu item text that is no menu text' => ['text:navigation_item:1:title'];
        yield 'text: the global values of another owner' => ['text:global:1:x'];
        yield 'text: the navigation settings without their owner' => ['text:navigation_settings::logo_alt'];
        yield 'text: no key' => ['text:section:3'];
        yield 'text: empty key' => ['text:page:1:'];
        yield 'text: zero id' => ['text:page:0:title'];
        yield 'text: id is no number' => ['text:page:abc:title'];
        yield 'text: negative id' => ['text:page:-3:title'];
        yield 'text: id too big' => ['text:page:12345678901:title'];
        yield 'text: a space in the key' => ['text:page:1:ti tle'];
        yield 'text: a key that is too long for the store' => ['text:section:3:' . str_repeat('a', 192)];
        yield 'text: a colon in the key' => ['text:section:3:a:b'];
        yield 'the retired page field id' => ['page:12:field:title'];
        yield 'the retired section field id' => ['page:1:section:3:text'];
        yield 'page: no part' => ['page:1'];
        yield 'page: unknown part' => ['page:1:what:title'];
        yield 'global: zero id' => ['page:0:global:x'];
        yield 'global: empty variable' => ['page:1:global:'];
        yield 'the retired action id' => ['action:1:key'];
        yield 'the retired menu item id' => ['navigation_item:1:label'];
        yield 'record: no column' => ['record:1:2:'];
        yield 'record: zero row' => ['record:1:0:col'];
        yield 'record: zero table' => ['record:0:1:col'];
        yield 'record: no row' => ['record:1'];
        yield 'system: another owner than 0' => ['text:system:1:mail.confirm.subject'];
        yield 'res: a type that is no type code' => ['text:res:Qa-Item:1:title'];
        yield 'res: zero item' => ['text:res:qa_item:0:title'];
        yield 'res: no key' => ['text:res:qa_item:1'];
    }

    #[DataProvider('notIds')]
    public function testATextThatIsNoIdIsRefused(string $text): void
    {
        self::assertNull(TranslationUnitId::parse($text));
    }

    public function testNothingThatAnyBuilderWritesIsRefused(): void
    {
        $ids = [
            TranslationUnitId::text(TranslationKind::PAGE, 1, 'description'),
            TranslationUnitId::text(TranslationKind::SECTION, 2, 'label'),
            TranslationUnitId::text(TranslationKind::SECTION, 2, TextKey::item('options', 'A')),
            TranslationUnitId::text(TranslationKind::GLOBAL, 0, 'x'),
            TranslationUnitId::text(TranslationKind::NAVIGATION_SETTINGS, 0, 'logo_alt'),
            TranslationUnitId::text(TranslationKind::ASSET, 4, 'alt'),
            TranslationUnitId::action(1, 'k'),
            TranslationUnitId::menuItem(1, 'aria_label'),
            TranslationUnitId::record(1, 2, 'section_3'),
            TranslationUnitId::text(TranslationKind::SYSTEM, 0, 'web.form_list.add'),
            TranslationUnitId::resource('qa_item', 3, 'title'),
        ];
        foreach ($ids as $id) {
            self::assertNotNull(TranslationUnitId::parse($id), $id);
        }
    }
}
