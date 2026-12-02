<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What one revision did to one part of one item, or (for a checkpoint or a snapshot) what that part held afterwards.
 *
 * A change names the part by its stable `path` (a field key for a record) and keeps the label it had
 * then, so a value can still be understood after the field is renamed or removed. `id_languages` is
 * set for translated parts and NULL for parts without a language. `before` / `after` point at
 * immutable values. An empty text, a removed part and a part that never existed are three different
 * things: an empty text is a value with no content, a removal has no `after`, and a part that never
 * existed has no row at all.
 *
 * The values are not deleted while a change names them (`RESTRICT`): history is erased by scope, changes first.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revision_changes')]
#[ORM\Index(name: 'idx_revision_changes_id_revisions', columns: ['id_revisions'])]
#[ORM\Index(name: 'idx_revision_changes_id_languages', columns: ['id_languages'])]
#[ORM\Index(name: 'idx_revision_changes_id_before_values', columns: ['id_before_values'])]
#[ORM\Index(name: 'idx_revision_changes_id_after_values', columns: ['id_after_values'])]
class RevisionChange
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Revision::class)]
    #[ORM\JoinColumn(name: 'id_revisions', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Revision $revision = null;

    /** Stable path of the part (the field key, `section_<input id>` for a core form). */
    #[ORM\Column(name: 'path', type: Types::STRING, length: 255)]
    private string $path = '';

    /** The human label of the part when the change was made. */
    #[ORM\Column(name: 'label', type: Types::STRING, length: 255, nullable: true)]
    private ?string $label = null;

    /** The language of a translated part; NULL for a part without one. Removed together with the language, like its cells. */
    #[ORM\ManyToOne(targetEntity: Language::class)]
    #[ORM\JoinColumn(name: 'id_languages', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Language $language = null;

    /** True for a checkpoint or snapshot entry: the state after the revision, not a change. */
    #[ORM\Column(name: 'is_snapshot', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isSnapshot = false;

    #[ORM\ManyToOne(targetEntity: RevisionValue::class)]
    #[ORM\JoinColumn(name: 'id_before_values', referencedColumnName: 'id', nullable: true)]
    private ?RevisionValue $beforeValue = null;

    /** NULL means the part is absent after the revision (removed). */
    #[ORM\ManyToOne(targetEntity: RevisionValue::class)]
    #[ORM\JoinColumn(name: 'id_after_values', referencedColumnName: 'id', nullable: true)]
    private ?RevisionValue $afterValue = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRevision(): ?Revision
    {
        return $this->revision;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getLanguage(): ?Language
    {
        return $this->language;
    }

    public function isSnapshot(): bool
    {
        return $this->isSnapshot;
    }

    public function getBeforeValue(): ?RevisionValue
    {
        return $this->beforeValue;
    }

    public function getAfterValue(): ?RevisionValue
    {
        return $this->afterValue;
    }
}
