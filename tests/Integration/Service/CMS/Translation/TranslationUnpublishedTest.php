<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationSaveService;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnpublishedService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The pages whose translated text waits for a publish (contract C6): the draft texts of the pages the caller may read
 * are compared with the published copy of each page, per real language.
 *
 * Pinned behaviour: a page that was never published is listed when it holds translatable text; a published page is
 * listed once a text of its draft differs from the published copy, with the languages and the number of texts that
 * differ, and is no longer listed after the next publish; the caller sees only the pages they may read and learns
 * whether they may publish each and who holds its edit lock.
 */
#[Group('security')]
final class TranslationUnpublishedTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    /** @var list<int> */
    private array $lockedPages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        foreach ($this->lockedPages as $pageId) {
            $this->service(PageEditLockService::class)->forget($pageId);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    /**
     * The row of one page in the answer, or null when the page is not listed.
     *
     * @return array<string, mixed>|null
     */
    private function listed(int $pageId): ?array
    {
        foreach ($this->service(TranslationUnpublishedService::class)->pages()['pages'] as $row) {
            if ($row['page_id'] === $pageId) {
                return $row;
            }
        }

        return null;
    }

    private function publish(int $pageId): void
    {
        $this->service(PageVersionService::class)->createAndPublishVersion($pageId);
    }

    /**
     * Save a text into the draft, as the Translations screen does.
     */
    private function translate(string $unitId, string $value): void
    {
        $reader = $this->service(TranslationReader::class);
        foreach ($reader->readableUnits() as $unit) {
            if ($unit->unitId === $unitId) {
                $entry = $reader->entryOf($unit, self::SOURCE, self::TARGET);
                $answer = $this->service(TranslationSaveService::class)->save(self::TARGET, null, [[
                    'unit_id' => $unitId,
                    'value' => $value,
                    'source_hash' => $entry['source_hash'],
                    'seen_target_hash' => $entry['target_hash'],
                    'expected_version' => null,
                ]]);
                self::assertSame(1, $answer['saved']);

                return;
            }
        }
        self::fail('The unit ' . $unitId . ' is not one the caller reads.');
    }

    public function testAPageThatWasNeverPublishedIsListedWhenItHoldsText(): void
    {
        $world = $this->pageWorld('qa_tf_up_never', 'Titel', 'Hallo Welt');
        $empty = $this->translationPages()->createPage('qa_tf_up_empty', true);

        $row = $this->listed($world['pageId']);

        self::assertNotNull($row, 'There is no published copy: all the text of the page is still to be published.');
        self::assertSame('qa_tf_up_never', $row['keyword']);
        self::assertSame('Titel', $row['title'], 'The title is the one in the source language.');
        self::assertSame(2, $row['changed_units']);
        self::assertSame([self::SOURCE], $row['languages']);
        self::assertTrue($row['can_publish']);
        self::assertNull($row['locked_by']);
        self::assertNull($this->listed((int) $empty->getId()), 'A page without any text has nothing to publish for the translators.');
    }

    public function testAPublishedPageIsListedOnlyWhileADraftTextDiffersFromTheCopyAndNoLongerAfterThePublish(): void
    {
        $world = $this->pageWorld('qa_tf_up_published', 'Titel', 'Hallo Welt');
        $this->publish($world['pageId']);
        self::assertNull($this->listed($world['pageId']), 'The draft equals the published copy.');

        $this->translate($world['title'], 'Title');
        $row = $this->listed($world['pageId']);
        self::assertNotNull($row, 'A translated title waits for the publish.');
        self::assertSame(1, $row['changed_units']);
        self::assertSame([self::TARGET], $row['languages']);

        $this->translate($world['text'], 'Hello world');
        $row = $this->listed($world['pageId']);
        self::assertNotNull($row);
        self::assertSame(2, $row['changed_units'], 'The title and the text of the section.');

        $this->publish($world['pageId']);
        self::assertNull($this->listed($world['pageId']), 'After the publish the copy holds the texts.');
    }

    public function testASectionThatSitsInsideAnotherSectionIsCompared(): void
    {
        $world = $this->pageWorld('qa_tf_up_nested', 'Titel', null);
        $inner = $this->translationPages()->createSection('qa_tf_up_nested_inner', 'text');
        $this->translationPages()->linkSectionToParent($world['section'], $inner, 10);
        $this->translationPages()->setSectionField($inner, 'text', 'Innerer Text', self::SOURCE);
        $this->publish($world['pageId']);
        self::assertNull($this->listed($world['pageId']));

        $this->translate(TranslationUnitId::text(TranslationKind::SECTION, (int) $inner->getId(), 'text'), 'Inner text');

        $row = $this->listed($world['pageId']);
        self::assertNotNull($row, 'The text of a child section is part of the published copy of the page.');
        self::assertSame(1, $row['changed_units']);
    }

    public function testACallerSeesOnlyThePagesTheyMayReadAndLearnsWhetherTheyMayPublish(): void
    {
        $own = $this->pageWorld('qa_tf_up_own', 'Eigen', 'Eigener Text');
        $other = $this->pageWorld('qa_tf_up_other', 'Fremd', 'Fremder Text');

        $noPublish = $this->persona('tf_up_editor', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($noPublish['role'], $own['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->actAs($noPublish['user']);
        $row = $this->listed($own['pageId']);
        self::assertNotNull($row);
        self::assertFalse($row['can_publish'], 'Without admin.page_version.publish the page is shown but cannot be published by this person.');
        self::assertNull($this->listed($other['pageId']), 'No read grant, no row.');

        $publisher = $this->persona('tf_up_publisher', ['admin.access', 'admin.page.read', 'admin.page.update', 'admin.page_version.publish']);
        $this->grants()->grantPageAccess($publisher['role'], $other['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->actAs($publisher['user']);
        $row = $this->listed($other['pageId']);
        self::assertNotNull($row);
        self::assertTrue($row['can_publish']);
        self::assertNull($this->listed($own['pageId']));

        $nobody = $this->persona('tf_up_nobody', ['admin.access']);
        $this->actAs($nobody['user']);
        self::assertSame([], $this->service(TranslationUnpublishedService::class)->pages()['pages'], 'Without admin.page.read nothing is listed.');
    }

    public function testThePersonWhoHoldsTheEditLockOfAPageIsNamed(): void
    {
        $world = $this->pageWorld('qa_tf_up_lock', 'Titel', 'Hallo');
        $holder = $this->persona('tf_up_holder', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($holder['role'], $world['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->lockedPages[] = $world['pageId'];
        $this->service(PageEditLockService::class)->acquire($world['pageId'], $holder['user']);

        $row = $this->listed($world['pageId']);

        self::assertNotNull($row);
        $lockedBy = $row['locked_by'];
        self::assertIsArray($lockedBy);
        self::assertSame((int) $holder['user']->getId(), $lockedBy['user_id']);
        self::assertNotSame('', $lockedBy['name']);
    }

    public function testThePagesReadLiveHaveNoDraftAndAreNotListed(): void
    {
        foreach (['tpfwb-global-values', 'tpfwb-mail-config', 'tpfwb-cms-preferences', 'tpfwb-global-css'] as $keyword) {
            $id = $this->db()->fetchOne('SELECT id FROM pages WHERE keyword = ?', [$keyword]);
            if ($id === false) {
                continue;
            }
            self::assertNull($this->listed(self::coerceInt($id)), $keyword . ' is read live: a text there is live as soon as it is saved.');
        }
    }

    public function testThePagesAreOrderedByKeyword(): void
    {
        $this->pageWorld('qa_tf_up_order_b', 'B', 'b');
        $this->pageWorld('qa_tf_up_order_a', 'A', 'a');

        $keywords = array_map(
            static fn (array $row): string => $row['keyword'],
            $this->service(TranslationUnpublishedService::class)->pages()['pages'],
        );
        $sorted = $keywords;
        sort($sorted, SORT_STRING);

        self::assertSame($sorted, $keywords);
        self::assertContains('qa_tf_up_order_a', $keywords);
        self::assertContains('qa_tf_up_order_b', $keywords);
    }
}
