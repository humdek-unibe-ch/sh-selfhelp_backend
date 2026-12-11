<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Entity\Page;
use App\Entity\Section;
use App\Repository\LookupCodeSql;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageDraftVersionService;
use App\Service\CMS\Common\StyleNames;
use App\Service\Core\LookupService;
use App\Service\Mercure\MercureTopicResolver;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNotifier;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\MercureTestRecorder;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared sections and the text store (P1-A12). The texts of a section are one set, so only a ref container (and what lies
 * inside one) may stand in more than one place; a text saved through one of the pages that show it changes the draft of
 * every one of them and nothing a visitor sees.
 *
 * Three pages A, B and C show one ref container with a text section inside, each page has an editor of its own:
 *
 *  - linking a section that is no ref container into a second page answers `400 section_not_shareable`;
 *  - a text save through B raises the draft version of A, B and C (B is claimed by the route, A and C by the service),
 *    clears the cached draft renders of the three, tells the three editors, and leaves the published pages as they were;
 *  - a save on A that still carries the version A had before answers `409 stale_page_version` and changes nothing.
 */
#[Group('text-store')]
final class SharedSectionTextTest extends QaWebTestCase
{
    private const BASE = '/cms-api/v1/admin/pages/';

    private const GERMAN = 1;

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;
    private RoleDataAccessFactory $roles;

    protected function setUp(): void
    {
        parent::setUp();
        // One kernel, so the caches the write clears are the ones the next read uses
        $this->client->disableReboot();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->roles = new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
    }

    // -- who may be shared ------------------------------------------------------------------------------------------

    public function testLinkingASectionThatIsNoRefContainerIntoASecondPageAnswersSectionNotShareable(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageA = $this->pages->createPage('qa_ss_plain_a', true);
        $pageB = $this->pages->createPage('qa_ss_plain_b', true);
        $plain = $this->pages->createSection('qa_ss_plain_text', 'text');
        $this->pages->linkSectionToPage($pageA, $plain, 10);
        $box = $this->pages->createSection('qa_ss_plain_box', 'container');
        $this->pages->linkSectionToPage($pageB, $box, 10);

        $toPage = $this->jsonRequest('PUT', self::BASE . $pageB->getId() . '/sections', ['sections' => [['sectionId' => $plain->getId()]]], $admin);
        $this->assertNotShareable($toPage, (int) $plain->getId());

        $toSection = $this->jsonRequest('PUT', self::BASE . $pageB->getId() . '/sections/' . $box->getId() . '/sections', ['sections' => [['sectionId' => $plain->getId()]]], $admin);
        $this->assertNotShareable($toSection, (int) $plain->getId());

        self::assertSame([(int) $pageA->getId()], $this->pagesOf($plain), 'The refused link was not made.');
        self::assertSame([], $this->childrenOf($box), 'Nor was the link under a section.');
    }

