<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A section of a page: a name and a style. Everything a person edits on it is a field of its style: a text in
 * `texts` (owner kind `section`), a property in `section_properties`. That includes the five settings every
 * section has (`condition`, `data_config`, `css`, `css_mobile`, `debug`): they are properties of fields that every
 * style carries, not columns of this table.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sections')]
#[ORM\Index(name: 'idx_sections_id_styles', columns: ['id_styles'])]
class Section
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    // Scalar mirror of the id_styles FK (also mapped via the $style
    // association below). Kept because repository DQL projects/filters it
    // by field name (e.g. `s.idStyles`); Doctrine hydrates it and DQL
    // reads it, both invisible to PHPStan — see the documented
    // property.onlyRead ignore in phpstan.dist.neon.
    #[ORM\Column(name: 'id_styles', type: 'integer')]
    private int $idStyles;

    #[ORM\Column(name: 'name', type: 'string', length: 100)]
    private string $name;

    #[ORM\ManyToOne(targetEntity: Style::class)]
    #[ORM\JoinColumn(name: 'id_styles', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Style $style = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getStyle(): ?Style
    {
        return $this->style;
    }

    public function setStyle(?Style $style): static
    {
        $this->style = $style;

        return $this;
    }
}
// ENTITY RULE
