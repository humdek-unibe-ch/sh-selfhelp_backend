<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS;

use App\Service\CMS\GlobalVariableService;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaKernelTestCase;

/**
 * Behavioural coverage for {@see GlobalVariableService} (plan Phase 8: global
 * variables). Asserts the safe contract: values/names always resolve to arrays
 * (empty when the optional sh-global-values page is absent) and memoise stably.
 *
 * Every variable is read along the translation chain (P1-A5, finding F402): the requested language's
 * value when it is not missing, else the effective default language's value, variable by variable.
 */
final class GlobalVariableServiceTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;

    /** The real languages of the test CMS: German is the lowest, English the other. */
    private const GERMAN = 2;
    private const ENGLISH = 3;

    private GlobalVariableService $globals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->globals = $this->service(GlobalVariableService::class);
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testGlobalValuesResolveToAnArray(): void
    {
        $values = $this->globals->getGlobalVariableValues(1);

        self::assertGreaterThanOrEqual(0, count($values), 'Global values must always be an array (empty when no global page).');
    }

    public function testGlobalValuesAreStableAcrossCalls(): void
    {
        self::assertSame(
            $this->globals->getGlobalVariableValues(1),
            $this->globals->getGlobalVariableValues(1),
            'Repeated lookups for the same language must be deterministic (memoised).',
        );
    }

    public function testGlobalVariableNamesAreNamespaced(): void
    {
        $names = $this->globals->getGlobalVariableNames();

        foreach ($names as $name) {
            self::assertStringStartsWith('global.', $name, 'Global names are exposed with the global. prefix.');
        }
    }

    public function testAVariableMissingInTheRequestedLanguageReadsTheEffectiveDefaultsValue(): void
    {
        $this->storeGlobalValues([
            self::GERMAN => ['clinic' => 'Klinik', 'phone' => '+41 31 000 00 00', 'motto' => 'Gesundheit', 'empty_everywhere' => ''],
            self::ENGLISH => ['clinic' => 'Clinic', 'motto' => '', 'only_english' => 'English only', 'empty_everywhere' => ''],
        ]);
        // No CMS setting: the effective default is the lowest real language (German). Also clears the cached values.
        $this->writeCmsDefaultLanguage(null);

        $english = $this->globals->getGlobalVariableValues(self::ENGLISH);

        self::assertSame('Clinic', $english['clinic'], 'The requested language wins when it has a value.');
        self::assertSame('+41 31 000 00 00', $english['phone'], 'A variable missing in the requested language reads the default\'s value.');
        self::assertSame('Gesundheit', $english['motto'], 'An empty value counts as missing.');
        self::assertSame('English only', $english['only_english']);
        self::assertSame('', $english['empty_everywhere'], 'A variable that no language fills is still listed.');

        $german = $this->globals->getGlobalVariableValues(self::GERMAN);
        self::assertSame('Klinik', $german['clinic']);
        self::assertArrayNotHasKey('only_english', $german, 'The default never reads another language than the chain.');
    }

    public function testTheEffectiveDefaultIsTheCmsSettingWhenSetAndNeverStale(): void
    {
        $this->storeGlobalValues([
            self::GERMAN => ['clinic' => 'Klinik'],
            self::ENGLISH => ['clinic' => 'Clinic', 'fax' => '+41 31 111 11 11'],
        ]);
        $this->writeCmsDefaultLanguage(null);
        self::assertArrayNotHasKey('fax', $this->globals->getGlobalVariableValues(self::GERMAN), 'German is the default: nothing to fall back to.');

        // English becomes the default. Only the preference cache is cleared: a cached German result of the former
        // default must not be served, because the default is part of the cache key.
        $this->writeCmsDefaultLanguage(self::ENGLISH, keepResults: true);
        $this->globals->reset();

        $german = $this->globals->getGlobalVariableValues(self::GERMAN);
        self::assertSame('Klinik', $german['clinic']);
        self::assertSame('+41 31 111 11 11', $german['fax'], 'A variable missing in German now reads English, the new default.');

        // And back: the first default is a new entry again.
        $this->writeCmsDefaultLanguage(null, keepResults: true);
        $this->globals->reset();
        self::assertArrayNotHasKey('fax', $this->globals->getGlobalVariableValues(self::GERMAN));
    }

    public function testAReadWithoutALanguageStartsAtTheEffectiveDefault(): void
    {
        $this->storeGlobalValues([
            self::GERMAN => ['clinic' => 'Klinik'],
            self::ENGLISH => ['clinic' => 'Clinic'],
        ]);
        $this->writeCmsDefaultLanguage(self::ENGLISH);

        self::assertSame('Clinic', $this->globals->getGlobalVariableValues(1)['clinic']);
    }

    /**
     * Stores the `global_values` field of the `sh-global-values` page, and nothing else of that field.
     *
     * The seeded schema of a fresh instance has no `global_values` field (the page type carries only a title and a
     * description; instances upgraded from SelfHelp 1 have the field), so the test adds it. The test transaction is
     * rolled back, which removes the field again.
     *
     * @param array<int, array<string, string>> $valuesByLanguage language id => variable => value
     */
    private function storeGlobalValues(array $valuesByLanguage): void
    {
        $db = $this->em->getConnection();
        $pageId = self::coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'sh-global-values'"));
        self::assertGreaterThan(0, $pageId, 'The seeded sh-global-values page is required. Run: composer test:reset-db');

        $fieldId = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'global_values'"));
        if ($fieldId === 0) {
            $jsonTypeId = self::coerceInt($db->fetchOne("SELECT id FROM field_types WHERE name = 'json'"));
            self::assertGreaterThan(0, $jsonTypeId, 'The json field type is required. Run: composer test:reset-db');
            $db->executeStatement(
                'INSERT INTO fields (name, id_field_types, display) VALUES (:name, :type, 1)',
                ['name' => 'global_values', 'type' => $jsonTypeId],
            );
            $fieldId = self::coerceInt($db->lastInsertId());
        }
        self::assertGreaterThan(0, $fieldId);

        $db->executeStatement(
            'DELETE FROM pages_fields_translation WHERE id_pages = :p AND id_fields = :f',
            ['p' => $pageId, 'f' => $fieldId],
        );
        foreach ($valuesByLanguage as $languageId => $values) {
            $db->executeStatement(
                'INSERT INTO pages_fields_translation (id_pages, id_fields, id_languages, content) VALUES (:p, :f, :l, :c)',
                ['p' => $pageId, 'f' => $fieldId, 'l' => $languageId, 'c' => json_encode($values, JSON_THROW_ON_ERROR)],
            );
        }
        $this->markCmsDefaultLanguageChanged();
        $this->globals->reset();
    }
}
