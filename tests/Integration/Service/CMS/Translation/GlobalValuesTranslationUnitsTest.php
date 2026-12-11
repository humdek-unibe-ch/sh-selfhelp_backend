<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A global value (a text of the owner `global`, `text:global:0:<name>`) is one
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
        // A global value is a text of the owner `global` (id 0), written through its service
        $this->service(GlobalVariableService::class)->writeEntries([['key' => 'qa_greeting', 'language_id' => self::SOURCE, 'content' => 'Hello']]);
        $this->service(TranslationReader::class)->reset();

        $expectedUnitId = TranslationUnitId::text(TranslationKind::GLOBAL, 0, 'qa_greeting');
        $found = null;
        foreach ($this->service(TranslationReader::class)->readableUnits(TranslationKind::GLOBAL) as $unit) {
            if ($unit->unitId === $expectedUnitId) {
                $found = $unit;
                break;
            }
        }

        self::assertInstanceOf(TranslationUnitRow::class, $found, 'Translations must list unit for key qa_greeting');
        self::assertSame('Hello', $found->shownIn(self::SOURCE));
        self::assertSame(['context' => 'global', 'id' => null], $found->variables, 'The `{{` autocomplete of a global value offers the global variables.');
        self::assertTrue(TranslationReader::isTarget(TranslationKind::GLOBAL, self::SOURCE, self::SOURCE), 'The default language of a global value is edited on this screen.');

        $this->service(GlobalVariableService::class)->writeEntries([['key' => 'qa_greeting', 'language_id' => self::SOURCE, 'content' => null]]);
    }
}
