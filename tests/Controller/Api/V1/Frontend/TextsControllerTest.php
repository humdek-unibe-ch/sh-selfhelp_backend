<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Service\Cache\Core\CacheService;
use App\Service\JSON\JsonSchemaValidationService;
use App\Tests\Support\QaWebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /texts/{audience}` (P3-A2): the texts of one audience in the request language, public, cached and cleared when
 * an override is written; an unknown audience is not a route.
 */
final class TextsControllerTest extends QaWebTestCase
{
    private const API = '/cms-api/v1/texts/';
    private const GERMAN = 1;

    protected function tearDown(): void
    {
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
        parent::tearDown();
    }

    public function testWebAnswersWebKeysOnly(): void
    {
        $texts = $this->texts('web');

        self::assertArrayHasKey('web.form_list.add', $texts);
        foreach (array_keys($texts) as $key) {
            self::assertStringStartsWith('web.', $key, 'Only web texts (no plugin is enabled in the QA install).');
        }
        $this->assertResponseSchema();
    }

    public function testMobileAnswersMobileKeysOnly(): void
    {
        $texts = $this->texts('mobile');

        self::assertArrayHasKey('mobile.update_required.title', $texts);
        foreach (array_keys($texts) as $key) {
            self::assertStringStartsWith('mobile.', $key);
        }
    }

    public function testTheTextsAreInTheRequestLanguage(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', '/cms-api/v1/admin/texts/system', ['entries' => [
            ['key' => 'web.form_list.add', 'language_id' => self::GERMAN, 'content' => 'Eintrag hinzufügen', 'seen_hash' => ''],
        ]], $admin));

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . 'web?language_id=' . self::GERMAN));
        self::assertSame(self::GERMAN, $data['language_id']);
        self::assertSame('Eintrag hinzufügen', self::asArray($data['texts'])['web.form_list.add']);
    }

    public function testAnOverrideWriteClearsTheCachedTexts(): void
    {
        $before = $this->texts('web', self::GERMAN)['web.form_list.add'];
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', '/cms-api/v1/admin/texts/system', ['entries' => [
            ['key' => 'web.form_list.add', 'language_id' => self::GERMAN, 'content' => 'Neuer Eintrag', 'seen_hash' => ''],
        ]], $this->loginAsQaAdmin()));

        $after = $this->texts('web', self::GERMAN)['web.form_list.add'];
        self::assertNotSame('Neuer Eintrag', $before);
        self::assertSame('Neuer Eintrag', $after, 'The second GET shows the new value.');
    }

    public function testAnUnknownAudienceIsNotFound(): void
    {
        $this->jsonRequest('GET', self::API . 'admin');

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function texts(string $audience, ?int $languageId = null): array
    {
        $path = self::API . $audience . ($languageId !== null ? '?language_id=' . $languageId : '');

        return self::asArray($this->assertEnvelopeSuccess($this->jsonRequest('GET', $path))['texts']);
    }

    private function assertResponseSchema(): void
    {
        $content = json_decode((string) $this->client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($content);
        self::assertSame([], $this->service(JsonSchemaValidationService::class)->validate($content, 'responses/frontend/texts'));
    }
}
