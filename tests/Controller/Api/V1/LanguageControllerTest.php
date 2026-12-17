<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Tests\Controller\Api\V1;

use App\Entity\Language;
use App\Service\Core\PublicId;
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
        
        // 3. Mark the language deleted (row stays)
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
        $this->assertTrue($this->jsonGet($content, 'data', 'deleted'));
        $this->assertEmpty($this->jsonSchemaValidationService->validate(
            $this->decodeObject(),
            'responses/admin/languages/delete_language'
        ));

        $language = $this->entityManager->getRepository(Language::class)->find($languageId);
        $this->assertNotNull($language);
        $this->assertNotNull($language->getDeletedAt());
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
            $this->assertEquals('language_not_found', $content['error'] ?? null, $method . ' of an unknown language');
            $this->assertEquals('Language not found', $content['message'] ?? null, $method . ' of an unknown language');
        }
    }

    public function testDeletingALanguageMarksItAndKeepsItsData(): void
    {
        $token = $this->getAdminAccessToken();
        $db = $this->entityManager->getConnection();

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['locale' => 'qa', 'language' => 'QA Marked', 'csv_separator' => ','])
        );
        $this->assertResponseIsSuccessful();
        $languageId = $this->asInt($this->jsonGet($this->decodeArray(), 'data', 'id'));

        $userId = $this->coerceInt($db->fetchOne("SELECT id FROM users WHERE email = 'qa.user@tpfwb.test' LIMIT 1"));
        $this->assertGreaterThan(0, $userId);
        $previousLanguage = $db->fetchOne('SELECT id_languages FROM users WHERE id = :id', ['id' => $userId]);
        $db->executeStatement('UPDATE users SET id_languages = :lang WHERE id = :id', ['lang' => $languageId, 'id' => $userId]);

        $ownerKind = $this->coerceInt($db->fetchOne("SELECT id FROM lookups WHERE type_code = 'textOwnerKinds' AND lookup_code = 'global' LIMIT 1"));
        $db->executeStatement(
            'INSERT INTO texts (id_text_owner_kinds, owner_id, text_key, id_languages, content, updated_at)
             VALUES (:kind, 1, :key, :lang, :content, UTC_TIMESTAMP())',
            ['kind' => $ownerKind, 'key' => 'qa_dbf_mark_text', 'lang' => $languageId, 'content' => 'hello']
        );

        $tableId = $this->coerceInt($db->fetchOne('SELECT id FROM data_tables WHERE deleted_at IS NULL ORDER BY id LIMIT 1'));
        $colId = $this->coerceInt($db->fetchOne('SELECT id FROM data_cols WHERE id_data_tables = :t AND deleted_at IS NULL ORDER BY id LIMIT 1', ['t' => $tableId]));
        $db->executeStatement(
            'INSERT INTO data_rows (id_data_tables, id_users, timestamp, version, public_id) VALUES (:t, :u, UTC_TIMESTAMP(), 1, :p)',
            ['t' => $tableId, 'u' => $userId, 'p' => PublicId::generate()]
        );
        $rowId = $this->coerceInt($db->lastInsertId());
        $db->executeStatement(
            'INSERT INTO data_cells (id_data_rows, id_data_cols, id_languages, value) VALUES (:r, :c, :lang, :v)',
            ['r' => $rowId, 'c' => $colId, 'lang' => $languageId, 'v' => 'cell']
        );

        $usersBefore = $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM users WHERE id_languages = :lang', ['lang' => $languageId]));
        $cellsBefore = $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM data_cells WHERE id_languages = :lang', ['lang' => $languageId]));
        $textsBefore = $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM texts WHERE id_languages = :lang', ['lang' => $languageId]));
        $revisionsBefore = $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM revision_changes WHERE id_languages = :lang', ['lang' => $languageId]));

        $this->client->request(
            'DELETE',
            '/cms-api/v1/admin/languages/' . $languageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $body = $this->decodeArray();
        $this->assertTrue($this->jsonGet($body, 'data', 'deleted'));

        $this->entityManager->clear();
        $language = $this->entityManager->getRepository(Language::class)->find($languageId);
        $this->assertNotNull($language);
        $this->assertNotNull($language->getDeletedAt());
        $this->assertSame($usersBefore, $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM users WHERE id_languages = :lang', ['lang' => $languageId])));
        $this->assertSame($cellsBefore, $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM data_cells WHERE id_languages = :lang', ['lang' => $languageId])));
        $this->assertSame($textsBefore, $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM texts WHERE id_languages = :lang', ['lang' => $languageId])));
        $this->assertSame($revisionsBefore, $this->coerceInt($db->fetchOne('SELECT COUNT(*) FROM revision_changes WHERE id_languages = :lang', ['lang' => $languageId])));

        $db->executeStatement(
            'UPDATE users SET id_languages = :lang WHERE id = :id',
            ['lang' => $previousLanguage !== false ? $previousLanguage : null, 'id' => $userId]
        );
    }

    public function testTheDefaultLanguageCannotBeDeleted(): void
    {
        $token = $this->getAdminAccessToken();
        $this->client->request(
            'GET',
            '/cms-api/v1/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $defaultId = null;
        foreach ($this->asList($this->jsonGet($this->decodeArray(), 'data')) as $row) {
            if (is_array($row) && ($row['isDefault'] ?? null) === true) {
                $defaultId = $this->asInt($row['id']);
                break;
            }
        }
        $this->assertNotNull($defaultId);

        $this->client->request(
            'DELETE',
            '/cms-api/v1/admin/languages/' . $defaultId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertEquals(409, $this->client->getResponse()->getStatusCode());
        $content = $this->decodeArray();
        $this->assertEquals('language_is_default', $content['error'] ?? null);
        $language = $this->entityManager->getRepository(Language::class)->find($defaultId);
        $this->assertNotNull($language);
        $this->assertNull($language->getDeletedAt());
    }

    public function testAMarkedLanguageIsNotFoundByIdForReadOrUpdate(): void
    {
        $token = $this->getAdminAccessToken();
        $languageId = $this->createAndMarkLanguage($token, 'qa', 'QA Hidden');
        $readerToken = $this->loginAsReader();

        foreach ([$token, $readerToken] as $caller) {
            $this->client->request(
                'GET',
                '/cms-api/v1/admin/languages/' . $languageId,
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $caller, 'CONTENT_TYPE' => 'application/json']
            );
            $this->assertEquals(404, $this->client->getResponse()->getStatusCode());
            $this->assertEquals('language_not_found', $this->decodeArray()['error'] ?? null);
        }

        $this->client->request(
            'PUT',
            '/cms-api/v1/admin/languages/' . $languageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['locale' => 'qa', 'language' => 'Changed'])
        );
        $this->assertEquals(404, $this->client->getResponse()->getStatusCode());
        $this->assertEquals('language_not_found', $this->decodeArray()['error'] ?? null);
        $this->entityManager->clear();
        $language = $this->entityManager->getRepository(Language::class)->find($languageId);
        $this->assertSame('QA Hidden', $language?->getLanguage());
    }

    public function testRestoreBringsTheLanguageBack(): void
    {
        $token = $this->getAdminAccessToken();
        $languageId = $this->createAndMarkLanguage($token, 'qa', 'QA Restore');

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/languages/' . $languageId . '/restore',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->jsonGet($this->decodeArray(), 'data', 'restored'));

        $this->client->request(
            'GET',
            '/cms-api/v1/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $locales = [];
        foreach ($this->asList($this->jsonGet($this->decodeArray(), 'data')) as $row) {
            if (is_array($row)) {
                $locales[] = $this->asString($row['locale'] ?? '');
            }
        }
        $this->assertContains('qa', $locales);
    }

    public function testRestoreIsRefusedWhileTheLocaleIsTaken(): void
    {
        $token = $this->getAdminAccessToken();
        $markedId = $this->createAndMarkLanguage($token, 'qa', 'QA Taken Marked');

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['locale' => 'qa', 'language' => 'QA Taken Live', 'csv_separator' => ','])
        );
        $this->assertResponseIsSuccessful();

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/languages/' . $markedId . '/restore',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertEquals(409, $this->client->getResponse()->getStatusCode());
        $this->assertEquals('name_taken', $this->decodeArray()['error'] ?? null);
    }

    public function testListsHideMarkedLanguages(): void
    {
        $token = $this->getAdminAccessToken();
        $this->createAndMarkLanguage($token, 'qa', 'QA List Hidden');
        $readerToken = $this->loginAsReader();

        $this->client->request(
            'GET',
            '/cms-api/v1/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $public = $this->asList($this->jsonGet($this->decodeArray(), 'data'));
        foreach ($public as $row) {
            $this->assertIsArray($row);
            $this->assertNotSame('qa', $row['locale'] ?? null);
            $this->assertArrayNotHasKey('deleted_at', $row);
        }

        $this->client->request(
            'GET',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        foreach ($this->asList($this->jsonGet($this->decodeArray(), 'data')) as $row) {
            $this->assertIsArray($row);
            $this->assertNotSame('qa', $row['locale'] ?? null);
        }

        $this->client->request(
            'GET',
            '/cms-api/v1/admin/languages?deleted=include',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();
        $included = $this->asList($this->jsonGet($this->decodeArray(), 'data'));
        $marked = array_values(array_filter(
            $included,
            static fn (mixed $row): bool => is_array($row) && ($row['locale'] ?? null) === 'qa'
        ));
        $this->assertCount(1, $marked);
        $this->assertNotNull($marked[0]['deleted_at'] ?? null);

        $this->client->request(
            'GET',
            '/cms-api/v1/admin/languages?deleted=include',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $readerToken, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertEquals(403, $this->client->getResponse()->getStatusCode());
        $this->assertEquals('delete_right_required', $this->decodeArray()['error'] ?? null);
    }

    private function createAndMarkLanguage(string $token, string $locale, string $name): int
    {
        $existing = $this->entityManager->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        if ($existing !== null) {
            if ($existing->isDeleted()) {
                return (int) $existing->getId();
            }
            $this->client->request(
                'DELETE',
                '/cms-api/v1/admin/languages/' . $existing->getId(),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
            );
            $this->assertResponseIsSuccessful();
            $this->entityManager->clear();

            return (int) $existing->getId();
        }

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/languages',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['locale' => $locale, 'language' => $name, 'csv_separator' => ','])
        );
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $languageId = $this->asInt($this->jsonGet($this->decodeArray(), 'data', 'id'));

        $this->client->request(
            'DELETE',
            '/cms-api/v1/admin/languages/' . $languageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $this->assertResponseIsSuccessful();

        return $languageId;
    }

    private function loginAsReader(): string
    {
        $this->client->request(
            'POST',
            '/cms-api/v1/auth/login',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'email' => \App\DataFixtures\Test\QaBaselineFixture::readPersonaEmail('admin.language.read'),
                'password' => \App\DataFixtures\Test\QaBaselineFixture::QA_PASSWORD,
            ])
        );
        $this->assertEquals(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $data = $this->asArray(json_decode((string) $this->client->getResponse()->getContent(), true));
        $tokenData = $this->asArray($data['data'] ?? null, 'Login response missing data');

        return $this->asString($tokenData['access_token']);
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
     * Saves `default_language_id` through the admin page save of `tpfwb-cms-preferences`, which clears every server cache.
     */
    private function saveCmsDefaultLanguage(string $content, string $token): void
    {
        $db = $this->entityManager->getConnection();
        $pageId = $this->coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'tpfwb-cms-preferences'"));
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
