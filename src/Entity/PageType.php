<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'page_types')]
#[ORM\UniqueConstraint(name: 'uq_page_types_name', columns: ['name'])]
class PageType
{
    /** Name of the single content page type (was `experiment`). */
    public const CONTENT = 'content';

    /** Name of the single system page type (was `core`). */
    public const SYSTEM = 'system';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 100)]
    private ?string $name = null;

    #[ORM\Column(name: 'kind', type: 'string', length: 20, enumType: PageKind::class)]
    private PageKind $kind = PageKind::Content;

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

    public function getKind(): PageKind
    {
        return $this->kind;
    }

    public function setKind(PageKind $kind): static
    {
        $this->kind = $kind;

        return $this;
    }
}
