<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS;

use Doctrine\ORM\EntityManagerInterface;
use App\Service\CMS\GlobalVariableService;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaKernelTestCase;

/**
 * Behavioural coverage for {@see GlobalVariableService} (plan Phase 8: global
 * variables). Asserts the safe contract: values/names always resolve to arrays
 * (empty when no global value is stored) and memoise stably.
 *
 * Every variable is read along the translation chain (P1-A5, finding F402): the requested language's
 * value when it is not missing, else the effective default language's value, variable by variable.
 */
final class GlobalVariableServiceTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;

    /** The real languages of the test CMS: German is the lowest, English the other. */
    private const GERMAN = 1;
    private const ENGLISH = 2;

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
        self::assertArrayNotHasKey('empty_everywhere', $english, 'An empty value is no text: a variable that no language fills does not exist.');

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

        self::assertSame('Clinic', $this->globals->getGlobalVariableValues(0)['clinic'], 'A read without a language starts at the effective default (English here).');
    }

    /**
     * Stores the global values (owner `global` of the text store) through their service: every earlier value goes,
     * then each variable is written in each language.
     *
     * @param array<int, array<string, string>> $valuesByLanguage language id => variable => value
     */
    private function storeGlobalValues(array $valuesByLanguage): void
    {
        $globals = $this->service(GlobalVariableService::class);
        $entries = [];
        $languageIds = array_map(static fn (mixed $id): int => self::coerceInt($id), $this->service(EntityManagerInterface::class)->getConnection()->fetchFirstColumn('SELECT id FROM languages'));
        foreach ($globals->names() as $name) {
            foreach ($languageIds as $languageId) {
                $entries[] = ['key' => $name, 'language_id' => $languageId, 'content' => null];
            }
        }
        foreach ($valuesByLanguage as $languageId => $values) {
            foreach ($values as $name => $value) {
                $entries[] = ['key' => $name, 'language_id' => $languageId, 'content' => $value];
            }
        }
        if ($entries !== []) {
            $globals->writeEntries($entries);
        }
        $this->markCmsDefaultLanguageChanged();
        $this->globals->reset();
    }
}
