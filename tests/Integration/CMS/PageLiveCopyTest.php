<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Admin\PageSnapshotParts;
use App\Service\CMS\Admin\PageVersionInfo;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What a visitor sees and can do comes from the live copy of the published page, never from the draft and never from
 * the journal (rules 5.6a and 5.6b).
 *
 * A publish writes a `page` revision and the live copy (`pages.published_json`, `pages.published_version`) in one
 * transaction. Visitors read the copy; the version list, comparison, publish-version, restore and unpublish read the
 * journal. The records a visitor saves carry the version they were saved against (`page:<id>@v<n>`), and that
 * version stays readable when an editor hides it from the list.
 */
#[PhpUnitGroup('integration')]
#[PhpUnitGroup('versioning')]
final class PageLiveCopyTest extends QaWebTestCase
{
    private const SUBMIT = '/cms-api/v1/forms/submit';
    private const PAGES = '/cms-api/v1/pages/by-keyword/';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    /**
     * P2-A13: version 1 holds input A; input B is added to the draft only. The visitor renders version 1, a value for
     * B is refused, a value for A is stored against `page:<id>@v1`, and the public render never reads the journal.
     * Publishing version 2 brings B in; publishing version 1 again takes it out; restoring version 1 into the draft
     * while version 2 is live changes nothing for visitors; unpublishing serves the draft.
     */
    public function testVisitorsGetTheLiveCopyWhateverTheDraftOrTheJournalHolds(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_live_copy', openAccess: false);
        $this->grantSubjects($page);
        $inputA = $this->input($form, 'qa_live_a', 10);
        $v1 = $this->publish($page, 'v1 with A');
        $inputB = $this->input($form, 'qa_live_b', 20);  // the draft only
        $this->pages->invalidatePageScopedCaches();
        $token = $this->loginAsQaUser();

        // The public page is version 1: A is there, B is not.
        $rendered = $this->renderedSectionIds($page, $token);
        self::assertContains($inputA->getId(), $rendered);
        self::assertNotContains($inputB->getId(), $rendered, 'An input only the draft has is not on the public page.');

        // Rule 5.6b: serving the page did not read the journal.
        $queries = $this->queriesOfTheLastRequest();
        self::assertNotEmpty($queries, 'The query log recorded the request.');
        $journalReads = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => preg_match('/\b(revisions|revision_changes|revision_values)\b/i', $sql) === 1,
        ));
        self::assertSame([], $journalReads, 'The public render reads the live copy, not the journal.');

        // A value for B is refused; a value for A is stored against version 1.
        $refused = $this->submit($page, $form, $token, ['qa_live_b' => 'only in the draft']);
        self::assertSame(400, $refused['status'] ?? null);
        self::assertSame('unknown_field', $this->reasonOf($refused));
        self::assertSame(0, $this->recordCount($form), 'The refused value stored nothing.');

        $stored = $this->assertEnvelopeSuccess($this->submit($page, $form, $token, ['qa_live_a' => 'answer A']));
        $publicId = $this->publicRecordId($stored['record_id'] ?? null);
        $recordId = $this->internalRecordId($publicId);
        self::assertSame('page:' . $page->getId() . '@v' . $v1->version, $this->contentRefOf($recordId));

        // Version 2 (with B) is published: B is accepted now.
        $v2 = $this->publish($page, 'v2 with A and B');
        self::assertSame(['A', 'B'], $this->acceptedInputs($page, $form, $token, ['qa_live_a' => 'A', 'qa_live_b' => 'B']));

        // Publishing version 1 again serves it again: B is refused, and the render drops B.
        $this->publishVersion($page, $v1->version);
        $this->pages->invalidatePageScopedCaches();
        self::assertNotContains($inputB->getId(), $this->renderedSectionIds($page, $token));
        self::assertSame(400, $this->submit($page, $form, $token, ['qa_live_b' => 'again refused'])['status'] ?? null);

        // Version 2 is live again; restoring version 1 into the DRAFT leaves visitors where they are.
        $this->publishVersion($page, $v2->version);
        $this->restoreIntoDraft($page, $v1->version);
        $this->pages->invalidatePageScopedCaches();
        self::assertSame($v2->version, $this->liveVersionOf($page), 'A restore writes the draft only.');
        self::assertContains($inputB->getId(), $this->renderedSectionIds($page, $token), 'Visitors stay on version 2.');
        self::assertSame(200, $this->submit($page, $form, $token, ['qa_live_b' => 'still accepted'])['status'] ?? null);

        // Unpublishing serves the draft (now version 1 again) to a visitor who may see the page.
        $this->unpublish($page);
        $this->pages->invalidatePageScopedCaches();
        self::assertNull($this->liveVersionOf($page));
        self::assertNotContains($inputB->getId(), $this->renderedSectionIds($page, $token), 'The draft has no B any more.');
    }

    /**
     * P2-A1: a record keeps the version of the page it was saved against. Hiding that version ("delete") takes it
     * out of the list; the record's reference still resolves.
     */
    public function testAHiddenPageVersionStaysReadableForTheRecordsThatNameIt(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_live_hidden', openAccess: false);
        $this->grantSubjects($page);
        $this->input($form, 'qa_hidden_a', 10);
        $v1 = $this->publish($page, 'first');
        $token = $this->loginAsQaUser();

        $stored = $this->assertEnvelopeSuccess($this->submit($page, $form, $token, ['qa_hidden_a' => 'saved on v1']));
        $publicId = $this->publicRecordId($stored['record_id'] ?? null);
        $recordId = $this->internalRecordId($publicId);
        $v2 = $this->publish($page, 'second');
        self::assertGreaterThan($v1->version, $v2->version);

        $this->deleteVersion($page, $v1->version);

        $ref = $this->contentRefOf($recordId);
        self::assertSame('page:' . $page->getId() . '@v' . $v1->version, $ref);
        $listed = array_map(
            static fn (array $row): mixed => $row['id'],
            $this->service(PageVersionService::class)->getVersionHistory((int) $page->getId(), 50, 0)['versions'],
        );
        self::assertNotContains($v1->version, $listed, 'The hidden version leaves the list.');
        self::assertContains($v2->version, $listed);

        $journal = $this->service(RevisionJournal::class);
        $state = PageSnapshotParts::join($journal->snapshotParts('page', (int) $page->getId(), $v1->version));
        self::assertNotEmpty($state['page'] ?? null, 'The reference still resolves to what version 1 held.');
        // The generic read of a version (`stateAt`) answers the same parts as the page kind's own read.
        self::assertSame(
            array_keys($journal->snapshotParts('page', (int) $page->getId(), $v1->version)),
            array_keys($journal->stateAt('page', (int) $page->getId(), $v1->version)),
        );
        self::assertArrayHasKey('hidden_at', $journal->header('page', (int) $page->getId(), $v1->version));
    }

    // -- helpers ----------------------------------------------------------------

    private function input(Section $form, string $name, int $position): Section
    {
        // A publish clears the entity manager: take the form as the manager holds it now.
        $parent = $this->em->find(Section::class, $form->getId());
        self::assertInstanceOf(Section::class, $parent);

        $input = $this->pages->createSection($parent->getName() . '_' . $name, 'text-input');
        $this->pages->setSectionField($input, 'name', $name);
        $this->pages->linkSectionToParent($parent, $input, $position);

        return $input;
    }

    private function grantSubjects(Page $page): void
    {
        $group = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $group);
        $this->pages->grantGroupAcl($page, $group);
    }

    /**
     * Run a page write as the signed-in QA admin (the grant checks need a person); the token is dropped again so the
     * requests that follow carry only their own bearer token.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function asAdmin(callable $write): mixed
    {
        $this->pages->invalidatePageScopedCaches();
        // What the last request memoised (its signed-in user, its page access) is request state: drop it, as the next request would.
        $resetter = self::getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        $tokens = $this->service(TokenStorageInterface::class);
        $admin = $this->service(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $tokens->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        try {
            return $write();
        } finally {
            $tokens->setToken(null);
        }
    }

    private function publish(Page $page, string $name): PageVersionInfo
    {
        $version = $this->asAdmin(fn (): PageVersionInfo => $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId(), $name));
        $this->pages->invalidatePageScopedCaches();

        return $version;
    }

    private function publishVersion(Page $page, int $version): void
    {
        $this->asAdmin(fn (): PageVersionInfo => $this->service(PageVersionService::class)->publishVersion((int) $page->getId(), $version));
    }

    private function unpublish(Page $page): void
    {
        $this->asAdmin(function () use ($page): bool {
            $this->service(PageVersionService::class)->unpublishPage((int) $page->getId());

            return true;
        });
    }

    private function deleteVersion(Page $page, int $version): void
    {
        $this->asAdmin(function () use ($page, $version): bool {
            $this->service(PageVersionService::class)->deleteVersion((int) $page->getId(), $version);

            return true;
        });
    }

    private function restoreIntoDraft(Page $page, int $version): void
    {
        $this->asAdmin(fn (): array => $this->service(AdminSectionService::class)->restoreSectionsFromVersion((int) $page->getId(), $version));
    }

    private function liveVersionOf(Page $page): ?int
    {
        $value = $this->em->getConnection()->fetchOne('SELECT published_version FROM pages WHERE id = :id', ['id' => $page->getId()]);

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @return list<int> the ids of every section the public page shows
     */
    private function renderedSectionIds(Page $page, string $token): array
    {
        $envelope = $this->jsonRequest('GET', self::PAGES . $page->getKeyword(), null, $token);
        $data = $this->assertEnvelopeSuccess($envelope);

        $ids = [];
        $walk = static function (mixed $node) use (&$walk, &$ids): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['section_name']) && is_int($node['id'] ?? null)) {
                $ids[] = $node['id'];
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($this->asArray($data['page'] ?? null)['sections'] ?? []);

        return $ids;
    }

    /**
     * The SQL the application ran for the request that came last (the DBAL debug holder records it).
     *
     * @return list<string>
     */
    private function queriesOfTheLastRequest(): array
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);

        $sql = [];
        foreach ($this->asList($holder->getData()['default'] ?? []) as $query) {
            $sql[] = $this->coerceString($this->asArray($query)['sql'] ?? '');
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function submit(Page $page, Section $form, string $token, array $values): array
    {
        return $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $form->getId(),
            'form_data' => $values,
        ], $token);
    }

    /**
     * Submit each value on its own and name the inputs that were accepted ('A' for qa_live_a, 'B' for qa_live_b).
     *
     * @param array<string, string> $values input name => value
     * @return list<string>
     */
    private function acceptedInputs(Page $page, Section $form, string $token, array $values): array
    {
        $accepted = [];
        foreach ($values as $name => $value) {
            $envelope = $this->submit($page, $form, $token, [$name => $value]);
            if (($envelope['status'] ?? null) === 200) {
                $accepted[] = $name === 'qa_live_a' ? 'A' : 'B';
            }
        }

        return $accepted;
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function reasonOf(array $envelope): ?string
    {
        $data = $envelope['data'] ?? null;

        return is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : null;
    }

    private function recordCount(Section $form): int
    {
        return self::coerceInt($this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM data_rows r INNER JOIN data_tables t ON t.id = r.id_data_tables WHERE t.name = :name',
            ['name' => (string) $form->getId()],
        ));
    }

    private function contentRefOf(int $recordId): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            "SELECT content_ref FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id ORDER BY version ASC LIMIT 1",
            ['id' => $recordId],
        );

        return is_string($value) ? $value : null;
    }
}
