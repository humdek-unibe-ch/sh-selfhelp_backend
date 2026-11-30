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
 * Something about the planning or sending of jobs that a person must look at (C13): a planning job that gave up,
 * a delivery that failed or whose outcome is unknown, a condition that raised an error, a resumed action with
 * overdue jobs, a record date that is missing or invalid.
 *
 * There is one open item per cause: `open_key` holds a text naming the cause while the item is open and is NULL
 * once it is resolved, and its unique index lets the database refuse a second open item for the same cause, even
 * under two writers. A repeated observation updates the open item. An item closes by itself when its cause is
 * gone (`resolution` `auto`) or by hand with a note (`handled`).
 *
 * The `detail` holds codes, ids and counts only: never a recipient address or a rendered text, so the row carries
 * no personal data beyond the subject (`id_users`), whose erasure deletes it (C20).
 */
#[ORM\Entity]
#[ORM\Table(name: 'attention_items')]
#[ORM\Index(name: 'idx_attention_items_kind', columns: ['kind'])]
#[ORM\Index(name: 'idx_attention_items_id_actions', columns: ['id_actions'])]
#[ORM\Index(name: 'idx_attention_items_id_users', columns: ['id_users'])]
#[ORM\Index(name: 'idx_attention_items_id_scheduled_jobs', columns: ['id_scheduled_jobs'])]
#[ORM\Index(name: 'idx_attention_items_id_resolved_by_users', columns: ['id_resolved_by_users'])]
#[ORM\Index(name: 'idx_attention_items_resolved_at', columns: ['resolved_at'])]
#[ORM\UniqueConstraint(name: 'uq_attention_items_open_key', columns: ['open_key'])]
class AttentionItem
{
    public const KIND_PLANNING_FAILED = 'planning_failed';
    public const KIND_DELIVERY_FAILED = 'delivery_failed';
    public const KIND_DELIVERY_UNKNOWN = 'delivery_unknown';
    public const KIND_CONDITION_ERROR = 'condition_error';
    public const KIND_PAUSED_OVERDUE = 'paused_overdue';
    public const KIND_MISSING_RECORD_DATE = 'missing_record_date';

    public const KINDS = [
        self::KIND_PLANNING_FAILED,
        self::KIND_DELIVERY_FAILED,
        self::KIND_DELIVERY_UNKNOWN,
        self::KIND_CONDITION_ERROR,
        self::KIND_PAUSED_OVERDUE,
        self::KIND_MISSING_RECORD_DATE,
    ];

    public const RESOLUTION_AUTO = 'auto';
    public const RESOLUTION_HANDLED = 'handled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'kind', type: 'string', length: 32)]
    private string $kind = '';

    /** The action version involved (`action:<id>@v<n>`), when there is one. */
    #[ORM\Column(name: 'action_ref', type: 'string', length: 191, nullable: true)]
    private ?string $actionRef = null;

    /** The action involved, for the list to be filtered by the actions the caller may view. */
    #[ORM\ManyToOne(targetEntity: Action::class)]
    #[ORM\JoinColumn(name: 'id_actions', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Action $action = null;

    #[ORM\Column(name: 'record_ref', type: 'string', length: 191, nullable: true)]
    private ?string $recordRef = null;

    /** The person the item is about. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: ScheduledJob::class)]
    #[ORM\JoinColumn(name: 'id_scheduled_jobs', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?ScheduledJob $scheduledJob = null;

    /**
     * Codes, ids and counts that say what happened.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'detail', type: Types::JSON)]
    private array $detail = [];

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** Names the cause while the item is open; NULL when resolved (so a new cause may open a new item). */
    #[ORM\Column(name: 'open_key', type: 'string', length: 191, nullable: true)]
    private ?string $openKey = null;

    #[ORM\Column(name: 'resolved_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_resolved_by_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $resolvedBy = null;

    /** `auto` or `handled`. */
    #[ORM\Column(name: 'resolution', type: 'string', length: 8, nullable: true)]
    private ?string $resolution = null;

    #[ORM\Column(name: 'note', type: 'text', nullable: true)]
    private ?string $note = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): self
    {
        $this->kind = $kind;

        return $this;
    }

    public function getActionRef(): ?string
    {
        return $this->actionRef;
    }

    public function setActionRef(?string $actionRef): self
    {
        $this->actionRef = $actionRef;

        return $this;
    }

    public function getAction(): ?Action
    {
        return $this->action;
    }

    public function setAction(?Action $action): self
    {
        $this->action = $action;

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

    public function getScheduledJob(): ?ScheduledJob
    {
        return $this->scheduledJob;
    }

    public function setScheduledJob(?ScheduledJob $scheduledJob): self
    {
        $this->scheduledJob = $scheduledJob;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getDetail(): array
    {
        return $this->detail;
    }

    /** @param array<string, mixed> $detail */
    public function setDetail(array $detail): self
    {
        $this->detail = $detail;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getOpenKey(): ?string
    {
        return $this->openKey;
    }

    public function setOpenKey(?string $openKey): self
    {
        $this->openKey = $openKey;

        return $this;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function setResolvedAt(?\DateTimeImmutable $resolvedAt): self
    {
        $this->resolvedAt = $resolvedAt;

        return $this;
    }

    public function getResolvedBy(): ?User
    {
        return $this->resolvedBy;
    }

    public function setResolvedBy(?User $resolvedBy): self
    {
        $this->resolvedBy = $resolvedBy;

        return $this;
    }

    public function getResolution(): ?string
    {
        return $this->resolution;
    }

    public function setResolution(?string $resolution): self
    {
        $this->resolution = $resolution;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): self
    {
        $this->note = $note;

        return $this;
    }

    public function isOpen(): bool
    {
        return $this->resolvedAt === null;
    }
}
