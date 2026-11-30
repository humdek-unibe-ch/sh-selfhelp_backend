<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\Entity\Page;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * Who may reach a page has a history (F43, contract C2): creating a page and every change of the groups that may see
 * it is one `page_access` revision of that page, and `GET /admin/pages/{id}/access-history` lists them. Access itself
 * stays live (the rows are what the server decides on); the journal only says how it changed.
 */
#[PhpUnitGroup('integration')]
final class PageAccessRevisionTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    public function testCreatingAPageAndChangingItsGroupsAreRevisionsOfItsAccess(): void
    {
        $admin = $this->loginAsQaAdmin();
        $group = (new GroupFactory($this->em))->createGroup('qa_page_access_group');
        $groupId = (int) $group->getId();

        $created = $this->jsonRequest('POST', self::API . '/admin/pages', [
            'keyword' => 'qa_page_access_history',
            'pageAccessTypeCode' => 'web',
            'headless' => false,
            'openAccess' => false,
            'url' => '/qa_page_access_history',
            'parent' => null,
        ], $admin);
        $this->assertEnvelopeSuccess($created, 201);
        $page = $this->em->getRepository(Page::class)->findOneBy(['keyword' => 'qa_page_access_history']);
        self::assertInstanceOf(Page::class, $page);
        $pageId = (int) $page->getId();

        $journal = $this->service(RevisionJournal::class);
        self::assertSame(1, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId), 'The creation is the first version of the access.');

        // The group may see the page: version 2. The same list again changes nothing: no version.
        $this->putAcls($admin, $groupId, [['page_id' => $pageId, 'acl_select' => true]]);
        self::assertSame(2, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId));
        $this->putAcls($admin, $groupId, [['page_id' => $pageId, 'acl_select' => true]]);
        self::assertSame(2, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId), 'An unchanged list is not a change.');

        // The group loses it again: version 3.
        $this->putAcls($admin, $groupId, []);
        self::assertSame(3, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId));

        // The history lists the three versions, newest first, and the journal answers who could reach the page then.
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/pages/{$pageId}/access-history", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        self::assertSame(3, $history['total']);
        self::assertSame(3, $history['current_version']);
        $items = array_map(static fn (mixed $item): array => is_array($item) ? $item : [], self::asList($history['items'] ?? null));
        self::assertSame([3, 2, 1], array_map(static fn (array $item): mixed => $item['version'] ?? null, $items));
        self::assertSame('create', $items[2]['operation'] ?? null);
        // Each change touched one part of the access: the groups.
        foreach ([3, 2] as $version) {
            $changed = array_map(static fn (RevisionChangeRow $row): string => $row->path, $journal->changes(PageAccessRevisionAdapter::KIND, $pageId, $version));
            self::assertSame(['groups'], $changed, 'Version ' . $version . ' changed the groups only.');
        }
        self::assertSame(1, $items[0]['changed_fields'] ?? null);

        // A new website page is readable by the groups flagged "add to new pages"; the QA group is not one of them.
        $atCreation = $this->groupsAt($journal, $pageId, 1);
        self::assertNotContains($groupId, $atCreation);
        $withGroup = array_merge($atCreation, [$groupId]);
        sort($withGroup);
        self::assertSame($withGroup, $this->groupsAt($journal, $pageId, 2), 'Version 2: the QA group may see the page.');
        self::assertSame($atCreation, $this->groupsAt($journal, $pageId, 3), 'Version 3: it may not any more.');
    }

    public function testChangingARouteOrOpeningThePageIsARevisionOfItsAccessToo(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->jsonRequest('POST', self::API . '/admin/pages', [
            'keyword' => 'qa_page_access_routes',
            'pageAccessTypeCode' => 'web',
            'headless' => false,
            'openAccess' => false,
            'url' => '/qa_page_access_routes',
            'parent' => null,
        ], $admin);
        $this->assertEnvelopeSuccess($created, 201);
        $page = $this->em->getRepository(Page::class)->findOneBy(['keyword' => 'qa_page_access_routes']);
        self::assertInstanceOf(Page::class, $page);
        $pageId = (int) $page->getId();
        $journal = $this->service(RevisionJournal::class);
        self::assertSame(1, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId));

        // A second route: version 2, the routes only.
        $existing = $this->routesOf($pageId);
        self::assertNotEmpty($existing, 'A new page has its canonical route.');
        $extra = ['path_pattern' => '/qa_page_access_routes/extra', 'is_canonical' => false];
        $this->updatePage($admin, $pageId, ['routes' => array_merge($existing, [$extra])]);
        self::assertSame(2, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId));
        self::assertSame(['routes'], $this->changedParts($journal, $pageId, 2));

        // Opening the page to everybody: version 3, the open-access flag only.
        $this->updatePage($admin, $pageId, ['openAccess' => true]);
        self::assertSame(3, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId));
        self::assertSame(['open_access'], $this->changedParts($journal, $pageId, 3));

        // One save that closes the page and drops the extra route is one revision with both parts, not two.
        $this->updatePage($admin, $pageId, ['openAccess' => false, 'routes' => $existing]);
        self::assertSame(4, $journal->currentVersion(PageAccessRevisionAdapter::KIND, $pageId));
        self::assertSame(['open_access', 'routes'], $this->changedParts($journal, $pageId, 4));

        // The journal says which routes the page had at a version.
        self::assertNotContains('/qa_page_access_routes/extra', $this->routePatternsAt($journal, $pageId, 1));
        self::assertContains('/qa_page_access_routes/extra', $this->routePatternsAt($journal, $pageId, 2));
        self::assertNotContains('/qa_page_access_routes/extra', $this->routePatternsAt($journal, $pageId, 4));
    }

    // -- helpers ----------------------------------------------------------------

    /**
     * Save a page the way the page editor does.
     *
     * @param array<string, mixed> $pageData
     */
    private function updatePage(string $token, int $pageId, array $pageData): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/admin/pages/{$pageId}", ['pageData' => $pageData, 'fields' => []], $token));
    }

    /**
     * The routes of the page as the editor sends them back (with their ids, so none is dropped).
     *
     * @return list<array<string, mixed>>
     */
    private function routesOf(int $pageId): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, path_pattern, is_canonical, is_active, priority FROM page_routes WHERE id_pages = :id ORDER BY id',
            ['id' => $pageId],
        );

        return array_map(static fn (array $row): array => [
            'id' => self::coerceInt($row['id']),
            'path_pattern' => is_string($row['path_pattern']) ? $row['path_pattern'] : '',
            'is_canonical' => self::coerceInt($row['is_canonical']) === 1,
            'is_active' => self::coerceInt($row['is_active']) === 1,
            'priority' => self::coerceInt($row['priority']),
        ], $rows);
    }

    /**
     * @return list<string> the parts a version of the page access changed, sorted
     */
    private function changedParts(RevisionJournal $journal, int $pageId, int $version): array
    {
        $paths = array_map(static fn (RevisionChangeRow $row): string => $row->path, $journal->changes(PageAccessRevisionAdapter::KIND, $pageId, $version));
        sort($paths);

        return $paths;
    }

    /**
     * @return list<string> the route patterns the page had at a version
     */
    private function routePatternsAt(RevisionJournal $journal, int $pageId, int $version): array
    {
        $part = $journal->stateAt(PageAccessRevisionAdapter::KIND, $pageId, $version)[RevisionPart::identityOf('routes', null)] ?? null;
        self::assertInstanceOf(RevisionPart::class, $part, 'Every version of the access holds its routes.');
        $patterns = [];
        foreach (self::asList(json_decode($part->value, true, 512, JSON_THROW_ON_ERROR)) as $route) {
            $pattern = self::asArray($route)['path_pattern'] ?? null;
            $patterns[] = is_string($pattern) ? $pattern : '';
        }

        return $patterns;
    }

    /**
     * @param list<array{page_id: int, acl_select: bool}> $acls
     */
    private function putAcls(string $token, int $groupId, array $acls): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/admin/groups/{$groupId}/acls", ['acls' => $acls], $token));
    }

    /**
     * The ids of the groups that could see the page at a version.
     *
     * @return list<int>
     */
    private function groupsAt(RevisionJournal $journal, int $pageId, int $version): array
    {
        $state = $journal->stateAt(PageAccessRevisionAdapter::KIND, $pageId, $version);
        $part = $state[RevisionPart::identityOf('groups', null)] ?? null;
        self::assertInstanceOf(RevisionPart::class, $part, 'Every version of the access holds its groups.');
        $decoded = json_decode((string) $part->value, true, 512, JSON_THROW_ON_ERROR);

        $ids = [];
        foreach (self::asList($decoded) as $row) {
            $ids[] = self::coerceInt(self::asArray($row)['group_id'] ?? null);
        }
        sort($ids);

        return $ids;
    }
}