    public function testARefContainerAndTheSectionsInsideItMayStandInMorePlaces(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageA = $this->pages->createPage('qa_ss_ok_a', true);
        $pageB = $this->pages->createPage('qa_ss_ok_b', true);
        $ref = $this->pages->createSection('qa_ss_ok_ref', StyleNames::STYLE_REF_CONTAINER);
        $this->pages->linkSectionToPage($pageA, $ref, 10);
        $inside = $this->pages->createSection('qa_ss_ok_inside', 'text');
        $this->pages->linkSectionToParent($ref, $inside, 10);
        $outer = $this->pages->createSection('qa_ss_ok_outer', 'container');
        $this->pages->linkSectionToPage($pageB, $outer, 10);

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . $pageB->getId() . '/sections', ['sections' => [['sectionId' => $ref->getId()]]], $admin));
        self::assertEqualsCanonicalizing([(int) $pageA->getId(), (int) $pageB->getId()], $this->pagesOf($ref), 'A ref container is shown by both pages.');

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . $pageB->getId() . '/sections/' . $outer->getId() . '/sections', ['sections' => [['sectionId' => $inside->getId()]]], $admin));
        self::assertEqualsCanonicalizing([(int) $ref->getId(), (int) $outer->getId()], $this->parentsOf($inside), 'A section inside a ref container may be nested in a second place.');
    }

    // -- a text saved through one page ----------------------------------------------------------------------------

    public function testATextSaveThroughPageBRaisesTheDraftOfAllThreePagesClearsTheirPreviewsTellsTheirEditorsAndLeavesTheLivePagesAlone(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world();
        $this->publishAll($world, $admin);
        $user = $this->loginAsQaUser();

        $liveBefore = [];
        foreach ($world['pages'] as $name => $page) {
            self::assertSame(['Gemeinsam'], $this->textsOfPage($this->read($page, false, $user)), 'Page ' . $name . ' is live with the text.');
            self::assertSame(['Gemeinsam'], $this->textsOfPage($this->read($page, true, $admin)), 'Its cached draft render is warm with the text.');
            $liveBefore[$name] = $this->read($page, false, $user);
        }
        $versionsBefore = $this->versions($world['pages']);

        $this->recorder()->reset();
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::BASE . $world['pages']['B']->getId() . '/sections/' . $world['text']->getId(),
            ['contentFields' => [['fieldId' => $this->field('text')->getId(), 'languageId' => self::GERMAN, 'value' => 'Gemeinsam neu']], 'propertyFields' => []],
            $admin,
        ));

        $versionsAfter = $this->versions($world['pages']);
        foreach (['A', 'B', 'C'] as $name) {
            self::assertSame($versionsBefore[$name] + 1, $versionsAfter[$name], 'The draft version of page ' . $name . ' rose by one.');
        }

        foreach ($world['pages'] as $name => $page) {
            self::assertSame(['Gemeinsam neu'], $this->textsOfPage($this->read($page, true, $admin)), 'The cached draft render of page ' . $name . ' was cleared: it shows the new text.');
            self::assertSame($liveBefore[$name], $this->read($page, false, $user), 'The live page ' . $name . ' is as it was until the next publish.');
        }

        $sent = $this->sent();
        foreach ($world['editors'] as $name => $role) {
            $topic = $this->service(MercureTopicResolver::class)->syncRoleTopic((int) $role->getId());
            self::assertArrayHasKey($topic, $sent, 'The editor of page ' . $name . ' was told.');
            self::assertEqualsCanonicalizing(
                ['page_draft:' . $world['pages'][$name]->getId(), 'section:' . $world['text']->getId()],
                $sent[$topic],
                'The notice names the section and the draft of that editor\'s own page only.',
            );
        }
    }

    public function testAStaleSaveOnPageAAnswersConflictAfterTheTextWasSavedThroughPageB(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world();
        $versionA = $this->versions($world['pages'])['A'];
        $path = fn (string $page): string => self::BASE . $world['pages'][$page]->getId() . '/sections/' . $world['text']->getId();
        $textField = (int) $this->field('text')->getId();
        $save = static fn (string $value): array => ['contentFields' => [['fieldId' => $textField, 'languageId' => self::GERMAN, 'value' => $value]], 'propertyFields' => []];

        // A's editor opened the page at its version; B's editor saves the shared text
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', $path('B'), $save('Von B'), $admin));
        self::assertSame($versionA + 1, $this->versions($world['pages'])['A'], 'The save through B moved the draft of A on.');

        $stale = $this->jsonRequest('PUT', $path('A'), $save('Von A'), $admin, ['HTTP_X_PAGE_VERSION' => (string) $versionA]);

        self::assertSame(Response::HTTP_CONFLICT, $stale['status'] ?? null);
        self::assertSame(PageDraftVersionService::ERROR_STALE, $stale['error'] ?? null);
        $data = $stale['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame($versionA + 1, $data['current_version'] ?? null);
        self::assertSame($versionA + 1, $this->versions($world['pages'])['A'], 'A refused save leaves the version alone.');
        self::assertSame('Von B', $this->storedText($world['text']), 'The stale save changed nothing.');

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', $path('A'), $save('Von A'), $admin, ['HTTP_X_PAGE_VERSION' => (string) ($versionA + 1)]));
        self::assertSame('Von A', $this->storedText($world['text']), 'The same save on the version A now has goes through.');
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * Pages A, B and C, a ref container on each of them with a text section inside it, an editor role per page.
     *
     * @return array{pages: array<string, Page>, ref: Section, text: Section, editors: array<string, \App\Entity\Role>}
     */
    private function world(): array
    {
        $ref = $this->pages->createSection('qa_ss_ref', StyleNames::STYLE_REF_CONTAINER);
        $text = $this->pages->createSection('qa_ss_text', 'text');
        $this->pages->linkSectionToParent($ref, $text, 10);
        $this->pages->setSectionField($text, 'text', 'Gemeinsam', self::GERMAN);

        $pages = [];
        $editors = [];
        foreach (['A', 'B', 'C'] as $name) {
            $page = $this->pages->createPage('qa_ss_page_' . strtolower($name), true);
            $this->pages->linkSectionToPage($page, $ref, 10);
            $role = $this->roles->createRole('qa_ss_editor_' . strtolower($name));
            $this->roles->grantPageAccess($role, (int) $page->getId(), DataAccessSecurityService::PERMISSION_UPDATE);
            $pages[$name] = $page;
            $editors[$name] = $role;
        }

        return ['pages' => $pages, 'ref' => $ref, 'text' => $text, 'editors' => $editors];
    }

    /** @param array{pages: array<string, Page>, ref: Section, text: Section, editors: array<string, \App\Entity\Role>} $world */
    private function publishAll(array $world, string $admin): void
    {
        foreach ($world['pages'] as $name => $page) {
            $this->assertEnvelopeSuccess(
                $this->jsonRequest('POST', self::BASE . $page->getId() . '/versions/publish', ['version_name' => 'qa_ss_v1_' . $name], $admin),
                Response::HTTP_CREATED,
            );
        }
    }

    /** @return array<string, mixed> the page as a visitor (live) or an editor (draft preview) gets it in German */
    private function read(Page $page, bool $preview, string $token): array
    {
        $uri = '/cms-api/v1/pages/by-keyword/' . $page->getKeyword() . '?language_id=' . self::GERMAN . ($preview ? '&preview=true' : '');

        return $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $token));
    }

    /**
     * The text of every `text` section of a served page, in order.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function textsOfPage(array $payload): array
    {
        $page = $payload['page'] ?? null;
        self::assertIsArray($page);
        $sections = $page['sections'] ?? [];
        self::assertIsArray($sections);

        $texts = [];
        $walk = function (array $nodes) use (&$walk, &$texts): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (($node['style_name'] ?? null) === 'text') {
                    $field = $node['text'] ?? null;
                    $texts[] = is_array($field) && is_string($field['content'] ?? null) ? $field['content'] : '';
                }
                $children = $node['children'] ?? [];
                if (is_array($children)) {
                    $walk($children);
                }
            }
        };
        $walk($sections);

        return $texts;
    }

    /**
     * @param array<string, Page> $pages
     *
     * @return array<string, int> page name => draft version
     */
    private function versions(array $pages): array
    {
        $versions = [];
        foreach ($pages as $name => $page) {
            $version = $this->em->getConnection()->fetchOne('SELECT draft_version FROM pages WHERE id = ?', [$page->getId()]);
            self::assertIsNumeric($version);
            $versions[$name] = (int) $version;
        }

        return $versions;
    }

    private function storedText(Section $section): ?string
    {
        $content = $this->em->getConnection()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = ? AND text_key = 'text' AND id_languages = ?",
            [$section->getId(), self::GERMAN],
        );

        return is_string($content) ? $content : null;
    }

    /** @return list<int> */
    private function pagesOf(Section $section): array
    {
        return array_map(static fn (mixed $id): int => self::coerceInt($id), $this->em->getConnection()->fetchFirstColumn('SELECT id_pages FROM rel_pages_sections WHERE id_sections = ? ORDER BY id_pages', [$section->getId()]));
    }

    /** @return list<int> */
    private function parentsOf(Section $section): array
    {
        return array_map(static fn (mixed $id): int => self::coerceInt($id), $this->em->getConnection()->fetchFirstColumn('SELECT id_parent_section FROM rel_sections_hierarchy WHERE id_child_section = ? ORDER BY id_parent_section', [$section->getId()]));
    }

    /** @return list<int> */
    private function childrenOf(Section $section): array
    {
        return array_map(static fn (mixed $id): int => self::coerceInt($id), $this->em->getConnection()->fetchFirstColumn('SELECT id_child_section FROM rel_sections_hierarchy WHERE id_parent_section = ? ORDER BY id_child_section', [$section->getId()]));
    }

    /** @param array<string, mixed> $envelope */
    private function assertNotShareable(array $envelope, int $sectionId): void
    {
        self::assertSame(Response::HTTP_BAD_REQUEST, $envelope['status'] ?? null, 'The link is refused: ' . json_encode($envelope['error'] ?? null));
        self::assertSame('section_not_shareable', $envelope['error'] ?? null);
        $data = $envelope['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('section_not_shareable', $data['code'] ?? null);
        self::assertSame($sectionId, $data['section_id'] ?? null);
    }

    /**
     * What the last request sent: topic => tags of its `changed` messages.
     *
     * @return array<string, list<string>>
     */
    private function sent(): array
    {
        $out = [];
        foreach ($this->recorder()->getUpdates() as $update) {
            if ($update->getType() !== ChangeNotifier::EVENT_NAME) {
                continue;
            }
            $decoded = json_decode($update->getData(), true);
            self::assertIsArray($decoded);
            $tags = $decoded['tags'] ?? null;
            self::assertIsArray($tags);
            foreach ($update->getTopics() as $topic) {
                self::assertIsString($topic);
                $out[$topic] = array_values(array_unique(array_merge($out[$topic] ?? [], array_map(static fn (mixed $tag): string => is_string($tag) ? $tag : '', $tags))));
            }
        }

        return $out;
    }

    private function recorder(): MercureTestRecorder
    {
        $recorder = self::getContainer()->get(MercureTestRecorder::class);
        self::assertInstanceOf(MercureTestRecorder::class, $recorder);

        return $recorder;
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return $field;
    }
}
