<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\CMS\Admin\PageSnapshotBuilder;
use App\Service\CMS\Admin\PageSnapshotParts;
use App\Service\Revision\RevisionKindAdapter;

/**
 * The `page` kind of the revision journal (contract C2): the published versions of a page. A revision holds the
 * whole snapshot of the page at publish (settings, every section with every language, what it was bound to), cut
 * into parts by {@see PageSnapshotParts} so the values the journal already holds are not stored again. The live copy
 * that visitors are served is `pages.published_json`; the journal is only read for history (rule 5.6b).
 */
final class PageRevisionAdapter implements RevisionKindAdapter
{
    public const KIND = 'page';

    public function __construct(private readonly PageSnapshotBuilder $snapshots)
    {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'page:' . $itemId;
    }

    /**
     * The page's draft as it is now, cut into parts.
     *
     * @return array<string, \App\Service\Revision\RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        return PageSnapshotParts::split($this->snapshots->build($itemId));
    }

    public function fileMarker(): ?string
    {
        return null;
    }

    /**
     * @return list<string>
     */
    public function fileKeysIn(string $content): array
    {
        return [];
    }
}
