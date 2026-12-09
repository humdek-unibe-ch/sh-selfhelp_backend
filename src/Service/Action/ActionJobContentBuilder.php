<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Entity\Language;
use App\Entity\User;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\Auth\MailTemplateService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\VariableResolverService;
use App\Util\ActionConfig;

/**
 * What a job an action plans says and whom it goes to (contracts C5, C12, C17): the subject and body rendered for one
 * recipient from the translations of the pinned version and the trigger context, the delivery addresses of a mail, and
 * the email, notification and plugin config a job carries.
 *
 * {@see ActionSchedulerService} decides which jobs exist and when they run; this class decides what each of them contains.
 */
class ActionJobContentBuilder extends BaseService
{
    public function __construct(
        private readonly ActionTemplateContextBuilder $templateContextBuilder,
        private readonly MailTemplateService $mailTemplateService,
        private readonly VariableResolverService $variableResolverService,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * Resolve an action subject/body value.
     *
     * Admin-authored subjects/bodies are stored as CMS translation keys (the key based
     * `block_<block key>.job_<job key>.notification.subject`, C17); this maps the key to the
     * recipient's language content of the pinned version, falling back to the effective default
     * language through the translation resolver (an empty text counts as missing).
     * Literal text and `{{...}}` placeholders that are not translation keys
     * pass through unchanged, so the value is always safe to render afterwards.
     */
    private function resolveActionText(ActionSnapshot $snapshot, string $value, User $recipient): string
    {
        if ($value === '') {
            return $value;
        }

        $content = $this->translationResolver->pick(
            $snapshot->translations[$value] ?? [],
            (int) $recipient->getLanguage()?->getId(),
        );

        return $content ?? $value;
    }

    /**
     * Build the structured action template context for one recipient, populating
     * all three documented scopes so every token the picker offers actually
     * resolves at render time (issue #56 v2):
     *  - `recipient.*` from the recipient user + active validation code,
     *  - `record.<field_key>` from the trigger's submitted values (already keyed
     *    by the immutable storage field_key, so it matches the picker tokens),
     *  - `system.*` (+ global values) from {@see VariableResolverService} — the
     *    same source a page/section render uses, so `{{system.*}}` interpolates
     *    identically everywhere.
     *
     * @return array<string, mixed>
     *   The structured context keyed by scope (`recipient`, `record`, `system`).
     */
    private function buildTemplateContext(User $recipient, ActionTriggerContext $context): array
    {
        return $this->templateContextBuilder->buildContext(
            $recipient,
            $this->getActiveValidationCode($recipient),
            $context->submittedValues,
            $this->resolveSystemScope($recipient)
        );
    }

    /**
     * Resolve the `system.*` scope values (project name, date/time, user,
     * platform, maintenance note + global values) via the shared resolver, so
     * action templates interpolate the same `{{system.*}}` set as page/section
     * content. Localised to the recipient's language for global-value
     * translation, falling back to the effective default language.
     *
     * @return array<string, mixed>
     */
    private function resolveSystemScope(User $recipient): array
    {
        $languageId = $recipient->getLanguage()?->getId();
        if (!is_int($languageId) || $languageId <= Language::INDEPENDENT_ID) {
            $languageId = $this->translationResolver->effectiveDefaultLanguageId();
        }

        return $this->variableResolverService->getAllVariables(null, $languageId, true);
    }

    /**
     * The `plugin_config` of a plugin job for one recipient (contract C12): the properties the
     * plugin's schema marks `format: variable-text` get their `{{variables}}` resolved like the
     * texts of core jobs (`{{recipient.*}}`, `{{record.<field>}}`, `{{system.*}}`); every other
     * property is passed on as stored.
     *
     * @param array<string, mixed> $configSchema
     *   The job type's flat JSON Schema.
     * @param array<string, mixed> $storedConfig
     *   The `plugin_config` as the editor saved it.
     *
     * @return array<string, mixed>
     */
    public function renderPluginConfig(array $configSchema, array $storedConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        $properties = $this->asArray($configSchema['properties'] ?? null);
        $rendered = $storedConfig;
        $context = null;

        foreach ($storedConfig as $name => $value) {
            $property = $this->asArray($properties[$name] ?? null);
            if (($property['format'] ?? null) !== 'variable-text' || !is_string($value) || $value === '') {
                continue;
            }

            $context ??= $this->buildTemplateContext($recipient, $triggerContext);
            $rendered[$name] = $this->templateContextBuilder->render($value, $context);
        }

        return $rendered;
    }

    /**
     * Resolve the concrete delivery addresses for an email job.
     *
     * For group/user-targeted actions each recipient user is already iterated,
     * so we deliver to that user's own mailbox. Otherwise the configured
     * recipient template is rendered per recipient and split into addresses.
     *
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated action configuration.
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the email job.
     *
     * @return list<string>
     *   The trimmed, de-duplicated, non-empty recipient addresses.
     */
    public function resolveRecipientAddresses(array $runtimeConfig, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        if (($runtimeConfig[ActionConfig::TARGET_GROUPS] ?? false) === true) {
            return $this->splitAddresses((string) ($recipient->getEmail() ?? ''));
        }

        $context = $this->buildTemplateContext($recipient, $triggerContext);
        $rendered = $this->templateContextBuilder->render(
            $this->asString($notificationConfig[ActionConfig::RECIPIENT] ?? ''),
            $context
        );

        return $this->splitAddresses($rendered);
    }

    /**
     * Split a `;`/`,` separated recipient string into clean, unique addresses.
     *
     * @return list<string>
     */
    private function splitAddresses(string $value): array
    {
        $parts = preg_split('/[;,]/', $value) ?: [];
        $seen = [];
        $addresses = [];
        foreach ($parts as $part) {
            $candidate = trim($part);
            if ($candidate === '') {
                continue;
            }
            $key = strtolower($candidate);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $addresses[] = $candidate;
        }

        return $addresses;
    }

    /**
     * Build the persisted email configuration for a scheduled email job.
     *
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the email job.
     *
     * @return array<string, mixed>
     *   The shared email configuration (without `recipient_emails`, which is set
     *   per address by {@see ActionSchedulerService::scheduleEmailJobs()}).
     */
    public function buildEmailConfig(ActionSnapshot $snapshot, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        // Sender identity defaults to the CMS mail config (sh-mail-config page)
        // so admins control From/Reply-To centrally; the action may still
        // override per notification. Hardcoded fallbacks are a last resort only.
        $global = $this->mailTemplateService->resolveGlobalConfig();
        $fromEmail = $this->firstNonEmpty(
            $this->asString($notificationConfig[ActionConfig::FROM_EMAIL] ?? ''),
            $this->asString($global['from_email'] ?? ''),
            MailTemplateDefaults::FROM_EMAIL
        );
        $fromName = $this->firstNonEmpty(
            $this->asString($notificationConfig[ActionConfig::FROM_NAME] ?? ''),
            $this->asString($global['from_name'] ?? ''),
            MailTemplateDefaults::FROM_NAME
        );
        $replyTo = $this->firstNonEmpty(
            $this->asString($notificationConfig[ActionConfig::REPLY_TO] ?? ''),
            $this->asString($global['reply_to'] ?? ''),
            $fromEmail
        );

        $texts = $this->renderNotificationTexts($snapshot, $notificationConfig, $recipient, $triggerContext);

        return [
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'reply_to' => $replyTo,
            'subject' => $texts['subject'],
            'body' => $texts['body'],
            'attachments' => $this->normalizeAttachments($notificationConfig[ActionConfig::ATTACHMENTS] ?? []),
            'is_html' => true,
            // Normal action mail respects recipient communication preferences (issue #29).
            'delivery_policy' => LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES,
        ];
    }

    /**
     * The subject and body of a job (or reminder) definition of one version of an action, rendered for a recipient: the
     * text keys are looked up in the version's translations and the `{{...}}` placeholders are filled from the trigger
     * context. The planner stores this on the job; "apply text" (C5) stores it again on a queued job.
     *
     * @param array<string, mixed> $element the job or reminder definition (it holds the `notification` section)
     * @return array{subject: string, body: string}
     */
    public function renderTextsOf(ActionSnapshot $snapshot, array $element, User $recipient, ActionTriggerContext $triggerContext): array
    {
        return $this->renderNotificationTexts($snapshot, $this->asAssocArray($element[ActionConfig::NOTIFICATION] ?? null), $recipient, $triggerContext);
    }

    /**
     * @param array<string, mixed> $notificationConfig the `notification` section of a job or reminder
     * @return array{subject: string, body: string}
     */
    private function renderNotificationTexts(ActionSnapshot $snapshot, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        $context = $this->buildTemplateContext($recipient, $triggerContext);

        return [
            'subject' => $this->templateContextBuilder->render(
                $this->resolveActionText($snapshot, $this->asString($notificationConfig[ActionConfig::SUBJECT] ?? ''), $recipient),
                $context
            ),
            'body' => $this->templateContextBuilder->render(
                $this->resolveActionText($snapshot, $this->asString($notificationConfig[ActionConfig::BODY] ?? ''), $recipient),
                $context
            ),
        ];
    }

    /**
     * Return the first non-empty trimmed value, or an empty string.
     */
    private function firstNonEmpty(string ...$values): string
    {
        foreach ($values as $value) {
            $trimmed = trim($value);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }

    /**
     * Build the persisted notification configuration for a scheduled notification job.
     *
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the job.
     *
     * @return array<string, mixed>
     *   The normalized notification configuration stored on the scheduled job.
     */
    public function buildNotificationConfig(ActionSnapshot $snapshot, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        $texts = $this->renderNotificationTexts($snapshot, $notificationConfig, $recipient, $triggerContext);

        return [
            'subject' => $texts['subject'],
            'body' => $texts['body'],
            'url' => $this->asString($notificationConfig[ActionConfig::REDIRECT_URL] ?? ''),
            'notification_type' => $this->asString($notificationConfig[ActionConfig::NOTIFICATION_TYPES] ?? LookupService::NOTIFICATION_TYPES_PUSH_NOTIFICATION),
        ];
    }

    /**
     * Normalize attachment inputs into persisted attachment descriptors.
     *
     * @param mixed $attachments
     *   The raw attachment payload from the action config.
     *
     * @return array<int, array<string, string>>
     *   A list of attachment metadata arrays keyed by filename and path.
     */
    private function normalizeAttachments(mixed $attachments): array
    {
        if (!is_array($attachments)) {
            return [];
        }

        $normalized = [];
        foreach ($attachments as $attachment) {
            if (!is_string($attachment) || trim($attachment) === '') {
                continue;
            }

            $normalized[] = [
                'filename' => basename($attachment),
                'path' => $attachment,
            ];
        }

        return $normalized;
    }

    /**
     * Fetch the first active validation code for the given recipient.
     *
     * @param User $recipient
     *   The user whose validation codes should be inspected.
     *
     * @return string
     *   The first unconsumed validation code, or an empty string if none exist.
     */
    private function getActiveValidationCode(User $recipient): string
    {
        foreach ($recipient->getValidationCodes() as $validationCode) {
            if ($validationCode->getConsumed() === null) {
                return (string) $validationCode->getCode();
            }
        }

        return '';
    }
}
