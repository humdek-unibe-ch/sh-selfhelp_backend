<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PagesFieldsTranslation;
use App\Entity\PageType;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;

/**
 * A page without a title has none in the page list (F460): after the translation chain a missing title is `null`, and no
 * other translated field of the page (its description, say) stands in for it. The title of a page that has one, and the
 * description of every page, are listed as they are.
 */
#[TestGroup('integration')]
final class PagesListTitleTest extends QaWebTestCase
{
    /** English (en-GB) is language 3 of the test CMS. */
    private const ENGLISH = 3;

    public function testAPageWhoseOnlyTranslatedFieldIsTheDescriptionIsListedWithoutATitle(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $factory = new PageSectionFactory(
            $em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );

        $content = $em->getRepository(PageType::class)->findOneBy(['name' => PageType::CONTENT]);
        self::assertInstanceOf(PageType::class, $content);

        $descriptionOnly = $factory->createPage('qa_pages_title_description_only', openAccess: true);
        $titled = $factory->createPage('qa_pages_title_titled', openAccess: true);
        $untranslated = $factory->createPage('qa_pages_title_untranslated', openAccess: true);
        foreach ([$descriptionOnly, $titled, $untranslated] as $page) {
            $page->setPageType($content);
        }
        $em->flush();

        $this->translate($descriptionOnly, 'description', 'Only a description');
        $this->translate($titled, 'title', 'A title');
        $this->translate($titled, 'description', 'Its description');
        $factory->invalidatePageScopedCaches();

        $listed = $this->listedPages(sprintf('/cms-api/v1/pages/language/%d', self::ENGLISH));

        self::assertArrayHasKey('qa_pages_title_description_only', $listed);
        self::assertNull($listed['qa_pages_title_description_only']['title'], 'The description is never listed as the title.');
        self::assertSame('Only a description', $listed['qa_pages_title_description_only']['description']);

        self::assertSame('A title', $listed['qa_pages_title_titled']['title'] ?? null);
        self::assertSame('Its description', $listed['qa_pages_title_titled']['description'] ?? null);

        self::assertArrayHasKey('qa_pages_title_untranslated', $listed);
        self::assertNull($listed['qa_pages_title_untranslated']['title']);
        self::assertNull($listed['qa_pages_title_untranslated']['description']);
    }

    private function translate(Page $page, string $fieldName, string $content): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $field = $em->getRepository(Field::class)->findOneBy(['name' => $fieldName]);
        self::assertInstanceOf(Field::class, $field);
        $language = $em->find(Language::class, self::ENGLISH);
        self::assertInstanceOf(Language::class, $language);

        $row = new PagesFieldsTranslation();
        $row->setPage($page);
        $row->setField($field);
        $row->setLanguage($language);
        $row->setContent($content);
        $em->persist($row);
        $em->flush();
    }

    /**
     * Every page of the tree the anonymous visitor is sent, by keyword.
     *
     * @return array<string, array<string, mixed>>
     */
    private function listedPages(string $uri): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, null));

        $pages = [];
        $walk = function (mixed $nodes) use (&$walk, &$pages): void {
            if (!is_array($nodes)) {
                return;
            }
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (is_string($node['keyword'] ?? null)) {
                    $pages[$node['keyword']] = self::asArray($node);
                }
                $walk($node['children'] ?? null);
            }
        };
        $walk($data);

        return $pages;
    }
}
