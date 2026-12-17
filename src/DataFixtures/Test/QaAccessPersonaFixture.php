<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\DataFixtures\Test;

use App\Service\Action\ActionKeyService;
use App\Entity\DataTable;
use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Entity\Role;
use App\Entity\User;
use App\Util\ActionConfig;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminActionService;
use App\Service\CMS\Admin\AdminDataAccessService;
use App\Service\CMS\Admin\AdminGroupService;
use App\Service\CMS\Admin\AdminUserService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use Psr\Clock\ClockInterface;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * View-only grants of the read/update persona (F239, least-privilege walk).
 *
 * `qa_read_update` (seeded by {@see QaBaselineFixture}) holds every core read
 * and update right, but on the QA items it gets the VIEW bit only, so the walk
 * proves that item controls follow the server's per-item flags (rule 4.11,
 * F234) and not the route rights. Items:
 *
 *   page        qa-feedback      ({@see QaFrontendGoldenFixture})
 *   data table  qa_events_table  ({@see QaFormListFixture})
 *   group       qa_access_group  (created here; no QA fixture seeds a group)
 *   asset       not seeded: no QA fixture creates an asset.
 *
 * Lock-walk personas (F259 / fix-1): grants on the content page `qa-events`
 * ({@see QaFormListFixture}, page type `content`) so the editor shows the
 * Actions block (F276 hides it on settings pages; `qa-feedback` is also a
 * content page): `qa_page_delete` gets read + delete; `qa_page_publish` gets
 * read + update.
 *
 * December walk personas (P10): `qa_interviewer` gets update on
 * `qa_access_group`; `qa_blinded` gets read on it; `qa.participant` joins the
 * group; `qa_read_action` gets view on a seeded randomized action
 * (`qa_blind_walk`) so the least-privilege walk can open the C19 action
 * surfaces without `admin.action.arms.read`.
 *
 * The blinded walk needs something to be blind to (fix 1 of the December rework): `qa_blind_walk` listens to its own
 * table `qa_blind_walk_table` (the rows of `qa_events_table` are pinned by other specs) and both of its blocks hold
 * a task job that adds the participant to the group `qa-blind-walk-secret-group` and a mail with a secret subject.
 * `qa.participant` has a record in the table, saved through the data service, so the action drew an arm, planned the
 * jobs of that arm and ran the task job: the participant has a membership change by a job, a trigger log, a done job
 * whose transactions name the secret group and a queued mail. The read persona of the actions may read and update the
 * table, which is what a dry run with a record reference asks for
 * ({@see \App\Service\CMS\Admin\AdminDataHistoryService::assertCanRead()}). The blinded coordinator may view the action
 * (a grant, no route right), so the timeline filter on it has jobs to show, blinded.
 *
 * Group, table, action, record and grants go through {@see AdminGroupService}, {@see AdminActionService},
 * {@see DataService} and {@see AdminDataAccessService} as qa.admin (Testing Rule 8). Only the table row is written by
 * the ORM, the way the test factories make one; nothing is raw SQL.
 */
final class QaAccessPersonaFixture extends Fixture implements FixtureGroupInterface, DependentFixtureInterface
{
    public const QA_ACCESS_GROUP_NAME = 'qa_access_group';

    /** Randomized action the action-read persona may view (arms stay hidden). */
    public const QA_BLIND_WALK_ACTION = 'qa_blind_walk';

    /** The table `qa_blind_walk` listens to: its own, so that the rows of `qa_events_table` stay what other specs pin. */
    public const QA_BLIND_WALK_TABLE = 'qa_blind_walk_table';

    /** The group both blocks of `qa_blind_walk` add the participant to: the name a blinded caller must never read on a job surface. */
    public const QA_BLIND_WALK_SECRET_GROUP = 'qa-blind-walk-secret-group';

    /** The subjects of the two mails of `qa_blind_walk`; one per block (also listed by `e2e/utils/access.ts`). */
    public const QA_BLIND_WALK_SUBJECTS = ['qa-blind-walk-secret-a', 'qa-blind-walk-secret-b'];

    public function __construct(
        private readonly AdminGroupService $adminGroupService,
        private readonly AdminDataAccessService $adminDataAccessService,
        private readonly AdminUserService $adminUserService,
        private readonly AdminActionService $adminActionService,
        private readonly LookupService $lookupService,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UserContextService $userContextService,
        private readonly DataService $dataService,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['qa'];
    }

