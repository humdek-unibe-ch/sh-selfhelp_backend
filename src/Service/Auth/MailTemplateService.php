<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Auth;

use App\Http\RequestContext;
use App\Repository\PageRepository;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\InterpolationService;
use App\Service\Core\LookupService;
use App\Service\Text\SystemTextResolver;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Builds the mails of the auth flow.
 *
 * The subject and body of mail type `mail_<name>` are the system texts `mail.<name>.subject` and `mail.<name>.body`
 * (`config/texts/mail.yaml`), picked by {@see SystemTextResolver} in the recipient's language: an override, the
 * shipped default for that language, the default language's override and shipped default, then English. The
 * recipient's language is the language of `$preferredLocale` when it is one of this CMS, else the requested language
 * (`language_id`), else the effective default language.
 *
 * The sender (from email, from name, reply-to, HTML) are properties of the `tpfwb-mail-config` page, with the constants
 * of {@see MailTemplateDefaults} when a property is empty. Caller overrides (`buildEmailConfig` $overrides) win last.
 * All `{{placeholders}}` in the picked subject and body are then rendered via {@see InterpolationService} (Mustache).
 */
class MailTemplateService
{
    /** @var array{from_email: string|null, from_name: string|null, reply_to: string|null, is_html: bool|null}|null lazy-cached global sender config (request-scoped) */
    private ?array $globalConfig = null;

