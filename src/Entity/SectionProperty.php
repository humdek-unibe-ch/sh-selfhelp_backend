<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SectionPropertyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One property of a section: the value of a field with `translatable = false` (a size, a switch, a JSON
 * configuration, and the five section settings `condition`, `data_config`, `css`, `css_mobile`, `debug`).
 *
 * A property has no language: it is the same for every visitor. A value that a person reads in a language is a
 * text in `texts`. Clearing a property deletes its row.
 */
#[ORM\Entity(repositoryClass: SectionPropertyRepository::class)]
#[ORM\Table(name: 'section_properties')]
#[ORM\Index(name: 'idx_section_properties_id_fields', columns: ['id_fields'])]
class SectionProperty
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Section::class)]
    #[ORM\JoinColumn(name: 'id_sections', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Section $section = null;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Field::class)]
    #[ORM\JoinColumn(name: 'id_fields', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Field $field = null;

    #[ORM\Column(name: 'content', type: Types::TEXT, length: 16777215)]
    private string $content = '';

    public function getSection(): ?Section
    {
        return $this->section;
    }

    public function setSection(?Section $section): static
    {
        $this->section = $section;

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
