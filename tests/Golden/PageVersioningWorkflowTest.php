<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Golden;

use App\Entity\Field;
use App\Entity\Style;
use App\Service\JSON\JsonSchemaValidationService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Golden CMS workflow (Slice 3 / plan §"golden workflow"):
 *
 *   create page -> publish (creates version) -> list versions ->
 *   compare draft against the published version (also with the page
 *   structures for the readable comparison) -> unpublish ->
 *   delete page -> verify it is gone.
 *
 * This proves the page versioning/publishing chain end to end through the
 * public admin API (plan §13: assert domain-visible effects, not internals)
 * and doubles as the cleanup proof for the slice (the page it creates is
 * deleted through the API and DAMA rolls back the transaction afterwards).
 *
 * All data is qa_-prefixed and deterministic (anti-flakiness §9): DAMA wraps
 * each test in a transaction and rolls it back, so the deterministic keyword
 * never collides across runs.
 *
 * The second test is the text store's proof (P1-A5): the words of an option are texts of the option, part of the page
 * version like every other text, so the published page, the preview and an earlier revision each show their own label,
 * and the option keeps its value on all of them.
 */
#[Group('golden')]
final class PageVersioningWorkflowTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_page_versioning_workflow';
    private const URL = '/qa-page-versioning-workflow';

    public function testCreatePublishCompareUnpublishDeletePageLifecycle(): void
    {
        $admin = $this->loginAsQaAdmin();

        // 1. Create the page (web access type, default content page type).
        $created = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => 'web',
            'url' => self::URL,
        ], $admin);
        $pageData = $this->assertEnvelopeSuccess($created, 201);
        self::assertSame(self::KEYWORD, $pageData['keyword'] ?? null, 'Created page keyword mismatch');
        self::assertIsInt($pageData['id'] ?? null, 'Created page must expose an integer id');
        $pageId = (int) $pageData['id'];

        // 2. Publish the current draft -> creates and publishes version 1.
        $published = $this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/versions/publish', $pageId),
            ['version_name' => 'qa_v1'],
            $admin
        );
        $publishData = $this->assertEnvelopeSuccess($published, 201);
        self::assertIsInt($publishData['version_id'] ?? null, 'Publish must return the new version id');
        $versionId = (int) $publishData['version_id'];
        // Contract: the publish response matches its (now-existing) schema.
        $this->assertLastResponseMatchesSchema('responses/admin/page_version_published');

        // 2b. Fetch the version details (covers the page_version_details schema).
        $versionDetails = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/versions/%d', $pageId, $versionId),
            null,
            $admin
        );
        $detailsData = $this->assertEnvelopeSuccess($versionDetails);
        self::assertSame($versionId, $detailsData['id'] ?? null, 'Version details must return the requested version');
        $this->assertLastResponseMatchesSchema('responses/admin/page_version_details');

        // 3. The published version is now visible through the versions list.
        $versions = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/versions', $pageId),
            null,
            $admin
        );
        $versionsData = $this->assertEnvelopeSuccess($versions);
        self::assertTrue(
            $this->versionListContainsId($versionsData, $versionId),
            sprintf('Published version %d must appear in the versions list', $versionId)
        );

        // 4. Compare the live draft against the published version.
        $comparison = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/versions/compare-draft/%d', $pageId, $versionId),
            null,
            $admin
        );
        $comparisonData = $this->assertEnvelopeSuccess($comparison);
        self::assertSame('side_by_side', $comparisonData['format'] ?? null, 'Default comparison format must be side_by_side');
        self::assertArrayHasKey('draft', $comparisonData);
        self::assertArrayHasKey('published_version', $comparisonData);
        self::assertArrayHasKey('diff', $comparisonData);
        self::assertSame($versionId, $this->asArray($comparisonData['published_version'])['id'] ?? null, 'Comparison must reference the published version');

        // 4b. With include_page_json the comparison also carries both page structures and the
        // styles' field titles/types, which the admin uses to describe changes in plain words.
        $readable = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/versions/compare-draft/%d?include_page_json=true', $pageId, $versionId),
            null,
            $admin
        );
        $readableData = $this->assertEnvelopeSuccess($readable);
        $this->assertLastResponseMatchesSchema('responses/admin/page_draft_comparison');
        foreach (['draft', 'published_version'] as $side) {
            $pageJson = $this->asArray($this->asArray($readableData[$side] ?? null)['page_json'] ?? null);
            self::assertSame(self::KEYWORD, $this->asArray($pageJson['page'] ?? null)['keyword'] ?? null, "$side page_json must hold the page structure");
        }
        self::assertArrayHasKey('field_info', $readableData, 'include_page_json must add the field info of the styles');
        self::assertArrayNotHasKey('page_json', $this->asArray($comparisonData['draft'] ?? null), 'Without the flag the response keeps its old shape');

        // 5. Unpublish -> revert to draft mode.
        $unpublished = $this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/versions/unpublish', $pageId),
            null,
            $admin
        );
        $this->assertEnvelopeSuccess($unpublished);
        $this->assertLastResponseMatchesSchema('responses/admin/page_unpublished');

        // 5b. Deleting the version exercises the page_version_deleted schema.
        $versionDeleted = $this->jsonRequest(
            'DELETE',
            sprintf('/cms-api/v1/admin/pages/%d/versions/%d', $pageId, $versionId),
            null,
            $admin
        );
        $this->assertEnvelopeSuccess($versionDeleted);
        $this->assertLastResponseMatchesSchema('responses/admin/page_version_deleted');

        // 6. Delete the page (cleanup through the API) and prove it is gone.
        $deleted = $this->jsonRequest(
            'DELETE',
            sprintf('/cms-api/v1/admin/pages/%d', $pageId),
            null,
            $admin
        );
        $this->assertEnvelopeSuccess($deleted);

        $afterDelete = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d', $pageId),
            null,
            $admin
        );
        $this->assertEnvelope404($afterDelete);
    }

    public function testThePublishedPageThePreviewAndAnEarlierRevisionEachShowTheirOwnOptionLabel(): void
    {
        $admin = $this->loginAsQaAdmin();
        $base = '/cms-api/v1/admin/pages';

        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', $base, [
            'keyword' => 'qa_pv_option_labels',
            'pageAccessTypeCode' => 'web',
            'url' => '/qa-pv-option-labels',
        ], $admin), 201);
        $pageId = $this->coerceInt($page['id']);
        $section = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf('%s/%d/sections/create', $base, $pageId),
            ['styleId' => $this->styleId('select'), 'position' => 10, 'name' => 'qa_pv_select'],
            $admin,
        ), 201);
        $sectionId = $this->coerceInt($section['id']);
        $optionsField = $this->fieldId('options');

        // 1. Two options with a German label each; published as version 1
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', sprintf('%s/%d/sections/%d', $base, $pageId, $sectionId), [
            'contentFields' => [],
            'propertyFields' => [['fieldId' => $optionsField, 'value' => '[{"value":"a"},{"value":"b"}]']],
            'itemTexts' => $this->labels($optionsField, 'Alpha', 'Beta'),
        ], $admin));
        $v1 = $this->publish($pageId, 'qa_pv_labels_1', $admin);

        // 2. The label of the first option changes; published as version 2
        $this->saveLabels($pageId, $sectionId, $optionsField, 'Alpha zwei', 'Beta', $admin);
        $v2 = $this->publish($pageId, 'qa_pv_labels_2', $admin);

        // 3. And once more, in the draft only
        $this->saveLabels($pageId, $sectionId, $optionsField, 'Alpha drei', 'Beta', $admin);

        $keyword = 'qa_pv_option_labels';
        $public = $this->optionsOfPage($this->readPage($keyword, false, $admin));
        $preview = $this->optionsOfPage($this->readPage($keyword, true, $admin));
        self::assertSame([['value' => 'a', 'label' => 'Alpha zwei'], ['value' => 'b', 'label' => 'Beta']], $public, 'The public page shows the published German label.');
        self::assertSame([['value' => 'a', 'label' => 'Alpha drei'], ['value' => 'b', 'label' => 'Beta']], $preview, 'The preview shows the draft label.');

        // The earlier revisions each hold their own texts, under the same option key
        $first = $this->optionTextsOfVersion($pageId, $v1, $admin);
        $second = $this->optionTextsOfVersion($pageId, $v2, $admin);
        self::assertSame(['options.a' => 'Alpha', 'options.b' => 'Beta'], $first, 'Version 1 keeps its own label.');
        self::assertSame(['options.a' => 'Alpha zwei', 'options.b' => 'Beta'], $second, 'Version 2 keeps its own label.');

        // The identity of the options (their values) is the same in all three places
        self::assertSame(['a', 'b'], array_column($public, 'value'));
        self::assertSame(['a', 'b'], array_column($preview, 'value'));
        self::assertSame(['a', 'b'], $this->optionValuesOfVersion($pageId, $v1, $admin));
        self::assertSame(['a', 'b'], $this->optionValuesOfVersion($pageId, $v2, $admin));
    }

    /**
     * @return list<array{fieldId: int, itemId: string, languageId: int, value: string}>
     */
    private function labels(int $fieldId, string $a, string $b): array
    {
        return [
            ['fieldId' => $fieldId, 'itemId' => 'a', 'languageId' => 1, 'value' => $a],
            ['fieldId' => $fieldId, 'itemId' => 'b', 'languageId' => 1, 'value' => $b],
        ];
    }

    private function saveLabels(int $pageId, int $sectionId, int $optionsField, string $a, string $b, string $token): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId), [
            'contentFields' => [],
            'propertyFields' => [],
            'itemTexts' => $this->labels($optionsField, $a, $b),
        ], $token));
    }

    private function publish(int $pageId, string $name, string $token): int
    {
        $published = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', sprintf('/cms-api/v1/admin/pages/%d/versions/publish', $pageId), ['version_name' => $name], $token),
            201,
        );

        return $this->asInt($published['version_id'] ?? null);
    }

    /** @return array<string, mixed> the page as a visitor (published) or an editor (draft preview) gets it in German */
    private function readPage(string $keyword, bool $preview, string $token): array
    {
        $uri = '/cms-api/v1/pages/by-keyword/' . $keyword . '?language_id=1' . ($preview ? '&preview=true' : '');

        return $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $token));
    }

    /**
     * The options of the select of a served page, the way the client draws them.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<array{value: string, label: string}>
     */
    private function optionsOfPage(array $payload): array
    {
        $sections = $this->asList($this->asArray($payload['page'] ?? null)['sections'] ?? null);
        foreach ($sections as $node) {
            $node = $this->asArray($node);
            if (($node['style_name'] ?? null) !== 'select') {
                continue;
            }
            $content = $this->asArray($node['options'] ?? null)['content'] ?? null;
            self::assertIsString($content, 'The select carries its options as the filled property.');
            return array_map(
                fn (mixed $item): array => ['value' => $this->asString($this->asArray($item)['value'] ?? null), 'label' => $this->asString($this->asArray($item)['label'] ?? null)],
                $this->asList(json_decode($content, true, 512, JSON_THROW_ON_ERROR)),
            );
        }
        self::fail('The page has no select.');
    }

    /** @return array<string, mixed> the select node of a version's snapshot */
    private function selectOfVersion(int $pageId, int $versionId, string $token): array
    {
        $details = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/versions/%d?include_page_json=true', $pageId, $versionId),
            null,
            $token,
        ));
        $pageJson = $this->asArray($details['page_json'] ?? null);
        foreach ($this->asList($this->asArray($pageJson['page'] ?? null)['sections'] ?? null) as $node) {
            $node = $this->asArray($node);
            if (($node['style_name'] ?? null) === 'select') {
                return $node;
            }
        }
        self::fail('The version has no select.');
    }

    /** @return array<string, string> the German texts of the select in a version, by key */
    private function optionTextsOfVersion(int $pageId, int $versionId, string $token): array
    {
        $german = $this->asArray($this->jsonGet($this->selectOfVersion($pageId, $versionId, $token), 'translations', 1));
        $texts = [];
        foreach ($german as $key => $entry) {
            if (str_starts_with((string) $key, 'options.')) {
                $texts[(string) $key] = $this->asString($this->asArray($entry)['content'] ?? null);
            }
        }
        ksort($texts);

        return $texts;
    }

    /** @return list<string> */
    private function optionValuesOfVersion(int $pageId, int $versionId, string $token): array
    {
        $stored = $this->asArray($this->selectOfVersion($pageId, $versionId, $token)['properties'] ?? null)['options'] ?? null;
        self::assertIsString($stored, 'The version keeps the stored options.');

        return array_map(
            fn (mixed $item): string => $this->asString($this->asArray($item)['value'] ?? null),
            $this->asList(json_decode($stored, true, 512, JSON_THROW_ON_ERROR)),
        );
    }

    private function styleId(string $name): int
    {
        $style = $this->service(EntityManagerInterface::class)->getRepository(Style::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Style::class, $style);

        return (int) $style->getId();
    }

    private function fieldId(string $name): int
    {
        $field = $this->service(EntityManagerInterface::class)->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return (int) $field->getId();
    }

    /**
     * Validate the most recent client response against a JSON schema. Decodes
     * the raw response body as objects (the validator expects stdClass for
     * "object" schemas) and asserts zero validation errors — proving the
     * controller's live response matches its declared response schema.
     */
    private function assertLastResponseMatchesSchema(string $schemaName): void
    {
        $content = (string) $this->client->getResponse()->getContent();
        $decoded = json_decode($content, false);
        self::assertIsObject($decoded, 'Response body must be a JSON object.');

        $errors = $this->service(JsonSchemaValidationService::class)->validate($decoded, $schemaName);
        self::assertSame([], $errors, sprintf("Response does not match %s:\n%s", $schemaName, implode("\n", $errors)));
    }

    /**
     * The versions list payload shape varies (list vs {versions:[...]}); scan
     * defensively for the published version id rather than coupling to one shape.
     *
     * @param array<string, mixed> $versionsData
     */
    private function versionListContainsId(array $versionsData, int $versionId): bool
    {
        $candidates = $versionsData['versions'] ?? $versionsData;
        if (!is_array($candidates)) {
            return false;
        }

        foreach ($candidates as $version) {
            if (is_array($version) && $this->coerceInt($version['id'] ?? $version['version_id'] ?? 0) === $versionId) {
                return true;
            }
        }

        return false;
    }
}
