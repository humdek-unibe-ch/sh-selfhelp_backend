<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * How many times a block of a randomized action was picked (C5, F337): one row per action and block key (C17).
 * Even presentation reads these rows; they are changed under the row lock of the action's sequence
 * ({@see \App\Service\Action\ActionRandomizer}), so two triggers never lose a count. No person is in
 * a count, so erasing a participant leaves the rows as they are (C20); test users never touch them (C11).
 */
#[ORM\Entity]
#[ORM\Table(name: 'action_randomization_counts')]
#[ORM\Index(name: 'idx_action_randomization_counts_id_actions', columns: ['id_actions'])]
#[ORM\UniqueConstraint(name: 'uq_action_randomization_counts_id_actions_block_key', columns: ['id_actions', 'block_key'])]
class ActionRandomizationCount
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Action::class)]
    #[ORM\JoinColumn(name: 'id_actions', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Action $action;

    /** The key of the block (C17), never its position. */
    #[ORM\Column(name: 'block_key', type: 'string', length: 32)]
    private string $blockKey = '';

    #[ORM\Column(name: 'picked_count', type: 'integer', options: ['default' => 0])]
    private int $count = 0;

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

    public function getBlockKey(): string
    {
        return $this->blockKey;
    }

    public function setBlockKey(string $blockKey): self
    {
        $this->blockKey = $blockKey;

        return $this;
    }

    public function getCount(): int
    {
        return $this->count;
    }

    public function setCount(int $count): self
    {
        $this->count = $count;

        return $this;
    }
}
