<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

/**
 * A system text a service puts into a response's `data` (a field error's `message`). The response layer
 * ({@see \App\Service\Core\ApiResponseFormatter}) replaces it by its text in the caller's language.
 */
final class MessageText implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $params scalars, or a system text ({@see self})
     */
    public function __construct(
        public readonly string $key,
        public readonly array $params = [],
    ) {
    }

    /**
     * Outside a response (a log line), the key stands for the text.
     */
    public function jsonSerialize(): string
    {
        return $this->key;
    }
}
