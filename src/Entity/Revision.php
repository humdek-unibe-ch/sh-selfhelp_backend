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
 * One event in the history of one versioned item: the header of the revision journal (contract C2).
 *
 * Every kind of item shares this table (`id_revision_kinds` + `item_id`; the kind is a lookup of the group
 * `revisionKinds`, D263). A header says who (actor, the administrator behind an impersonated session, the
 * owner of the item), through which door, what happened, and with which software wrote it
 * (`writer`: `core@<version>` or `plugin:<id>@<semver>`). What changed is in {@see RevisionChange}; the
 * values are in {@see RevisionValue}.
 *
 * There is no foreign key to the versioned item: items are never removed, and erasing a person's
 * data removes the history by `scope_key` (for example `record:12`). A header exists only for a
 * change that was really persisted; `version` is the item's version after the event and is unique
 * per item, so two writers can never both create the same version. Rows are written by
 * `RevisionJournal` in the same database transaction as the change they describe; live reads never
 * read this table.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revisions')]
#[ORM\UniqueConstraint(name: 'uq_revisions_kind_item_version', columns: ['id_revision_kinds', 'item_id', 'version'])]
#[ORM\Index(name: 'idx_revisions_kind_item_created_at', columns: ['id_revision_kinds', 'item_id', 'created_at'])]
#[ORM\Index(name: 'idx_revisions_id_owner_users_created_at', columns: ['id_owner_users', 'created_at'])]
#[ORM\Index(name: 'idx_revisions_scope_key', columns: ['scope_key'])]
#[ORM\Index(name: 'idx_revisions_id_users', columns: ['id_users'])]
#[ORM\Index(name: 'idx_revisions_id_impersonating_users', columns: ['id_impersonating_users'])]
#[ORM\Index(name: 'idx_revisions_id_owner_users', columns: ['id_owner_users'])]
#[ORM\Index(name: 'idx_revisions_id_sources', columns: ['id_sources'])]
#[ORM\Index(name: 'idx_revisions_id_operations', columns: ['id_operations'])]
#[ORM\Index(name: 'idx_revisions_id_transactions', columns: ['id_transactions'])]
#[ORM\Index(name: 'idx_revisions_id_scheduled_jobs', columns: ['id_scheduled_jobs'])]
class Revision
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: Types::BIGINT)]
    private ?int $id = null;

    /** Lookup group `revisionKinds`: the kind of item (`record`, `page`, `res:<type>`, ...; D263). */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_revision_kinds', referencedColumnName: 'id', nullable: false)]
    private ?Lookup $kind = null;

    #[ORM\Column(name: 'item_id', type: Types::BIGINT)]
    private ?int $itemId = null;

    /** The item's version after this event (1 = created). */
    #[ORM\Column(name: 'version', type: Types::INTEGER)]
    private int $version = 1;

    /** What erasing a person's data removes together (`record:12`, `user:7`, `page:3`). */
    #[ORM\Column(name: 'scope_key', type: Types::STRING, length: 191)]
    private string $scopeKey = '';

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** The effective actor. Detached (NULL) when that user is removed; the content stays. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    /** The administrator behind an impersonated session, when there was one. Independent of `actor_kind`. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_impersonating_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $impersonatingUser = null;

    /** `user`, `visitor`, `system`, `job` or `on_behalf` ({@see \App\Service\Revision\ActorKind}). */
    #[ORM\Column(name: 'actor_kind', type: Types::STRING, length: 16)]
    private string $actorKind = 'system';

    /** The person the item belongs to (the owner of a record); detached when that user is removed. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_owner_users', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $ownerUser = null;

    /** Lookup group `dataRevisionSources`: the door the change came through. */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_sources', referencedColumnName: 'id', nullable: false)]
    private ?Lookup $source = null;

    /** Lookup group `dataRevisionOperations`: what happened to the item. */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_operations', referencedColumnName: 'id', nullable: false)]
    private ?Lookup $operation = null;

    /** The audit event of the same write (`transactions`); NULL when that audit row is gone. */
    #[ORM\ManyToOne(targetEntity: Transaction::class)]
    #[ORM\JoinColumn(name: 'id_transactions', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Transaction $transaction = null;

    /** The scheduled job whose run wrote this revision; NULL for every other writer (F286). */
    #[ORM\ManyToOne(targetEntity: ScheduledJob::class)]
    #[ORM\JoinColumn(name: 'id_scheduled_jobs', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?ScheduledJob $scheduledJob = null;

    /** The software that wrote it: `core@<selfhelp.cms_version>` or `plugin:<id>@<semver>` (F289). */
    #[ORM\Column(name: 'writer', type: Types::STRING, length: 191)]
    private string $writer = '';

    /**
     * The content this write was made for (contract C19): `page:<id>@v<n>`, `page:<id>@draft` or
     * `res:<type>:<id>@v<n>`. NULL: the write named none (a job, an import).
     */
    #[ORM\Column(name: 'content_ref', type: Types::STRING, length: 191, nullable: true)]
    private ?string $contentRef = null;

    /** The page version at submit (contract C15): `page:<id>@v<n>` or `page:<id>@draft`; NULL when no page was named. */
    #[ORM\Column(name: 'page_ref', type: Types::STRING, length: 191, nullable: true)]
    private ?string $pageRef = null;

    /** The actor-owner's `membership:<user>@v<n>` at write time (records only); NULL until memberships are journalled. */
    #[ORM\Column(name: 'membership_ref', type: Types::STRING, length: 191, nullable: true)]
    private ?string $membershipRef = null;

    /** The seed a plugin drew for this write (contract C14). */
    #[ORM\Column(name: 'random_seed', type: Types::STRING, length: 191, nullable: true)]
    private ?string $randomSeed = null;

    /** For a restore: the version whose content was applied as a new revision. */
    #[ORM\Column(name: 'restored_from_version', type: Types::INTEGER, nullable: true)]
    private ?int $restoredFromVersion = null;

    /** A checkpoint also stores the full state after it, so reconstruction can start here. */
    #[ORM\Column(name: 'is_checkpoint', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isCheckpoint = false;

    /** A name for the version (a page version's label); NULL for records. */
    #[ORM\Column(name: 'label', type: Types::STRING, length: 255, nullable: true)]
    private ?string $label = null;

    /** When the version went live (pages); NULL for records. */
    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    /** A version "deleted" in the UI is hidden, never removed. */
    #[ORM\Column(name: 'hidden_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $hiddenAt = null;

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
        return $this->kind?->getLookupCode() ?? '';
    }

    public function setKind(Lookup $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function getItemId(): ?int
    {
        return $this->itemId;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getImpersonatingUser(): ?User
    {
        return $this->impersonatingUser;
    }

    public function getActorKind(): string
    {
        return $this->actorKind;
    }

    public function getOwnerUser(): ?User
    {
        return $this->ownerUser;
    }

    public function getSource(): ?Lookup
    {
        return $this->source;
    }

    public function getOperation(): ?Lookup
    {
        return $this->operation;
    }

    public function getTransaction(): ?Transaction
    {
        return $this->transaction;
    }

    public function getScheduledJob(): ?ScheduledJob
    {
        return $this->scheduledJob;
    }

    public function getWriter(): string
    {
        return $this->writer;
    }

    public function getContentRef(): ?string
    {
        return $this->contentRef;
    }

    public function getPageRef(): ?string
    {
        return $this->pageRef;
    }

    public function getMembershipRef(): ?string
    {
        return $this->membershipRef;
    }

    public function getRandomSeed(): ?string
    {
        return $this->randomSeed;
    }

    public function getRestoredFromVersion(): ?int
    {
        return $this->restoredFromVersion;
    }

    public function isCheckpoint(): bool
    {
        return $this->isCheckpoint;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getHiddenAt(): ?\DateTimeImmutable
    {
        return $this->hiddenAt;
    }
}
