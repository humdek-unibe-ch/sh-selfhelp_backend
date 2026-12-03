<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\Language;
use App\Repository\PageRepository;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\InterpolationService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;

/**
 * Resolves and renders email templates configured via the `sh-mail-config`
 * CMS page.
 *
 * Resolution order for every value (last wins):
 *   1. Hardcoded constants in {@see MailTemplateDefaults}.
 *   2. `pages_fields_translation` row for the `sh-mail-config` page
 *      (the admin-editable copy seeded by the install migration).
 *   3. Caller-provided overrides (`buildEmailConfig` $overrides argument).
 *
 * The stored subject and body follow the translation chain
 * ({@see TranslationResolver::chain()}): the recipient's language, then the
 * effective default language; an empty stored text counts as missing. The
 * hardcoded constants are used only when nothing is stored: in the first
 * language of the chain that has a shipped locale, else in
 * `MailTemplateDefaults::LOCALES[0]`.
 *
 * All `{{placeholders}}` in the resolved subject + body are then rendered
 * via {@see InterpolationService} (Mustache).
 *
 * @see MailTemplateDefaults
 */
class MailTemplateService
{
    /** @var array{from_email: string|null, from_name: string|null, reply_to: string|null, is_html: bool|null}|null lazy-cached global sender config (request-scoped) */
    private ?array $globalConfig = null;

    /** @var array<string, array{subject: string|null, body: string|null}> */
    private array $typeCache = [];

