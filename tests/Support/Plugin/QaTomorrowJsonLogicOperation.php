<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Plugin;

use App\Plugin\Logic\JsonLogicOperationInterface;

/**
 * Test double of {@see JsonLogicOperationInterface}: `qa.tomorrow` answers `2027-03-02`.
 */
final class QaTomorrowJsonLogicOperation implements JsonLogicOperationInterface
{
    public const NAME = 'qa.tomorrow';

    public function name(): string
    {
        return self::NAME;
    }

    public function apply(array $args): mixed
    {
        return '2027-03-02';
    }
}
