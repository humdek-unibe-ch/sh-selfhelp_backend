<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Action;

use App\Entity\Action;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Language;
use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Plugin\Lookup\LookupPolicyRegistry;
use App\Repository\DataTableRepository;
use App\Repository\LanguageRepository;
use App\Repository\LookupRepository;
use App\Repository\PagePropertyRepository;
use App\Repository\PageRepository;
use App\Repository\SectionPropertyRepository;
use App\Repository\UserRepository;
use App\Service\Action\ActionConditionEvaluatorService;
use App\Util\ActionConfig;
use App\Service\Action\ActionConfigRuntimeService;
use App\Service\Action\ActionJobContentBuilder;
use App\Service\Action\ActionScheduleCalculatorService;
use App\Service\Action\ActionSchedulerService;
use App\Service\Action\ActionSnapshot;
use App\Service\Action\ActionTemplateContextBuilder;
use App\Service\Action\ActionTriggerContext;
use App\Service\Action\ConditionOutcome;
use App\Service\Auth\MailTemplateService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\InterpolationService;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\UserClock;
use App\Service\Core\VariableResolverService;
use App\Service\Text\PropertyStore;
use App\Tests\Support\NarrowsJson;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Unit test for the action scheduler. With the calculators and evaluators stubbed, the scheduler must map an
 * email-notification action job of a pinned version into an `email`-typed scheduled job for each resolved recipient,
 * resolve its texts from the version's translations and the trigger context, and say where each job came from.
 */
final class ActionSchedulerServiceTest extends TestCase
{
    use NarrowsJson;

    private \DateTimeImmutable $executionDate;

    protected function setUp(): void
    {
        $this->executionDate = new \DateTimeImmutable('2026-01-01 10:00:00', new \DateTimeZone('UTC'));
    }

    public function testEmailNotificationJobIsScheduledAsEmailTypeForEachRecipient(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'QA subject',
            ActionConfig::BODY => 'QA body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);
        $context = $this->context();
        $action = $this->createStub(Action::class);

        $user = $this->user(42, 'qa.recipient@selfhelp.test', 'QA Recipient');
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($user);

        $scheduledJob = $this->createStub(ScheduledJob::class);
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->expects(self::once())
            ->method('scheduleJobStrict')
            ->with(
                self::callback(function (array $jobData) use ($action, $context): bool {
                    return $jobData['type'] === LookupService::JOB_TYPES_EMAIL
                        && $jobData['user_id'] === 42
                        && $jobData['action'] === $action
                        && $jobData['action_ref'] === 'action:1@v3'
                        && $jobData['record_ref'] === 'record:200@v1'
                        && $jobData['subject_user_id'] === 42
                        && $jobData['dataTable'] === $context->dataTable
                        && $jobData['dataRow'] === $context->dataRow
                        && (self::asArray($jobData['email_config'] ?? [])['recipient_emails'] ?? null) === 'qa.recipient@selfhelp.test'
                        && self::asArray($jobData['position'] ?? [])['block_key'] === 'bk1'
                        && self::asArray($jobData['position'] ?? [])['job_key'] === 'jk1';
                }),
                LookupService::TRANSACTION_BY_BY_SYSTEM,
            )
            ->willReturn($scheduledJob);

        $result = $this->scheduler($jobScheduler, $userRepository, action: $action)
            ->schedule($this->snapshot($config), $config, $context, [42], null);

        self::assertCount(1, $result->jobs);
        self::assertSame($scheduledJob, $result->jobs[0]->job);
    }

