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
 * One immutable value in the revision journal (contract C2).
 *
 * The same exact text is stored once per scope (`scope_key`, for example `record:12`), however many
 * revisions refer to it ({@see RevisionChange}). The digest only finds a candidate; reuse is confirmed
 * by comparing the stored bytes, so a collision can never serve wrong content: the index on
 * (`scope_key`, `content_hash`) is deliberately not unique, a colliding value is stored beside the other.
 * Values are never shared between scopes, so erasing a scope erases every value that belongs to it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revision_values')]
#[ORM\Index(name: 'idx_revision_values_scope_key_content_hash', columns: ['scope_key', 'content_hash'])]
class RevisionValue
{
    /** Version of the encoding of `content` (1 = the text exactly as stored, UTF-8). */
    public const ENCODING_VERSION = 1;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\Column(name: 'scope_key', type: Types::STRING, length: 191)]
    private string $scopeKey = '';

    #[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
    private string $contentHash = '';

    #[ORM\Column(name: 'byte_length', type: Types::INTEGER)]
    private int $byteLength = 0;

    #[ORM\Column(name: 'encoding_version', type: Types::SMALLINT, options: ['default' => 1])]
    private int $encodingVersion = self::ENCODING_VERSION;

    #[ORM\Column(name: 'content', type: Types::TEXT)]
    private string $content = '';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function getByteLength(): int
    {
        return $this->byteLength;
    }

    public function getEncodingVersion(): int
    {
        return $this->encodingVersion;
    }

    public function getContent(): string
    {
        return $this->content;
    }
}
