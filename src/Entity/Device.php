<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DeviceRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One native Firebase push token of one signed-in user (D315). A person may have
 * several devices; the token is unique, so registering a token another user held
 * moves that row to the caller. A device goes when the user signs out with its
 * token, when Firebase answers UNREGISTERED or 404, and when the user's data is erased.
 */
#[ORM\Entity(repositoryClass: DeviceRepository::class)]
#[ORM\Table(name: 'devices')]
#[ORM\UniqueConstraint(name: 'uq_devices_token', columns: ['token'])]
#[ORM\Index(name: 'idx_devices_user', columns: ['id_users'])]
class Device
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** Bundle id or package name the app reports. */
    #[ORM\Column(name: 'app_id', type: 'string', length: 191)]
    private string $appId;

    /** `ios` or `android`. */
    #[ORM\Column(name: 'platform', type: 'string', length: 16)]
    private string $platform;

    #[ORM\Column(name: 'token', type: 'string', length: 512)]
    private string $token;

    #[ORM\Column(name: 'device_name', type: 'string', length: 191, nullable: true)]
    private ?string $deviceName = null;

    #[ORM\Column(name: 'os_version', type: 'string', length: 64, nullable: true)]
    private ?string $osVersion = null;

    #[ORM\Column(name: 'app_version', type: 'string', length: 32, nullable: true)]
    private ?string $appVersion = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_seen_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $lastSeenAt;

    public function __construct(User $user, string $appId, string $platform, string $token, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->appId = $appId;
        $this->platform = $platform;
        $this->token = $token;
        $this->createdAt = $now;
        $this->lastSeenAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getAppId(): string
    {
        return $this->appId;
    }

    public function setAppId(string $appId): self
    {
        $this->appId = $appId;

        return $this;
    }

    public function getPlatform(): string
    {
        return $this->platform;
    }

    public function setPlatform(string $platform): self
    {
        $this->platform = $platform;

        return $this;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getDeviceName(): ?string
    {
        return $this->deviceName;
    }

    public function setDeviceName(?string $deviceName): self
    {
        $this->deviceName = $deviceName;

        return $this;
    }

    public function getOsVersion(): ?string
    {
        return $this->osVersion;
    }

    public function setOsVersion(?string $osVersion): self
    {
        $this->osVersion = $osVersion;

        return $this;
    }

    public function getAppVersion(): ?string
    {
        return $this->appVersion;
    }

    public function setAppVersion(?string $appVersion): self
    {
        $this->appVersion = $appVersion;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(\DateTimeImmutable $lastSeenAt): self
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }
}
// ENTITY RULE
