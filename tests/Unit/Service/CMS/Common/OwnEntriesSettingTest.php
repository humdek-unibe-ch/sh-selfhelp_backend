<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Common;

use App\Service\CMS\Common\OwnEntriesSetting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OwnEntriesSettingTest extends TestCase
{
    #[DataProvider('offValues')]
    public function testOnlyAnExplicitOffTurnsItOff(mixed $value, bool $expected): void
    {
        self::assertSame($expected, OwnEntriesSetting::isOn($value));
    }

    /**
     * @return iterable<string, array{0: mixed, 1: bool}>
     */
    public static function offValues(): iterable
    {
        yield 'null' => [null, true];
        yield 'empty string' => ['', true];
        yield 'string 1' => ['1', true];
        yield 'int 1' => [1, true];
        yield 'string true' => ['true', true];
        yield 'bool true' => [true, true];
        yield 'anything' => ['anything', true];
        yield 'string 0' => ['0', false];
        yield 'int 0' => [0, false];
        yield 'bool false' => [false, false];
        yield 'FALSE padded' => [' FALSE ', false];
        yield 'no' => ['no', false];
        yield 'off' => ['off', false];
    }

    public function testASectionWithoutTheFieldIsOn(): void
    {
        self::assertTrue(OwnEntriesSetting::isOnIn([]));
        self::assertFalse(OwnEntriesSetting::isOnIn(['own_entries_only' => ['content' => '0']]));
    }
}
