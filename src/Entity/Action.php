<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An action: what runs when a trigger happens (a record of a table is saved, a user joins or leaves a group,
 * registers, stays away, or a time of day comes).
 *
 * `id_data_tables` and `id_action_trigger_types` are RESTRICT (F284, F341): removing a table or a trigger
 * type never deletes its actions, and through them the jobs they planned, as a side effect. Whoever removes
 * them on purpose (a plugin purge) deletes the actions explicitly, after their jobs
 * ({@see \App\Service\Core\ScheduledJobEraser}). Deleting an action is a deleted marker (contract C3): it
 * plans nothing while marked and can be restored.
 *
 * `id_data_tables` is only set for the record triggers (`started`, `updated`, `finished`, `deleted`); the other
 * triggers carry what they need in `trigger_config` (C5). Every version of the action is a revision of the
 * journal (kind `action`, C2): jobs and trigger logs name the version they were planned from.
 *
 * `random_seed` is made once when the action is created and never changes (C9): the draws of its randomized
 * blocks come from it. `paused_at` set: the action plans nothing (C5).
 */
#[ORM\Entity]
#[ORM\Table(name: 'actions')]
#[ORM\Index(name: 'idx_actions_id_deleted_by_users', columns: ['id_deleted_by_users'])]
#[ORM\Index(name: 'idx_actions_id_action_trigger_types', columns: ['id_action_trigger_types'])]
#[ORM\Index(name: 'idx_actions_id_data_tables', columns: ['id_data_tables'])]
class Action
{
    use DeletedMarkerTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'name', type: 'string', length: 200)]
    private string $name = '';

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_action_trigger_types', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private ?Lookup $actionTriggerType = null; // ENTITY RULE

    #[ORM\Column(name: 'config', type: 'text', nullable: true)]
    private ?string $config = null;

    #[ORM\ManyToOne(targetEntity: DataTable::class)]
    #[ORM\JoinColumn(name: 'id_data_tables', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?DataTable $dataTable = null; // ENTITY RULE

    /**
     * What a non-record trigger needs: `group_ids`, `inactive_days`, `time` (C5). Null for the record triggers.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'trigger_config', type: Types::JSON, nullable: true)]
    private ?array $triggerConfig = null;

    /** 32 hex characters, made when the action is created and never edited (C9). Null only for a row older than the seed. */
    #[ORM\Column(name: 'random_seed', type: 'string', length: 32, nullable: true)]
    private ?string $randomSeed = null;

    /** When the action was paused (UTC); NULL: not paused. A paused action plans nothing (C5). */
    #[ORM\Column(name: 'paused_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $pausedAt = null;

    public function __construct()
    {
        $this->randomSeed = bin2hex(random_bytes(16));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getActionTriggerType(): ?Lookup
    {
        return $this->actionTriggerType;
    }

    public function setActionTriggerType(?Lookup $actionTriggerType): static
    {
        $this->actionTriggerType = $actionTriggerType;
        return $this;
    }
    // ENTITY RULE

    public function getConfig(): ?string
    {
        return $this->config;
    }

    public function setConfig(?string $config): static
    {
        $this->config = $config;

        return $this;
    }

    public function getDataTable(): ?DataTable
    {
        return $this->dataTable;
    }

    public function setDataTable(?DataTable $dataTable): static
    {
        $this->dataTable = $dataTable;
        return $this;
    }
    // ENTITY RULE

    /** @return array<string, mixed>|null */
    public function getTriggerConfig(): ?array
    {
        return $this->triggerConfig;
    }

    /** @param array<string, mixed>|null $triggerConfig */
    public function setTriggerConfig(?array $triggerConfig): static
    {
        $this->triggerConfig = $triggerConfig;

        return $this;
    }

    public function getRandomSeed(): ?string
    {
        return $this->randomSeed;
    }

    /** Only for a row that has no seed yet, and for tests that need two actions to draw alike; an edit never calls it. */
    public function setRandomSeed(string $randomSeed): static
    {
        $this->randomSeed = $randomSeed;

        return $this;
    }

    public function getPausedAt(): ?\DateTimeImmutable
    {
        return $this->pausedAt;
    }

    public function isPaused(): bool
    {
        return $this->pausedAt !== null;
    }

    public function setPausedAt(?\DateTimeImmutable $pausedAt): static
    {
        $this->pausedAt = $pausedAt;

        return $this;
    }
}
// ENTITY RULE
