<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PagePropertyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One property of a page: the value of a page field with `translatable = false` (the modal switch and size, the
 * search visibility, a setting of a settings page).
 *
 * A property has no language. A value that a person reads in a language (the title, the description) is a text in
 * `texts`. Clearing a property deletes its row.
 */
#[ORM\Entity(repositoryClass: PagePropertyRepository::class)]
#[ORM\Table(name: 'page_properties')]
#[ORM\Index(name: 'idx_page_properties_id_fields', columns: ['id_fields'])]
class PageProperty
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(name: 'id_pages', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Page $page = null;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Field::class)]
    #[ORM\JoinColumn(name: 'id_fields', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Field $field = null;

    #[ORM\Column(name: 'content', type: Types::TEXT, length: 16777215)]
    private string $content = '';

    public function getPage(): ?Page
    {
        return $this->page;
    }

    public function setPage(?Page $page): static
    {
        $this->page = $page;

        return $this;
    }

    public function getField(): ?Field
    {
        return $this->field;
    }

    public function setField(?Field $field): static
    {
        $this->field = $field;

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
}
// ENTITY RULE
