<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Entity\Page;
use App\Repository\PageRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\NavigationSearchService;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Every page field waits for Publish (rule 5.6, P1-A16).
 *
 * Before the text store only five page fields (`title`, `description` and the three modal fields) went into a
 * version; every other field of a page type was live. The list is gone: a page field, text or property, is part of
 * the snapshot, the public page reads the snapshot, the preview reads the draft and an earlier revision keeps its own
 * copy. The one field of a content or system page that was live before is `search_visibility`; the only visitor who
 * reads it is the public search, so the search reads the published copy of a page (its draft only for a page that was
 * never published) and a change of the field is public with the next Publish.
 *
 * The settings pages (page type kind `settings`) stay live: nothing there is versioned.
 *
 * The data is qa_-prefixed and deterministic; DAMA rolls every test back.
 */
#[Group('integration')]
final class PagePublishAllFieldsTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_publish_all_fields';
    private const TITLE = 'qa_publish_all_fields_findme';
    private const BASE = '/cms-api/v1/admin/pages';

    public function testAFieldThatWasLiveBeforeWaitsForPublishAndTheEarlierRevisionKeepsItsOwnCopy(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageId = $this->createPage($admin);
        $this->saveField($pageId, 'title', 1, self::TITLE, $admin);
        $first = $this->publish($pageId, 'qa_all_fields_1', $admin);

        self::assertFalse($this->hasUnpublishedChanges($pageId, $admin), 'Right after Publish the draft is the published page.');
        self::assertTrue($this->searchFinds($pageId), 'A visitor finds the published page.');

        // The change of a field that no version ever held
        $this->saveField($pageId, 'search_visibility', null, 'hidden', $admin);

        self::assertTrue($this->hasUnpublishedChanges($pageId, $admin), 'The change waits for Publish.');
        $comparison = $this->comparison($pageId, $first, $admin);
        self::assertSame('hidden', $this->propertiesOf($this->asArray($comparison['draft'] ?? null))['search_visibility'] ?? null, 'The preview (the draft) shows it.');
        self::assertArrayNotHasKey('search_visibility', $this->propertiesOf($this->asArray($comparison['published_version'] ?? null)), 'The published copy does not have it yet.');
        self::assertTrue($this->searchFinds($pageId), 'The public search still reads the published page: it is not hidden yet.');

        // The next Publish makes it public, and version 1 keeps what it was
        $second = $this->publish($pageId, 'qa_all_fields_2', $admin);

        self::assertFalse($this->hasUnpublishedChanges($pageId, $admin));
        self::assertFalse($this->searchFinds($pageId), 'After Publish the public search no longer finds the page.');
        self::assertSame('hidden', $this->propertiesOf($this->versionStructure($pageId, $second, $admin))['search_visibility'] ?? null);
        self::assertArrayNotHasKey('search_visibility', $this->propertiesOf($this->versionStructure($pageId, $first, $admin)), 'An earlier revision keeps its own copy.');

        // And back: showing the page again waits for Publish just the same
        $this->saveField($pageId, 'search_visibility', null, 'visible', $admin);

        self::assertTrue($this->hasUnpublishedChanges($pageId, $admin));
        self::assertFalse($this->searchFinds($pageId), 'The page stays hidden for the public until the next Publish.');
        $this->publish($pageId, 'qa_all_fields_3', $admin);
        self::assertTrue($this->searchFinds($pageId), 'After Publish the page is found again.');
    }

    public function testAPageThatWasNeverPublishedIsReadAsItsDraft(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageId = $this->createPage($admin);
        $this->saveField($pageId, 'title', 1, self::TITLE, $admin);
        self::assertTrue($this->searchFinds($pageId));

        $this->saveField($pageId, 'search_visibility', null, 'hidden', $admin);

        self::assertFalse($this->searchFinds($pageId), 'No published copy: the draft decides.');
    }

    public function testASettingsPageFieldIsLiveAtOnce(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->service(PageRepository::class)->findOneBy(['keyword' => CmsPreferenceService::TPFWB_CMS_PREFERENCES_KEYWORD]);
        self::assertInstanceOf(Page::class, $page);
        $pageId = (int) $page->getId();
        $preferences = $this->service(CmsPreferenceService::class);
        $connection = $this->service(EntityManagerInterface::class)->getConnection();
        $zones = $connection->fetchAllKeyValue(
            "SELECT lookup_code, id FROM lookups WHERE type_code = ? AND lookup_code IN ('Europe/London', 'America/New_York')",
            [LookupService::TIMEZONES],
        );
        self::assertCount(2, $zones, 'The two timezones are seeded.');
        $before = $preferences->getDefaultTimezoneCode();

        try {
            $this->saveField($pageId, 'default_timezone', null, $this->coerceString($zones['Europe/London']), $admin);
            self::assertSame('Europe/London', $preferences->getDefaultTimezoneCode(), 'A field of a settings page is read as soon as it is saved.');

            $this->saveField($pageId, 'default_timezone', null, $this->coerceString($zones['America/New_York']), $admin);
            self::assertSame('America/New_York', $preferences->getDefaultTimezoneCode(), 'The next save is live as well: there is nothing to publish on a settings page.');
        } finally {
            $restore = $connection->fetchOne('SELECT id FROM lookups WHERE type_code = ? AND lookup_code = ?', [LookupService::TIMEZONES, $before]);
            $this->saveField($pageId, 'default_timezone', null, $this->coerceString($restore), $admin);
        }
    }

    private function createPage(string $token): int
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::BASE, [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . str_replace('_', '-', self::KEYWORD),
        ], $token), 201);

        return $this->asInt($created['id'] ?? null);
    }

    /** Save one page field through the admin API; a text with its language, a property without one. */
    private function saveField(int $pageId, string $name, ?int $languageId, string $content, string $token): void
    {
        $field = $this->service(EntityManagerInterface::class)->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field, $name);
        $entry = ['fieldId' => (int) $field->getId(), 'content' => $content];
        if ($languageId !== null) {
            $entry['languageId'] = $languageId;
        }
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/' . $pageId, ['pageData' => new \stdClass(), 'fields' => [$entry]], $token));
    }

    private function publish(int $pageId, string $name, string $token): int
    {
        $published = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', sprintf('%s/%d/versions/publish', self::BASE, $pageId), ['version_name' => $name], $token),
            201,
        );

        return $this->asInt($published['version_id'] ?? null);
    }

    private function hasUnpublishedChanges(int $pageId, string $token): bool
    {
        $answer = $this->assertEnvelopeSuccess($this->jsonRequest('GET', sprintf('%s/%d/versions/has-changes', self::BASE, $pageId), null, $token));

        return $answer['has_unpublished_changes'] === true;
    }

    /** @return array<string, mixed> the draft against a version, with both page structures */
    private function comparison(int $pageId, int $versionId, string $token): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf('%s/%d/versions/compare-draft/%d?include_page_json=true', self::BASE, $pageId, $versionId),
            null,
            $token,
        ));
    }

    /** @return array<string, mixed> the snapshot of a version */
    private function versionStructure(int $pageId, int $versionId, string $token): array
    {
        $details = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf('%s/%d/versions/%d?include_page_json=true', self::BASE, $pageId, $versionId),
            null,
            $token,
        ));

        return $this->asArray($details['page_json'] ?? null);
    }

    /**
     * The properties of a page structure; a side of a comparison holds the structure under `page_json`.
     *
     * @param array<string, mixed> $structure
     * @return array<string, mixed>
     */
    private function propertiesOf(array $structure): array
    {
        $json = array_key_exists('page_json', $structure) ? $this->asArray($structure['page_json']) : $structure;

        return $this->asArray($this->asArray($json['page'] ?? null)['properties'] ?? null);
    }

    /** Does the public search (the language the page's title is written in) list the page? */
    private function searchFinds(int $pageId): bool
    {
        $results = $this->service(NavigationSearchService::class)->searchPageMetadataOnly(
            self::TITLE,
            LookupService::PAGE_ACCESS_TYPES_WEB,
            1,
            20,
        );

        foreach ($results as $row) {
            if (($row['page_id'] ?? null) === $pageId) {
                return true;
            }
        }

        return false;
    }
}
