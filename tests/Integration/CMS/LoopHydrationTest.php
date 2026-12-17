<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\PageRoute;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The `loop` style is a server-hydrated repeater: the backend clones the child
 * template once per row of the style's `loop` table and flattens each row's
 * column values into the interpolation data, so `{{column}}` resolves per item.
 */
final class LoopHydrationTest extends QaWebTestCase
{
    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var EntityManagerInterface $em */
        $em = $this->service(EntityManagerInterface::class);
        $this->em = $em;
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testLoopFieldRowsCloneTheChildTemplatePerItem(): void
    {
        $page = $this->buildLoopPage(
            'qa_loop_static',
            $this->loopTable(
                [['key' => 'title', 'type' => 'plain']],
                [
                    ['id' => 'r1', 'values' => ['title' => 'Alpha'], 'cells' => []],
                    ['id' => 'r2', 'values' => ['title' => 'Beta'], 'cells' => []],
                    ['id' => 'r3', 'values' => ['title' => 'Gamma'], 'cells' => []],
                ],
            ),
        );

        $loopSection = $this->renderAndFindLoopSection($page);

        $children = is_array($loopSection['children'] ?? null) ? $loopSection['children'] : [];
        self::assertCount(3, $children, 'The child template must be cloned once per loop row.');

        $texts = [];
        foreach ($children as $child) {
            self::assertIsArray($child);
            $textField = is_array($child['text'] ?? null) ? $child['text'] : [];
            $texts[] = $textField['content'] ?? null;
        }
        self::assertSame(
            ['Alpha', 'Beta', 'Gamma'],
            $texts,
            'Each clone must interpolate {{title}} with its own row.'
        );
    }

    public function testLoopWithoutRowsRendersNoChildren(): void
    {
        $page = $this->buildLoopPage('qa_loop_empty', '');

        $loopSection = $this->renderAndFindLoopSection($page);

        self::assertSame([], $loopSection['children'] ?? null, 'No rows must mean no children.');
    }

    public function testTextColumnsFollowTheVisitorsLanguage(): void
    {
        $table = $this->loopTable(
            [
                ['key' => 'name', 'type' => 'plain'],
                ['key' => 'role', 'type' => 'text'],
            ],
            [
                ['id' => 'r1', 'values' => ['name' => 'Ada'], 'cells' => [['column' => 'role']]],
            ],
        );
        $page = $this->buildLoopPage('qa_loop_lang', $table, '{{name}}|{{role}}');
        $loop = $this->em->getRepository(Section::class)->findOneBy(['name' => 'qa_loop_lang_holder']);
        self::assertInstanceOf(Section::class, $loop);
        $store = $this->service(\App\Service\Text\FieldValueStore::class);
        $store->writeSectionItemText((int) $loop->getId(), 'loop', 'r1', null, 1, 'Leitung', 'role');
        $store->writeSectionItemText((int) $loop->getId(), 'loop', 'r1', null, 2, 'Lead', 'role');
        $this->pages->invalidatePageScopedCaches();

        $de = $this->firstChildText($this->renderAndFindLoopSection($page, 1));
        $en = $this->firstChildText($this->renderAndFindLoopSection($page, 2));
        self::assertSame('Ada|Leitung', $de);
        self::assertSame('Ada|Lead', $en);

        $this->em->getConnection()->executeStatement(
            "DELETE FROM texts WHERE owner_id = :id AND text_key = 'loop.r1.cell.role' AND id_languages = 2",
            ['id' => $loop->getId()],
        );
        $this->pages->invalidatePageScopedCaches();

        $fallback = $this->firstChildText($this->renderAndFindLoopSection($page, 2));
        self::assertSame('Ada|Leitung', $fallback, 'Missing translation falls back to the default language.');
    }

