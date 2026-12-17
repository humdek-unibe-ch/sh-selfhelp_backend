<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\DataFixtures\Test;

use App\Entity\Field;
use App\Entity\Group;
use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Entity\PageRoute;
use App\Entity\PagesSection;
use App\Entity\PageType;
use App\Entity\Section;
use App\Entity\SectionProperty;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Text\TextStore;
use Psr\Clock\ClockInterface;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Canonical QA frontend golden fixture: the `qa-feedback` page the frontend
 * golden E2E (`tpfwb-frontend/e2e/golden/form-action-job.spec.ts`)
 * drives end-to-end. Seeded once by `php bin/console app:test:reset-db`
 * (alongside {@see QaBaselineFixture}) and kept stable across the run by
 * DAMA transaction rollback.
 *
 * WHY this is backend-owned: the golden spec used to require developers to
 * export QA_* env vars by hand and hand-build a matching form page. Making
 * the backend the single source of the canonical QA form removes that
 * manual step — `npm run test:golden` and the CI workflow now rely on these
 * exact keyword / field-name / success-message values instead of GitHub
 * vars/secrets.
 *
 * The graph this builds (mirroring the production entity/service patterns of
 * {@see \App\Tests\Support\Factories\PageSectionFactory}, without depending
 * on that test-only class from `src/`):
 *
 *   page  keyword=qa-feedback url=/qa-feedback (NOT open access — ACL governs)
 *     └─ section  style=form-log  alert_success=…
 *          └─ section  style=text-input  name=qa_message  label/placeholder=…
 *   ACL   subject group → select + insert  (qa.user@tpfwb.test is in the
 *         subject group via QaBaselineFixture, so it inherits view + submit)
 *
 * `form-log` (not `form-record`) is deliberate: a log form does not read a
 * per-section data table on render, so the page renders without the fixture
 * having to pre-create the section's data table — `DataService::saveData`
 * auto-creates it on first submit (proven by FormControllerTest). The
 * frontend FormStyle shows its success Alert only when `alert_success` has
 * content, so seeding it is what makes the spec's "Success" assertion pass.
 *
 * Non-translatable fields (`name`, `type_input`) are properties of their
 * section (`section_properties`), stored once; translatable fields
 * (`alert_success`, `label`, `placeholder`) are texts (`texts`) stored for
 * every shipped content locale (de-CH + en-GB) so the form renders correctly
 * whatever the resolved CMS language is.
 *
 * Tagged with the `qa` group so `doctrine:fixtures:load --group=qa --append`
 * loads it on top of the migration baseline.
 */
final class QaFrontendGoldenFixture extends Fixture implements FixtureGroupInterface
{
    /** Page keyword the frontend golden spec opens (`QA_FORM_PAGE_KEYWORD`). */
    public const QA_FORM_PAGE_KEYWORD = 'qa-feedback';

    /** Public URL of the seeded page. */
    public const QA_FORM_PAGE_URL = '/qa-feedback';

    /** The form input the spec fills (`QA_FORM_FIELDS` key). */
    public const QA_FORM_FIELD_NAME = 'qa_message';

    /** Form section name (qa-prefixed, deterministic — Testing Rules 9/14). */
    public const QA_FORM_SECTION_NAME = 'qa-feedback-form';

    /** Input section name. */
    public const QA_FORM_INPUT_SECTION_NAME = 'qa-feedback-message';

    /** Content locales every shipped install carries (de-CH + en-GB). */
    private const CONTENT_LOCALES = ['de-CH', 'en-GB'];

