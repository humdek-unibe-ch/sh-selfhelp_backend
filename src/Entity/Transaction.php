<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'transactions')]
#[ORM\Index(name: 'idx_transactions_id_transaction_types', columns: ['id_transaction_types'])]
#[ORM\Index(name: 'idx_transactions_id_transaction_by', columns: ['id_transaction_by'])]
#[ORM\Index(name: 'idx_transactions_id_users', columns: ['id_users'])]
#[ORM\Index(name: 'idx_transactions_table_entry', columns: ['table_name', 'id_table_name'])]
class Transaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'transaction_time', type: 'datetime_immutable', options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $transactionTime;

    #[ORM\Column(name: 'id_transaction_types', type: 'integer', nullable: true)]
    private ?int $idTransactionTypes = null;

    #[ORM\Column(name: 'id_transaction_by', type: 'integer', nullable: true)]
    private ?int $idTransactionBy = null;

    #[ORM\Column(name: 'id_users', type: 'integer', nullable: true)]
    private ?int $idUsers = null;

    #[ORM\Column(name: 'table_name', type: 'string', length: 100, nullable: true)]
    private ?string $tableName = null;

    #[ORM\Column(name: 'id_table_name', type: 'integer', nullable: true)]
    private ?int $idTableName = null;

    #[ORM\Column(name: 'transaction_log', type: 'text', nullable: true)]
    private ?string $transactionLog = null;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_transaction_types', referencedColumnName: 'id', onDelete: 'RESTRICT')]
    private ?Lookup $transactionType = null;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_transaction_by', referencedColumnName: 'id', onDelete: 'RESTRICT')]
    private ?Lookup $transactionBy = null;

    // The audit row outlives the person: when the user is deleted the link is
    // cleared (SET NULL) and the row stays. See UserDataCleanerService.
    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'transactions')]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', onDelete: 'SET NULL')]
    private ?User $user = null;

    public function __construct()
    {
        $this->transactionTime = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTransactionTime(): \DateTimeImmutable
    {
        return $this->transactionTime;
    }

    public function setTransactionTime(\DateTimeInterface $transactionTime): static
    {
        // Ensure UTC storage
        $this->transactionTime = $transactionTime instanceof \DateTimeImmutable
            ? ($transactionTime->getTimezone()->getName() === 'UTC' ? $transactionTime : $transactionTime->setTimezone(new \DateTimeZone('UTC')))
            : \DateTimeImmutable::createFromMutable(
                $transactionTime->getTimezone()->getName() === 'UTC'
                    ? $transactionTime
                    : $transactionTime->setTimezone(new \DateTimeZone('UTC'))
            );

        return $this;
    }

    public function getTableName(): ?string
    {
        return $this->tableName;
    }

    public function setTableName(?string $tableName): static
    {
        $this->tableName = $tableName;

        return $this;
    }

    public function getIdTableName(): ?int
    {
        return $this->idTableName;
    }

    public function setIdTableName(?int $idTableName): static
    {
        $this->idTableName = $idTableName;

        return $this;
    }

    public function getTransactionLog(): ?string
    {
        return $this->transactionLog;
    }

    public function setTransactionLog(?string $transactionLog): static
    {
        $this->transactionLog = $transactionLog;

        return $this;
    }

    public function getTransactionType(): ?Lookup
    {
        return $this->transactionType;
    }

    public function setTransactionType(?Lookup $transactionType): static
    {
        $this->transactionType = $transactionType;
        $this->idTransactionTypes = $transactionType?->getId();

        return $this;
    }

    public function getIdTransactionTypes(): ?int
    {
        return $this->idTransactionTypes;
    }

    public function getTransactionBy(): ?Lookup
    {
        return $this->transactionBy;
    }

    public function setTransactionBy(?Lookup $transactionBy): static
    {
        $this->transactionBy = $transactionBy;
        $this->idTransactionBy = $transactionBy?->getId();

        return $this;
    }

    public function getIdTransactionBy(): ?int
    {
        return $this->idTransactionBy;
    }

    public function getIdUsers(): ?int
    {
        return $this->idUsers;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;
        $this->idUsers = $user?->getId();

        return $this;
    }
}
// ENTITY RULE