    public function testALoopCannotReplaceTheRoute(): void
    {
        $page = $this->buildLoopPage(
            'qa_loop_route',
            $this->loopTable(
                [
                    ['key' => 'name', 'type' => 'plain'],
                    ['key' => 'route', 'type' => 'plain'],
                ],
                [
                    [
                        'id' => 'r1',
                        'values' => ['name' => 'Ada', 'route' => 'stolen'],
                        'cells' => [],
                    ],
                ],
            ),
            '{{name}}|{{route.record_id}}',
        );
        $page->setUrl('/qa-loop-route/{record_id}');
        $this->em->flush();
        $route = new PageRoute(new \DateTimeImmutable('now'));
        $route->setPage($page);
        $route->setPathPattern('/qa-loop-route/{record_id}');
        $route->setRequirements(['record_id' => '\\d+']);
        $route->setIsCanonical(true);
        $route->setIsActive(true);
        $this->em->persist($route);
        $this->em->flush();
        $this->pages->invalidatePageScopedCaches();

        $token = $this->loginAsQaAdmin();
        $envelope = $this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/resolve?path=' . rawurlencode('/qa-loop-route/7') . '&preview=true',
            null,
            $token,
        );
        $data = $this->assertEnvelopeSuccess($envelope);
        $sections = is_array($data['page'] ?? null) && is_array($data['page']['sections'] ?? null)
            ? $data['page']['sections']
            : [];
        $loopSection = $this->findSectionByStyle($sections, 'loop');
        self::assertNotNull($loopSection);
        self::assertSame('Ada|7', $this->firstChildText($loopSection));
    }

    /**
     * @param list<array{key: string, type: string}> $columns
     * @param list<array{id: string, values: array<string, string>, cells: list<array<string, string>>}> $rows
     */
    private function loopTable(array $columns, array $rows): string
    {
        return json_encode(['columns' => $columns, 'rows' => $rows], JSON_THROW_ON_ERROR);
    }

    private function buildLoopPage(string $keyword, string $loopJson, string $itemText = '{{title}}'): Page
    {
        $page = $this->pages->createPage($keyword, openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: []);

        $loopSection = $this->pages->createSection($keyword . '_holder', 'loop');
        $this->pages->linkSectionToPage($page, $loopSection, 10);
        if ($loopJson !== '') {
            $this->setSectionField($loopSection, 'loop', $loopJson, 1);
        }

        $itemSection = $this->pages->createSection($keyword . '_item', 'text');
        $this->linkChild($loopSection, $itemSection);
        $this->setSectionField($itemSection, 'text', $itemText, 1);
        $this->setSectionField($itemSection, 'text', $itemText, 2);

        $this->pages->invalidatePageScopedCaches();

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function renderAndFindLoopSection(Page $page, ?int $languageId = null): array
    {
        $token = $this->loginAsQaAdmin();
        $query = 'preview=true' . ($languageId !== null ? '&language_id=' . $languageId : '');
        $envelope = $this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/by-keyword/' . $page->getKeyword() . '?' . $query,
            null,
            $token
        );
        $data = $this->assertEnvelopeSuccess($envelope);

        $sections = is_array($data['page'] ?? null) && is_array($data['page']['sections'] ?? null)
            ? $data['page']['sections']
            : (is_array($data['sections'] ?? null) ? $data['sections'] : []);

        $loopSection = $this->findSectionByStyle($sections, 'loop');
        self::assertNotNull($loopSection, 'The rendered page must contain the loop section.');

        return $loopSection;
    }

    /**
     * @param array<string, mixed> $loopSection
     */
    private function firstChildText(array $loopSection): string
    {
        $children = is_array($loopSection['children'] ?? null) ? $loopSection['children'] : [];
        self::assertNotEmpty($children);
        $child = $children[0];
        self::assertIsArray($child);
        $textField = is_array($child['text'] ?? null) ? $child['text'] : [];

        return is_string($textField['content'] ?? null) ? $textField['content'] : '';
    }

    /**
     * @param array<int|string, mixed> $sections
     * @return array<string, mixed>|null
     */
    private function findSectionByStyle(array $sections, string $styleName): ?array
    {
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            if (($section['style_name'] ?? null) === $styleName) {
                /** @var array<string, mixed> $section */
                return $section;
            }
            if (is_array($section['children'] ?? null)) {
                $found = $this->findSectionByStyle($section['children'], $styleName);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function linkChild(Section $parent, Section $child): void
    {
        $link = new SectionsHierarchy();
        $link->setParentSection($parent);
        $link->setChildSection($child);
        $link->setPosition(10);
        $this->em->persist($link);
        $this->em->flush();
    }

    private function setSectionField(Section $section, string $fieldName, string $content, int $languageId): void
    {
        $this->pages->setSectionField($section, $fieldName, $content, $languageId);
    }

    private function subjectGroup(): Group
    {
        $group = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $group, 'QA baseline subject group missing. Run: composer test:reset-db');

        return $group;
    }
}
