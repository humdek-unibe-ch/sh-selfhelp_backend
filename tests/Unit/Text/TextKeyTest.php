<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Text;

use App\Exception\ServiceException;
use App\Service\Text\TextKey;
use App\Tests\Support\NarrowsJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The key encoder of the text store against the cases both suites share (P1-A6): `tests/fixtures/text-store/key-encoding.json`
 * is also read by `@selfhelp/shared` (`src/texts/textKey.test.ts`), so the PHP and the TypeScript encoder cannot drift.
 */
final class TextKeyTest extends TestCase
{
    use NarrowsJson;

    public const FIXTURE = '/fixtures/text-store/key-encoding.json';

    /**
     * @return array<string, mixed>
     */
    private static function fixture(): array
    {
        $path = dirname(__DIR__, 2) . self::FIXTURE;
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return self::asArray($decoded);
    }

    /**
     * @param string $section a list of the fixture
     *
     * @return iterable<string, array<string, mixed>>
     */
    private static function cases(string $section): iterable
    {
        $rows = self::fixture()[$section] ?? null;
        self::assertIsArray($rows);
        self::assertNotSame([], $rows);
        foreach ($rows as $row) {
            self::assertIsArray($row);
            yield self::coerceString($row['name']) => ['case' => self::asArray($row)];
        }
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function segments(): iterable
    {
        yield from self::cases('segments');
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function items(): iterable
    {
        yield from self::cases('items');
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function parsedItems(): iterable
    {
        yield from self::cases('parsedItems');
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function limits(): iterable
    {
        yield from self::cases('limit');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('segments')]
    public function testASegmentIsEncodedAsTheFixtureSays(array $case): void
    {
        self::assertSame($case['expected'], TextKey::segment(self::coerceString($case['input'])));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('items')]
    public function testTheKeyOfAnItemIsBuiltAsTheFixtureSays(array $case): void
    {
        $member = $case['member'] ?? null;

        self::assertSame(
            $case['expected'],
            TextKey::item(self::coerceString($case['property']), self::coerceString($case['itemId']), is_string($member) ? $member : null),
        );
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('parsedItems')]
    public function testAnItemKeyIsReadBackAsTheFixtureSays(array $case): void
    {
        self::assertSame($case['expected'], TextKey::parseItem(self::coerceString($case['key'])));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('limits')]
    public function testTheLimitOf191BytesIsAppliedAfterTheEncoding(array $case): void
    {
        $member = $case['member'] ?? null;
        $key = TextKey::item(self::coerceString($case['property']), self::coerceString($case['itemId']), is_string($member) ? $member : null);

        if ($case['fits'] === true) {
            TextKey::assertValid($key);
            self::assertLessThanOrEqual(TextKey::MAX_BYTES, strlen($key));

            return;
        }

        self::assertGreaterThan(TextKey::MAX_BYTES, strlen($key));
        try {
            TextKey::assertValid($key);
            self::fail('A key of ' . strlen($key) . ' bytes was accepted.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(TextKey::TOO_LONG, $e->getData()['code'] ?? null);
        }
    }

    public function testTheFixtureNamesTheSameLimitAsTheColumn(): void
    {
        self::assertSame(TextKey::MAX_BYTES, self::fixture()['maxKeyBytes'] ?? null);
    }

    /** What the parser reads is what the builder wrote: every item case round-trips. */
    public function testEveryItemKeyOfTheFixtureParsesBackToItsParts(): void
    {
        foreach (self::cases('items') as $name => $row) {
            $case = self::asArray($row['case']);
            $member = $case['member'] ?? null;
            $parsed = TextKey::parseItem(self::coerceString($case['expected']));

            self::assertSame(
                ['property' => $case['property'], 'itemId' => $case['itemId'], 'member' => is_string($member) ? $member : null],
                $parsed,
                $name,
            );
        }
    }
}
