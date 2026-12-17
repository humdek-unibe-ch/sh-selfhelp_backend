<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use DateTimeInterface;

#[ORM\Entity]
#[ORM\Table(name: 'user_2fa_codes')]
#[ORM\Index(name: 'idx_user_2fa_codes_id_users', columns: ['id_users'])]
#[ORM\UniqueConstraint(name: 'uq_user_2fa_codes_challenge', columns: ['challenge'])]
class Users2faCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'code', type: 'string', length: 6)]
    private string $code;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'is_used', type: 'boolean')]
    private bool $isUsed = false;

    #[ORM\Column(name: 'challenge', type: 'string', length: 36, unique: true, options: ['fixed' => true])]
    private string $challenge;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_users', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    public function __construct(\DateTimeImmutable $now, string $challenge)
    {
        $this->createdAt = $now;
        $this->expiresAt = $now->modify('+10 minutes'); // Default 10 minute expiry
        $this->challenge = $challenge;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChallenge(): string
    {
        return $this->challenge;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): static
    {
        // Ensure UTC storage
        $this->createdAt = $createdAt instanceof \DateTimeImmutable
            ? ($createdAt->getTimezone()->getName() === 'UTC' ? $createdAt : $createdAt->setTimezone(new \DateTimeZone('UTC')))
            : \DateTimeImmutable::createFromMutable(
                $createdAt->getTimezone()->getName() === 'UTC'
                    ? $createdAt
                    : $createdAt->setTimezone(new \DateTimeZone('UTC'))
            );

        return $this;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(\DateTimeInterface $expiresAt): static
    {
        // Ensure UTC storage
        $this->expiresAt = $expiresAt instanceof \DateTimeImmutable
            ? ($expiresAt->getTimezone()->getName() === 'UTC' ? $expiresAt : $expiresAt->setTimezone(new \DateTimeZone('UTC')))
            : \DateTimeImmutable::createFromMutable(
                $expiresAt->getTimezone()->getName() === 'UTC'
                    ? $expiresAt
                    : $expiresAt->setTimezone(new \DateTimeZone('UTC'))
            );

        return $this;
    }
    public function isIsUsed(): bool { return $this->isUsed; }

    public function setIsUsed(bool $isUsed): static
    {
        $this->isUsed = $isUsed;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function isUsed(): ?bool
    {
        return $this->isUsed;
    }
}
// ENTITY RULE
