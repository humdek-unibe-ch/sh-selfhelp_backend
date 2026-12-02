<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One row per trigger and action (C5, F291): what happened when an action was asked to plan.
 *
 * The `outcome` says whether anything was planned and why not, block by block, with the values every condition was
 * judged on (`inputs`), so a skip names its reason. `action_ref` is the version the plan was made from (C16).
 *
 * The subject (`id_users`) is the person the trigger is about. When that person is erased the row goes with them
 * (C20: the inputs copy their answers); an erased table strips `record_ref` and `inputs` instead (C4).
 */
#[ORM\Entity]
#[ORM\Table(name: 'action_trigger_logs')]
#[ORM\Index(name: 'idx_action_trigger_logs_id_actions', columns: ['id_actions'])]
#[ORM\Index(name: 'idx_action_trigger_logs_id_users', columns: ['id_users'])]
#[ORM\Index(name: 'idx_action_trigger_logs_record_ref', columns: ['record_ref'])]
#[ORM\Index(name: 'idx_action_trigger_logs_occurred_at', columns: ['occurred_at'])]
#[ORM\Index(name: 'idx_action_trigger_logs_id_scheduled_jobs', columns: ['id_scheduled_jobs'])]
#[ORM\Index(name: 'idx_action_trigger_logs_id_actions_id_users_occurred_at', columns: ['id_actions', 'id_users', 'occurred_at'])]
#[ORM\UniqueConstraint(name: 'uq_action_trigger_logs_id_scheduled_jobs_id_actions', columns: ['id_scheduled_jobs', 'id_actions'])]
class ActionTriggerLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Action::class)]
    #[ORM\JoinColumn(name: 'id_actions', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Action $action;

    /** The version of the action the plan was made from (`action:<id>@v<n>`). */
    #[ORM\Column(name: 'action_ref', type: 'string', length: 191)]
    private string $actionRef = '';

    /** The record version that triggered it; null for the other triggers, and after the record's table was erased. */
    #[ORM\Column(name: 'record_ref', type: 'string', length: 191, nullable: true)]
    private ?string $recordRef = null;

    /** The person the trigger is about. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    /** The trigger type code (`finished`, `group_joined`, ...). */
    #[ORM\Column(name: 'trigger_type', type: 'string', length: 32)]
    private string $trigger = '';

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $occurredAt;

    /**
     * The `TriggerOutcome` of C5: `planned`, an optional `reason` and the `blocks` with their jobs.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'outcome', type: Types::JSON)]
    private array $outcome = [];

    /** The planning job that wrote the row (no FK: the job may be erased with its user and the row stays). */
    #[ORM\Column(name: 'id_scheduled_jobs', type: 'integer', nullable: true)]
    private ?int $planJobId = null;

    public function __construct()
    {
        $this->occurredAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAction(): Action
    {
        return $this->action;
    }

    public function setAction(Action $action): self
    {
        $this->action = $action;

        return $this;
    }

    public function getActionRef(): string
    {
        return $this->actionRef;
    }

    public function setActionRef(string $actionRef): self
    {
        $this->actionRef = $actionRef;

        return $this;
    }

    public function getRecordRef(): ?string
    {
        return $this->recordRef;
    }

    public function setRecordRef(?string $recordRef): self
    {
        $this->recordRef = $recordRef;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function getTrigger(): string
    {
        return $this->trigger;
    }

    public function setTrigger(string $trigger): self
    {
        $this->trigger = $trigger;

        return $this;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function setOccurredAt(\DateTimeImmutable $occurredAt): self
    {
        $this->occurredAt = $occurredAt;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getOutcome(): array
    {
        return $this->outcome;
    }

    /** @param array<string, mixed> $outcome */
    public function setOutcome(array $outcome): self
    {
        $this->outcome = $outcome;

        return $this;
    }

    public function getPlanJobId(): ?int
    {
        return $this->planJobId;
    }

    public function setPlanJobId(?int $planJobId): self
    {
        $this->planJobId = $planJobId;

        return $this;
    }
}
// ENTITY RULE
