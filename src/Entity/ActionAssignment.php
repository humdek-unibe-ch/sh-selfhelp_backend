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
 * The blocks a participant was drawn for in a randomized action (C5, C9, C17): the first draw is kept and reused
 * while the action's `randomization_mode` is `sticky`; `per_trigger` draws again and stores nothing.
 *
 * Besides the picked block keys it stores everything needed to repeat the draw from the seed: the sequence
 * (`real` or `test`), the position in it, the algorithm version, the rules that applied and the counts the
 * even presentation looked at. Erasing the participant deletes the row (C20); a re-run of the draws then shows
 * their position as "erased".
 */
#[ORM\Entity]
#[ORM\Table(name: 'action_assignments')]
#[ORM\Index(name: 'idx_action_assignments_id_actions', columns: ['id_actions'])]
#[ORM\Index(name: 'idx_action_assignments_id_users', columns: ['id_users'])]
#[ORM\UniqueConstraint(name: 'uq_action_assignments_id_actions_id_users', columns: ['id_actions', 'id_users'])]
class ActionAssignment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Action::class)]
    #[ORM\JoinColumn(name: 'id_actions', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Action $action;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /**
     * The keys of the picked blocks (C17).
     *
     * @var list<string>
     */
    #[ORM\Column(name: 'block_keys', type: Types::JSON)]
    private array $blockKeys = [];

    /** `random` or `even_presentation`. */
    #[ORM\Column(name: 'method', type: 'string', length: 24)]
    private string $method = 'random';

    /** How many blocks were picked of the blocks that existed (`random_elements`). */
    #[ORM\Column(name: 'random_elements', type: 'integer', options: ['default' => 1])]
    private int $randomElements = 1;

    /** `real` or `test` (C9, C11). */
    #[ORM\Column(name: 'sequence', type: 'string', length: 8)]
    private string $sequence = 'real';

    /** The position in the sequence the draw used. */
    #[ORM\Column(name: 'position', type: 'integer', nullable: true)]
    private ?int $position = null;

    /**
     * What the draw looked at: the block keys that were candidates and, for even presentation, their counts.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'inputs', type: Types::JSON)]
    private array $inputs = [];

    /** The action version the draw was made under (`action:<id>@v<n>`). */
    #[ORM\Column(name: 'action_ref', type: 'string', length: 191)]
    private string $actionRef = '';

    /** The version of the draw's mapping (`hmac-sha256-v1`). */
    #[ORM\Column(name: 'algorithm', type: 'string', length: 32)]
    private string $algorithm = '';

    #[ORM\Column(name: 'assigned_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $assignedAt;

    public function __construct()
    {
        $this->assignedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): self
    {
        $this->user = $user;

        return $this;
    }

    /** @return list<string> */
    public function getBlockKeys(): array
    {
        return $this->blockKeys;
    }

    /** @param list<string> $blockKeys */
    public function setBlockKeys(array $blockKeys): self
    {
        $this->blockKeys = $blockKeys;

        return $this;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function setMethod(string $method): self
    {
        $this->method = $method;

        return $this;
    }

    public function getRandomElements(): int
    {
        return $this->randomElements;
    }

    public function setRandomElements(int $randomElements): self
    {
        $this->randomElements = $randomElements;

        return $this;
    }

    public function getSequence(): string
    {
        return $this->sequence;
    }

    public function setSequence(string $sequence): self
    {
        $this->sequence = $sequence;

        return $this;
    }

    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function setPosition(?int $position): self
    {
        $this->position = $position;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getInputs(): array
    {
        return $this->inputs;
    }

    /** @param array<string, mixed> $inputs */
    public function setInputs(array $inputs): self
    {
        $this->inputs = $inputs;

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

    public function getAlgorithm(): string
    {
        return $this->algorithm;
    }

    public function setAlgorithm(string $algorithm): self
    {
        $this->algorithm = $algorithm;

        return $this;
    }

    public function getAssignedAt(): \DateTimeImmutable
    {
        return $this->assignedAt;
    }

    public function setAssignedAt(\DateTimeImmutable $assignedAt): self
    {
        $this->assignedAt = $assignedAt;

        return $this;
    }
}
