<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * The result of one randomization for one participant and trigger ({@see ActionRandomizer::pick()}).
 */
final readonly class RandomPick
{
    /**
     * @param list<string> $blockKeys the keys of the blocks picked, in the order they were drawn
     * @param array<string, mixed> $inputs what the draw was made from (candidates, counts)
     */
    public function __construct(
        public array $blockKeys,
        public string $method,
        public string $sequence,
        public int $position,
        public string $mode,
        public bool $drawn,
        public array $inputs,
    ) {
    }
}
