<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * A group has a history (contract C2): creating it, changing its settings, changing which pages it may see, marking it
 * deleted and restoring it are each one `group` revision, and `GET /admin/groups/{id}/history` lists them. The journal
 * answers what the group was at a version; the groups themselves stay live rows (the server decides on those).
 */
#[PhpUnitGroup('integration')]
final class GroupRevisionTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';

    public function testEveryChangeOfAGroupIsAVersionAndTheJournalAnswersWhatItWasThen(): void
    {
        $admin = $this->loginAsQaAdmin();
        $journal = $this->service(RevisionJournal::class);

        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups', ['name' => 'qa_group_history', 'description' => 'first'], $admin), 201);
        $groupId = self::coerceInt($created['id'] ?? null);
        self::assertSame(1, $journal->currentVersion(GroupRevisionAdapter::KIND, $groupId), 'The creation is the first version.');

        // A new description is version 2; the same description again is no change.
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/admin/groups/{$groupId}", ['description' => 'second'], $admin));
        self::assertSame(2, $journal->currentVersion(GroupRevisionAdapter::KIND, $groupId));
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/admin/groups/{$groupId}", ['description' => 'second'], $admin));
        self::assertSame(2, $journal->currentVersion(GroupRevisionAdapter::KIND, $groupId), 'An unchanged save is not a change.');

        // The page access of the group is version 3.
        $pageId = $this->createPage($admin, 'qa_group_history_page');
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/admin/groups/{$groupId}/acls", ['acls' => [['page_id' => $pageId, 'acl_select' => true]]], $admin));
        self::assertSame(3, $journal->currentVersion(GroupRevisionAdapter::KIND, $groupId));

        // Marking the group deleted is version 4, restoring it version 5, although no content changes.
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/groups/{$groupId}", null, $admin));
        self::assertSame(4, $journal->currentVersion(GroupRevisionAdapter::KIND, $groupId));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/groups/{$groupId}/restore", null, $admin));
        self::assertSame(5, $journal->currentVersion(GroupRevisionAdapter::KIND, $groupId));

        // The history lists the five versions, newest first, with what each one did.
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/groups/{$groupId}/history", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        self::assertSame(5, $history['total']);
        self::assertSame(5, $history['current_version']);
        $items = array_map(static fn (mixed $item): array => self::asArray($item), self::asList($history['items'] ?? null));
        self::assertSame([5, 4, 3, 2, 1], array_map(static fn (array $item): mixed => $item['version'] ?? null, $items));
        self::assertSame(['restore', 'mark_deleted', 'update', 'update', 'create'], array_map(static fn (array $item): mixed => $item['operation'] ?? null, $items));

        // Each change touched one part of the group.
        self::assertSame(['description'], $this->changedPaths($journal, $groupId, 2));
        self::assertSame(['page_access'], $this->changedPaths($journal, $groupId, 3));

        // What the group was at a version.
        self::assertSame('first', $this->partAt($journal, $groupId, 1, 'description'));
        self::assertSame('second', $this->partAt($journal, $groupId, 2, 'description'));
        self::assertSame([], $this->pageAccessAt($journal, $groupId, 2), 'Version 2: the group sees no page yet.');
        self::assertSame([['page_id' => $pageId, 'acl_select' => 1]], $this->pageAccessAt($journal, $groupId, 3));
        self::assertSame([['page_id' => $pageId, 'acl_select' => 1]], $this->pageAccessAt($journal, $groupId, 5), 'Restoring brings the access back as it was.');
    }

    // -- helpers ----------------------------------------------------------------

    private function createPage(string $token, string $keyword): int
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => 'web',
            'headless' => false,
            'openAccess' => false,
            'url' => '/' . $keyword,
            'parent' => null,
        ], $token), 201);

        return self::coerceInt($this->service(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT id FROM pages WHERE keyword = :keyword', ['keyword' => $keyword]));
    }

    /**
     * @return list<string> the paths a version changed
     */
    private function changedPaths(RevisionJournal $journal, int $groupId, int $version): array
    {
        return array_map(static fn (RevisionChangeRow $row): string => $row->path, $journal->changes(GroupRevisionAdapter::KIND, $groupId, $version));
    }

    private function partAt(RevisionJournal $journal, int $groupId, int $version, string $path): string
    {
        $part = $journal->stateAt(GroupRevisionAdapter::KIND, $groupId, $version)[RevisionPart::identityOf($path, null)] ?? null;
        self::assertInstanceOf(RevisionPart::class, $part, "Version {$version} of the group holds its {$path}.");

        return $part->value;
    }

    /**
     * @return list<array<string, mixed>> the page access list of the group at a version
     */
    private function pageAccessAt(RevisionJournal $journal, int $groupId, int $version): array
    {
        $decoded = json_decode($this->partAt($journal, $groupId, $version, 'page_access'), true, 512, JSON_THROW_ON_ERROR);

        return array_map(static fn (mixed $row): array => self::asArray($row), self::asList($decoded));
    }
}
