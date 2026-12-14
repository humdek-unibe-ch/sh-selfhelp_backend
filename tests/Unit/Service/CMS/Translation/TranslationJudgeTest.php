<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation;

use App\Service\CMS\Translation\TranslationJudge;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;
use PHPUnit\Framework\TestCase;

/**
 * Contract C5: the verdict on one text of a save is pure. It is `unchanged` for a repeated request, then the first of
 * the conflicts (source, target, record version) in that order, else nothing: the text may be written.
 */
final class TranslationJudgeTest extends TestCase
{
    private const SOURCE = 1;
    private const TARGET = 2;

    /**
     * @param array<int, string> $values
     */
    private function row(array $values, string $kind = TranslationKind::PAGE, ?int $version = null): TranslationUnitRow
    {
        return new TranslationUnitRow(
            TranslationUnitId::text(TranslationKind::PAGE, 1, 'title'),
            $kind,
            1,
            'Item',
            'Context',
            TranslationUnitRow::FORMAT_TEXT,
            $values,
            true,
            true,
            null,
            $version,
        );
    }

    private function write(TranslationUnitRow $row, string $value, ?string $sourceSeen, ?string $targetSeen, ?int $version = null): TranslationWrite
    {
        $parsed = TranslationUnitId::parse($row->unitId);
        self::assertNotNull($parsed);

        return new TranslationWrite(
            $parsed,
            $value,
            TranslationUnitRow::hashOf($sourceSeen),
            TranslationUnitRow::hashOf($targetSeen),
            $version,
            $row,
        );
    }

    private function verdict(TranslationUnitRow $row, TranslationWrite $write): ?string
    {
        return TranslationJudge::verdict($row, $write, self::SOURCE, self::TARGET);
    }

    public function testATextTheTargetAlreadyHoldsIsUnchanged(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo', self::TARGET => 'Hello']);

        self::assertSame(TranslationJudge::UNCHANGED, $this->verdict($row, $this->write($row, 'Hello', 'Hallo', 'Hello')));
        self::assertSame(
            TranslationJudge::UNCHANGED,
            $this->verdict($row, $this->write($row, 'Hello', 'old source', 'old target')),
            'A repeated request is unchanged even when the person saw something else: it is idempotent.',
        );
    }

    public function testAnEmptyValueForAMissingTargetIsUnchanged(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo']);
        self::assertSame(TranslationJudge::UNCHANGED, $this->verdict($row, $this->write($row, '', 'Hallo', null)));

        $emptyStored = $this->row([self::SOURCE => 'Hallo', self::TARGET => '']);
        self::assertSame(TranslationJudge::UNCHANGED, $this->verdict($emptyStored, $this->write($emptyStored, '', 'Hallo', null)));
    }

    public function testAChangedSourceIsRefusedBeforeAChangedTarget(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo Welt', self::TARGET => 'Hello']);

        self::assertSame(
            TranslationRefusal::SOURCE_CHANGED,
            $this->verdict($row, $this->write($row, 'Hello world', 'Hallo', 'Hi')),
            'The source and the target both changed since the person looked: the source is the first reason.',
        );
        self::assertSame(TranslationRefusal::SOURCE_CHANGED, $this->verdict($row, $this->write($row, 'Hello world', null, 'Hello')));
    }

    public function testAChangedTargetIsRefused(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo', self::TARGET => 'Hello']);

        self::assertSame(TranslationRefusal::TARGET_CHANGED, $this->verdict($row, $this->write($row, 'Hello world', 'Hallo', 'Hi')));
        self::assertSame(TranslationRefusal::TARGET_CHANGED, $this->verdict($row, $this->write($row, 'Hello world', 'Hallo', null)));
    }

    public function testAMissingTargetSeenAsMissingMayBeWritten(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo']);

        self::assertNull($this->verdict($row, $this->write($row, 'Hello', 'Hallo', null)));
    }

    public function testAnEmptyRichTextCountsAsMissingForTheHashes(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo', self::TARGET => '<p></p>'], TranslationKind::PAGE);

        self::assertNull(
            $this->verdict($row, $this->write($row, 'Hello', 'Hallo', null)),
            'An empty rich text is missing: the person saw no target, and the stored one is empty.',
        );
    }

    public function testARecordNeedsTheVersionThePersonSaw(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo'], TranslationKind::RECORD, 4);

        self::assertNull($this->verdict($row, $this->write($row, 'Hello', 'Hallo', null, 4)));
        self::assertSame(TranslationRefusal::STALE_VERSION, $this->verdict($row, $this->write($row, 'Hello', 'Hallo', null, 3)));
        self::assertSame(TranslationRefusal::STALE_VERSION, $this->verdict($row, $this->write($row, 'Hello', 'Hallo', null, null)), 'A record save without a version is stale by definition.');
    }

    public function testOtherKindsIgnoreTheVersion(): void
    {
        $row = $this->row([self::SOURCE => 'Hallo'], TranslationKind::ACTION);

        self::assertNull($this->verdict($row, $this->write($row, 'Hello', 'Hallo', null, null)));
        self::assertNull($this->verdict($row, $this->write($row, 'Hello', 'Hallo', null, 99)));
    }
}
