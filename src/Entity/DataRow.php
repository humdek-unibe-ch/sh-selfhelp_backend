<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: \App\Repository\DataRowRepository::class)]
#[ORM\Table(name: 'data_rows')]
#[ORM\Index(name: 'idx_data_rows_id_deleted_by_users', columns: ['id_deleted_by_users'])]
#[ORM\Index(name: 'idx_data_rows_id_excluded_by_users', columns: ['id_excluded_by_users'])]
#[ORM\Index(name: 'idx_data_rows_id_data_tables', columns: ['id_data_tables'])]
#[ORM\Index(name: 'idx_data_rows_id_users', columns: ['id_users'])]
// Ordered and owner-scoped pages and counts of the data query engine: the index order is
// `ORDER BY timestamp DESC, id DESC` and the deleted marker (`deleted_at`, contract C3) is in the
// index, so the "not deleted" condition is answered from the index (see the migration).
#[ORM\Index(name: 'idx_data_rows_table_timestamp', columns: ['id_data_tables', 'timestamp', 'id', 'deleted_at'])]
#[ORM\Index(name: 'idx_data_rows_table_user_timestamp', columns: ['id_data_tables', 'id_users', 'timestamp', 'id', 'deleted_at'])]
#[ORM\UniqueConstraint(name: 'uq_data_rows_public_id', columns: ['public_id'])]
class DataRow
{
    /** `deleted_at` and `id_deleted_by_users`: the deleted marker of a record (contract C3, F23). */
    use DeletedMarkerTrait;

    #[ORM\ManyToOne(targetEntity: DataTable::class, inversedBy: 'dataRows', cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'id_data_tables', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?DataTable $dataTable = null;

    /**
     * @var \Doctrine\Common\Collections\Collection<int, DataCell>
     */
    #[ORM\OneToMany(mappedBy: 'dataRow', targetEntity: DataCell::class, cascade: ['persist', 'remove'])]
    private \Doctrine\Common\Collections\Collection $dataCells;

    public function __construct(\DateTimeImmutable $now, string $publicId)
    {
        $this->dataCells = new \Doctrine\Common\Collections\ArrayCollection();
        $this->timestamp = $now;
        $this->publicId = $publicId;
    }
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;


    #[ORM\Column(name: 'timestamp', type: 'datetime_immutable')]
    private \DateTimeImmutable $timestamp;

    #[ORM\Column(name: 'public_id', type: 'string', length: 36, unique: true, options: ['fixed' => true])]
    private string $publicId;

    /** The owner; NULL for an anonymous submission. A user is removed only after UserDataCleanerService removed their rows (rule 2.11). */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $owner = null;

    #[ORM\Column(name: 'id_action_trigger_types', type: 'integer', nullable: true)]
    private ?int $idActionTriggerTypes = null;

    /**
     * Version of the record: 1 when created, +1 for every persisted change. It is
     * advanced only by `DataRevisionService`, with one atomic statement inside the
     * write transaction, so two saves of the same version can never both succeed.
     */
    #[ORM\Column(name: 'version', type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    /**
     * The content the latest write that named one was made for (contract C19):
     * `page:<id>@v<n>`, `page:<id>@draft` or `res:<type>:<id>@v<n>`. NULL means
     * "unknown": records written before the reference existed, and records only
     * jobs or imports wrote. A write without a reference never clears it.
     */
    #[ORM\Column(name: 'content_ref', type: 'string', length: 191, nullable: true)]
    private ?string $contentRef = null;

    /**
     * The page version at submit (contract C15): the version the write was validated against,
     * `page:<id>@v<n>` or `page:<id>@draft`. For a core form it equals `content_ref`. NULL means
     * "unknown": jobs, imports and admin edits name no page. Like `content_ref`, the row keeps the
     * newest one any write named; a write without one never clears it.
     */
    #[ORM\Column(name: 'page_ref', type: 'string', length: 191, nullable: true)]
    private ?string $pageRef = null;

    /**
     * The push this record was saved after (`job:<job id>`, F421). NULL when no write named a prompt.
     * The row keeps the newest prompt any write named; a write without one never clears it.
     */
    #[ORM\Column(name: 'prompt_ref', type: 'string', length: 191, nullable: true)]
    private ?string $promptRef = null;

