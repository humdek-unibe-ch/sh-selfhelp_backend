<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\FirebaseAppRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One Firebase service-account key for one app id of this instance (D315, F695).
 * The key is stored encrypted (`enc:v1:`) and never returned by a route; `key_hint`
 * is the last four characters of the key's `private_key_id`. A live `app_id` is unique
 * in the service, like an asset name (the marked row keeps its `app_id` and can be restored).
 */
#[ORM\Entity(repositoryClass: FirebaseAppRepository::class)]
#[ORM\Table(name: 'firebase_apps')]
#[ORM\Index(name: 'idx_firebase_apps_id_deleted_by_users', columns: ['id_deleted_by_users'])]
class FirebaseApp
{
    use DeletedMarkerTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'app_id', type: 'string', length: 191)]
    private string $appId;

    #[ORM\Column(name: 'label', type: 'string', length: 191)]
    private string $label;

    #[ORM\Column(name: 'project_id', type: 'string', length: 191)]
    private string $projectId;

    /** Encrypted service-account JSON (`enc:v1:`). Never returned by a route. */
    #[ORM\Column(name: 'service_account', type: 'text')]
    private string $serviceAccount;

    /** Last four characters of the key's `private_key_id`. */
    #[ORM\Column(name: 'key_hint', type: 'string', length: 8, nullable: true)]
    private ?string $keyHint = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $appId, string $label, string $projectId, string $serviceAccount, ?string $keyHint, \DateTimeImmutable $now)
    {
        $this->appId = $appId;
        $this->label = $label;
        $this->projectId = $projectId;
        $this->serviceAccount = $serviceAccount;
        $this->keyHint = $keyHint;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAppId(): string
    {
        return $this->appId;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function getProjectId(): string
    {
        return $this->projectId;
    }

    public function setProjectId(string $projectId): self
    {
        $this->projectId = $projectId;

        return $this;
    }

    public function getServiceAccount(): string
    {
        return $this->serviceAccount;
    }

    public function setServiceAccount(string $serviceAccount): self
    {
        $this->serviceAccount = $serviceAccount;

        return $this;
    }

    public function getKeyHint(): ?string
    {
        return $this->keyHint;
    }

    public function setKeyHint(?string $keyHint): self
    {
        $this->keyHint = $keyHint;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(\DateTimeImmutable $now): self
    {
        $this->updatedAt = $now;

        return $this;
    }
}
// ENTITY RULE