    /** @var list<array{owner: Section|Page, key: string, locale: string, content: string}> texts that wait until their owner has an id */
    private array $queuedTexts = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ACLService $aclService,
        private readonly LookupService $lookupService,
        private readonly CacheService $cache,
        private readonly TextStore $texts,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['qa'];
    }

    public function load(ObjectManager $manager): void
    {
        // Idempotent under `--append`: a previous load (or a not-yet-reset DB)
        // already seeded the page — leave it untouched.
        if ($this->em->getRepository(Page::class)->findOneBy(['keyword' => self::QA_FORM_PAGE_KEYWORD]) instanceof Page) {
            return;
        }

        $subjectGroup = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        if (!$subjectGroup instanceof Group) {
            throw new \RuntimeException(
                'QA frontend golden fixture cannot seed: the seeded "subject" group is missing. '
                . 'The schema baseline + reference-data seed migrations must run first.'
            );
        }

        $page = $this->createPage();

        // Page title (a text of the page: key `title`). A real CMS page
        // always carries one; without it the frontend resolves `title: undefined`
        // and renders no <title>, which the a11y suite (rightly) flags. Seeding it
        // keeps the QA page representative and makes the document accessible.
        $this->setPageTitle($page, [
            'de-CH' => 'QA Feedback',
            'en-GB' => 'QA Feedback',
        ]);

        // Form section (log form: no data-table read on render).
        $formSection = $this->createSection(self::QA_FORM_SECTION_NAME, 'form-log');
        $this->setTranslatableField($formSection, 'alert_success', [
            'de-CH' => 'Ihr Feedback wurde gespeichert.',
            'en-GB' => 'Your feedback was saved.',
        ]);
        $this->linkSectionToPage($page, $formSection, 10);

        // Child input the spec fills: a plain (non-translatable) text input
        // whose CMS `name` becomes the DOM `name="qa_message"`.
        $inputSection = $this->createSection(self::QA_FORM_INPUT_SECTION_NAME, 'text-input');
        $this->setPropertyField($inputSection, 'name', self::QA_FORM_FIELD_NAME);
        $this->setTranslatableField($inputSection, 'label', [
            'de-CH' => 'Ihre Nachricht',
            'en-GB' => 'Your message',
        ]);
        $this->setTranslatableField($inputSection, 'placeholder', [
            'de-CH' => 'Schreiben Sie uns Ihr Feedback…',
            'en-GB' => 'Tell us your feedback…',
        ]);
        $this->linkSectionToParent($formSection, $inputSection, 10);

        // Flush first so the page/sections have positive ids: addGroupAcl
        // invalidates the page entity scope by id and rejects id 0.
        $this->flush();

        // qa.user (subject group) must be able to view (select) and submit
        // (insert) — the authenticated form path the golden spec exercises.
        $this->aclService->addGroupAcl($page, $subjectGroup, $this->em);
        $this->flush();

        // Redis persists across runs while reset-db recreates the DB and reuses
        // auto-increment ids, so drop the page/section/permission generations so
        // the freshly started backend recomputes this page from the DB.
        $this->invalidatePageScopedCaches();
    }

    private function createPage(): Page
    {
        $page = new Page();
        $page->setKeyword(self::QA_FORM_PAGE_KEYWORD);
        $page->setUrl(self::QA_FORM_PAGE_URL);
        $page->setPageType($this->anyPageType());
        $page->setPageAccessType($this->webAccessType());
        $page->setIsHeadless(false);
        $page->setIsOpenAccess(false);
        $this->em->persist($page);

        // A page is reached by its public path through `page_routes`; without a row the frontend answers "Page not found".
        $route = new PageRoute(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $route->setPage($page);
        $route->setPathPattern(self::QA_FORM_PAGE_URL);
        $route->setIsCanonical(true);
        $route->setIsActive(true);
        $route->setPriority(100);
        $this->em->persist($route);

        return $page;
    }

    private function createSection(string $name, string $styleName): Section
    {
        $section = new Section();
        $section->setName($name);
        $section->setStyle($this->style($styleName));
        $this->em->persist($section);

        return $section;
    }

    private function linkSectionToPage(Page $page, Section $section, int $position): void
    {
        $link = new PagesSection();
        $link->setPage($page);
        $link->setSection($section);
        $link->setPosition($position);
        $this->em->persist($link);
    }

    private function linkSectionToParent(Section $parent, Section $child, int $position): void
    {
        $link = new SectionsHierarchy();
        $link->setParentSection($parent);
        $link->setChildSection($child);
        $link->setPosition($position);
        $this->em->persist($link);
    }

    /**
     * Store a non-translatable field value: a property of the section, stored once.
     */
    private function setPropertyField(Section $section, string $fieldName, string $content): void
    {
        $property = new SectionProperty();
        $property->setSection($section);
        $property->setField($this->field($fieldName));
        $property->setContent($content);
        $this->em->persist($property);
    }

    /**
     * Store a translatable field value for every shipped content locale.
     *
     * @param array<string, string> $byLocale locale => content
     */
    private function setTranslatableField(Section $section, string $fieldName, array $byLocale): void
    {
        foreach (self::CONTENT_LOCALES as $locale) {
            if (!isset($byLocale[$locale])) {
                continue;
            }
            $this->queuedTexts[] = ['owner' => $section, 'key' => $fieldName, 'locale' => $locale, 'content' => $byLocale[$locale]];
        }
    }

    /**
     * Flush, then write the texts whose owners have an id now: a text names its owner by id.
     */
    private function flush(): void
    {
        $this->em->flush();
        $queued = $this->queuedTexts;
        $this->queuedTexts = [];
        foreach ($queued as $text) {
            $owner = $text['owner'];
            $this->texts->write(
                $owner instanceof Section ? TextStore::OWNER_SECTION : TextStore::OWNER_PAGE,
                (int) $owner->getId(),
                $text['key'],
                (int) $this->languageByLocale($text['locale'])->getId(),
                $text['content'],
            );
        }
        $this->em->flush();
    }

    /**
     * Store the page-level `title` for every shipped content locale (a text of
     * the page, `texts`), the source the frontend resolves into the document
     * `<title>`.
     *
     * @param array<string, string> $byLocale locale => title
     */
    private function setPageTitle(Page $page, array $byLocale): void
    {
        foreach (self::CONTENT_LOCALES as $locale) {
            if (!isset($byLocale[$locale])) {
                continue;
            }
            $this->queuedTexts[] = ['owner' => $page, 'key' => 'title', 'locale' => $locale, 'content' => $byLocale[$locale]];
        }
    }

    private function invalidatePageScopedCaches(): void
    {
        foreach ([
            CacheService::CATEGORY_PAGES,
            CacheService::CATEGORY_SECTIONS,
            CacheService::CATEGORY_PERMISSIONS,
        ] as $category) {
            $this->cache->withCategory($category)->invalidateCategory();
        }
    }

    private function anyPageType(): PageType
    {
        $pageType = $this->em->getRepository(PageType::class)->findOneBy(['name' => PageType::CONTENT]);
        if (!$pageType instanceof PageType) {
            throw new \RuntimeException('Missing page type "' . PageType::CONTENT . '". The baseline seed migrations must run first.');
        }

        return $pageType;
    }

    private function webAccessType(): Lookup
    {
        $lookup = $this->lookupService->findByTypeAndCode(LookupService::PAGE_ACCESS_TYPES, LookupService::PAGE_ACCESS_TYPES_WEB);
        if (!$lookup instanceof Lookup) {
            throw new \RuntimeException('Missing pageAccessTypes/web lookup. The reference-data seed migration must run first.');
        }

        return $lookup;
    }

    private function style(string $name): Style
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => $name]);
        if (!$style instanceof Style) {
            throw new \RuntimeException(sprintf('Missing seeded style "%s". The fields/styles seed migration must run first.', $name));
        }

        return $style;
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        if (!$field instanceof Field) {
            throw new \RuntimeException(sprintf('Missing seeded field "%s". The fields/styles seed migration must run first.', $name));
        }

        return $field;
    }

    private function languageByLocale(string $locale): Language
    {
        $language = $this->em->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        if (!$language instanceof Language) {
            throw new \RuntimeException(sprintf('Missing language locale "%s". The reference-data seed migration must run first.', $locale));
        }

        return $language;
    }
}
