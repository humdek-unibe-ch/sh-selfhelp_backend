<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Service\Revision\ActorKind;
use App\Service\Revision\Kind\PageRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes the system pages through the journal (F140).
 *
 * The system pages (page type kind `system`: home, login, impressum, ...) are created and changed by migrations, which
 * write the draft only. Visitors read the live copy of a published page, so after a migration run:
 *  - a system page that was never published is published now, so a fresh install serves a published page with a
 *    `page:<id>@v1` reference like every other page;
 *  - a system page whose live copy was written by the platform itself (the revision's actor is `system`) and that no
 *    longer matches its draft is published again, so a content migration reaches the visitors;
 *  - a system page an editor published is left alone: its live copy is the editor's decision. It is listed in the
 *    result (`left`), and the caller tells the operator.
 *
 * Every publication is a normal `page` revision with its live copy in one transaction ({@see PageVersionService}); it
 * names the platform as its actor. A page that fails is logged and does not stop the others.
 */
final class SystemPagePublisher
{
    public const LABEL_INITIAL = 'System page';
    public const LABEL_UPDATED = 'System page updated by a migration';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageVersionService $versions,
        private readonly RevisionJournal $journal,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{published: list<string>, updated: list<string>, left: list<string>, failed: list<string>} page keywords by outcome
     */
    public function publishPending(): array
    {
        $result = ['published' => [], 'updated' => [], 'left' => [], 'failed' => []];

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT p.id, p.keyword, p.published_version
             FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.kind = \'system\'
             WHERE p.deleted_at IS NULL
             ORDER BY p.id',
        );
        foreach ($rows as $row) {
            $pageId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $keyword = is_string($row['keyword'] ?? null) ? $row['keyword'] : (string) $pageId;
            $publishedVersion = is_numeric($row['published_version'] ?? null) ? (int) $row['published_version'] : null;
            if ($pageId < 1) {
                continue;
            }

            try {
                if ($publishedVersion === null) {
                    $this->versions->publishAsSystem($pageId, self::LABEL_INITIAL);
                    $result['published'][] = $keyword;
                } elseif ($this->versions->hasUnpublishedChanges($pageId)) {
                    if ($this->wasPublishedByThePlatform($pageId, $publishedVersion)) {
                        $this->versions->publishAsSystem($pageId, self::LABEL_UPDATED);
                        $result['updated'][] = $keyword;
                    } else {
                        $result['left'][] = $keyword;
                    }
                }
            } catch (\Throwable $e) {
                $result['failed'][] = $keyword;
                $this->logger->error('A system page could not be published after the migrations.', [
                    'page' => $keyword,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    private function wasPublishedByThePlatform(int $pageId, int $version): bool
    {
        try {
            $header = $this->journal->header(PageRevisionAdapter::KIND, $pageId, $version);
        } catch (\Throwable) {
            // The version the copy came from is gone from the journal: it is not ours to replace.
            return false;
        }

        return ($header['actor_kind'] ?? null) === ActorKind::System->value;
    }
}
