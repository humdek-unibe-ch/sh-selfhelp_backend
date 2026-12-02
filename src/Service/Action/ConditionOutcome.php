<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * The answer of {@see ActionConditionEvaluatorService::evaluate()}: whether the condition holds, whether it could not be
 * evaluated at all (`error` is the reason; `passed` is then false and callers treat it as an error, not as "not met"),
 * and the values of the variables the expression read (`inputs`, contract C5).
 */
final readonly class ConditionOutcome
{
    /**
     * @param array<string, mixed> $inputs
     */
    public function __construct(
        public bool $passed,
        public ?string $error,
        public array $inputs,
    ) {
    }

    public static function ok(): self
    {
        return new self(true, null, []);
    }

    /**
     * @param array<string, mixed> $inputs
     */
    public static function failed(string $error, array $inputs = []): self
    {
        return new self(false, $error, $inputs);
    }

    public function isError(): bool
    {
        return $this->error !== null;
    }
}
