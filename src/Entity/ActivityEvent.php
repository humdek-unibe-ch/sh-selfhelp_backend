<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ActivityEventRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One page view or click a tracked participant reported (D321). The unique
 * key on `(id_users, client_event_id)` makes a retry of the same event safe.
 */
#[ORM\Entity(repositoryClass: ActivityEventRepository::class)]
#[ORM\Table(name: 'activity_events')]
#[ORM\UniqueConstraint(name: 'uq_activity_events_client', columns: ['id_users', 'client_event_id'])]
#[ORM\Index(name: 'idx_activity_events_user_time', columns: ['id_users', 'started_at'])]
#[ORM\Index(name: 'idx_activity_events_page_time', columns: ['id_pages', 'started_at'])]
class ActivityEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'bigint')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'client_event_id', type: 'string', length: 36, options: ['fixed' => true])]
    private string $clientEventId;

    #[ORM\Column(name: 'session_id', type: 'string', length: 36, options: ['fixed' => true])]
    private string $sessionId;

    /** `page_view` or `click`. */
    #[ORM\Column(name: 'kind', type: 'string', length: 16)]
    private string $kind;

    /** `web` or `mobile`, from `X-Client-Type`. */
    #[ORM\Column(name: 'client_type', type: 'string', length: 16)]
    private string $clientType;

    #[ORM\Column(name: 'client_version', type: 'string', length: 32, nullable: true)]
    private ?string $clientVersion;

    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(name: 'id_pages', referencedColumnName: 'id', nullable: false)]
    private Page $page;

    #[ORM\Column(name: 'page_ref', type: 'string', length: 191)]
    private string $pageRef;

    #[ORM\Column(name: 'id_sections', type: 'integer', nullable: true)]
    private ?int $sectionId;

    #[ORM\Column(name: 'started_at', type: 'datetime_immutable', columnDefinition: 'DATETIME(3) NOT NULL')]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'ended_at', type: 'datetime_immutable', nullable: true, columnDefinition: 'DATETIME(3) DEFAULT NULL')]
    private ?\DateTimeImmutable $endedAt;

    #[ORM\Column(name: 'visible_ms', type: 'integer', nullable: true)]
    private ?int $visibleMs;

    #[ORM\Column(name: 'is_test', type: 'boolean')]
    private bool $isTest;

    #[ORM\Column(name: 'id_scheduled_jobs', type: 'integer', nullable: true)]
    private ?int $jobId;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        User $user,
        string $clientEventId,
        string $sessionId,
        string $kind,
        string $clientType,
        ?string $clientVersion,
        Page $page,
        string $pageRef,
        ?int $sectionId,
        \DateTimeImmutable $startedAt,
        ?\DateTimeImmutable $endedAt,
        ?int $visibleMs,
        bool $isTest,
        ?int $jobId,
        \DateTimeImmutable $now,
    ) {
        $this->user = $user;
        $this->clientEventId = $clientEventId;
        $this->sessionId = $sessionId;
        $this->kind = $kind;
        $this->clientType = $clientType;
        $this->clientVersion = $clientVersion;
        $this->page = $page;
        $this->pageRef = $pageRef;
        $this->sectionId = $sectionId;
        $this->startedAt = $startedAt;
        $this->endedAt = $endedAt;
        $this->visibleMs = $visibleMs;
        $this->isTest = $isTest;
        $this->jobId = $jobId;
        $this->createdAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getClientEventId(): string
    {
        return $this->clientEventId;
    }

    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getClientType(): string
    {
        return $this->clientType;
    }

    public function getClientVersion(): ?string
    {
        return $this->clientVersion;
    }

    public function getPage(): Page
    {
        return $this->page;
    }

    public function getPageRef(): string
    {
        return $this->pageRef;
    }

    public function getSectionId(): ?int
    {
        return $this->sectionId;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function getVisibleMs(): ?int
    {
        return $this->visibleMs;
    }

    public function isTest(): bool
    {
        return $this->isTest;
    }

    public function getJobId(): ?int
    {
        return $this->jobId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
// ENTITY RULE
