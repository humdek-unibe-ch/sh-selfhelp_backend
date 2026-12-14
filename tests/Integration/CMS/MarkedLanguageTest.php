<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Language;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataWrite\RecordRowWriter;
use App\Service\CMS\LanguageService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Text\RequestLanguage;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marked languages fall back to the effective default (D267, D268) and refuse writes (P2-A5, P2-A6).
 */
final class MarkedLanguageTest extends QaWebTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
    }

    public function testAUserOfAMarkedLanguageReadsTheDefault(): void
    {
        [$defaultId, $markedId] = $this->ensureDefaultAndMarked();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $marked = $this->em->getRepository(Language::class)->find($markedId);
        self::assertInstanceOf(Language::class, $marked);
        $user->setLanguage($marked);
        $this->em->flush();

        $this->loginAs(QaBaselineFixture::QA_USER_EMAIL);
        $requestLanguage = self::getContainer()->get(RequestLanguage::class);
        self::assertInstanceOf(RequestLanguage::class, $requestLanguage);
        self::assertSame($defaultId, $requestLanguage->languageId());
    }

    public function testARequestedMarkedLanguageFallsBack(): void
    {
        [$defaultId, $markedId] = $this->ensureDefaultAndMarked();
        $resolver = self::getContainer()->get(TranslationResolver::class);
        self::assertInstanceOf(TranslationResolver::class, $resolver);
        self::assertSame([$defaultId], $resolver->chain($markedId));

        $this->loginAsQaUser();
        $requestLanguage = self::getContainer()->get(RequestLanguage::class);
        self::assertInstanceOf(RequestLanguage::class, $requestLanguage);
        self::assertSame($defaultId, $requestLanguage->languageId($markedId));
    }

    public function testARequestedMarkedLanguageGivesTheDefaultNotTheUsersLanguage(): void
    {
        $token = $this->loginAsQaAdmin();
        $prefs = self::getContainer()->get(CmsPreferenceService::class);
        self::assertInstanceOf(CmsPreferenceService::class, $prefs);
        $en = $prefs->getEffectiveDefaultLanguageId();

        $de = $this->createLiveLanguage($token, 'qade', 'QA Deutsch');
        $fr = $this->createLiveLanguage($token, 'qafr', 'QA Français');
        $this->markLanguage($token, $fr);
        $this->clearLanguageCaches();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $deLang = $this->em->getRepository(Language::class)->find($de);
        self::assertInstanceOf(Language::class, $deLang);
        $user->setLanguage($deLang);
        $this->em->flush();

        $this->loginAs(QaBaselineFixture::QA_USER_EMAIL);
        $requestLanguage = self::getContainer()->get(RequestLanguage::class);
        self::assertInstanceOf(RequestLanguage::class, $requestLanguage);
        self::assertSame($en, $requestLanguage->languageId($fr), 'A marked request gives the default, not the user language.');
    }

    public function testACellInAMarkedLanguageIsRefused(): void
    {
        [, $markedId] = $this->ensureDefaultAndMarked();
        $writer = self::getContainer()->get(RecordRowWriter::class);
        self::assertInstanceOf(RecordRowWriter::class, $writer);

        $ref = new \ReflectionClass($writer);
        $method = $ref->getMethod('assertTranslationsNameKnownLanguages');
        $method->setAccessible(true);

        try {
            $method->invoke($writer, [
                'section_1' => [['language_id' => $markedId, 'value' => 'nope']],
            ]);
            self::fail('Expected language_unknown');
        } catch (ServiceException $e) {
            self::assertSame('language_unknown', $e->getMessage());
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
        }

        $cells = self::coerceInt($this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM data_cells WHERE id_languages = :lang AND value = :v',
            ['lang' => $markedId, 'v' => 'nope']
        ));
        self::assertSame(0, $cells);
    }

    public function testAMarkedLanguageCannotBecomeTheDefault(): void
    {
        [, $markedId] = $this->ensureDefaultAndMarked();
        $token = $this->loginAsQaAdmin();
        $db = $this->em->getConnection();
        $pageId = self::coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'tpfwb-cms-preferences'"));
        $fieldId = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'default_language_id'"));

        $this->client->request(
            'PUT',
            '/cms-api/v1/admin/pages/' . $pageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['pageData' => new \stdClass(), 'fields' => [['fieldId' => $fieldId, 'content' => (string) $markedId]]])
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $body = $this->asArray(json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame('language_unknown', $body['error'] ?? null);
    }

    /**
     * @return array{0: int, 1: int} default id, marked id
     */
    private function ensureDefaultAndMarked(): array
    {
        $prefs = self::getContainer()->get(CmsPreferenceService::class);
        self::assertInstanceOf(CmsPreferenceService::class, $prefs);
        $defaultId = $prefs->getEffectiveDefaultLanguageId();
        $token = $this->loginAsQaAdmin();
        $markedId = $this->createLiveLanguage($token, 'qa', 'QA Marked');
        self::assertNotSame($defaultId, $markedId);
        $this->markLanguage($token, $markedId);
        $this->clearLanguageCaches();

        return [$defaultId, $markedId];
    }

    private function createLiveLanguage(string $token, string $locale, string $name): int
    {
        $existing = $this->em->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        if ($existing !== null) {
            if ($existing->isDeleted()) {
                $this->client->request(
                    'POST',
                    '/cms-api/v1/admin/languages/' . $existing->getId() . '/restore',
                    [],
                    [],
                    ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
                );
                self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
                $this->em->clear();
            }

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
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return self::asInt(self::jsonGet(
            $this->asArray(json_decode((string) $this->client->getResponse()->getContent(), true)),
            'data',
            'id'
        ));
    }

    private function markLanguage(string $token, int $languageId): void
    {
        $this->client->request(
            'DELETE',
            '/cms-api/v1/admin/languages/' . $languageId,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json']
        );
        $status = $this->client->getResponse()->getStatusCode();
        self::assertTrue(in_array($status, [200, 404], true), (string) $this->client->getResponse()->getContent());
    }

    private function clearLanguageCaches(): void
    {
        $cache = self::getContainer()->get(CacheService::class);
        self::assertInstanceOf(CacheService::class, $cache);
        $cache->withCategory(CacheService::CATEGORY_LANGUAGES)->invalidateAllListsInCategory();
    }
}