    /**
     * @return list<class-string<\Doctrine\Common\DataFixtures\FixtureInterface>>
     */
    public function getDependencies(): array
    {
        return [QaBaselineFixture::class, QaFrontendGoldenFixture::class, QaFormListFixture::class];
    }

    public function load(ObjectManager $manager): void
    {
        $qaAdmin = $manager->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        $role = $manager->getRepository(Role::class)->findOneBy(['name' => QaBaselineFixture::QA_READ_UPDATE_ROLE]);
        $page = $manager->getRepository(Page::class)->findOneBy(['keyword' => QaFrontendGoldenFixture::QA_FORM_PAGE_KEYWORD]);
        $lockWalkPage = $manager->getRepository(Page::class)->findOneBy(['keyword' => QaFormListFixture::EVENTS_PAGE_KEYWORD]);
        $table = $manager->getRepository(DataTable::class)->findOneBy(['name' => QaFormListFixture::EVENTS_TABLE_NAME]);
        if (
            !$qaAdmin instanceof User
            || !$role instanceof Role
            || !$page instanceof Page
            || !$lockWalkPage instanceof Page
            || !$table instanceof DataTable
        ) {
            throw new \RuntimeException(
                'QA access persona fixture cannot seed: qa.admin, role qa_read_update, page qa-feedback, page '
                . QaFormListFixture::EVENTS_PAGE_KEYWORD . ' or table qa_events_table is missing. '
                . 'The other qa fixtures must load first.'
            );
        }
        $qaAdminId = (int) $qaAdmin->getId();
        $this->actAsAdmin($qaAdmin);

        if (!$manager->getRepository(Group::class)->findOneBy(['name' => self::QA_ACCESS_GROUP_NAME]) instanceof Group) {
            $this->adminGroupService->createGroup([
                'name' => self::QA_ACCESS_GROUP_NAME,
                'description' => 'QA group the read/update persona may only view',
            ]);
        }
        $group = $manager->getRepository(Group::class)->findOneBy(['name' => self::QA_ACCESS_GROUP_NAME]);
        if (!$group instanceof Group) {
            throw new \RuntimeException('QA access persona fixture could not create group ' . self::QA_ACCESS_GROUP_NAME . '.');
        }
        $groupId = (int) $group->getId();

        $grants = [];
        foreach ([
            LookupService::RESOURCE_TYPES_PAGES => (int) $page->getId(),
            LookupService::RESOURCE_TYPES_DATA_TABLE => (int) $table->getId(),
            LookupService::RESOURCE_TYPES_GROUP => $groupId,
        ] as $resourceType => $resourceId) {
            $typeId = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, $resourceType);
            if ($typeId === null) {
                throw new \RuntimeException('QA access persona fixture: resource type lookup missing: ' . $resourceType);
            }
            $grants[] = (object) [
                'resource_type_id' => $typeId,
                'resource_id' => $resourceId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ,
            ];
        }

        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $role->getId(), $grants);

        $pageTypeId = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_PAGES);
        if ($pageTypeId === null) {
            throw new \RuntimeException('QA access persona fixture: pages resource type lookup missing.');
        }
        $lockWalkPageId = (int) $lockWalkPage->getId();

        $deleteRole = $manager->getRepository(Role::class)->findOneBy(['name' => QaBaselineFixture::QA_PAGE_DELETE_ROLE]);
        if (!$deleteRole instanceof Role) {
            throw new \RuntimeException('QA access persona fixture cannot seed: role ' . QaBaselineFixture::QA_PAGE_DELETE_ROLE . ' is missing.');
        }
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $deleteRole->getId(), [
            (object) [
                'resource_type_id' => $pageTypeId,
                'resource_id' => $lockWalkPageId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_DELETE,
            ],
        ]);

        $publishRole = $manager->getRepository(Role::class)->findOneBy(['name' => QaBaselineFixture::QA_PAGE_PUBLISH_ROLE]);
        if (!$publishRole instanceof Role) {
            throw new \RuntimeException('QA access persona fixture cannot seed: role ' . QaBaselineFixture::QA_PAGE_PUBLISH_ROLE . ' is missing.');
        }
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $publishRole->getId(), [
            (object) [
                'resource_type_id' => $pageTypeId,
                'resource_id' => $lockWalkPageId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE,
            ],
        ]);

        $this->seedDecemberWalkGrants($manager, $qaAdminId, $groupId);
    }

    private function actAsAdmin(User $qaAdmin): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken($qaAdmin, 'main', $qaAdmin->getRoles()));
        $this->userContextService->reset();
    }

    private function seedDecemberWalkGrants(ObjectManager $manager, int $qaAdminId, int $groupId): void
    {
        $groupTypeId = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_GROUP);
        if ($groupTypeId === null) {
            throw new \RuntimeException('QA access persona fixture: group resource type lookup missing.');
        }

        $interviewerRole = $manager->getRepository(Role::class)->findOneBy(['name' => QaBaselineFixture::QA_INTERVIEWER_ROLE]);
        if (!$interviewerRole instanceof Role) {
            throw new \RuntimeException('QA access persona fixture cannot seed: role ' . QaBaselineFixture::QA_INTERVIEWER_ROLE . ' is missing.');
        }
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $interviewerRole->getId(), [
            (object) [
                'resource_type_id' => $groupTypeId,
                'resource_id' => $groupId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE,
            ],
        ]);

        $blindedRole = $manager->getRepository(Role::class)->findOneBy(['name' => QaBaselineFixture::QA_BLINDED_ROLE]);
        if (!$blindedRole instanceof Role) {
            throw new \RuntimeException('QA access persona fixture cannot seed: role ' . QaBaselineFixture::QA_BLINDED_ROLE . ' is missing.');
        }
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $blindedRole->getId(), [
            (object) [
                'resource_type_id' => $groupTypeId,
                'resource_id' => $groupId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ,
            ],
        ]);

        // Timeline (C7) needs user.read plus read on one of the participant's groups.
        $userReadRole = $manager->getRepository(Role::class)->findOneBy([
            'name' => QaBaselineFixture::readPersonaRole('admin.user.read'),
        ]);
        if (!$userReadRole instanceof Role) {
            throw new \RuntimeException('QA access persona fixture cannot seed: role qa_read_user is missing.');
        }
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $userReadRole->getId(), [
            (object) [
                'resource_type_id' => $groupTypeId,
                'resource_id' => $groupId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ,
            ],
        ]);

        $participant = $manager->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_PARTICIPANT_EMAIL]);
        if (!$participant instanceof User) {
            throw new \RuntimeException('QA access persona fixture cannot seed: ' . QaBaselineFixture::QA_PARTICIPANT_EMAIL . ' is missing.');
        }
        $subject = $manager->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        $groupIds = [$groupId];
        if ($subject instanceof Group) {
            $groupIds[] = (int) $subject->getId();
        }
        $this->adminUserService->updateUser($qaAdminId, (int) $participant->getId(), [
            'group_ids' => array_values(array_unique($groupIds)),
        ]);

        $finished = $manager->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ACTION_TRIGGER_TYPES,
            'lookupCode' => LookupService::ACTION_TRIGGER_TYPES_FINISHED,
        ]);
        if (!$finished instanceof Lookup) {
            throw new \RuntimeException('QA access persona fixture: finished action trigger lookup is missing.');
        }

        $walkTable = $this->walkTable($manager);
        $secretGroupId = $this->walkSecretGroup($manager);

        // The mails wait a month: a job list that holds only finished jobs is a poor thing to be blind to, and the planning
        // that runs in this load must not send anything.
        $mailSchedule = [
            ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_AFTER_PERIOD,
            ActionConfig::SEND_AFTER => 30,
            ActionConfig::SEND_AFTER_TYPE => LookupService::TIME_PERIOD_DAYS,
        ];
        // A notification names its texts by key (rule 6.2b); the texts go in with the action, the same in every language.
        $translations = [];
        $languageIds = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn('SELECT id FROM languages ORDER BY id'));
        $emailJob = static function (string $blockKey, string $key, string $subject, string $body) use ($mailSchedule, $languageIds, &$translations): array {
            foreach (['subject' => $subject, 'body' => $body] as $field => $content) {
                foreach ($languageIds as $languageId) {
                    $translations[] = [
                        'translation_key' => ActionKeyService::textKey($blockKey, $key, null, $field),
                        'id_languages' => $languageId,
                        'content' => $content,
                    ];
                }
            }

            return [
                ActionConfig::KEY => $key,
                ActionConfig::JOB_NAME => 'qa_job_' . $key,
                ActionConfig::JOB_TYPE => '',
                ActionConfig::SCHEDULE_TIME => $mailSchedule,
                ActionConfig::NOTIFICATION => [
                    ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
                    ActionConfig::RECIPIENT => '{{recipient.email}}',
                    ActionConfig::SUBJECT => ActionKeyService::textKey($blockKey, $key, null, 'subject'),
                    ActionConfig::BODY => ActionKeyService::textKey($blockKey, $key, null, 'body'),
                    ActionConfig::FROM_EMAIL => 'qa-noreply@tpfwb.test',
                    ActionConfig::FROM_NAME => 'QA',
                ],
            ];
        };
        // A task job: it runs at once and writes `add_group <name> for user N` into the log of the job (F354).
        $groupJob = static function (string $key) use ($secretGroupId): array {
            return [
                ActionConfig::KEY => $key,
                ActionConfig::JOB_NAME => 'qa_job_' . $key,
                ActionConfig::JOB_TYPE => ActionConfig::JOB_TYPE_ADD_GROUP,
                ActionConfig::SCHEDULE_TIME => [ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_IMMEDIATELY],
                ActionConfig::JOB_ADD_REMOVE_GROUPS => [$secretGroupId],
            ];
        };
        $created = $this->adminActionService->createAction([
            'name' => self::QA_BLIND_WALK_ACTION,
            'id_action_trigger_types' => (int) $finished->getId(),
            'id_data_tables' => (int) $walkTable->getId(),
            'config' => [
                ActionConfig::RANDOMIZE => true,
                ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
                ActionConfig::BLOCKS => [
                    [
                        ActionConfig::KEY => 'qablindwalka0001',
                        ActionConfig::JOBS => [
                            $groupJob('qablindwalkgrpa01'),
                            $emailJob('qablindwalka0001', 'qablindwalkjoba01', self::QA_BLIND_WALK_SUBJECTS[0], 'qa-blind-walk-body-a'),
                        ],
                    ],
                    [
                        ActionConfig::KEY => 'qablindwalkb0001',
                        ActionConfig::JOBS => [
                            $groupJob('qablindwalkgrpb01'),
                            $emailJob('qablindwalkb0001', 'qablindwalkjobb01', self::QA_BLIND_WALK_SUBJECTS[1], 'qa-blind-walk-body-b'),
                        ],
                    ],
                ],
            ],
            'translations' => $translations,
        ]);
        $rawId = $created['id'] ?? null;
        if (!is_numeric($rawId)) {
            throw new \RuntimeException('QA access persona fixture could not create ' . self::QA_BLIND_WALK_ACTION . '.');
        }
        $actionId = (int) $rawId;
        if ($actionId < 1) {
            throw new \RuntimeException('QA access persona fixture could not create ' . self::QA_BLIND_WALK_ACTION . '.');
        }

        $this->seedBlindWalkRecord($participant, $actionId, $secretGroupId);

        $actionTypeId = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_ACTION);
        $tableTypeId = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_DATA_TABLE);
        if ($actionTypeId === null || $tableTypeId === null) {
            throw new \RuntimeException('QA access persona fixture: action or data table resource type lookup missing.');
        }
        $actionReadRole = $manager->getRepository(Role::class)->findOneBy([
            'name' => QaBaselineFixture::readPersonaRole('admin.action.read'),
        ]);
        if (!$actionReadRole instanceof Role) {
            throw new \RuntimeException('QA access persona fixture cannot seed: role qa_read_action is missing.');
        }
        // The blinded coordinator may also view the action (no route right on the actions: the list and the editor stay
        // shut): the timeline filter on the action then returns the neutral lines of its jobs instead of an empty page. A
        // role's grants are set as a whole, so the group grant of above is given again.
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $blindedRole->getId(), [
            (object) [
                'resource_type_id' => $groupTypeId,
                'resource_id' => $groupId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ,
            ],
            (object) [
                'resource_type_id' => $actionTypeId,
                'resource_id' => $actionId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ,
            ],
        ]);

        // One call: a role's grants are set as a whole. View on the action; read and update on the table of the participant's
        // record, which is what `POST /admin/actions/{id}/dry-run` with a `record_ref` asks of the caller.
        $this->adminDataAccessService->setRolePermissions($qaAdminId, (int) $actionReadRole->getId(), [
            (object) [
                'resource_type_id' => $actionTypeId,
                'resource_id' => $actionId,
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ,
            ],
            (object) [
                'resource_type_id' => $tableTypeId,
                'resource_id' => (int) $walkTable->getId(),
                'crud_permissions' => DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE,
            ],
        ]);
    }

    /** The table of `qa_blind_walk` (made when it is new), the way the test factories make a table: one row of `data_tables`. */
    private function walkTable(ObjectManager $manager): DataTable
    {
        $table = $manager->getRepository(DataTable::class)->findOneBy(['name' => self::QA_BLIND_WALK_TABLE]);
        if ($table instanceof DataTable) {
            return $table;
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $table = new DataTable($now);
        $table->setName(self::QA_BLIND_WALK_TABLE);
        $table->setDisplayName('QA blind walk');
        $table->setTimestamp($now);
        $manager->persist($table);
        $manager->flush();

        return $table;
    }

    /** The group both blocks add the participant to (made through the group service when it is new). */
    private function walkSecretGroup(ObjectManager $manager): int
    {
        if (!$manager->getRepository(Group::class)->findOneBy(['name' => self::QA_BLIND_WALK_SECRET_GROUP]) instanceof Group) {
            $this->adminGroupService->createGroup([
                'name' => self::QA_BLIND_WALK_SECRET_GROUP,
                'description' => 'QA group a randomized action adds its participants to; its name is an arm secret',
            ]);
        }
        $group = $manager->getRepository(Group::class)->findOneBy(['name' => self::QA_BLIND_WALK_SECRET_GROUP]);
        if (!$group instanceof Group) {
            throw new \RuntimeException('QA access persona fixture could not create group ' . self::QA_BLIND_WALK_SECRET_GROUP . '.');
        }

        return (int) $group->getId();
    }

    /**
     * The participant's record of the walk table, saved as the data service saves one for a person: the `finished` trigger
     * queues the planning job of `qa_blind_walk`, and the service runs it in this process right after the save, then the jobs
     * that are due. The task job of the drawn block adds the participant to the secret group; the mail waits for its day.
     *
     * The service only logs what goes wrong in that run, so the result is checked here: a fixture that cannot make what
     * the walk needs stops the load and says why.
     */
    private function seedBlindWalkRecord(User $participant, int $actionId, int $secretGroupId): void
    {
        $participantId = (int) $participant->getId();
        $saved = $this->dataService->saveData(
            self::QA_BLIND_WALK_TABLE,
            ['id_users' => $participantId, 'qa_answer' => 'qa-blind-walk-answer'],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
        );
        if (!is_int($saved)) {
            throw new \RuntimeException('QA access persona fixture could not save the record of ' . self::QA_BLIND_WALK_TABLE . '.');
        }

        $jobs = $this->connection->fetchAllAssociative(
            'SELECT jt.lookup_code AS type, js.lookup_code AS status
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = :jobTypes
         INNER JOIN lookups js ON js.id = sj.id_job_status AND js.type_code = :jobStatus
              WHERE sj.id_actions = :action AND sj.id_subject_users = :subject AND sj.arm IS NOT NULL
           ORDER BY sj.id',
            [
                'jobTypes' => LookupService::JOB_TYPES,
                'jobStatus' => LookupService::SCHEDULED_JOBS_STATUS,
                'action' => $actionId,
                'subject' => $participantId,
            ],
        );
        $seen = array_map(
            static fn (array $job): string => (is_string($job['type'] ?? null) ? $job['type'] : '?') . ':' . (is_string($job['status'] ?? null) ? $job['status'] : '?'),
            $jobs,
        );
        if (
            $seen !== [
                LookupService::JOB_TYPES_TASK . ':' . LookupService::SCHEDULED_JOBS_STATUS_DONE,
                LookupService::JOB_TYPES_EMAIL . ':' . LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            ]
        ) {
            throw new \RuntimeException(sprintf(
                'QA access persona fixture: the record of %s should have planned a done task job and a queued mail for the drawn block of %s, found [%s]. Look for "A planning job could not be run" in the log.',
                self::QA_BLIND_WALK_TABLE,
                self::QA_BLIND_WALK_ACTION,
                implode(', ', $seen),
            ));
        }

        $member = $this->connection->fetchOne(
            'SELECT 1 FROM rel_groups_users WHERE id_users = :user AND id_groups = :group',
            ['user' => $participantId, 'group' => $secretGroupId],
        );
        if ($member === false) {
            throw new \RuntimeException('QA access persona fixture: the task job of ' . self::QA_BLIND_WALK_ACTION . ' did not add the participant to ' . self::QA_BLIND_WALK_SECRET_GROUP . '.');
        }
    }
}
