<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * One trigger, as the planner receives it (contract C16): what happened, to whom, with which record, and the actions
 * that matched at that moment, each pinned to the version it had then.
 *
 * The same object is stored as the config of the `action_plan` job (`toConfig()`) and read back by the runner
 * (`fromConfig()`), so a retry plans from exactly what the first attempt had.
 */
final readonly class ActionPlanRequest
{
    /**
     * @param list<array{action_ref: string, paused: bool}> $pins the matching actions and their versions at the event
     * @param array<string, mixed> $context what the trigger adds (`group_id`, `period_key`, the clock of a test user)
     */
    public function __construct(
        public string $trigger,
        public ?int $tableId,
        public ?string $recordRef,
        public ?int $recordId,
        public ?int $subjectUserId,
        public array $pins,
        public array $context = [],
        public string $transactionBy = 'by_system',
        public int $attempt = 1,
    ) {
    }

    /**
     * @return array<string, mixed> the `config` of the planning job
     */
    public function toConfig(): array
    {
        return [
            'trigger' => $this->trigger,
            'table_id' => $this->tableId,
            'record_ref' => $this->recordRef,
            'record_id' => $this->recordId,
            'user_id' => $this->subjectUserId,
            'actions' => $this->pins,
            'context' => $this->context,
            'transaction_by' => $this->transactionBy,
            'attempts' => $this->attempt,
        ];
    }

    /**
     * @param array<string, mixed> $config the `config` of a planning job
     */
    public static function fromConfig(array $config): self
    {
        $pins = [];
        $stored = $config['actions'] ?? null;
        if (is_array($stored)) {
            foreach ($stored as $pin) {
                if (is_array($pin) && is_string($pin['action_ref'] ?? null)) {
                    $pins[] = ['action_ref' => $pin['action_ref'], 'paused' => ($pin['paused'] ?? false) === true];
                }
            }
        }
        $context = $config['context'] ?? null;

        return new self(
            is_string($config['trigger'] ?? null) ? $config['trigger'] : '',
            is_numeric($config['table_id'] ?? null) ? (int) $config['table_id'] : null,
            is_string($config['record_ref'] ?? null) ? $config['record_ref'] : null,
            is_numeric($config['record_id'] ?? null) ? (int) $config['record_id'] : null,
            is_numeric($config['user_id'] ?? null) ? (int) $config['user_id'] : null,
            $pins,
            is_array($context) ? self::stringKeys($context) : [],
            is_string($config['transaction_by'] ?? null) ? $config['transaction_by'] : 'by_system',
            is_numeric($config['attempts'] ?? null) ? max(1, (int) $config['attempts']) : 1,
        );
    }

    /**
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private static function stringKeys(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
