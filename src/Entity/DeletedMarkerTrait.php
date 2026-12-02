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
 * The deleted marker (contract C3): `deleted_at` (UTC) and `id_deleted_by_users`.
 *
 * An item with `deleted_at` set is hidden from lists, inactive and restorable; nothing is
 * removed. Used by `actions`, `pages`, `assets`, `assets_folders`, `groups`, `roles`,
 * `data_tables`, `data_cols`, `data_rows` and `cms_apps`. Rows are read through
 * {@see \App\Service\Core\DeletedFilter} and marked or restored through
 * {@see \App\Service\Core\DeletedMarker}, so a reader cannot forget the condition.
 *
 * `id_deleted_by_users` becomes NULL when that user is removed; the item stays deleted.
 */
trait DeletedMarkerTrait
{
    /** When the item was marked deleted (UTC); NULL: live. */
    #[ORM\Column(name: 'deleted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** Who marked it deleted; NULL when nobody is known (a system flow) or that user is gone. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_deleted_by_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $deletedBy = null;

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function getDeletedBy(): ?User
    {
        return $this->deletedBy;
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    /** Mark the item deleted now (UTC) by `$by`; marking an item that is already deleted keeps the first mark. */
    public function markDeleted(?User $by = null, ?\DateTimeImmutable $at = null): static
    {
        if ($this->deletedAt === null) {
            $this->deletedAt = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $this->deletedBy = $by;
        }

        return $this;
    }

    /** Make the item live again. */
    public function restoreFromDeleted(): static
    {
        $this->deletedAt = null;
        $this->deletedBy = null;

        return $this;
    }
}
