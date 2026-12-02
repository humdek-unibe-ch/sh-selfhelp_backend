<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Where an action's draws stand (C9): one row per action and sequence (`real` or `test`), holding the position of
 * the next draw. A draw takes the row lock, reads the position, uses it and moves it on, so two triggers at the
 * same moment never share a position. Draw *n* is a function of the action's seed, the sequence and *n* alone.
 */
#[ORM\Entity]
#[ORM\Table(name: 'action_random_sequences')]
#[ORM\Index(name: 'idx_action_random_sequences_id_actions', columns: ['id_actions'])]
#[ORM\UniqueConstraint(name: 'uq_action_random_sequences_id_actions_sequence', columns: ['id_actions', 'sequence'])]
class ActionRandomSequence
{
    public const REAL = 'real';
    public const TEST = 'test';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Action::class)]
    #[ORM\JoinColumn(name: 'id_actions', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Action $action;

    #[ORM\Column(name: 'sequence', type: 'string', length: 8)]
    private string $sequence = self::REAL;

    /** The position of the next draw. */
    #[ORM\Column(name: 'position', type: 'integer', options: ['default' => 0])]
    private int $position = 0;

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

    public function getSequence(): string
    {
        return $this->sequence;
    }

    public function setSequence(string $sequence): self
    {
        $this->sequence = $sequence;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }
}
