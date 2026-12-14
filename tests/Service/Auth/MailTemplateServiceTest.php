<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Http\RequestContext;
use App\Repository\PageRepository;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\Auth\MailTemplateService;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\InterpolationService;
use App\Service\Text\SystemTextCatalogue;
use App\Service\Text\SystemTextResolver;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\NarrowsJson;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The subject and body of a mail are the system texts `mail.<type>.subject` / `.body` (P3-A5), picked in the
 * recipient's language (its locale, else the requested language, else the effective default), then interpolated.
 */
final class MailTemplateServiceTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;
    use NarrowsJson;

    private const GERMAN = 1;
    private const ENGLISH = 2;
    private const ACTIVATION_URL = 'http://localhost:3000/validate/1/token';

    private bool $requestPushed = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writeCmsDefaultLanguage(self::GERMAN);
    }

    protected function tearDown(): void
    {
        if ($this->requestPushed) {
            $this->service(RequestStack::class)->pop();
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testSubjectAndBodyFromSystemTexts(): void
    {
        $this->service(TextStore::class)->write(TextStore::OWNER_SYSTEM, 0, 'mail.confirm.subject', self::GERMAN, 'Jetzt <b>bestätigen</b>, {{system.user_name}}');

        $config = $this->buildConfirm($this->service(MailTemplateService::class), 'de-CH');

        self::assertSame('Jetzt bestätigen, Stefan', $config['subject'], 'The German override, without markup, interpolated.');
        self::assertSame($this->shippedConfirmBody('de-CH'), $config['body'], 'The shipped German body, interpolated.');
        self::assertStringContainsString(self::ACTIVATION_URL, $this->coerceString($config['body']));
        self::assertSame(QaBaselineFixture::QA_USER_EMAIL, $config['recipient_emails']);
    }

    public function testAnOverrideInAnotherLanguageIsNotRead(): void
    {
        $this->service(TextStore::class)->write(TextStore::OWNER_SYSTEM, 0, 'mail.confirm.subject', self::GERMAN, 'Jetzt bestätigen');

        $config = $this->buildConfirm($this->service(MailTemplateService::class), 'en-GB');

        self::assertSame('Please validate your account', $config['subject']);
        self::assertSame($this->shippedConfirmBody('en-GB'), $config['body']);
    }

    public function testAnUnknownRecipientLocaleReadsTheDefaultLanguage(): void
    {
        $config = $this->buildConfirm($this->service(MailTemplateService::class), 'fr-FR');

        self::assertSame('Bitte bestätigen Sie Ihr Konto', $config['subject']);
    }

    public function testWithoutARecipientLocaleTheRequestedLanguageIsRead(): void
    {
        $this->pushRequest(['language_id' => (string) self::ENGLISH]);

        self::assertSame('Please validate your account', $this->buildConfirm($this->service(MailTemplateService::class), null)['subject']);
    }

    public function testWithoutLocaleAndRequestedLanguageTheDefaultLanguageIsRead(): void
    {
        self::assertSame('Bitte bestätigen Sie Ihr Konto', $this->buildConfirm($this->service(MailTemplateService::class), null)['subject']);
    }

    /**
     * Callers pass flat auth vars (`user_name`, `code`); the service maps them onto the `{{system.*}}` namespace the
     * shipped texts use.
     */
    public function testFlatAuthVarsAreMappedToTheSystemNamespace(): void
    {
        $config = $this->service(MailTemplateService::class)->buildEmailConfig(
            MailTemplateDefaults::TYPE_2FA,
            ['user_name' => 'Alice Example', 'code' => '482913'],
            [],
            'en-GB',
        );

        $body = $this->coerceString($config['body']);
        self::assertStringContainsString('Alice Example', $body);
        self::assertStringContainsString('482913', $body);
    }

    /** A text reads `{{system.*}}` and `{{globals.*}}` only: `{{user_name}}` stays empty. */
    public function testATextReadsTheSystemTokensOnlyNeverTheFlatKeys(): void
    {
        $this->service(TextStore::class)->write(
            TextStore::OWNER_SYSTEM,
            0,
            'mail.confirm.body',
            self::GERMAN,
            '<p>flat:{{user_name}}|{{validation_url}} system:{{system.user_name}}|{{system.special.activation_link}}</p>',
        );

        self::assertSame(
            '<p>flat:| system:Stefan|' . self::ACTIVATION_URL . '</p>',
            $this->buildConfirm($this->service(MailTemplateService::class), 'de-CH')['body'],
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
        $service = new MailTemplateService(
            $this->service(Connection::class),
            $this->service(PageRepository::class),
            $this->service(TranslationResolver::class),
            new InterpolationService(),
            new NullLogger(),
            $globals,
            $this->service(SystemTextResolver::class),
            $this->service(RequestContext::class),
        );

        $this->buildConfirm($service, 'en-GB');
        $this->buildConfirm($service, null);

        self::assertSame([self::ENGLISH, self::GERMAN], $languageIds, 'The recipient\'s language, else the effective default.');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildConfirm(MailTemplateService $service, ?string $locale): array
    {
        return $service->buildEmailConfig(
            MailTemplateDefaults::TYPE_CONFIRM,
            ['user_name' => 'Stefan', 'validation_url' => self::ACTIVATION_URL],
            ['recipient_emails' => QaBaselineFixture::QA_USER_EMAIL],
            $locale,
        );
    }

    private function shippedConfirmBody(string $locale): string
    {
        $entry = $this->service(SystemTextCatalogue::class)->entry('mail.confirm.body');
        self::assertNotNull($entry);

        return (new InterpolationService())->interpolate(
            $entry->defaults[$locale],
            ['system' => ['user_name' => 'Stefan', 'special' => ['activation_link' => self::ACTIVATION_URL]]],
        );
    }

    /** @param array<string, string> $query */
    private function pushRequest(array $query): void
    {
        $this->service(RequestStack::class)->push(Request::create('/', 'GET', $query));
        $this->requestPushed = true;
    }
}
