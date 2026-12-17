<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Core;

use App\Service\Core\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * Public ids are random UUID v4 values (D313).
 */
final class PublicIdTest extends TestCase
{
    public function testGenerateIsAValidV4(): void
    {
        $id = PublicId::generate();

        self::assertTrue(PublicId::isValid($id));
        self::assertSame(1, preg_match('/^' . PublicId::PATTERN . '$/', $id));
    }

    public function testIsValidRefusesAnInteger(): void
    {
        self::assertFalse(PublicId::isValid('12'));
    }

    public function testTwoIdsDiffer(): void
    {
        self::assertNotSame(PublicId::generate(), PublicId::generate());
    }
}
