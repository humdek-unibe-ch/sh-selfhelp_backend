<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\LockableRevisionKindAdapter;
use App\Service\Revision\RevisionPart;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the kinds that keep their state in ordinary rows share: reading through the connection (the live rows are
 * the truth, never the journal) and turning values into stable parts. A part value is always text: a scalar as it is,
 * a list as sorted JSON, so the same state always produces the same bytes and the journal can reuse the stored value.
 */
abstract class SqlKindAdapter implements LockableRevisionKindAdapter
{
    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function fileMarker(): ?string
    {
        return null;
    }

    public function fileKeysIn(string $content): array
    {
        return [];
    }

    protected function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * @param array<string, RevisionPart> $state
     */
    protected function put(array &$state, string $path, ?string $label, string $value, ?int $languageId = null): void
    {
        $part = new RevisionPart($path, $label, $languageId, $value);
        $state[$part->identity()] = $part;
    }

    /** A list or map as the one JSON text every writer of the same state produces. */
    protected function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    protected function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    protected function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