    private ?int $pageId = null;
    private bool $pageLoaded = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly PageRepository $pageRepository,
        private readonly TranslationResolver $translationResolver,
        private readonly InterpolationService $interpolationService,
        private readonly LoggerInterface $logger,
        private readonly GlobalVariableService $globalVariableService,
        private readonly SystemTextResolver $systemTexts,
        private readonly RequestContext $requestContext,
    ) {
    }

    /**
     * Build a complete email config array ready to pass to the job scheduler.
     *
     * @param string                $type            One of {@see MailTemplateDefaults::TYPES}.
     * @param array<string, mixed>  $vars            `{{placeholder}}` values for subject + body interpolation.
     * @param array<string, mixed>  $overrides       Caller overrides applied last (e.g. `recipient_emails`).
     * @param string|null           $preferredLocale Recipient locale: the language the texts are read in when it is one
     *                                               of this CMS.
     *
     * @return array<string, mixed> Keys: from_email, from_name, reply_to, is_html, subject, body
     *                              plus any keys passed in $overrides.
     */
    public function buildEmailConfig(string $type, array $vars = [], array $overrides = [], ?string $preferredLocale = null): array
    {
        $global = $this->resolveGlobalConfig();
        $isHtml = $global['is_html'] ?? MailTemplateDefaults::IS_HTML;

        $languageId = $this->recipientLanguageId($preferredLocale);
        $name = substr($type, strlen('mail_'));
        $subject = html_entity_decode(
            strip_tags($this->systemTexts->resolve('mail.' . $name . '.subject', $languageId)),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        );
        $body = $this->systemTexts->resolve('mail.' . $name . '.body', $languageId);

        $fromEmail = $global['from_email'] ?? MailTemplateDefaults::FROM_EMAIL;
        $fromName  = $global['from_name']  ?? MailTemplateDefaults::FROM_NAME;
        $replyTo   = $global['reply_to']   ?? MailTemplateDefaults::REPLY_TO;

        $context = $this->buildMailContext($vars, $languageId);

        $config = [
            'from_email' => $fromEmail,
            'from_name'  => $fromName,
            'reply_to'   => $replyTo,
            'is_html'    => $isHtml,
            'subject'    => $this->interpolationService->interpolate($subject, $context),
            'body'       => $this->interpolationService->interpolate($body, $context),
            // Account/security mail must reach the user even when they disabled
            // platform emails (issue #29). Welcome mail stays preference-controlled.
            'delivery_policy' => $this->resolveDeliveryPolicy($type),
        ];

        return array_merge($config, $overrides);
    }

    /**
     * Build the interpolation context for a mail template (issue #56 v2).
     *
     * Callers pass flat `$vars` (`user_name`, `code`, `validation_url`, …);
     * this maps them to the unified CMS namespaces so the mail-config picker
     * (`{{system.user_name}}`, `{{system.user_code}}`, `{{system.special.
     * activation_link}}`, `{{globals.*}}`) resolves at send time. Those are the
     * only places a mail template reads a value from: the flat keys are not part
     * of the context, so a template that writes `{{user_name}}` renders it empty.
     *
     * @param array<string, mixed> $vars       Flat caller-provided placeholder values.
     * @param int|null             $languageId Language of the mail (for globals); null when the CMS has no real language.
     * @return array<string, mixed> Mustache context.
     */
    private function buildMailContext(array $vars, ?int $languageId): array
    {
        // Map the flat auth/mail vars to the shared system / system.special scopes.
        $flatToSystem = [
            'user_name' => 'user_name',
            'code'      => 'user_code',
        ];
        $flatToSpecial = [
            'validation_url' => 'activation_link',
            'reset_url'      => 'reset_link',
            'platform_url'   => 'platform_link',
        ];

        $system = [];
        $special = [];
        foreach ($vars as $key => $value) {
            if (isset($flatToSystem[$key])) {
                $system[$flatToSystem[$key]] = $value;
            } elseif (isset($flatToSpecial[$key])) {
                $special[$flatToSpecial[$key]] = $value;
            } else {
                // Unknown caller var: still expose it under system.* for forward use.
                $system[$key] = $value;
            }
        }
        if ($special !== []) {
            $system['special'] = $special;
        }

        $context = ['system' => $system];

        $globals = $languageId === null ? [] : $this->resolveGlobalValues($languageId);
        if ($globals !== []) {
            $context['globals'] = $globals;
        }

        return $context;
    }

    /**
     * Resolve the global values (texts of the owner `global` of the text store) for the language of the mail
     * (a variable missing there reads the effective default's value) so
     * `{{globals.*}}` interpolates in mail templates too.
     *
     * @return array<array-key, mixed> global key => value
     */
    private function resolveGlobalValues(int $languageId): array
    {
        try {
            return $this->globalVariableService->getGlobalVariableValues($languageId);
        } catch (\Throwable $e) {
            $this->logger->warning('MailTemplateService: failed to resolve global values for mail', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Map a mail template type to its scheduled-job delivery policy.
     *
     * Account/security mail (validation, 2FA, password recovery) is
     * `required_system` and bypasses the recipient's email preference. All
     * other types default to `respect_user_preferences`.
     */
    private function resolveDeliveryPolicy(string $type): string
    {
        $requiredSystemTypes = [
            MailTemplateDefaults::TYPE_CONFIRM,
            MailTemplateDefaults::TYPE_2FA,
            MailTemplateDefaults::TYPE_RECOVERY,
            MailTemplateDefaults::TYPE_PASSWORD_CHANGED,
        ];

        return in_array($type, $requiredSystemTypes, true)
            ? LookupService::SCHEDULED_JOB_DELIVERY_POLICY_REQUIRED_SYSTEM
            : LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES;
    }

    /**
     * Resolve global sender configuration shared by all email types.
     *
     * @return array{from_email: string|null, from_name: string|null, reply_to: string|null, is_html: bool|null}
     */
    public function resolveGlobalConfig(): array
    {
        if ($this->globalConfig !== null) {
            return $this->globalConfig;
        }

        $pageId = $this->getPageId();
        if ($pageId === null) {
            return $this->globalConfig = [
                'from_email' => null,
                'from_name'  => null,
                'reply_to'   => null,
                'is_html'    => null,
            ];
        }

        // Global sender fields are page properties (stored once, no language).
        $isHtmlRaw = $this->fetchField($pageId, 'mail_is_html');

        return $this->globalConfig = [
            'from_email' => $this->fetchField($pageId, 'mail_from_email'),
            'from_name'  => $this->fetchField($pageId, 'mail_from_name'),
            'reply_to'   => $this->fetchField($pageId, 'mail_reply_to'),
            'is_html'    => $isHtmlRaw !== null
                ? in_array(strtolower($isHtmlRaw), ['1', 'true', 'yes', 'on'], true)
                : null,
        ];
    }

    /**
     * The language the mail is written in: the recipient's locale when it names a language of this CMS, else the
     * requested language, else the effective default language.
     */
    private function recipientLanguageId(?string $preferredLocale): int
    {
        $languageId = $preferredLocale !== null ? $this->getLanguageIdByLocale($preferredLocale) : null;

        return $languageId ?? $this->requestContext->requestedLanguageId() ?? $this->translationResolver->effectiveDefaultLanguageId();
    }

    private function getPageId(): ?int
    {
        if (!$this->pageLoaded) {
            try {
                $page = $this->pageRepository->findOneBy(['keyword' => MailTemplateDefaults::PAGE_KEYWORD]);
                $this->pageId = $page?->getId();
            } catch (\Throwable $e) {
                $this->logger->warning('MailTemplateService: failed to resolve tpfwb-mail-config page id', [
                    'error' => $e->getMessage(),
                ]);
                $this->pageId = null;
            }
            $this->pageLoaded = true;
        }

        return $this->pageId;
    }

    private function getLanguageIdByLocale(string $locale): ?int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM languages WHERE locale = :locale AND deleted_at IS NULL LIMIT 1',
            ['locale' => $locale]
        );

        return is_numeric($id) ? (int) $id : null;
    }

    private function fetchField(int $pageId, string $fieldName): ?string
    {
        $content = $this->connection->fetchOne(
            'SELECT pp.content
               FROM page_properties pp
               INNER JOIN fields f ON pp.id_fields = f.id
              WHERE pp.id_pages = :pageId
                AND f.name      = :fieldName
              LIMIT 1',
            ['pageId' => $pageId, 'fieldName' => $fieldName]
        );

        if ($content === false || $content === null || $content === '') {
            return null;
        }

        return is_scalar($content) ? (string) $content : null;
    }
}
