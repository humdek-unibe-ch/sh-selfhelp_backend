<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A stored key of the `global_values` field on `sh-global-values` is one
 * Translations unit (F35 / P1-A9). Value resolution is covered by
 * {@see \App\Tests\Service\CMS\GlobalVariableServiceTest}.
 */
#[Group('security')]
final class GlobalValuesTranslationUnitsTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testAStoredGlobalValueOfTheDefaultLanguageIsATranslationsUnit(): void
    {
        $db = $this->em->getConnection();
        $pageId = self::coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'sh-global-values'"));
        self::assertGreaterThan(0, $pageId, 'The seeded sh-global-values page is required. Run: composer test:reset-db');

        $fieldId = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'global_values'"));
        self::assertGreaterThan(0, $fieldId, 'The seeded global_values field is required. Run: composer test:reset-db');

        $db->executeStatement(
            'DELETE FROM pages_fields_translation WHERE id_pages = :p AND id_fields = :f',
            ['p' => $pageId, 'f' => $fieldId],
        );
        $db->executeStatement(
            'INSERT INTO pages_fields_translation (id_pages, id_fields, id_languages, content) VALUES (:p, :f, :l, :c)',
            [
                'p' => $pageId,
                'f' => $fieldId,
                'l' => self::SOURCE,
                'c' => json_encode(['qa_greeting' => 'Hello'], JSON_THROW_ON_ERROR),
            ],
        );

        $this->service(TranslationReader::class)->reset();

        $expectedUnitId = TranslationUnitId::globalValue($pageId, 'qa_greeting');
        $found = null;
        foreach ($this->service(TranslationReader::class)->readableUnits('page') as $unit) {
            if ($unit->unitId === $expectedUnitId) {
                $found = $unit;
                break;
            }
        }

        self::assertInstanceOf(TranslationUnitRow::class, $found, 'Translations must list unit for key qa_greeting');
        self::assertSame('Hello', $found->shownIn(self::SOURCE));
    }
}
