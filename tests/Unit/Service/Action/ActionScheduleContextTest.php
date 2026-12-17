<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Action;

use App\Service\Action\ActionScheduleContext;
use PHPUnit\Framework\TestCase;

/**
 * ActionScheduleContext::forTimezone takes the planning time; it never reads the clock.
 */
final class ActionScheduleContextTest extends TestCase
{
    public function testForTimezoneUsesTheGivenNow(): void
    {
        $now = new \DateTimeImmutable('2027-03-01 08:00', new \DateTimeZone('UTC'));

        $context = ActionScheduleContext::forTimezone('Europe/Zurich', $now);

        self::assertSame($now->getTimestamp(), $context->now->getTimestamp());
    }
}
