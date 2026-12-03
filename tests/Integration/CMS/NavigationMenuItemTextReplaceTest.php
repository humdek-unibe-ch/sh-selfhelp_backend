<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\Core\LookupService;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * The menu builder sends the whole set of texts of an item (`PUT /admin/navigation/items/{id}` with `translations`):
 * the languages it names are updated in place and the languages it leaves out are removed. An earlier version removed
 * every stored row first and looked the named ones up again; the lookup loaded the same row as a second object and the
 * flush deleted it, so every text a builder save sent again was lost (found by the work on the menu history, decided
 * to be fixed in the same part on 2026-12-01).
 */
#[PhpUnitGroup('integration')]
final class NavigationMenuItemTextReplaceTest extends QaWebTestCase
{
    use InteractsWithCmsDefaultLanguage;

    private const API = '/cms-api/v1';
    private const GERMAN = 2;
    private const ENGLISH = 3;

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testTheTextsASaveSendsAgainStayAndOnlyTheLanguagesItLeavesOutAreRemoved(): void
    {
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::API . '/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            ['item_type' => 'group', 'translations' => [['language_id' => self::GERMAN, 'label' => 'QA Replace']]],
            $admin,
        ), Response::HTTP_CREATED);
        $itemId = self::coerceInt(self::asArray($created['item'] ?? null)['id'] ?? null);

        // A second writer: the Translations screen sets one English text and leaves everything else as it is.
        $this->service(AdminNavigationService::class)->writeMenuItemTexts($itemId, self::ENGLISH, ['label' => 'QA Replace EN']);
        $before = $this->rows($itemId);
        self::assertSame('QA Replace', $before[self::GERMAN]['label'] ?? null);
        self::assertSame('QA Replace EN', $before[self::ENGLISH]['label'] ?? null);

        // The builder sends both languages again: a new German label and an English description.
        $this->saveFromTheBuilder($admin, $itemId, [
            ['language_id' => self::GERMAN, 'label' => 'QA Replace 2'],
            ['language_id' => self::ENGLISH, 'label' => 'QA Replace EN', 'description' => 'QA description EN'],
        ]);
        $after = $this->rows($itemId);
        self::assertSame([self::GERMAN, self::ENGLISH], array_keys($after), 'Both languages still have their row.');
        self::assertSame('QA Replace 2', $after[self::GERMAN]['label']);
        self::assertNull($after[self::GERMAN]['description']);
        self::assertSame('QA Replace EN', $after[self::ENGLISH]['label']);
        self::assertSame('QA description EN', $after[self::ENGLISH]['description']);
        self::assertSame($before[self::GERMAN]['id'], $after[self::GERMAN]['id'], 'A row that is sent again is updated in place.');
        self::assertSame($before[self::ENGLISH]['id'], $after[self::ENGLISH]['id'], 'A row that is sent again is updated in place.');
        self::assertSame('QA Replace 2', $this->storedLabel($itemId), 'The item\'s own label is its label in the default language.');

        // The builder sends the German text alone: the English row is the one that goes.
        $this->saveFromTheBuilder($admin, $itemId, [['language_id' => self::GERMAN, 'label' => 'QA Replace 3']]);
        $last = $this->rows($itemId);
        self::assertSame([self::GERMAN], array_keys($last), 'A language the save leaves out is removed.');
        self::assertSame('QA Replace 3', $last[self::GERMAN]['label']);
        self::assertSame($before[self::GERMAN]['id'], $last[self::GERMAN]['id']);
        self::assertSame('QA Replace 3', $this->storedLabel($itemId));
    }

    /**
     * @param list<array<string, mixed>> $translations
     */
    private function saveFromTheBuilder(string $token, int $itemId, array $translations): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . "/admin/navigation/items/{$itemId}",
            ['translations' => $translations],
            $token,
        ));
    }

    /**
     * @return array<int, array{id: int, label: string|null, description: string|null}> the text rows of the item, by language
     */
    private function rows(int $itemId): array
    {
        $rows = [];
        foreach ($this->service(EntityManagerInterface::class)->getConnection()->fetchAllAssociative(
            'SELECT id, id_languages, label, description FROM navigation_menu_item_translations WHERE id_navigation_menu_items = ? ORDER BY id_languages',
            [$itemId],
        ) as $row) {
            $rows[self::coerceInt($row['id_languages'])] = [
                'id' => self::coerceInt($row['id']),
                'label' => is_string($row['label']) ? $row['label'] : null,
                'description' => is_string($row['description']) ? $row['description'] : null,
            ];
        }

        return $rows;
    }

    private function storedLabel(int $itemId): ?string
    {
        $label = $this->service(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT label FROM navigation_menu_items WHERE id = ?', [$itemId]);

        return is_string($label) ? $label : null;
    }
}
