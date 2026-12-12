<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Service\Cache\Core\CacheService;
use App\Service\Text\SystemTextResolver;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The precedence of a system text (P3-A1), one test per row of the table: override in the requested language,
 * shipped default for it, override in the default language, shipped default for that, shipped English.
 * `mail.confirm.subject` ships English and German, `web.form_list.add` English only.
 */
#[Group('text-store')]
final class SystemTextPrecedenceTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;

    private const GERMAN = 1;
    private const ENGLISH = 2;
    private const SHIPPED_GERMAN = 'Bitte bestätigen Sie Ihr Konto';
    private const SHIPPED_ENGLISH = 'Please validate your account';

    private SystemTextResolver $resolver;
    private TextStore $texts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = $this->service(SystemTextResolver::class);
        $this->texts = $this->service(TextStore::class);
        $this->writeCmsDefaultLanguage(self::ENGLISH);
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testRow1NoOverrideGermanReadsTheShippedGerman(): void
    {
        $this->assertPick('mail.confirm.subject', self::GERMAN, self::SHIPPED_GERMAN, 'shipped');
    }

    public function testRow2AnEnglishOverrideDoesNotBeatTheShippedGerman(): void
    {
        $this->texts->write(TextStore::OWNER_SYSTEM, 0, 'mail.confirm.subject', self::ENGLISH, 'Confirm now');

        $this->assertPick('mail.confirm.subject', self::GERMAN, self::SHIPPED_GERMAN, 'shipped');
    }

    public function testRow3AGermanOverrideWins(): void
    {
        $this->texts->write(TextStore::OWNER_SYSTEM, 0, 'mail.confirm.subject', self::GERMAN, 'Jetzt bestätigen');

        $this->assertPick('mail.confirm.subject', self::GERMAN, 'Jetzt bestätigen', 'override');
    }

    public function testRow4WithoutShippedGermanTheEnglishOverrideIsInherited(): void
    {
        $this->texts->write(TextStore::OWNER_SYSTEM, 0, 'web.form_list.add', self::ENGLISH, 'Add item');

        $this->assertPick('web.form_list.add', self::GERMAN, 'Add item', 'inherited_override');
    }

    public function testRow5FrenchWithoutShippedFrenchReadsTheShippedEnglishOfTheDefault(): void
    {
        $this->assertPick('mail.confirm.subject', $this->language('fr-CH'), self::SHIPPED_ENGLISH, 'inherited_shipped');
    }

    public function testRow6AResetGermanOverrideFallsBackToTheShippedGerman(): void
    {
        $this->texts->write(TextStore::OWNER_SYSTEM, 0, 'mail.confirm.subject', self::GERMAN, 'Jetzt bestätigen');
        $this->texts->delete(TextStore::OWNER_SYSTEM, 0, 'mail.confirm.subject', self::GERMAN);

        $this->assertPick('mail.confirm.subject', self::GERMAN, self::SHIPPED_GERMAN, 'shipped');
        self::assertSame([], $this->texts->all(TextStore::OWNER_SYSTEM, [0], [self::GERMAN], ['mail.confirm.subject']));
    }

    public function testRow7ANonEnglishDefaultWithoutShippedTextFallsToEnglish(): void
    {
        $french = $this->language('fr-CH');
        $italian = $this->language('it-CH');
        $this->writeCmsDefaultLanguage($french);

        $this->assertPick('mail.confirm.subject', $italian, self::SHIPPED_ENGLISH, 'english');
    }

    private function assertPick(string $key, int $languageId, string $value, string $source): void
    {
        $explained = $this->resolver->explain($key, $languageId);

        self::assertSame($value, $this->resolver->resolve($key, $languageId));
        self::assertSame($value, $explained['value']);
        self::assertSame($source, $explained['source']);
    }

    private function language(string $locale): int
    {
        $db = $this->em->getConnection();
        $db->executeStatement('INSERT INTO languages (locale, language, csv_separator) VALUES (:l, :n, \',\')', ['l' => $locale, 'n' => 'qa_' . $locale]);
        // Raw INSERT bypasses LanguageService::clearLanguageCaches; live_language_ids must not stay stale (fix-3).
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->invalidateAllListsInCategory();

        return (int) $db->lastInsertId();
    }
}