    private ?int $pageId = null;
    private bool $pageLoaded = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly PageRepository $pageRepository,
        private readonly TranslationResolver $translationResolver,
        private readonly InterpolationService $interpolationService,
        private readonly LoggerInterface $logger,
        private readonly GlobalVariableService $globalVariableService,
    ) {
    }

    /**
     * Build a complete email config array ready to pass to the job scheduler.
     *
     * @param string                $type            One of {@see MailTemplateDefaults::TYPES}.
     * @param array<string, mixed>  $vars            `{{placeholder}}` values for subject + body interpolation.
     * @param array<string, mixed>  $overrides       Caller overrides applied last (e.g. `recipient_emails`).
     * @param string|null           $preferredLocale Recipient locale (the language the texts are read in first); the
     *                                               effective default language follows when a text is missing.
     *
     * @return array<string, mixed> Keys: from_email, from_name, reply_to, is_html, subject, body
     *                              plus any keys passed in $overrides.
     */
    public function buildEmailConfig(string $type, array $vars = [], array $overrides = [], ?string $preferredLocale = null): array
    {
        $global = $this->resolveGlobalConfig();
        $isHtml = $global['is_html'] ?? MailTemplateDefaults::IS_HTML;

        // The recipient's language when the locale names a language of this CMS, then the effective default.
        $requestedLanguageId = $preferredLocale !== null ? $this->getLanguageIdByLocale($preferredLocale) : null;
        $chain = $this->translationResolver->chain($requestedLanguageId ?? 0);

        $template = $this->resolveTemplate($type, $chain);

        $subject = $template['subject'];
        $body    = $template['body'];
        if ($subject === null || $body === null) {
            // Only a text nothing stored provides comes from the code defaults.
            $defaultsLocale = $this->resolveDefaultsLocale($preferredLocale, $requestedLanguageId, $chain);
            $subject ??= MailTemplateDefaults::getSubject($type, $defaultsLocale);
            $body    ??= MailTemplateDefaults::getBody($type, $defaultsLocale);
        }

        $fromEmail = $global['from_email'] ?? MailTemplateDefaults::FROM_EMAIL;
        $fromName  = $global['from_name']  ?? MailTemplateDefaults::FROM_NAME;
        $replyTo   = $global['reply_to']   ?? MailTemplateDefaults::REPLY_TO;

        $context = $this->buildMailContext($vars, $chain[0] ?? null);

        $config = [
            'from_email' => $fromEmail,
            'from_name'  => $fromName,
            'reply_to'   => $replyTo,
            'is_html'    => $isHtml,
            'subject'    => $this->interpolationService->interpolate((string) $subject, $context),
            'body'       => $this->interpolationService->interpolate((string) $body, $context),
            // Account/security mail must reach the user even when they disabled
            // platform emails (issue #29). Welcome mail stays preference-controlled.
            'delivery_policy' => $this->resolveDeliveryPolicy($type),
        ];

        return array_merge($config, $overrides);
    }

    /**
     * Build the interpolation context for a mail template (issue #56 v2).
     *
     * Callers still pass flat `$vars` (`user_name`, `code`, `validation_url`, …);
     * this maps them to the unified CMS namespaces so the mail-config picker
     * (`{{system.user_name}}`, `{{system.user_code}}`, `{{system.special.
     * activation_link}}`, `{{globals.*}}`) resolves at send time. The original
     * flat keys are kept at the top level as a safety net so any
     * admin-customised template still using the old `{{user_name}}` form keeps
     * working during the transition.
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

        // Keep the flat keys too (back-compat for any old `{{user_name}}` copy).
        $context = $vars;
        $context['system'] = $system;

        $globals = $languageId === null ? [] : $this->resolveGlobalValues($languageId);
        if ($globals !== []) {
            $context['globals'] = $globals;
        }

        return $context;
    }

    /**
     * Resolve global values (`sh-global-values`) for the language of the mail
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

        // Global sender fields are stored as "props" on the language-independent row.
        $propsLanguageId = $this->getLanguageIdByLocale(MailTemplateDefaults::PROPS_LOCALE) ?? Language::INDEPENDENT_ID;

        $isHtmlRaw = $this->fetchField($pageId, 'mail_is_html', $propsLanguageId);

        return $this->globalConfig = [
            'from_email' => $this->fetchField($pageId, 'mail_from_email', $propsLanguageId),
            'from_name'  => $this->fetchField($pageId, 'mail_from_name',  $propsLanguageId),
            'reply_to'   => $this->fetchField($pageId, 'mail_reply_to',   $propsLanguageId),
            'is_html'    => $isHtmlRaw !== null
                ? in_array(strtolower($isHtmlRaw), ['1', 'true', 'yes', 'on'], true)
                : null,
        ];
    }

    /**
     * Resolve the stored subject + body of a mail type along the translation
     * chain: the first language that holds a text that is not missing, per part.
     *
     * @param list<int> $chain languages to read, in order (recipient language, effective default)
     * @return array{subject: string|null, body: string|null}
     */
    private function resolveTemplate(string $type, array $chain): array
    {
        $cacheKey = $type . '|' . implode(',', $chain);
        if (isset($this->typeCache[$cacheKey])) {
            return $this->typeCache[$cacheKey];
        }

        $pageId = $this->getPageId();
        if ($pageId === null || $chain === []) {
            return $this->typeCache[$cacheKey] = ['subject' => null, 'body' => null];
        }

        $texts = $this->fetchTexts($pageId, [$type . '_subject', $type . '_body'], $chain);

        return $this->typeCache[$cacheKey] = [
            'subject' => TranslationResolver::pickAlong($texts[$type . '_subject'] ?? [], $chain),
            'body'    => TranslationResolver::pickAlong($texts[$type . '_body'] ?? [], $chain),
        ];
    }

    /**
     * The locale of the hardcoded defaults for a text nothing stored provides:
     * the first language of the chain that has a shipped locale, else the first
     * shipped mail locale.
     *
     * @param list<int> $chain languages to read, in order (recipient language, effective default)
     */
    private function resolveDefaultsLocale(?string $preferredLocale, ?int $requestedLanguageId, array $chain): string
    {
        // The recipient's own locale is the first language of the chain.
        if ($this->isSupportedLocale($preferredLocale)) {
            return $preferredLocale;
        }

        foreach ($chain as $languageId) {
            if ($languageId === $requestedLanguageId) {
                // Its locale is the recipient's, and it is not shipped.
                continue;
            }
            $locale = $this->getLocaleByLanguageId($languageId);
            if ($this->isSupportedLocale($locale)) {
                return $locale;
            }
        }

        return MailTemplateDefaults::LOCALES[0];
    }

    /**
     * @phpstan-assert-if-true string $locale
     */
    private function isSupportedLocale(?string $locale): bool
    {
        return $locale !== null && in_array($locale, MailTemplateDefaults::LOCALES, true);
    }

    private function getPageId(): ?int
    {
        if (!$this->pageLoaded) {
            try {
                $page = $this->pageRepository->findOneBy(['keyword' => MailTemplateDefaults::PAGE_KEYWORD]);
                $this->pageId = $page?->getId();
            } catch (\Throwable $e) {
                $this->logger->warning('MailTemplateService: failed to resolve sh-mail-config page id', [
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
            'SELECT id FROM languages WHERE locale = :locale LIMIT 1',
            ['locale' => $locale]
        );

        return is_numeric($id) ? (int) $id : null;
    }

    private function getLocaleByLanguageId(int $languageId): ?string
    {
        $locale = $this->connection->fetchOne(
            'SELECT locale FROM languages WHERE id = :id LIMIT 1',
            ['id' => $languageId]
        );

        return is_scalar($locale) ? (string) $locale : null;
    }

    private function fetchField(int $pageId, string $fieldName, int $languageId): ?string
    {
        $content = $this->connection->fetchOne(
            'SELECT pft.content
               FROM pages_fields_translation pft
               INNER JOIN fields f ON pft.id_fields = f.id
              WHERE pft.id_pages     = :pageId
                AND f.name           = :fieldName
                AND pft.id_languages = :languageId
              LIMIT 1',
            ['pageId' => $pageId, 'fieldName' => $fieldName, 'languageId' => $languageId]
        );

        if ($content === false || $content === null || $content === '') {
            return null;
        }

        return $this->normalizeText($fieldName, is_scalar($content) ? (string) $content : '');
    }

    /**
     * The stored texts of several fields in several languages, in one query.
     *
     * @param list<string> $fieldNames
     * @param list<int> $languageIds
     * @return array<string, array<int, string>> field name => language id => text (a stored empty text is left out)
     */
    private function fetchTexts(int $pageId, array $fieldNames, array $languageIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT f.name AS field_name, pft.id_languages AS language_id, pft.content AS content
               FROM pages_fields_translation pft
               INNER JOIN fields f ON pft.id_fields = f.id
              WHERE pft.id_pages     = :pageId
                AND f.name           IN (:fieldNames)
                AND pft.id_languages IN (:languageIds)',
            ['pageId' => $pageId, 'fieldNames' => $fieldNames, 'languageIds' => $languageIds],
            ['pageId' => ParameterType::INTEGER, 'fieldNames' => ArrayParameterType::STRING, 'languageIds' => ArrayParameterType::INTEGER]
        );

        $texts = [];
        foreach ($rows as $row) {
            $content = $row['content'] ?? null;
            if (!is_scalar($content) || (string) $content === '') {
                continue;
            }
            $fieldName = is_scalar($row['field_name'] ?? null) ? (string) $row['field_name'] : '';
            $languageId = is_numeric($row['language_id'] ?? null) ? (int) $row['language_id'] : 0;
            $texts[$fieldName][$languageId] = $this->normalizeText($fieldName, (string) $content);
        }

        return $texts;
    }

    private function normalizeText(string $fieldName, string $content): string
    {
        // Subjects should never carry HTML markup.
        if (str_ends_with($fieldName, '_subject')) {
            return html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $content;
    }
}
