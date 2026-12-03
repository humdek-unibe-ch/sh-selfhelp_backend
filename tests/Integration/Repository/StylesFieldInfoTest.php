<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Repository\StylesFieldRepository;
use App\Tests\Support\QaKernelTestCase;

/**
 * The page version comparison names fields the way the section inspector does:
 * {@see StylesFieldRepository::findFieldInfoByStyleNames()} returns each field's
 * editor title and field type for the styles a page uses. Read-only on the
 * seeded style catalogue.
 */
final class StylesFieldInfoTest extends QaKernelTestCase
{
    public function testReturnsTheEditorTitleTypeAndTranslationOfEveryFieldOfTheNamedStyles(): void
    {
        $info = $this->service(StylesFieldRepository::class)->findFieldInfoByStyleNames(['button', 'container', 'qa-no-such-style']);

        self::assertSame(['button', 'container'], $this->sortedKeys($info), 'Only styles that exist are listed.');
        self::assertArrayHasKey('url', $info['button']);
        self::assertSame('Path / external URL', $info['button']['url']['title']);
        self::assertSame('checkbox', $info['button']['open_in_new_tab']['type'], 'A yes/no field reports its checkbox type.');
        self::assertTrue($info['button']['label']['translatable'], 'The button label is a text per language.');
        self::assertFalse($info['button']['url']['translatable'], 'The button link is one value for all languages.');
        foreach ($info['container'] as $field => $fieldInfo) {
            self::assertNotNull($fieldInfo['type'], "$field must report its field type");
        }
    }

    public function testAnEmptyTitleIsReportedAsNoTitle(): void
    {
        $info = $this->service(StylesFieldRepository::class)->findFieldInfoByStyleNames(['button']);

        foreach ($info['button'] as $field => $fieldInfo) {
            self::assertNotSame('', $fieldInfo['title'], "$field: an empty editor title must come back as null");
        }
    }

    public function testNoStylesGiveNoInfo(): void
    {
        self::assertSame([], $this->service(StylesFieldRepository::class)->findFieldInfoByStyleNames([]));
    }

    /**
     * @param array<string, mixed> $map
     * @return list<string>
     */
    private function sortedKeys(array $map): array
    {
        $keys = array_keys($map);
        sort($keys);

        return $keys;
    }
}
