<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TextRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One stored text of the text store: the content of one key of one owner in one real language.
 *
 * The owner is named by kind and id (`section` + the section id, `page` + the page id, `global`, `system`,
 * `asset`, ...). The kind is a lookup of the group `textOwnerKinds` (D263), with a foreign key and no cascade; the
 * owner id has no foreign key, the same pattern as `role_data_access.id_resource_types`: an owner kind lives in
 * another table, or in none (`system`, `global`). Only {@see \App\Service\Text\TextStore} writes this table.
 *
 * `text_key` is ASCII and compared byte for byte (`ascii_bin`), so the keys `options.A` and `options.a` are two
 * keys. A text a person reads belongs to a real language; a value that is the same in every language is a property
 * (`section_properties`, `page_properties`), not a text.
 */
#[ORM\Entity(repositoryClass: TextRepository::class)]
#[ORM\Table(name: 'texts')]
#[ORM\UniqueConstraint(name: 'uq_texts_owner_key_language', columns: ['id_text_owner_kinds', 'owner_id', 'text_key', 'id_languages'])]
#[ORM\Index(name: 'idx_texts_owner', columns: ['id_text_owner_kinds', 'owner_id'])]
#[ORM\Index(name: 'idx_texts_id_languages', columns: ['id_languages'])]
class Text
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: Types::BIGINT, options: ['unsigned' => true])]
    private ?int $id = null;

    /** Lookup group `textOwnerKinds`. */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_text_owner_kinds', referencedColumnName: 'id', nullable: false)]
    private ?Lookup $ownerKind = null;

    #[ORM\Column(name: 'owner_id', type: Types::BIGINT, options: ['unsigned' => true])]
    private int $ownerId = 0;

    #[ORM\Column(name: 'text_key', type: Types::STRING, length: 191, options: ['charset' => 'ascii', 'collation' => 'ascii_bin'])]
    private string $key = '';

    #[ORM\ManyToOne(targetEntity: Language::class)]
    #[ORM\JoinColumn(name: 'id_languages', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private ?Language $language = null;

    #[ORM\Column(name: 'content', type: Types::TEXT, length: 16777215)]
    private string $content = '';

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwnerKind(): string
    {
        return $this->ownerKind?->getLookupCode() ?? '';
    }

    public function setOwnerKind(Lookup $ownerKind): static
    {
        $this->ownerKind = $ownerKind;

        return $this;
    }

    public function getOwnerId(): int
    {
        return $this->ownerId;
    }

    public function setOwnerId(int $ownerId): static
    {
        $this->ownerId = $ownerId;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function setKey(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getLanguage(): ?Language
    {
        return $this->language;
    }

    public function setLanguage(?Language $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
// ENTITY RULE
