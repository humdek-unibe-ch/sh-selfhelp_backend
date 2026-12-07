<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Repository\PageRepository;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\Auth\MailTemplateService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\InterpolationService;
use App\Tests\Support\NarrowsJson;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MailTemplateServiceTest extends TestCase
{
    use NarrowsJson;

    /** The languages of the test CMS: id => locale. `all` is the language-independent row (id 1). */
    private const LOCALES_BY_LANGUAGE_ID = [1 => 'all', 2 => 'de-CH', 3 => 'en-GB'];

    private const DEFAULT_LANGUAGE_ID = 2;
    private const ENGLISH_LANGUAGE_ID = 3;
    private const OTHER_LANGUAGE_ID = 4;

    /**
     * A GlobalVariableService stub that exposes no globals, so the mail context
     * is driven purely by the caller-provided vars (issue #56 v2).
     */
    private function emptyGlobals(): GlobalVariableService
    {
        $globals = $this->createStub(GlobalVariableService::class);
        $globals->method('getGlobalVariableValues')->willReturn([]);

        return $globals;
    }

    private function resolver(int $effectiveDefault = self::DEFAULT_LANGUAGE_ID): TranslationResolver
    {
        $preferences = $this->createStub(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn($effectiveDefault);

        return new TranslationResolver($preferences);
    }

    /**
     * The `languages` lookups and the stored `sh-mail-config` texts of a CMS with the languages
     * {@see self::LOCALES_BY_LANGUAGE_ID}. The stored-text query honours the language ids and field names it is given, as
     * the real query does, so a language outside the chain is never returned.
     *
     * @param list<array{field_name: string, language_id: int, content: string}> $storedTexts
     */
    private function connection(array $storedTexts = []): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static function (string $sql, array $params = []): string|int|null {
                if (str_contains($sql, 'SELECT id FROM languages')) {
                    $locale = $params['locale'] ?? null;
                    $id = array_search($locale, self::LOCALES_BY_LANGUAGE_ID, true);

                    return $id === false ? null : $id;
                }
                if (str_contains($sql, 'SELECT locale FROM languages')) {
                    $id = $params['id'] ?? null;

                    return is_int($id) ? (self::LOCALES_BY_LANGUAGE_ID[$id] ?? null) : null;
                }

                // The sender fields (`mail_from_email`, ...) are not stored.
                return null;
            }
        );
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) use ($storedTexts): array {
                $languageIds = is_array($params['languageIds'] ?? null) ? $params['languageIds'] : [];
                $fieldNames = is_array($params['fieldNames'] ?? null) ? $params['fieldNames'] : [];

                return array_values(array_filter(
                    $storedTexts,
                    static fn (array $row): bool => in_array($row['language_id'], $languageIds, true)
                        && in_array($row['field_name'], $fieldNames, true),
                ));
            }
        );

        return $connection;
    }

    private function mailConfigPageRepository(): PageRepository
    {
        $page = $this->createStub(Page::class);
        $page->method('getId')->willReturn(77);
        $pageRepository = $this->createStub(PageRepository::class);
        $pageRepository->method('findOneBy')->willReturn($page);

        return $pageRepository;
    }

    /**
     * @param list<array{field_name: string, language_id: int, content: string}> $storedTexts
     */
    private function serviceWithStoredTexts(array $storedTexts, ?GlobalVariableService $globals = null): MailTemplateService
    {
        return new MailTemplateService(
            $this->connection($storedTexts),
            $this->mailConfigPageRepository(),
            $this->resolver(),
            new InterpolationService(),
            $this->createStub(LoggerInterface::class),
            $globals ?? $this->emptyGlobals(),
        );
    }

    /**
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    private function buildConfirm(MailTemplateService $service, ?string $locale, array $vars = []): array
    {
        return $service->buildEmailConfig(
            MailTemplateDefaults::TYPE_CONFIRM,
            $vars + ['user_name' => 'Stefan', 'validation_url' => 'http://localhost:3000/validate/1/token'],
            [],
            $locale,
        );
    }

    public function testBuildEmailConfigPrefersSupportedRecipientLocale(): void
    {
        $connection = $this->createStub(Connection::class);
        $pageRepository = $this->createMock(PageRepository::class);
        $cmsPreferenceService = $this->createMock(CmsPreferenceService::class);
        $logger = $this->createStub(LoggerInterface::class);

        $pageRepository->expects($this->once())
            ->method('findOneBy')
            ->with(['keyword' => MailTemplateDefaults::PAGE_KEYWORD])
            ->willReturn(null);

        // The resolver asks for the effective default; the raw CMS setting is never read by a reader.
        $cmsPreferenceService->expects($this->never())
            ->method('getDefaultLanguageId');
        $cmsPreferenceService->method('getEffectiveDefaultLanguageId')
            ->willReturn(self::DEFAULT_LANGUAGE_ID);

        $service = new MailTemplateService(
            $connection,
            $pageRepository,
            new TranslationResolver($cmsPreferenceService),
            new InterpolationService(),
            $logger,
            $this->emptyGlobals()
        );

        $config = $service->buildEmailConfig(
            MailTemplateDefaults::TYPE_CONFIRM,
            [
                'user_name' => 'Stefan',
                'validation_url' => 'http://localhost:3000/validate/1/token',
            ],
            ['recipient_emails' => QaBaselineFixture::QA_USER_EMAIL],
            'de-CH'
        );

        $this->assertSame(
            MailTemplateDefaults::getSubject(MailTemplateDefaults::TYPE_CONFIRM, 'de-CH'),
            $config['subject']
        );
        // The confirm template now renders the one-time link via the namespaced
        // `{{system.special.activation_link}}` token; the caller still passes the
        // flat `validation_url`, which the service maps into that scope.
        $this->assertStringContainsString('http://localhost:3000/validate/1/token', $this->coerceString($config['body']));
        $this->assertSame(QaBaselineFixture::QA_USER_EMAIL, $config['recipient_emails']);
    }

    public function testBuildEmailConfigFallsBackToEffectiveDefaultWhenRecipientLocaleIsUnsupported(): void
    {
        $pageRepository = $this->createMock(PageRepository::class);
        $cmsPreferenceService = $this->createMock(CmsPreferenceService::class);
        $logger = $this->createStub(LoggerInterface::class);

        $pageRepository->expects($this->once())
            ->method('findOneBy')
            ->with(['keyword' => MailTemplateDefaults::PAGE_KEYWORD])
            ->willReturn(null);

        $cmsPreferenceService->expects($this->never())
            ->method('getDefaultLanguageId');
        $cmsPreferenceService->expects($this->atLeastOnce())
            ->method('getEffectiveDefaultLanguageId')
            ->willReturn(self::DEFAULT_LANGUAGE_ID);

        // `fr-FR` is no language of this CMS: the texts come from the effective default language (de-CH here).
        $service = new MailTemplateService(
            $this->connection(),
            $pageRepository,
            new TranslationResolver($cmsPreferenceService),
            new InterpolationService(),
            $logger,
            $this->emptyGlobals()
        );

        $config = $service->buildEmailConfig(
            MailTemplateDefaults::TYPE_WELCOME,
            [
                'user_name' => 'Stefan',
                'platform_url' => 'http://localhost:3000/',
            ],
            ['recipient_emails' => QaBaselineFixture::QA_USER_EMAIL],
            'fr-FR'
        );

        $this->assertSame(
            MailTemplateDefaults::getSubject(MailTemplateDefaults::TYPE_WELCOME, 'de-CH'),
            $config['subject']
        );
        // Welcome template renders the home link via `{{system.special.platform_link}}`.
        $this->assertStringContainsString('http://localhost:3000/', $this->coerceString($config['body']));
    }

    /**
     * Issue #56 v2 golden test: callers still pass flat auth vars
     * (`user_name`, `code`), and the service maps them onto the unified
     * `{{system.*}}` namespace the mail-config picker offers, so the seeded
     * templates (which now use `{{system.user_name}}` / `{{system.user_code}}`)
     * render correctly. This pins the flat→namespaced bridge that keeps the auth
     * mail flow working after the token rewrite.
     */
    public function testBuildEmailConfigMapsFlatAuthVarsToSystemNamespace(): void
    {
        $pageRepository = $this->createStub(PageRepository::class);
        $logger = $this->createStub(LoggerInterface::class);

        $pageRepository->method('findOneBy')->willReturn(null);

        $service = new MailTemplateService(
            $this->createStub(Connection::class),
            $pageRepository,
            $this->resolver(),
            new InterpolationService(),
            $logger,
            $this->emptyGlobals()
        );

        $config = $service->buildEmailConfig(
            MailTemplateDefaults::TYPE_2FA,
            [
                'user_name' => 'Alice Example',
                'code' => '482913',
            ],
            [],
            'en-GB'
        );

        $body = $this->coerceString($config['body']);
        $this->assertStringContainsString('Alice Example', $body, '{{system.user_name}} must resolve from the flat user_name var.');
        $this->assertStringContainsString('482913', $body, '{{system.user_code}} must resolve from the flat code var.');
    }

    /**
     * A mail template reads its values from `{{system.*}}` and `{{globals.*}}` only. The flat keys the callers pass
     * (`user_name`, `validation_url`) are mapped into `system`; they are not a second place to read them from, so a
     * template that still writes `{{user_name}}` does not get the name.
     */
    public function testATemplateReadsTheSystemTokensOnlyNeverTheFlatKeys(): void
    {
        $body = MailTemplateDefaults::TYPE_CONFIRM . '_body';
        $service = $this->serviceWithStoredTexts([
            [
                'field_name' => $body,
                'language_id' => self::DEFAULT_LANGUAGE_ID,
                'content' => '<p>flat:{{user_name}}|{{validation_url}} system:{{system.user_name}}|{{system.special.activation_link}}</p>',
            ],
        ]);

        $config = $this->buildConfirm($service, 'de-CH');

        $this->assertSame(
            '<p>flat:| system:Stefan|http://localhost:3000/validate/1/token</p>',
            $config['body'],
            '{{user_name}} stays unreplaced (empty); {{system.user_name}} is replaced.',
        );
    }

    /**
     * The stored subject and body follow the one translation chain (the recipient's language, then the effective default
     * language), part by part: an effectively empty body in the recipient's language falls through to the default's body
     * while the subject the recipient's language does have is kept.
     */
    public function testStoredTextsFollowTheTranslationChainPartByPart(): void
    {
        $subject = MailTemplateDefaults::TYPE_CONFIRM . '_subject';
        $body = MailTemplateDefaults::TYPE_CONFIRM . '_body';
        $service = $this->serviceWithStoredTexts([
            ['field_name' => $subject, 'language_id' => self::ENGLISH_LANGUAGE_ID, 'content' => 'Subject of the recipient language'],
            ['field_name' => $subject, 'language_id' => self::DEFAULT_LANGUAGE_ID, 'content' => 'Betreff der Standardsprache'],
            ['field_name' => $body, 'language_id' => self::ENGLISH_LANGUAGE_ID, 'content' => '<p></p>'],
            ['field_name' => $body, 'language_id' => self::DEFAULT_LANGUAGE_ID, 'content' => '<p>Hallo {{system.user_name}}</p>'],
        ]);

        $config = $this->buildConfirm($service, 'en-GB');

        $this->assertSame('Subject of the recipient language', $config['subject']);
        $this->assertSame('<p>Hallo Stefan</p>', $config['body'], 'An empty rich-text wrapper counts as missing.');
    }

    public function testAnEmptyStoredTextFallsThroughAndAnotherLanguageIsNeverRead(): void
    {
        $subject = MailTemplateDefaults::TYPE_CONFIRM . '_subject';
        $service = $this->serviceWithStoredTexts([
            ['field_name' => $subject, 'language_id' => self::ENGLISH_LANGUAGE_ID, 'content' => ''],
            ['field_name' => $subject, 'language_id' => self::DEFAULT_LANGUAGE_ID, 'content' => 'Betreff der Standardsprache'],
            ['field_name' => $subject, 'language_id' => self::OTHER_LANGUAGE_ID, 'content' => 'Subject of another language'],
        ]);

        $this->assertSame('Betreff der Standardsprache', $this->buildConfirm($service, 'en-GB')['subject']);
    }

    /**
     * A text nothing stored provides comes from the code defaults, in the locale of the recipient when it is shipped:
     * the stored subject stays, the body is the shipped English one, the same as when nothing is stored at all.
     */
    public function testATextNothingStoredProvidesComesFromTheCodeDefaultsInTheRecipientLocale(): void
    {
        $subject = MailTemplateDefaults::TYPE_CONFIRM . '_subject';
        $onlyTheSubjectStored = $this->serviceWithStoredTexts([
            ['field_name' => $subject, 'language_id' => self::DEFAULT_LANGUAGE_ID, 'content' => 'Betreff der Standardsprache'],
        ]);
        $nothingStored = $this->serviceWithStoredTexts([]);

        $config = $this->buildConfirm($onlyTheSubjectStored, 'en-GB');
        $allDefaults = $this->buildConfirm($nothingStored, 'en-GB');

        $this->assertSame('Betreff der Standardsprache', $config['subject']);
        $this->assertSame(
            MailTemplateDefaults::getSubject(MailTemplateDefaults::TYPE_CONFIRM, 'en-GB'),
            $allDefaults['subject'],
        );
        $this->assertSame($allDefaults['body'], $config['body'], 'The missing body is the shipped English default.');
        $this->assertNotSame(
            $this->buildConfirm($nothingStored, 'de-CH')['body'],
            $allDefaults['body'],
            'The two shipped locales differ, so the check above is not vacuous.',
        );
    }

    public function testWithoutARecipientLocaleTheEffectiveDefaultLanguageIsRead(): void
    {
        $subject = MailTemplateDefaults::TYPE_CONFIRM . '_subject';
        $service = $this->serviceWithStoredTexts([
            ['field_name' => $subject, 'language_id' => self::DEFAULT_LANGUAGE_ID, 'content' => 'Betreff der Standardsprache'],
            ['field_name' => $subject, 'language_id' => self::ENGLISH_LANGUAGE_ID, 'content' => 'Subject of the recipient language'],
        ]);

        $this->assertSame('Betreff der Standardsprache', $this->buildConfirm($service, null)['subject']);

        // Nothing stored: the code defaults in the locale of the effective default language (de-CH here).
        $this->assertSame(
            MailTemplateDefaults::getSubject(MailTemplateDefaults::TYPE_CONFIRM, 'de-CH'),
            $this->buildConfirm($this->serviceWithStoredTexts([]), null)['subject'],
        );
    }

    public function testGlobalValuesAreReadInTheLanguageOfTheMail(): void
    {
        $languageIds = [];
        $globals = $this->createStub(GlobalVariableService::class);
        $globals->method('getGlobalVariableValues')->willReturnCallback(
            static function (int $languageId) use (&$languageIds): array {
                $languageIds[] = $languageId;

                return [];
            }
        );
        $service = $this->serviceWithStoredTexts([], $globals);

        $this->buildConfirm($service, 'en-GB');
        $this->buildConfirm($service, null);

        $this->assertSame(
            [self::ENGLISH_LANGUAGE_ID, self::DEFAULT_LANGUAGE_ID],
            $languageIds,
            'The recipient\'s language when the locale names a language of this CMS, else the effective default.',
        );
    }
}
