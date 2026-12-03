<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Admin;

use App\Entity\Language;
use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminActionTranslationService;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issue #35: admin action-translation validation rejects deprecated `@user`-style
 * placeholders so action template content can only use the canonical
 * `{{recipient.*}}` / `{{record.*}}` / `{{system.*}}` scopes that
 * {@see \App\Service\Action\ActionTemplateContextBuilder} renders.
 */
final class AdminActionTranslationServiceTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;

    private AdminActionTranslationService $translations;
    private int $actionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->translations = $this->service(AdminActionTranslationService::class);
        $action = (new ActionFactory($this->em))->createImmediateEmailAction('qa_action_legacy_ph_table');
        $this->actionId = (int) $action->getId();
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testBulkCreateRejectsLegacyPlaceholderContent(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_BAD_REQUEST);

        $this->translations->bulkCreateTranslations($this->actionId, [[
            'id_languages' => $this->languageId('en-GB'),
            'translation_key' => 'qa_block.job.email.subject',
            'content' => 'Welcome @user_name',
        ]]);
    }

    public function testBulkCreateAcceptsCanonicalPlaceholderContent(): void
    {
        $result = $this->translations->bulkCreateTranslations($this->actionId, [[
            'id_languages' => $this->languageId('en-GB'),
            'translation_key' => 'qa_block.job.email.subject',
            'content' => 'Welcome {{recipient.user_name}}',
        ]]);

        self::assertNotEmpty($result['created'], 'Canonical {{...}} placeholder content must be accepted and persisted.');
    }

    /**
     * P1-A7: an action text is resolved along the translation chain (the requested language, then the effective default
     * language); a stored empty text counts as missing, and no other language is ever read.
     */
    public function testResolveTranslationFollowsTheChainAndAnEmptyTextFallsThrough(): void
    {
        $german = $this->languageId('de-CH');
        $english = $this->languageId('en-GB');
        $this->writeCmsDefaultLanguage($german);

        $this->translations->bulkCreateTranslations($this->actionId, [
            ['id_languages' => $german, 'translation_key' => 'qa_tf.both', 'content' => 'Beide DE'],
            ['id_languages' => $english, 'translation_key' => 'qa_tf.both', 'content' => 'Both EN'],
            ['id_languages' => $german, 'translation_key' => 'qa_tf.empty_in_english', 'content' => 'Nur Deutsch gefuellt'],
            ['id_languages' => $english, 'translation_key' => 'qa_tf.empty_in_english', 'content' => ''],
            ['id_languages' => $german, 'translation_key' => 'qa_tf.empty_html_in_english', 'content' => 'Deutscher Text'],
            ['id_languages' => $english, 'translation_key' => 'qa_tf.empty_html_in_english', 'content' => '<p></p>'],
            ['id_languages' => $english, 'translation_key' => 'qa_tf.only_english', 'content' => 'Only English'],
        ]);

        self::assertSame('Both EN', $this->translations->resolveTranslation($this->actionId, 'qa_tf.both', $english), 'The requested language wins.');
        self::assertSame('Beide DE', $this->translations->resolveTranslation($this->actionId, 'qa_tf.both', $german));
        self::assertSame('Nur Deutsch gefuellt', $this->translations->resolveTranslation($this->actionId, 'qa_tf.empty_in_english', $english), 'An empty text counts as missing.');
        self::assertSame('Deutscher Text', $this->translations->resolveTranslation($this->actionId, 'qa_tf.empty_html_in_english', $english), 'An empty rich-text wrapper counts as missing.');
        self::assertSame('qa_tf.only_english', $this->translations->resolveTranslation($this->actionId, 'qa_tf.only_english', $german), 'German is the default: English is no step of its chain, so the key is returned.');
        self::assertSame('qa_tf.unknown', $this->translations->resolveTranslation($this->actionId, 'qa_tf.unknown', $english), 'No translation anywhere: the key itself.');

        self::assertSame('Beide DE', $this->translations->resolveTranslationForDefaultLanguage($this->actionId, 'qa_tf.both'));

        // English becomes the default: now it is the step after the requested German.
        $this->writeCmsDefaultLanguage($english);
        self::assertSame('Only English', $this->translations->resolveTranslation($this->actionId, 'qa_tf.only_english', $german));
        self::assertSame('Both EN', $this->translations->resolveTranslationForDefaultLanguage($this->actionId, 'qa_tf.both'));
    }

    private function languageId(string $locale): int
    {
        $language = $this->em->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(
            Language::class,
            $language,
            sprintf('Seeded language "%s" is required. Run: composer test:reset-db', $locale)
        );
        $id = $language->getId();
        self::assertIsInt($id);

        return $id;
    }
}