    public function testMultipleRecipientsFanOutIntoOneJobPerRecipient(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'QA subject',
            ActionConfig::BODY => 'Hello {{recipient.name}}',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $userA = $this->user(42, 'qa.a@selfhelp.test', 'QA A');
        $userB = $this->user(43, 'qa.b@selfhelp.test', 'QA B');
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturnCallback(
            static fn (mixed $id): ?User => match ($id) {
                42 => $userA,
                43 => $userB,
                default => null,
            }
        );

        // One scheduleJobStrict() call per recipient, each carrying that recipient's email.
        $capturedRecipients = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->expects(self::exactly(2))
            ->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$capturedRecipients): bool {
                $capturedRecipients[] = self::asArray($jobData['email_config'] ?? [])['recipient_emails'] ?? null;

                return $jobData['type'] === LookupService::JOB_TYPES_EMAIL;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        $result = $this->scheduler($jobScheduler, $userRepository)
            ->schedule($this->snapshot($config), $config, $this->context(), [42, 43], null);

        self::assertCount(2, $result->jobs, 'Two recipients must fan out into two scheduled jobs.');
        self::assertEqualsCanonicalizing(
            ['qa.a@selfhelp.test', 'qa.b@selfhelp.test'],
            $capturedRecipients,
            'Each fanned-out job must target exactly one recipient email.'
        );
    }

    public function testUnknownRecipientIsSkippedWithoutScheduling(): void
    {
        $config = $this->config([]);

        // Recipient id resolves to no user: nothing is planned and the account says why.
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn(null);

        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->expects(self::never())->method('scheduleJobStrict');

        $result = $this->scheduler($jobScheduler, $userRepository)
            ->schedule($this->snapshot($config), $config, $this->context(), [999], null);

        self::assertSame([], $result->jobs);
        $jobAccount = self::asArray(self::asList(self::asArray($result->blocks[0] ?? null)['jobs'] ?? null)[0] ?? null);
        self::assertSame('no_recipient', $jobAccount['reason'] ?? null);
    }

