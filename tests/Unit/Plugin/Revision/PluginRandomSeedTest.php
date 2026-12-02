<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Plugin\Revision;

use App\Plugin\Revision\PluginRandomSeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C14: `PluginRandomSeedInterface::seedFor()` is a pure function of the key of the installation and its four inputs.
 */
final class PluginRandomSeedTest extends TestCase
{
    private const SECRET = 'qa-instance-secret-0123456789';

    public function testTheSameInputsGiveTheSameSeedOnEveryCallAndEveryInstanceObject(): void
    {
        $seed = (new PluginRandomSeed(self::SECRET))->seedFor('qa_item', 5, 12);

        self::assertSame($seed, (new PluginRandomSeed(self::SECRET))->seedFor('qa_item', 5, 12));
        self::assertSame($seed, (new PluginRandomSeed(self::SECRET))->seedFor('qa_item', 5, 12, 1), 'attempt 1 is the default');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $seed);
    }

    public function testEveryInputChangesTheSeed(): void
    {
        $seeds = new PluginRandomSeed(self::SECRET);
        $base = $seeds->seedFor('qa_item', 5, 12, 1);

        $others = [
            'the next attempt' => $seeds->seedFor('qa_item', 5, 12, 2),
            'another participant' => $seeds->seedFor('qa_item', 5, 13, 1),
            'another item' => $seeds->seedFor('qa_item', 6, 12, 1),
            'another type' => $seeds->seedFor('qa_other', 5, 12, 1),
            'another instance' => (new PluginRandomSeed('another-secret-of-another-instance'))->seedFor('qa_item', 5, 12, 1),
        ];

        foreach ($others as $what => $seed) {
            self::assertNotSame($base, $seed, $what);
        }
        self::assertCount(count($others), array_unique($others), 'and they differ among themselves');
    }

    public function testTheInputsCannotBeShiftedIntoEachOther(): void
    {
        $seeds = new PluginRandomSeed(self::SECRET);

        // "1|23" and "12|3" would collide without a separator the numbers cannot contain.
        self::assertNotSame($seeds->seedFor('qa_item', 1, 23, 4), $seeds->seedFor('qa_item', 12, 3, 4));
        self::assertNotSame($seeds->seedFor('qa_item', 1, 2, 34), $seeds->seedFor('qa_item', 1, 23, 4));
    }

    /**
     * @return iterable<string, array{string, int, int, int}>
     */
    public static function unusableInputs(): iterable
    {
        yield 'an empty type' => ['', 5, 12, 1];
        yield 'a type with capitals' => ['QA_ITEM', 5, 12, 1];
        yield 'a type with a colon' => ['qa:item', 5, 12, 1];
        yield 'an item below 1' => ['qa_item', 0, 12, 1];
        yield 'a guest' => ['qa_item', 5, 0, 1];
        yield 'a negative participant' => ['qa_item', 5, -1, 1];
        yield 'an attempt below 1' => ['qa_item', 5, 12, 0];
    }

    #[DataProvider('unusableInputs')]
    public function testUnusableInputsAreAProgrammingError(string $type, int $item, int $user, int $attempt): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new PluginRandomSeed(self::SECRET))->seedFor($type, $item, $user, $attempt);
    }

    public function testAnInstanceWithoutASecretCannotDeriveASeed(): void
    {
        $this->expectException(\LogicException::class);

        new PluginRandomSeed('');
    }
}
