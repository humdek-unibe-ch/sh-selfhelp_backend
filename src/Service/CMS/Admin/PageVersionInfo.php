<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

/**
 * One published version of a page, as the admin API shows it: the header of its `page` revision in the journal.
 *
 * The version id and the version number are the same number: the revision's version in the page's journal
 * (`page:<id>@v<n>`, contract C19). The numbers are not gapless: the journal also numbers the unpublish of a page.
 */
final readonly class PageVersionInfo
{
    /**
     * @param array{id: int, name: string|null}|null $createdBy
     * @param array<string, mixed>|null $metadata what the publisher added (change summary, tags)
     */
    public function __construct(
        public int $pageId,
        public int $version,
        public ?string $name,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $publishedAt,
        public ?array $createdBy,
        public ?array $metadata,
    ) {
    }

    /** The version id of the admin API: the number of the revision. */
    public function id(): int
    {
        return $this->version;
    }

    public function isPublished(): bool
    {
        return $this->publishedAt !== null;
    }

    /**
     * @param array<string, mixed> $header a header of {@see \App\Service\Revision\RevisionJournal::header()}
     * @param array<string, mixed>|null $metadata
     */
    public static function fromHeader(int $pageId, array $header, ?array $metadata): self
    {
        $actor = $header['actor'] ?? null;
        $createdBy = null;
        if (is_array($actor) && is_int($actor['id'] ?? null)) {
            $createdBy = ['id' => $actor['id'], 'name' => is_string($actor['name'] ?? null) ? $actor['name'] : null];
        }

        return new self(
            $pageId,
            is_int($header['version'] ?? null) ? $header['version'] : 0,
            is_string($header['label'] ?? null) ? $header['label'] : null,
            self::date($header['created_at'] ?? null) ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            self::date($header['published_at'] ?? null),
            $createdBy,
            $metadata,
        );
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