    public function testLiteralExtraAddressFansOutIntoOwnUnlinkedEmailJob(): void
    {
        // Mirrors the reported case: "{{recipient.email}};qa.therapist@selfhelp.test".
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'QA subject',
            ActionConfig::BODY => 'QA body',
            ActionConfig::RECIPIENT => '{{recipient.email}};qa.therapist@selfhelp.test',
        ]);

        $user = $this->user(42, 'qa.recipient@selfhelp.test', 'QA Recipient');
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        // The extra hardcoded address belongs to no user.
        $userRepository->method('findOneBy')->willReturn(null);

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->expects(self::exactly(2))
            ->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $emailConfig = self::asArray($jobData['email_config'] ?? []);
                $recipients = self::asList($jobData['recipients'] ?? []);
                $first = self::asArray($recipients[0] ?? []);
                $captured[] = [
                    'email' => $emailConfig['recipient_emails'] ?? null,
                    'user_id' => $jobData['user_id'] ?? null,
                    'snapshot_user_id' => $first['user_id'] ?? null,
                    'resolved_from' => $first['resolved_from'] ?? null,
                ];

                return $jobData['type'] === LookupService::JOB_TYPES_EMAIL;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        $result = $this->scheduler($jobScheduler, $userRepository)
            ->schedule($this->snapshot($config), $config, $this->context(), [42], null);

        self::assertCount(2, $result->jobs, 'Recipient template + one hardcoded address must fan out into two jobs.');

        $primary = self::asArray($captured[0] ?? null);
        $extra = self::asArray($captured[1] ?? null);

        // {{recipient.email}} must NOT collapse to empty; the leading address is
        // the resolved recipient, the second is the external therapist mailbox.
        self::assertSame('qa.recipient@selfhelp.test', $primary['email'] ?? null);
        self::assertSame(42, $primary['user_id'] ?? null, 'Primary recipient job keeps the action recipient user id.');
        self::assertSame(42, $primary['snapshot_user_id'] ?? null);
        self::assertSame('user_email', $primary['resolved_from'] ?? null);

        self::assertSame('qa.therapist@selfhelp.test', $extra['email'] ?? null);
        self::assertNull($extra['user_id'], 'External address job is unlinked from any user.');
        self::assertNull($extra['snapshot_user_id']);
        self::assertSame('external_email', $extra['resolved_from'] ?? null);
    }

    public function testSenderIdentityFallsBackToMailConfigNotHardcodedDefaults(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'QA subject',
            ActionConfig::BODY => 'QA body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
            // from_email/from_name/reply_to intentionally omitted.
        ]);

        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', null));

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $captured = self::asArray($jobData['email_config'] ?? []);

                return true;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        // Admin-configured mail config (sh-mail-config page) drives From/Reply-To.
        $mailTemplate = $this->createStub(MailTemplateService::class);
        $mailTemplate->method('resolveGlobalConfig')->willReturn([
            'from_email' => 'qa.clinic@selfhelp.test',
            'from_name' => 'Clinic Team',
            'reply_to' => 'qa.support@selfhelp.test',
            'is_html' => true,
        ]);

        $this->scheduler($jobScheduler, $userRepository, mailTemplate: $mailTemplate)
            ->schedule($this->snapshot($config), $config, $this->context(), [42], null);

        // From/Reply-To come from the admin mail config, NOT the hardcoded
        // MailTemplateDefaults sender (MailTemplateDefaults::FROM_EMAIL / FROM_NAME).
        self::assertSame('qa.clinic@selfhelp.test', $captured['from_email'] ?? null);
        self::assertSame('Clinic Team', $captured['from_name'] ?? null);
        self::assertSame('qa.support@selfhelp.test', $captured['reply_to'] ?? null);
    }

    public function testEmailSubjectAndBodyAreResolvedFromTranslationKeys(): void
    {
        // The admin UI stores subject/body as CMS translation keys, not text; the pinned version carries the texts.
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'block_bk1.job_jk1.notification.subject',
            ActionConfig::BODY => 'block_bk1.job_jk1.notification.body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $user = $this->user(42, 'qa.recipient@selfhelp.test', null, languageId: 2);
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($user);

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $captured = self::asArray($jobData['email_config'] ?? []);

                return true;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        $snapshot = $this->snapshot($config, [
            'block_bk1.job_jk1.notification.subject' => [2 => 'Welcome to the clinic', 3 => 'Willkommen in der Klinik'],
            'block_bk1.job_jk1.notification.body' => [2 => 'Your appointment is confirmed.', 3 => 'Ihr Termin ist bestaetigt.'],
        ]);

        $this->scheduler($jobScheduler, $userRepository)
            ->schedule($snapshot, $config, $this->context(), [42], null);

        // The persisted email config carries the resolved translated text, not the raw translation keys.
        self::assertSame('Welcome to the clinic', $captured['subject'] ?? null);
        self::assertSame('Your appointment is confirmed.', $captured['body'] ?? null);
    }

    /**
     * The text of an action mail follows the one translation chain: the recipient's language, then the effective default
     * language (C1). An empty stored text counts as missing, and no other language is ever read.
     */
    public function testAnEmptyOrMissingTextInTheRecipientLanguageFallsThroughToTheEffectiveDefault(): void
    {
        $recipientLanguageId = 3;
        $effectiveDefaultLanguageId = 2;
        $otherLanguageId = 4;

        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'block_bk1.job_jk1.notification.subject',
            ActionConfig::BODY => 'block_bk1.job_jk1.notification.body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', null, languageId: $recipientLanguageId));

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $captured = self::asArray($jobData['email_config'] ?? []);

                return true;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        $snapshot = $this->snapshot($config, [
            // Stored but empty in the recipient's language: falls through to the default.
            'block_bk1.job_jk1.notification.subject' => [
                $recipientLanguageId => '',
                $effectiveDefaultLanguageId => 'Default subject',
                $otherLanguageId => 'Subject in another language',
            ],
            // Not stored in the recipient's language at all: the default, never the other language.
            'block_bk1.job_jk1.notification.body' => [
                $effectiveDefaultLanguageId => 'Default body',
                $otherLanguageId => 'Body in another language',
            ],
        ]);

        $this->scheduler($jobScheduler, $userRepository)
            ->schedule($snapshot, $config, $this->context(), [42], null);

        self::assertSame('Default subject', $captured['subject'] ?? null);
        self::assertSame('Default body', $captured['body'] ?? null);
    }

    public function testATextInTheRecipientLanguageWinsOverTheEffectiveDefault(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'block_bk1.job_jk1.notification.subject',
            ActionConfig::BODY => 'QA body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', null, languageId: 3));

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $captured = self::asArray($jobData['email_config'] ?? []);

                return true;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        $snapshot = $this->snapshot($config, [
            'block_bk1.job_jk1.notification.subject' => [2 => 'Default subject', 3 => 'Recipient subject'],
        ]);

        $this->scheduler($jobScheduler, $userRepository)
            ->schedule($snapshot, $config, $this->context(), [42], null);

        self::assertSame('Recipient subject', $captured['subject'] ?? null);
    }

    /**
     * Issue #56 v2 golden test: an action email authored with the picker's `record.<field_key>` and `system.*` tokens
     * must actually resolve at render time, not just `recipient.*`. `record.*` comes from the trigger's submitted values
     * (keyed by the immutable field_key) and `system.*` from the shared VariableResolverService.
     */
    public function testEmailSubjectAndBodyResolveRecordAndSystemScopes(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'Re: {{record.section_230}}',
            ActionConfig::BODY => 'Hi {{recipient.name}}, you logged "{{record.section_230}}" on {{system.project_name}}.',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', 'QA Recipient'));

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $captured = self::asArray($jobData['email_config'] ?? []);

                return true;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        // system.* resolves through the same service a page/section render uses.
        $variableResolver = $this->createStub(VariableResolverService::class);
        $variableResolver->method('getAllVariables')->willReturn([
            'project_name' => 'QA Clinic',
            'current_datetime' => '2026-01-01 10:00:00',
        ]);

        // Submitted values are keyed by the immutable storage field_key, exactly matching the picker's tokens.
        $context = $this->context(['section_230' => 'Felt calm today', 'record_id' => 200]);

        $this->scheduler($jobScheduler, $userRepository, variables: $variableResolver)
            ->schedule($this->snapshot($config), $config, $context, [42], null);

        self::assertSame('Re: Felt calm today', $captured['subject'] ?? null, '{{record.<field_key>}} must resolve in the action email subject.');
        self::assertSame(
            'Hi QA Recipient, you logged "Felt calm today" on QA Clinic.',
            $captured['body'] ?? null,
            'recipient.*, record.<field_key> and system.* must all resolve in the action email body.',
        );
    }

    /**
     * A recipient without a language on an instance without a CMS default language gets the action email in the lowest
     * language: global values (`system.*`) and the translated subject are both read in that language, not in another one.
     */
    public function testRecipientWithoutLanguageAndNoCmsDefaultGetsLowestLanguage(): void
    {
        $lowestLanguageId = 1;

        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'block_bk1.job_jk1.notification.subject',
            ActionConfig::BODY => 'Welcome to {{system.project_name}}.',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        // The recipient has no language of their own.
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', null));

        // No CMS default language is set; the real effective-default resolution runs and falls back to the lowest
        // language of the repository.
        $languageRepository = $this->createStub(LanguageRepository::class);
        $languageRepository->method('findLowestLiveLanguageId')->willReturn($lowestLanguageId);
        $languageRepository->method('findLiveIds')->willReturn([$lowestLanguageId]);

        // A cache that keeps nothing: it computes every entry, so the lowest language comes from the repository.
        $cache = $this->createStub(CacheService::class);
        $cache->method('withCategory')->willReturnSelf();
        $cache->method('getList')->willReturnCallback(static fn (string $key, callable $compute): mixed => $compute());

        $cmsPreferences = $this->getMockBuilder(CmsPreferenceService::class)
            ->setConstructorArgs([
                $this->createStub(PageRepository::class),
                $cache,
                new LookupService(
                    $this->createStub(LookupRepository::class),
                    $this->createStub(CacheService::class),
                    $this->createStub(EventDispatcherInterface::class),
                    new LookupPolicyRegistry(),
                ),
                $languageRepository,
                new PropertyStore($this->createStub(SectionPropertyRepository::class), $this->createStub(PagePropertyRepository::class)),
            ])
            ->onlyMethods(['getDefaultLanguageId', 'getDefaultTimezoneCode'])
            ->getMock();
        $cmsPreferences->expects(self::atLeastOnce())->method('getDefaultLanguageId')->willReturn(null);
        $cmsPreferences->method('getDefaultTimezoneCode')->willReturn('UTC');

        $variableLanguageIds = [];
        $variableResolver = $this->createStub(VariableResolverService::class);
        $variableResolver->method('getAllVariables')->willReturnCallback(
            static function (?int $userId, int $languageId) use (&$variableLanguageIds, $lowestLanguageId): array {
                $variableLanguageIds[] = $languageId;

                return ['project_name' => $languageId === $lowestLanguageId ? 'QA Clinic' : 'QA wrong language ' . $languageId];
            }
        );

        $captured = [];
        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->method('scheduleJobStrict')
            ->with(self::callback(function (array $jobData) use (&$captured): bool {
                $captured = self::asArray($jobData['email_config'] ?? []);

                return true;
            }))
            ->willReturn($this->createStub(ScheduledJob::class));

        $snapshot = $this->snapshot($config, [
            'block_bk1.job_jk1.notification.subject' => [
                2 => 'Wrong language subject',
                $lowestLanguageId => 'Your reminder',
            ],
        ]);

        $this->scheduler($jobScheduler, $userRepository, cmsPreferences: $cmsPreferences, variables: $variableResolver)
            ->schedule($snapshot, $config, $this->context(), [42], null);

        self::assertSame('Welcome to QA Clinic.', $captured['body'] ?? null, 'system.* must resolve in the lowest language.');
        self::assertSame('Your reminder', $captured['subject'] ?? null, 'The subject translation must be read in the lowest language.');
        self::assertSame([$lowestLanguageId], array_values(array_unique($variableLanguageIds)));
    }

    /**
     * A block the participant did not draw (`arm`) plans nothing and is reported as not picked.
     */
    public function testABlockOutsideTheArmIsNotPlanned(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'QA subject',
            ActionConfig::BODY => 'QA body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', null));

        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->expects(self::never())->method('scheduleJobStrict');

        $result = $this->scheduler($jobScheduler, $userRepository)
            ->schedule($this->snapshot($config), $config, $this->context(), [42], ['other_block']);

        self::assertSame([], $result->jobs);
        self::assertFalse($result->blocks[0]['picked']);
    }

    /**
     * A dry run describes the job (type, recipient, date, subject) and writes nothing.
     */
    public function testADryRunDescribesTheJobAndWritesNothing(): void
    {
        $config = $this->config([
            ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
            ActionConfig::SUBJECT => 'QA subject',
            ActionConfig::BODY => 'QA body',
            ActionConfig::RECIPIENT => '{{recipient.email}}',
        ]);

        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($this->user(42, 'qa.recipient@selfhelp.test', null));

        $jobScheduler = $this->createMock(JobSchedulerService::class);
        $jobScheduler->expects(self::never())->method('scheduleJobStrict');

        $result = $this->scheduler($jobScheduler, $userRepository)
            ->schedule($this->snapshot($config), $config, $this->context(), [42], null, true);

        self::assertCount(1, $result->jobs);
        self::assertNull($result->jobs[0]->job);
        $preview = $result->jobs[0]->preview;
        self::assertSame(LookupService::JOB_TYPES_EMAIL, $preview['type'] ?? null);
        self::assertSame(42, $preview['recipient_user_id'] ?? null);
        self::assertSame('qa.recipient@selfhelp.test', $preview['recipient_email'] ?? null);
        self::assertSame('QA subject', $preview['subject'] ?? null);
        self::assertSame('2026-01-01T10:00:00+00:00', $preview['execute_at'] ?? null);
    }

    /**
     * The action config of one block with one job that has the given notification section.
     *
     * @param array<string, mixed> $notification
     * @return array<string, mixed>
     */
    private function config(array $notification): array
    {
        return [ActionConfig::BLOCKS => [[
            ActionConfig::KEY => 'bk1',
            ActionConfig::JOBS => [[
                ActionConfig::KEY => 'jk1',
                ActionConfig::JOB_NAME => 'qa_email_job',
                ActionConfig::NOTIFICATION => $notification,
            ]],
        ]]];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, array<int, string>> $translations the text of a job per translation key and language id
     */
    private function snapshot(array $config, array $translations = []): ActionSnapshot
    {
        return new ActionSnapshot(1, 3, 'qa_action', LookupService::ACTION_TRIGGER_TYPES_FINISHED, 9, [], $config, false, $translations, null);
    }

    /**
     * @param array<string, mixed> $submittedValues
     */
    private function context(array $submittedValues = []): ActionTriggerContext
    {
        return new ActionTriggerContext(
            $this->createStub(DataTable::class),
            $this->createStub(DataRow::class),
            $submittedValues,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            42,
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            'record:200@v1',
        );
    }

    private function user(int $id, string $email, ?string $name, ?int $languageId = null): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getEmail')->willReturn($email);
        $user->method('getName')->willReturn($name ?? '');
        $user->method('getValidationCodes')->willReturn(new ArrayCollection());
        if ($languageId !== null) {
            $language = $this->createStub(Language::class);
            $language->method('getId')->willReturn($languageId);
            $user->method('getLanguage')->willReturn($language);
        }

        return $user;
    }

    /**
     * The scheduler under test, with the calculators and the evaluator stubbed: every condition passes and every job is
     * due at 2026-01-01 10:00 UTC.
     */
    private function scheduler(
        JobSchedulerService $jobScheduler,
        UserRepository $userRepository,
        ?Action $action = null,
        ?CmsPreferenceService $cmsPreferences = null,
        ?MailTemplateService $mailTemplate = null,
        ?VariableResolverService $variables = null,
    ): ActionSchedulerService {
        $conditionEvaluator = $this->createStub(ActionConditionEvaluatorService::class);
        $conditionEvaluator->method('evaluate')->willReturn(ConditionOutcome::ok());

        $scheduleCalculator = $this->createStub(ActionScheduleCalculatorService::class);
        $scheduleCalculator->method('calculateDates')->willReturn([$this->executionDate]);

        $configRuntime = $this->createStub(ActionConfigRuntimeService::class);
        $configRuntime->method('getIterationCount')->willReturn(1);

        if ($cmsPreferences === null) {
            $cmsPreferences = $this->createStub(CmsPreferenceService::class);
            $cmsPreferences->method('getDefaultTimezoneCode')->willReturn('UTC');
            $cmsPreferences->method('getEffectiveDefaultLanguageId')->willReturn(2);
            $cmsPreferences->method('liveLanguageIds')->willReturn(range(1, 20));
        }

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getReference')->willReturn($action ?? $this->createStub(Action::class));

        return new ActionSchedulerService(
            $conditionEvaluator,
            $scheduleCalculator,
            $configRuntime,
            $jobScheduler,
            $userRepository,
            $this->createStub(DataTableRepository::class),
            new ActionJobContentBuilder(
                new ActionTemplateContextBuilder(new InterpolationService()),
                $mailTemplate ?? $this->createStub(MailTemplateService::class),
                $variables ?? $this->createStub(VariableResolverService::class),
                new TranslationResolver($cmsPreferences, $this->liveLanguagesStub($cmsPreferences)),
                $this->liveLanguagesStub($cmsPreferences),
            ),
            $cmsPreferences,
            new UserClock($entityManager),
            $entityManager,
        );
    }

    private function liveLanguagesStub(?\App\Service\CMS\CmsPreferenceService $preferences = null): \App\Service\CMS\LiveLanguages
    {
        if ($preferences === null) {
            $preferences = $this->createStub(\App\Service\CMS\CmsPreferenceService::class);
            $preferences->method('getEffectiveDefaultLanguageId')->willReturn(2);
            $preferences->method('liveLanguageIds')->willReturn(range(1, 20));
        }

        return new \App\Service\CMS\LiveLanguages($preferences);
    }
}