    /**
     * When an analyst excluded the record from analysis (contract C12), UTC; NULL: included. An analysis mark only:
     * the record stays visible to its owner and on pages, and the data browser marks it. Set and cleared by
     * `DataRevisionService` through the `exclude` / `include` routes, each with a record revision.
     */
    #[ORM\Column(name: 'excluded_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $excludedAt = null;

    /** Why the record was excluded (required with the exclusion), cleared when it is included again. */
    #[ORM\Column(name: 'excluded_reason', type: 'text', nullable: true)]
    private ?string $excludedReason = null;

    /** Who excluded the record; NULL when nobody is known or that user is gone (the exclusion stays). */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_excluded_by_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $excludedBy = null;

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getId(): ?int
    {
        return $this->id;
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

    /**
     * @return \Doctrine\Common\Collections\Collection<int, DataCell>
     */
    public function getDataCells(): \Doctrine\Common\Collections\Collection
    {
        return $this->dataCells;
    }
    public function addDataCell(DataCell $dataCell): self
    {
        if (!$this->dataCells->contains($dataCell)) {
            $this->dataCells[] = $dataCell;
            $dataCell->setDataRow($this);
        }
        return $this;
    }
    public function removeDataCell(DataCell $dataCell): self
    {
        if ($this->dataCells->removeElement($dataCell)) {
            if ($dataCell->getDataRow() === $this) {
                $dataCell->setDataRow(null);
            }
        }
        return $this;
    }

    public function getTimestamp(): \DateTimeImmutable
    {
        return $this->timestamp;
    }

    public function setTimestamp(\DateTimeInterface $timestamp): static
    {
        // Ensure UTC storage
        $this->timestamp = $timestamp instanceof \DateTimeImmutable
            ? ($timestamp->getTimezone()->getName() === 'UTC' ? $timestamp : $timestamp->setTimezone(new \DateTimeZone('UTC')))
            : \DateTimeImmutable::createFromMutable(
                $timestamp->getTimezone()->getName() === 'UTC'
                    ? $timestamp
                    : $timestamp->setTimezone(new \DateTimeZone('UTC'))
            );

        return $this;
    }

    public function getIdUsers(): ?int
    {
        return $this->owner?->getId();
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Keep the in-memory copy in step after the database version was advanced
     * by `DataRevisionService` (the statement, not this setter, is what counts).
     */
    public function setVersion(int $version): static
    {
        $this->version = $version;

        return $this;
    }

    public function getContentRef(): ?string
    {
        return $this->contentRef;
    }

    public function setContentRef(?string $contentRef): static
    {
        $this->contentRef = $contentRef;

        return $this;
    }

    public function getPageRef(): ?string
    {
        return $this->pageRef;
    }

    public function setPageRef(?string $pageRef): static
    {
        $this->pageRef = $pageRef;

        return $this;
    }

    public function getPromptRef(): ?string
    {
        return $this->promptRef;
    }

    public function setPromptRef(?string $promptRef): static
    {
        $this->promptRef = $promptRef;

        return $this;
    }

    public function getExcludedAt(): ?\DateTimeImmutable
    {
        return $this->excludedAt;
    }

    public function getExcludedReason(): ?string
    {
        return $this->excludedReason;
    }

    public function getExcludedBy(): ?User
    {
        return $this->excludedBy;
    }

    public function isExcluded(): bool
    {
        return $this->excludedAt !== null;
    }

    /** Keep the in-memory copy in step after `DataRevisionService` wrote the exclusion with a statement. */
    public function markExcluded(string $reason, ?User $by, \DateTimeImmutable $at): static
    {
        $this->excludedAt = $at;
        $this->excludedReason = $reason;
        $this->excludedBy = $by;

        return $this;
    }

    public function markIncluded(): static
    {
        $this->excludedAt = null;
        $this->excludedReason = null;
        $this->excludedBy = null;

        return $this;
    }

    public function getIdActionTriggerTypes(): ?int
    {
        return $this->idActionTriggerTypes;
    }

    public function setIdActionTriggerTypes(?int $idActionTriggerTypes): static
    {
        $this->idActionTriggerTypes = $idActionTriggerTypes;

        return $this;
    }
}
// ENTITY RULE
