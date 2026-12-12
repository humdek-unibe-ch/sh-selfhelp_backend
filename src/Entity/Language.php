<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;

use App\Repository\LanguageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A real language of the platform. Every row of `languages` is a language a person can read, write or choose: there
 * is no "all languages" row. A value that is the same in every language is a property or a cell without a language.
 * A language is never removed, only marked deleted (D267): its texts, answers and history stay.
 */
#[ORM\Entity(repositoryClass: LanguageRepository::class)]
#[ORM\Table(name: 'languages')]
#[ORM\Index(name: 'idx_languages_id_deleted_by_users', columns: ['id_deleted_by_users'])]
#[ORM\UniqueConstraint(name: 'uq_languages_locale_live', columns: ['locale_live'])]
class Language
{
    use DeletedMarkerTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'locale', type: 'string', length: 5)]
    private string $locale = '';

    /**
     * The locale while the language is live, NULL while it is marked deleted: a database-generated column (never
     * written by the ORM) that carries the unique key, so a locale is unique among live languages only (contract C3).
     */
    #[ORM\Column(name: 'locale_live', type: Types::STRING, length: 5, nullable: true, insertable: false, updatable: false)]
    private ?string $localeLive = null;

    #[ORM\Column(name: 'language', type: 'string', length: 100)]
    private string $language = '';

    #[ORM\Column(name: 'csv_separator', type: 'string', length: 1)]
    private string $csvSeparator = ',';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(string $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function getCsvSeparator(): ?string
    {
        return $this->csvSeparator;
    }

    public function setCsvSeparator(string $csvSeparator): static
    {
        $this->csvSeparator = $csvSeparator;

        return $this;
    }
}
// ENTITY RULE
