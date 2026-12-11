<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Tests\Controller\Api\V1;

use App\Entity\Language;
use Doctrine\ORM\EntityManagerInterface;

class LanguageControllerTest extends BaseControllerTest
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->entityManager = $em;
    }

    public function testGetAllLanguages(): void
    {
        // Get a user token
        $token = $this->getAdminAccessToken();

        // Make the API request
        $this->client->request(
            'GET',
            '/cms-api/v1/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        
        // Validate response structure
        $content = $this->decodeArray();
        $this->assertArrayHasKey('data', $content);
        $languages = $this->asList($content['data']);
        
        // Validate schema
        $validationErrors = $this->jsonSchemaValidationService->validate(
            $this->decodeObject(),
            'responses/languages/get_languages'
        );
        $this->assertEmpty($validationErrors);
        
        // Every row is a real language: there is no language-independent row, ids start at 1.
        $ids = [];
        $defaults = 0;
        foreach ($languages as $languageRaw) {
            $language = $this->asArray($languageRaw);
            $this->assertNotSame('all', $language['locale'], 'There is no language-independent row.');
            $ids[] = $this->asInt($language['id']);
            if (($language['isDefault'] ?? null) === true) {
                $defaults++;
            }
        }
        sort($ids);
        $this->assertSame(1, $ids[0] ?? null, 'The first real language has id 1.');
        $this->assertSame(1, $defaults, 'Exactly one language is marked isDefault.');
    }

    /**
     * D261: the server marks the CMS default language with `isDefault`; clients read the flag, not the order. The
     * default is set to a language that is not the lowest id, so the mark cannot come from "the first language".
     */
    public function testTheDefaultLanguageIsMarked(): void
    {
        $token = $this->getAdminAccessToken();

        $this->client->request(
            'GET',
            '/cms-api/v1/admin/cms-preferences',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $previous = $this->jsonGet($this->decodeArray(), 'data', 'default_language_id');

        $ids = array_map(
            static fn (Language $language): int => (int) $language->getId(),
            $this->entityManager->getRepository(Language::class)->findAll()
        );
        sort($ids);
        if (count($ids) < 2) {
            $this->client->request(
                'POST',
                '/cms-api/v1/admin/languages',
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['locale' => 'qa-XX', 'language' => 'QA default test', 'csv_separator' => ';'])
            );
            $this->assertResponseIsSuccessful();
            $ids[] = $this->asInt($this->jsonGet($this->decodeArray(), 'data', 'id'));
        }
        $target = max($ids);
        $this->assertNotSame(min($ids), $target, 'The default under test is not the lowest language.');

        try {
            $this->saveCmsDefaultLanguage((string) $target, $token);

            $this->client->request(
                'GET',
                '/cms-api/v1/languages',
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
            );
            $this->assertResponseIsSuccessful();
            $this->assertEmpty($this->jsonSchemaValidationService->validate(
                $this->decodeObject(),
                'responses/languages/get_languages'
            ));
            $languages = $this->asList($this->jsonGet($this->decodeArray(), 'data'));

            $marked = array_values(array_filter(
                $languages,
                static fn (mixed $row): bool => is_array($row) && ($row['isDefault'] ?? null) === true
            ));
            $this->assertCount(1, $marked, 'Exactly one language is marked isDefault.');
            $this->assertSame($target, $this->asInt($this->jsonGet($marked[0], 'id')));
            $this->assertSame($target, $this->asInt($this->jsonGet($languages[0], 'id')), 'The default language is first.');
        } finally {
            $this->saveCmsDefaultLanguage($previous === null ? '' : $this->coerceString($previous), $token);
        }
    }

    public function testAdminGetAllLanguages(): void
    {
        // Get an admin token
        $token = $this->getAdminAccessToken();

        // Make the API request
        $this->client->request(
            'GET',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        
        // Validate response structure
        $content = $this->decodeArray();
        $this->assertArrayHasKey('data', $content);
        $this->assertIsArray($content['data']);
        
        // Validate schema
        $validationErrors = $this->jsonSchemaValidationService->validate(
            $this->decodeObject(),
            'responses/languages/get_languages'
        );
        $this->assertEmpty($validationErrors);    
    }

    public function testAdminCreateUpdateDeleteLanguage(): void
    {
        // Get an admin token
        $token = $this->getAdminAccessToken();

        // Locales must fit languages.locale VARCHAR(5). Longer values pass on a
        // non-strict local MySQL (silent truncate) and 500 on CI's strict mode.
        $createData = [
            'locale' => 'qa-Es',
            'language' => 'Spanish Test',
            'csv_separator' => ';',
        ];

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($createData)
        );

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        
        $content = $this->decodeArray();
        $this->assertArrayHasKey('data', $content);
        
        // Validate schema
        $validationErrors = $this->jsonSchemaValidationService->validate(
            $this->decodeObject(),
            'responses/languages/language'
        );
        $this->assertEmpty($validationErrors);
        
        // Get the created language ID
        $languageId = $this->asInt($this->jsonGet($content, 'data', 'id'));
        
        // 2. Update the language
        $updateData = [
            'locale' => 'qa-Pt',
            'language' => 'Spanish Test Updated',
            'csv_separator' => ';',
        ];

        $this->client->request(
            'PUT',
            '/cms-api/v1/admin/languages/' . $languageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($updateData)
        );

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        
        $content = $this->decodeArray();
        $this->assertArrayHasKey('data', $content);
        $payload = $this->asArray($content['data']);
        $this->assertEquals('qa-Pt', $payload['locale']);
        $this->assertEquals('Spanish Test Updated', $payload['language']);
        
        // 3. Delete the language
        $this->client->request(
            'DELETE',
            '/cms-api/v1/admin/languages/' . $languageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        
        $content = $this->decodeArray();
        $this->assertArrayHasKey('data', $content);
        $this->assertEquals($languageId, $this->jsonGet($content, 'data', 'id'));
        
        // Validate schema
        $validationErrors = $this->jsonSchemaValidationService->validate(
            $this->decodeObject(),
            'responses/languages/language'
        );
        $this->assertEmpty($validationErrors);
        
        // Verify the language is deleted
        $language = $this->entityManager->getRepository(Language::class)->find($languageId);
        $this->assertNull($language);
    }

    /**
     * Language 1 is a real language (the language-independent row is gone, text-store part 1): it reads like any
     * other, with a real locale.
     */
    public function testTheFirstLanguageIsARealLanguage(): void
    {
        $token = $this->getAdminAccessToken();

        $this->client->request(
            'GET',
            '/cms-api/v1/admin/languages/1',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );

        $this->assertResponseIsSuccessful();
        $content = $this->decodeArray();
        $this->assertSame(1, $this->asInt($this->jsonGet($content, 'data', 'id')));
        $this->assertNotSame('all', $this->jsonGet($content, 'data', 'locale'));
    }

    /**
     * `LanguageService` answers an unknown language with the service exception of the 404 (the same status and
     * message as before it stopped throwing HTTP exceptions): read, update and delete.
     */
    public function testAnUnknownLanguageIsNotFound(): void
    {
        $token = $this->getAdminAccessToken();
        $unknownId = 987654;

        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->client->request(
                $method,
                '/cms-api/v1/admin/languages/' . $unknownId,
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                $method === 'PUT' ? (string) json_encode(['locale' => 'qa-Zz', 'language' => 'Unknown']) : null
            );

            $this->assertEquals(404, $this->client->getResponse()->getStatusCode(), $method . ' of an unknown language');
            $content = $this->decodeArray();
            $this->assertEquals('not_found', $content['error'] ?? null, $method . ' of an unknown language');
            $this->assertEquals('Language not found', $content['message'] ?? null, $method . ' of an unknown language');
        }
    }

    /** The three data checks of `LanguageService` answer 400 with their messages; nothing is stored. */
    public function testInvalidLanguageDataIsABadRequest(): void
    {
        $token = $this->getAdminAccessToken();

        $cases = [
            'Locale is required' => ['language' => 'Qa no locale'],
            'Language name is required' => ['locale' => 'qa-Ls'],
            'CSV separator must be a single character' => ['locale' => 'qa-Ls', 'language' => 'Qa long separator', 'csv_separator' => ';;'],
        ];

        foreach ($cases as $message => $body) {
            $this->client->request(
                'POST',
                '/cms-api/v1/admin/languages',
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode($body)
            );

            $this->assertEquals(400, $this->client->getResponse()->getStatusCode(), $message);
            $content = $this->decodeArray();
            $this->assertEquals('bad_request', $content['error'] ?? null, $message);
            $this->assertEquals($message, $content['message'] ?? null, $message);
        }

        $stored = $this->entityManager->getRepository(Language::class)->findOneBy(['locale' => 'qa-Ls']);
        $this->assertNull($stored, 'A refused language is not stored.');
    }

    public function testNonAdminCannotAccessAdminEndpoints(): void
    {
        // Get a regular user token
        $token = 'no-token';

        // Try to access admin endpoint
        $this->client->request(
            'GET',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );

        $response = $this->client->getResponse();
        $this->assertEquals(401, $response->getStatusCode());
    }

    /**
     * Saves `default_language_id` through the admin page save of `sh-cms-preferences`, which clears every server cache.
     */
    private function saveCmsDefaultLanguage(string $content, string $token): void
    {
        $db = $this->entityManager->getConnection();
        $pageId = $this->coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'sh-cms-preferences'"));
        $fieldId = $this->coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'default_language_id'"));

        $this->client->request(
            'PUT',
            '/cms-api/v1/admin/pages/' . $pageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['pageData' => new \stdClass(), 'fields' => [['fieldId' => $fieldId, 'content' => $content]]])
        );
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }
}
