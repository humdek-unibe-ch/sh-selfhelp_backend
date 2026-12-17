<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Action;
use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\Role;
use App\Entity\User;
use App\Util\ActionConfig;
use App\Service\Action\ActionKeyService;
use App\Service\Action\ActionPlanQueue;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminActionReader;
use App\Service\CMS\Admin\AdminActionService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Builders and readers for the tests of the action runtime, for a {@see QaKernelTestCase}: a `qa_` action with its blocks
 * and jobs (each with the key the server would have given it, C17), a record save as the form controller does it, and the
 * rows a plan leaves behind (jobs, trigger logs, planning jobs) read straight from the database, so a test sees what is
 * stored and not what the identity map still remembers.
 *
 * Every job built here is due after a day or later, so it stays queued after the plan unless a test asks for more.
 */
trait InteractsWithActionPlanning
{
    private ?ActionFactory $actionFactory = null;
    private ?UserFactory $planningUsers = null;

    protected function actionFactory(): ActionFactory
    {
        return $this->actionFactory ??= new ActionFactory($this->em);
    }

    protected function db(): Connection
    {
        return $this->em->getConnection();
    }

    protected function qaUser(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user, 'qa.user must be seeded. Run: composer test:reset-db');

        return $user;
    }

    protected function admin(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $user, 'qa.admin must be seeded. Run: composer test:reset-db');

        return $user;
    }

    /**
     * Make the user the caller of the services that check access (the token of a request). A user given by id is read
     * afresh, so a test that cleared the identity map in between is no problem.
     */
    protected function actAs(User|int $user): void
    {
        if (is_int($user)) {
            $found = $this->em->find(User::class, $user);
            self::assertInstanceOf(User::class, $found);
            $user = $found;
        }
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        // The context remembers the first caller of a request; a test that changes the caller starts a new "request".
        $this->service(UserContextService::class)->reset();
    }

    /** The admin service of the actions, called as qa.admin (a fresh read of the user, so a cleared identity map is no problem). */
    protected function asAdmin(): AdminActionService
    {
        $this->actAs($this->admin());

        return $this->service(AdminActionService::class);
    }

    /** The read side of the actions (detail, list, history, comparison, trigger log, dry run), called as qa.admin like {@see asAdmin()}. */
    protected function asAdminReader(): AdminActionReader
    {
        $this->actAs($this->admin());

        return $this->service(AdminActionReader::class);
    }

    /** The id of a trigger type lookup (`finished`, `group_joined`, ...). */
    protected function triggerTypeId(string $code): int
    {
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy(['typeCode' => LookupService::ACTION_TRIGGER_TYPES, 'lookupCode' => $code]);
        self::assertInstanceOf(Lookup::class, $lookup, 'Missing trigger type ' . $code . '. Run: composer test:reset-db');

        return (int) $lookup->getId();
    }

    /** The id of the QA table (made when it is new). */
    protected function tableId(string $tableName = 'qa_plan_table'): int
    {
        return (int) $this->actionFactory()->createDataTable($tableName)->getId();
    }

    /** The language the texts of a recipient without a language are read in. */
    protected function languageId(): int
    {
        return $this->service(CmsPreferenceService::class)->getEffectiveDefaultLanguageId();
    }

    /**
     * The `translations` of a save for the subject and body of one job (the keys follow the block and job keys, C17).
     *
     * @return list<array{id_languages: int, translation_key: string, content: string}>
     */
    protected function texts(string $blockKey, string $jobKey, string $subject, string $body): array
    {
        return [
            ['id_languages' => $this->languageId(), 'translation_key' => ActionKeyService::textKey($blockKey, $jobKey, null, 'subject'), 'content' => $subject],
            ['id_languages' => $this->languageId(), 'translation_key' => ActionKeyService::textKey($blockKey, $jobKey, null, 'body'), 'content' => $body],
        ];
    }

    /**
     * An email job whose subject and body are translation keys of its block and job (the way the editor stores them).
     *
     * @param array<string, mixed>|null $schedule
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    protected function keyedEmailJob(string $blockKey, string $jobKey, ?array $schedule = null, array $extra = []): array
    {
        return $this->emailJob(
            $jobKey,
            ActionKeyService::textKey($blockKey, $jobKey, null, 'subject'),
            ActionKeyService::textKey($blockKey, $jobKey, null, 'body'),
            $schedule,
            $extra,
        );
    }

    /**
     * A fresh `qa.plan.<slug>` participant, optionally a member of groups and optionally a test participant (C11).
     *
     * @param list<Group> $groups
     */
    protected function participant(string $slug, array $groups = [], bool $test = false): User
    {
        $this->planningUsers ??= new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $user = $this->planningUsers->createUser('qa.plan.' . $slug . '@tpfwb.test', 'QA ' . $slug, $groups);
        if ($test) {
            $user->setIsTest(true);
            $this->em->flush();
        }

        return $user;
    }

    /**
     * A staff user who holds the named route permissions through a role of their own (`qa_role_<slug>`); what the role may do
     * with single actions, tables and groups is given afterwards with {@see grants()}.
     *
     * @param list<string> $permissions e.g. `admin.action.read`
     * @param list<Group> $groups
     *
     * @return array{user: User, role: Role}
     */
    protected function persona(string $slug, array $permissions, array $groups = []): array
    {
        $role = (new RoleFactory($this->em))->createRole('qa_role_' . $slug);
        foreach ($permissions as $permission) {
            (new RoleFactory($this->em))->grantPermission($role, $permission);
        }
        $this->planningUsers ??= new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $user = $this->planningUsers->createUser('qa.plan.' . $slug . '@tpfwb.test', 'QA ' . $slug, $groups, [$role]);

        return ['user' => $user, 'role' => $role];
    }

    /** The factory that gives a role a grant on one action, table, group or page. */
    protected function grants(): RoleDataAccessFactory
    {
        return new RoleDataAccessFactory($this->em, $this->service(LookupService::class), $this->service(DataAccessSecurityService::class));
    }

    /**
     * A participant who lives in the timezone (an IANA name such as `Europe/Zurich`), as the person's own setting says.
     *
     * @param list<Group> $groups
     */
    protected function participantIn(string $slug, string $zone, array $groups = [], bool $test = false): User
    {
        $user = $this->participant($slug, $groups, $test);
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy(['typeCode' => LookupService::TIMEZONES, 'lookupCode' => $zone]);
        self::assertInstanceOf(Lookup::class, $lookup, 'The timezone ' . $zone . ' must be a lookup.');
        $user->setTimezone($lookup);
        $this->em->flush();

        return $user;
    }

    /**
     * An action of the QA table (made when it is new) with the given config, as a seeder or an import makes one: its first
     * version is written the first time a trigger pins it.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $triggerConfig
     */
    protected function action(
        string $name,
        array $config,
        string $trigger = LookupService::ACTION_TRIGGER_TYPES_FINISHED,
        string $tableName = 'qa_plan_table',
        array $triggerConfig = [],
    ): Action {
        $table = $this->actionFactory()->createDataTable($tableName);

        return $this->actionFactory()->createAction($table, $trigger, $config, $name, $triggerConfig);
    }

    /**
     * An action of a trigger that belongs to no record (a group change, a registration, an absence, a time of day).
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $triggerConfig
     */
    protected function actionWithoutTable(string $name, array $config, string $trigger, array $triggerConfig = []): Action
    {
        return $this->actionFactory()->createAction(null, $trigger, $config, $name, $triggerConfig);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, mixed> $extra further settings of the action (`randomize`, `stop_rules`, ...)
     *
     * @return array<string, mixed>
     */
    protected function config(array $blocks, array $extra = []): array
    {
        return [ActionConfig::BLOCKS => $blocks] + $extra;
    }

    /**
     * @param list<array<string, mixed>> $jobs
     * @param array<string, mixed> $extra further settings of the block (a `condition`)
     *
     * @return array<string, mixed>
     */
    protected function block(string $key, array $jobs, array $extra = []): array
    {
        return [ActionConfig::KEY => $key, ActionConfig::JOBS => $jobs] + $extra;
    }

    /**
     * An email job to the person the trigger is about (or to the address `$recipient` names: a coordinator, an external
     * mailbox). The texts are literal (no translation keys), the job is due after a day unless the schedule says otherwise.
     *
     * @param array<string, mixed>|null $schedule
     * @param array<string, mixed> $extra further settings of the job (`condition`, `reminders`, `on_job_execute`)
     *
     * @return array<string, mixed>
     */
    protected function emailJob(
        string $key,
        string $subject = 'qa subject',
        string $body = 'qa body',
        ?array $schedule = null,
        array $extra = [],
        string $recipient = '{{recipient.email}}',
    ): array {
        return [
            ActionConfig::KEY => $key,
            ActionConfig::JOB_NAME => 'qa_job_' . $key,
            ActionConfig::JOB_TYPE => '',
            ActionConfig::SCHEDULE_TIME => $schedule ?? self::afterDays(1),
            ActionConfig::NOTIFICATION => [
                ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
                ActionConfig::RECIPIENT => $recipient,
                ActionConfig::SUBJECT => $subject,
                ActionConfig::BODY => $body,
                ActionConfig::FROM_EMAIL => 'qa-noreply@tpfwb.test',
                ActionConfig::FROM_NAME => 'QA',
            ],
        ] + $extra;
    }

    /**
     * A randomized action of the QA table that draws one of the given text-only blocks for each participant who submits
     * it (sticky mode, seeded sequence); every block holds one email job.
     *
     * @param list<string> $blockKeys stable block keys (12 to 32 lowercase letters and digits)
     * @param array<string, mixed> $extra further settings of the action
     *
     * @return int the action id
     */
    protected function randomizedAction(string $name, array $blockKeys, array $extra = [], string $seed = '00112233445566778899aabbccddeeff'): int
    {
        $blocks = [];
        foreach ($blockKeys as $index => $blockKey) {
            $blocks[] = $this->block($blockKey, [$this->emailJob('qarjob' . $index . 'xxxxxxxx')]);
        }
        $action = $this->action($name, $this->config($blocks, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
        ] + $extra));
        $action->setRandomSeed($seed);
        $this->em->flush();

        return (int) $action->getId();
    }

    /**
     * A job that adds the participant to groups when it runs (a task job).
     *
     * @param list<int> $groupIds
     * @param array<string, mixed>|null $schedule
     *
     * @return array<string, mixed>
     */
    protected function addGroupJob(string $key, array $groupIds, ?array $schedule = null): array
    {
        return [
            ActionConfig::KEY => $key,
            ActionConfig::JOB_NAME => 'qa_job_' . $key,
            ActionConfig::JOB_TYPE => ActionConfig::JOB_TYPE_ADD_GROUP,
            ActionConfig::SCHEDULE_TIME => $schedule ?? [ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_IMMEDIATELY],
            ActionConfig::JOB_ADD_REMOVE_GROUPS => $groupIds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function afterDays(int $days): array
    {
        return [
            ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_AFTER_PERIOD,
            ActionConfig::SEND_AFTER => $days,
            ActionConfig::SEND_AFTER_TYPE => LookupService::TIME_PERIOD_DAYS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function afterHours(int $hours): array
    {
        return [
            ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_AFTER_PERIOD,
            ActionConfig::SEND_AFTER => $hours,
            ActionConfig::SEND_AFTER_TYPE => LookupService::TIME_PERIOD_HOURS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function immediately(): array
    {
        return [ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_IMMEDIATELY];
    }

    /**
     * Save a record of the QA table for a user, as the form controller does (the finished trigger fires), and drop the
     * identity map so the next read is a fresh one.
     *
     * @param array<string, mixed> $values
     *
     * @return int the id of the record
     */
    protected function saveRecord(User|int $user, array $values = [], string $tableName = 'qa_plan_table'): int
    {
        $userId = $user instanceof User ? (int) $user->getId() : $user;
        $recordId = $this->service(DataService::class)->saveData(
            $tableName,
            ['id_users' => $userId, 'qa_answer' => 'qa answer'] + $values,
            LookupService::TRANSACTION_BY_BY_USER,
        );
        self::assertIsInt($recordId);
        $this->em->clear();

        return $recordId;
    }

    /** Whether a save runs its planning job in the request (the default) or leaves it queued for the tick. */
    protected function planInProcess(bool $enabled): void
    {
        $this->service(ActionPlanQueue::class)->setRunInProcess($enabled);
    }

    /** Run one job the way the scheduler tick runs it. */
    protected function runJob(int $jobId): void
    {
        $this->service(ScheduledJobExecutor::class)->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $this->em->clear();
    }

    /**
     * The jobs of an action with their status and type codes, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function jobRows(int $actionId, ?string $status = null): array
    {
        $params = ['action' => $actionId];
        $sql = 'SELECT sj.id, sj.id_users, sj.id_subject_users, sj.id_data_rows, sj.id_data_tables, sj.record_ref, sj.action_ref, sj.position,
                       sj.arm, sj.reason, sj.attempt, sj.redacted_at, sj.id_action_trigger_logs, sj.date_to_be_executed, sj.config,
                       sj.description, js.lookup_code AS status, jt.lookup_code AS type
                  FROM scheduled_jobs sj
            INNER JOIN lookups js ON js.id = sj.id_job_status
            INNER JOIN lookups jt ON jt.id = sj.id_job_types
                 WHERE sj.id_actions = :action';
        if ($status !== null) {
            $sql .= ' AND js.lookup_code = :status';
            $params['status'] = $status;
        }

        return $this->db()->fetchAllAssociative($sql . ' ORDER BY sj.id', $params);
    }

    /**
     * The planning jobs of the triggers (`action_plan`) made since the test began, oldest first. The one a QA fixture left
     * behind is not the test's ({@see QaKernelTestCase::$jobsAtStart}).
     *
     * @return list<array<string, mixed>>
     */
    protected function planningJobRows(): array
    {
        return $this->db()->fetchAllAssociative(
            "SELECT sj.id, sj.reason, sj.attempt, sj.config, sj.date_to_be_executed, js.lookup_code AS status
               FROM scheduled_jobs sj
         INNER JOIN lookups js ON js.id = sj.id_job_status
         INNER JOIN lookups jt ON jt.id = sj.id_job_types
              WHERE jt.lookup_code = 'action_plan' AND sj.id > :start
           ORDER BY sj.id",
            ['start' => $this->jobsAtStart],
        );
    }

    /**
     * The trigger logs of an action, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function triggerLogRows(int $actionId): array
    {
        return $this->db()->fetchAllAssociative(
            'SELECT id, action_ref, record_ref, trigger_type, outcome, id_scheduled_jobs, id_users FROM action_trigger_logs WHERE id_actions = :action ORDER BY id',
            ['action' => $actionId],
        );
    }

    /**
     * The decoded JSON of a column (an outcome, a position, a config).
     *
     * @return array<string, mixed>
     */
    protected function json(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        self::assertIsString($value);
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $result = [];
        foreach ($decoded as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * The attention items (C13) as `kind`, `resolution` and the job and action they name; open ones first.
     *
     * @return list<array<string, mixed>>
     */
    protected function attentionRows(?int $actionId = null, ?int $jobId = null): array
    {
        $sql = 'SELECT id, kind, resolution, resolved_at, id_resolved_by_users, note, id_actions, id_users, id_scheduled_jobs, detail FROM attention_items WHERE 1 = 1';
        $params = [];
        if ($actionId !== null) {
            $sql .= ' AND id_actions = :action';
            $params['action'] = $actionId;
        }
        if ($jobId !== null) {
            $sql .= ' AND id_scheduled_jobs = :job';
            $params['job'] = $jobId;
        }

        return $this->db()->fetchAllAssociative($sql . ' ORDER BY resolved_at IS NOT NULL, id', $params);
    }

    /**
     * The block keys of the jobs of an action, in the order of the jobs: which block each job came from.
     *
     * @param list<array<string, mixed>> $jobRows
     *
     * @return list<string>
     */
    protected function blockKeysOf(array $jobRows): array
    {
        $keys = [];
        foreach ($jobRows as $row) {
            $keys[] = self::asString($this->json($row['position'] ?? null)['block_key'] ?? null);
        }

        return $keys;
    }
}
