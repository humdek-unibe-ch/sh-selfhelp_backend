<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\DataFixtures\Test;

use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\Permission;
use App\Entity\Role;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Entity\ValidationCode;
use App\Service\CMS\Admin\AdminRolePermissionService;
use App\Service\CMS\Admin\AdminRoleService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Canonical QA baseline: the four permission personas every backend test
 * logs in as, seeded once by `php bin/console app:test:reset-db` and kept
 * stable across the run by DAMA transaction rollback.
 *
 * WHY this mirrors {@see \App\Command\CreateAdminUserCommand} exactly
 * (active status lookup, user-type lookup, group membership through
 * `rel_groups_users`, admin role, validation code, bumped ACL version):
 * the seeded users must be INDISTINGUISHABLE from production users so the
 * permission checks the tests exercise are the real ones. Do not invent a
 * simplified fake role here (plan §16 / AGENTS.md Testing Rule 8).
 *
 * Persona → real seeded group/role mapping. The baseline schema seeds
 * ONE group (`subject`, the default group every new public page gives
 * `select`) and one role (`admin`); admin rights come from the role, there is
 * no admin group. There is no `editor`/`user`/`guest` role in production, so
 * the personas map onto the REAL group instead of fabricating roles. A test
 * that needs a second group creates a custom `qa_` group itself
 * (GroupFactory), it never relies on a seeded one:
 *
 *   qa.admin   (no group)       role=admin   full admin access
 *   qa.editor  group=subject    (no role)    non-admin with the default group
 *   qa.user    group=subject    (no role)    ordinary end user
 *   qa.guest   (no group)       (no role)    authenticated but unprivileged
 *
 * Only qa.admin holds the admin role among these four, so only qa.admin
 * passes admin API route permissions — which is exactly what the Slice 3
 * permission matrix asserts (admin → 200, everyone else → 403).
 *
 * Restricted personas (F239, least-privilege walk). For every core permission
 * `admin.<area>.read` the fixture seeds role `qa_read_<area>` holding exactly
 * `admin.access` + that read right, and user
 * `qa.read.<area with _ as ->@tpfwb.test` in it (see readPersonaEmail()).
 * Role `qa_read_update` holds `admin.access`, every core `admin.*.read` and
 * every core `admin.*.update`; its user is `qa.readupdate@tpfwb.test`. Its
 * view-only grants on the QA items are added by {@see QaAccessPersonaFixture}
 * once those items exist. Role `qa_role_update` holds exactly `admin.access`,
 * `admin.role.read` and `admin.role.update` (no grants); its user is
 * `qa.roleupdate@tpfwb.test`. Page lock walk personas (F259):
 * `qa.pagedelete@tpfwb.test` (role `qa_page_delete`: access, page read,
 * page delete) and `qa.pagepublish@tpfwb.test` (role `qa_page_publish`:
 * access, page read, page_version.publish); their grants on the content page
 * `qa-events` are added by {@see QaAccessPersonaFixture}. December walk personas
 * (task `2026-11-27-december-revision-rework` P10):
 * `qa.interviewer@tpfwb.test` (`form.on_behalf`, in `subject` for page ACL;
 * update on `qa_access_group` from {@see QaAccessPersonaFixture}),
 * `qa.actioneditor@tpfwb.test` (`admin.access`, `admin.action.read`,
 * `admin.action.update`, no create, no arms, no item grants),
 * `qa.blinded@tpfwb.test` (`admin.access`, `admin.user.read`,
 * `admin.scheduled_job.read`, no arms; read on `qa_access_group` from the
 * access fixture). Roles and their permissions go through
 * {@see AdminRoleService} and {@see AdminRolePermissionService} as qa.admin (Testing Rule 8), never raw SQL. No
 * restricted persona has two-factor login; only the interviewer holds a group
 * (`subject`) so they can open the QA form pages.
 *
 * The fixture is tagged with the `qa` group so `doctrine:fixtures:load
 * --group=qa --append` loads ONLY these rows on top of the migration
 * baseline (never purging the seeded lookups/styles/routes).
 */
final class QaBaselineFixture extends Fixture implements FixtureGroupInterface
{
    /**
     * Bump whenever the seeded rows change shape (added/removed/renamed
     * persona or attribute). Smoke tests read the marker user's name and
     * assert it equals this constant so a DB seeded by an OLD fixture fails
     * fast with a clear message instead of producing confusing downstream
     * failures (plan §32 / AGENTS.md Testing Rule 32).
     */
    public const QA_FIXTURE_VERSION = '2026_11_29_002';

    /** Shared password for every QA persona. Test-only, never a real secret. */
    public const QA_PASSWORD = 'QaPassw0rd!2026';

    public const QA_ADMIN_EMAIL = 'qa.admin@tpfwb.test';
    public const QA_EDITOR_EMAIL = 'qa.editor@tpfwb.test';
    public const QA_USER_EMAIL = 'qa.user@tpfwb.test';
    public const QA_GUEST_EMAIL = 'qa.guest@tpfwb.test';

    /** Persona holding every core read and update right (view grants only on the QA items). */
    public const QA_READ_UPDATE_EMAIL = 'qa.readupdate@tpfwb.test';
    public const QA_READ_UPDATE_ROLE = 'qa_read_update';

    /** Role editor without the permission catalogue right: exactly admin.access, admin.role.read, admin.role.update (F224). */
    public const QA_ROLE_UPDATE_EMAIL = 'qa.roleupdate@tpfwb.test';
    public const QA_ROLE_UPDATE_ROLE = 'qa_role_update';

    /**
     * Page delete without update: `admin.access`, `admin.page.read`, `admin.page.delete`.
     * Read + delete grant on `qa-events` is added by {@see QaAccessPersonaFixture}.
     */
    public const QA_PAGE_DELETE_EMAIL = 'qa.pagedelete@tpfwb.test';
    public const QA_PAGE_DELETE_ROLE = 'qa_page_delete';

    /**
     * Page publish without update: `admin.access`, `admin.page.read`, `admin.page_version.publish`.
     * Read + update grant on `qa-events` is added by {@see QaAccessPersonaFixture}.
     */
    public const QA_PAGE_PUBLISH_EMAIL = 'qa.pagepublish@tpfwb.test';
    public const QA_PAGE_PUBLISH_ROLE = 'qa_page_publish';

    /**
     * Interviewer: `form.on_behalf` only (plus `subject` membership for page ACL).
     * Update on `qa_access_group` is added by {@see QaAccessPersonaFixture}.
     */
    public const QA_INTERVIEWER_EMAIL = 'qa.interviewer@tpfwb.test';
    public const QA_INTERVIEWER_ROLE = 'qa_interviewer';

    /**
     * Action editor without item grants: `admin.access`, `admin.action.read`,
     * `admin.action.update` (no create, no arms.read, no grants).
     */
    public const QA_ACTION_EDITOR_EMAIL = 'qa.actioneditor@tpfwb.test';
    public const QA_ACTION_EDITOR_ROLE = 'qa_action_editor';

    /**
     * Blinded coordinator: `admin.access`, `admin.user.read`,
     * `admin.scheduled_job.read` (no arms.read). Read on `qa_access_group` is
     * added by {@see QaAccessPersonaFixture}.
     */
    public const QA_BLINDED_EMAIL = 'qa.blinded@tpfwb.test';
    public const QA_BLINDED_ROLE = 'qa_blinded';

    /** Participant the interviewer manages (membership on `qa_access_group` from the access fixture). */
    public const QA_PARTICIPANT_EMAIL = 'qa.participant@tpfwb.test';

    /** Matches a core area read right and captures the area (`admin.page_version.read` → `page_version`). */
    private const READ_PERMISSION_PATTERN = '/^admin\.([a-z0-9_]+)\.read$/';
    private const UPDATE_PERMISSION_PATTERN = '/^admin\.[a-z0-9_]+\.update$/';
    private const ADMIN_ACCESS_PERMISSION = 'admin.access';

    /**
     * Marker user whose display name carries QA_FIXTURE_VERSION so the
     * applied fixture version is observable from the database itself.
     */
    public const QA_FIXTURE_MARKER_EMAIL = 'qa.fixture@tpfwb.test';

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AdminRoleService $adminRoleService,
        private readonly AdminRolePermissionService $adminRolePermissions,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Email of the read-only persona for one core read right, by the persona
     * contract: `admin.page_version.read` → `qa.read.page-version@tpfwb.test`.
     */
    public static function readPersonaEmail(string $readPermission): string
    {
        return sprintf('qa.read.%s@tpfwb.test', str_replace('_', '-', self::readArea($readPermission)));
    }

    /** Role name of the read-only persona: `admin.page_version.read` → `qa_read_page_version`. */
    public static function readPersonaRole(string $readPermission): string
    {
        return 'qa_read_' . self::readArea($readPermission);
    }

    /** Whether a permission name is a core area read right (`admin.<area>.read`). */
    public static function isAreaReadPermission(string $permissionName): bool
    {
        return preg_match(self::READ_PERMISSION_PATTERN, $permissionName) === 1;
    }

    private static function readArea(string $readPermission): string
    {
        if (preg_match(self::READ_PERMISSION_PATTERN, $readPermission, $match) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an admin.<area>.read permission.', $readPermission));
        }

        return $match[1];
    }

    /**
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['qa'];
    }

    public function load(ObjectManager $manager): void
    {
        $activeStatus = $manager->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::USER_STATUS,
            'lookupCode' => LookupService::USER_STATUS_ACTIVE,
        ]);
        $userType = $manager->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::USER_TYPES,
            'lookupCode' => LookupService::USER_TYPES_USER,
        ]);

        if (!$activeStatus instanceof Lookup || !$userType instanceof Lookup) {
            throw new \RuntimeException(
                'QA baseline cannot seed users: userStatus/userTypes lookups are missing. '
                . 'Run migrations before loading fixtures (php bin/console doctrine:migrations:migrate).'
            );
        }

        $adminRole = $manager->getRepository(Role::class)->findOneBy(['isSuperuser' => true]);
        if (!$adminRole instanceof Role) {
            throw new \RuntimeException(
                'QA baseline cannot seed qa.admin: no role with is_superuser is present. '
                . 'The schema baseline migrations must run first.'
            );
        }

        // `subject` is part of the production seed too; map the editor/user
        // personas onto it. Resolve defensively so the fixture still seeds the
        // critical admin persona on an unusual DB.
        $subjectGroup = $manager->getRepository(Group::class)->findOneBy(['name' => 'subject']);

        $qaAdmin = $this->createPersona(
            $manager,
            self::QA_ADMIN_EMAIL,
            'QA Admin',
            $activeStatus,
            $userType,
            [],
            $adminRole,
        );
        $this->createPersona(
            $manager,
            self::QA_EDITOR_EMAIL,
            'QA Editor',
            $activeStatus,
            $userType,
            array_filter([$subjectGroup]),
            null,
        );
        $this->createPersona(
            $manager,
            self::QA_USER_EMAIL,
            'QA User',
            $activeStatus,
            $userType,
            array_filter([$subjectGroup]),
            null,
        );
        $this->createPersona(
            $manager,
            self::QA_GUEST_EMAIL,
            'QA Guest',
            $activeStatus,
            $userType,
            [],
            null,
        );

        // Version marker: name carries QA_FIXTURE_VERSION (see constant docblock).
        $this->createPersona(
            $manager,
            self::QA_FIXTURE_MARKER_EMAIL,
            self::QA_FIXTURE_VERSION,
            $activeStatus,
            $userType,
            [],
            null,
        );

        $manager->flush();

        $this->seedRestrictedPersonas(
            $manager,
            (int) $qaAdmin->getId(),
            $activeStatus,
            $userType,
            array_filter([$subjectGroup]),
        );

        $manager->flush();
    }

    /**
     * One read-only persona per core `admin.<area>.read`, plus the read/update
     * persona (see the class docblock). Roles are created and filled through
     * {@see AdminRoleService} and {@see AdminRolePermissionService} as qa.admin, exactly as the Roles screen does.
     *
     * @param list<Group> $subjectGroups the default `subject` group when present (interviewer page ACL)
     */
    private function seedRestrictedPersonas(
        ObjectManager $manager,
        int $qaAdminId,
        Lookup $activeStatus,
        Lookup $userType,
        array $subjectGroups,
    ): void
    {
        /** @var list<Permission> $corePermissions */
        $corePermissions = $manager->getRepository(Permission::class)->findBy(['plugin' => null], ['name' => 'ASC']);

        $idsByName = [];
        foreach ($corePermissions as $permission) {
            $idsByName[$permission->getName()] = (int) $permission->getId();
        }
        if (!isset($idsByName[self::ADMIN_ACCESS_PERMISSION])) {
            throw new \RuntimeException('QA baseline cannot seed restricted personas: the core permission admin.access is missing.');
        }
        $accessId = $idsByName[self::ADMIN_ACCESS_PERMISSION];

        $readUpdateIds = [$accessId];
        foreach ($idsByName as $name => $id) {
            if (self::isAreaReadPermission($name)) {
                $role = $this->createRoleWithPermissions($manager, $qaAdminId, self::readPersonaRole($name), 'QA read-only persona for ' . $name, [$accessId, $id]);
                $this->createPersona($manager, self::readPersonaEmail($name), 'QA Read ' . $name, $activeStatus, $userType, [], $role);
                $readUpdateIds[] = $id;
            } elseif (preg_match(self::UPDATE_PERMISSION_PATTERN, $name) === 1) {
                $readUpdateIds[] = $id;
            }
        }

        $role = $this->createRoleWithPermissions($manager, $qaAdminId, self::QA_READ_UPDATE_ROLE, 'QA persona with every core read and update right', $readUpdateIds);
        $this->createPersona($manager, self::QA_READ_UPDATE_EMAIL, 'QA Read Update', $activeStatus, $userType, [], $role);

        $roleUpdateIds = [];
        foreach (['admin.access', 'admin.role.read', 'admin.role.update'] as $name) {
            if (!isset($idsByName[$name])) {
                throw new \RuntimeException(sprintf('QA baseline cannot seed %s: the core permission %s is missing.', self::QA_ROLE_UPDATE_EMAIL, $name));
            }
            $roleUpdateIds[] = $idsByName[$name];
        }
        $role = $this->createRoleWithPermissions($manager, $qaAdminId, self::QA_ROLE_UPDATE_ROLE, 'QA persona that edits roles without the permission catalogue right', $roleUpdateIds);
        $this->createPersona($manager, self::QA_ROLE_UPDATE_EMAIL, 'QA Role Update', $activeStatus, $userType, [], $role);

        $pageDeleteIds = [];
        foreach (['admin.access', 'admin.page.read', 'admin.page.delete'] as $name) {
            if (!isset($idsByName[$name])) {
                throw new \RuntimeException(sprintf('QA baseline cannot seed %s: the core permission %s is missing.', self::QA_PAGE_DELETE_EMAIL, $name));
            }
            $pageDeleteIds[] = $idsByName[$name];
        }
        $role = $this->createRoleWithPermissions($manager, $qaAdminId, self::QA_PAGE_DELETE_ROLE, 'QA persona that may delete a page but not edit it', $pageDeleteIds);
        $this->createPersona($manager, self::QA_PAGE_DELETE_EMAIL, 'QA Page Delete', $activeStatus, $userType, [], $role);

        $pagePublishIds = [];
        foreach (['admin.access', 'admin.page.read', 'admin.page_version.publish'] as $name) {
            if (!isset($idsByName[$name])) {
                throw new \RuntimeException(sprintf('QA baseline cannot seed %s: the core permission %s is missing.', self::QA_PAGE_PUBLISH_EMAIL, $name));
            }
            $pagePublishIds[] = $idsByName[$name];
        }
        $role = $this->createRoleWithPermissions($manager, $qaAdminId, self::QA_PAGE_PUBLISH_ROLE, 'QA persona that may publish a page but not edit it', $pagePublishIds);
        $this->createPersona($manager, self::QA_PAGE_PUBLISH_EMAIL, 'QA Page Publish', $activeStatus, $userType, [], $role);

        if (!isset($idsByName['form.on_behalf'])) {
            throw new \RuntimeException(sprintf(
                'QA baseline cannot seed %s: the core permission form.on_behalf is missing.',
                self::QA_INTERVIEWER_EMAIL,
            ));
        }
        $role = $this->createRoleWithPermissions(
            $manager,
            $qaAdminId,
            self::QA_INTERVIEWER_ROLE,
            'QA interviewer: form.on_behalf; update on qa_access_group from the access fixture',
            [$idsByName['form.on_behalf']],
        );
        $this->createPersona(
            $manager,
            self::QA_INTERVIEWER_EMAIL,
            'QA Interviewer',
            $activeStatus,
            $userType,
            $subjectGroups,
            $role,
        );

        $actionEditorIds = [];
        foreach (['admin.access', 'admin.action.read', 'admin.action.update'] as $name) {
            if (!isset($idsByName[$name])) {
                throw new \RuntimeException(sprintf(
                    'QA baseline cannot seed %s: the core permission %s is missing.',
                    self::QA_ACTION_EDITOR_EMAIL,
                    $name,
                ));
            }
            $actionEditorIds[] = $idsByName[$name];
        }
        $role = $this->createRoleWithPermissions(
            $manager,
            $qaAdminId,
            self::QA_ACTION_EDITOR_ROLE,
            'QA action editor with read and update, no create, no arms, no item grants',
            $actionEditorIds,
        );
        $this->createPersona($manager, self::QA_ACTION_EDITOR_EMAIL, 'QA Action Editor', $activeStatus, $userType, [], $role);

        $blindedIds = [];
        foreach (['admin.access', 'admin.user.read', 'admin.scheduled_job.read'] as $name) {
            if (!isset($idsByName[$name])) {
                throw new \RuntimeException(sprintf(
                    'QA baseline cannot seed %s: the core permission %s is missing.',
                    self::QA_BLINDED_EMAIL,
                    $name,
                ));
            }
            $blindedIds[] = $idsByName[$name];
        }
        $role = $this->createRoleWithPermissions(
            $manager,
            $qaAdminId,
            self::QA_BLINDED_ROLE,
            'QA blinded coordinator: users and jobs without arms.read',
            $blindedIds,
        );
        $this->createPersona($manager, self::QA_BLINDED_EMAIL, 'QA Blinded', $activeStatus, $userType, [], $role);

        // Ordinary participant; group membership on qa_access_group is added by QaAccessPersonaFixture.
        $this->createPersona(
            $manager,
            self::QA_PARTICIPANT_EMAIL,
            'QA Participant',
            $activeStatus,
            $userType,
            $subjectGroups,
            null,
        );
    }

    /**
     * @param list<int> $permissionIds
     */
    private function createRoleWithPermissions(ObjectManager $manager, int $qaAdminId, string $name, string $description, array $permissionIds): Role
    {
        $this->adminRoleService->createRole($qaAdminId, ['name' => $name, 'description' => $description]);
        $role = $manager->getRepository(Role::class)->findOneBy(['name' => $name]);
        if (!$role instanceof Role) {
            throw new \RuntimeException(sprintf('QA baseline could not create role %s.', $name));
        }
        $this->adminRolePermissions->updateRolePermissions($qaAdminId, (int) $role->getId(), $permissionIds);

        return $role;
    }

    /**
     * @param list<Group> $groups
     */
    private function createPersona(
        ObjectManager $manager,
        string $email,
        string $displayName,
        Lookup $activeStatus,
        Lookup $userType,
        array $groups,
        ?Role $role,
    ): User {
        $user = new User(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), PublicId::generate());
        $user->setEmail($email);
        $user->setName($displayName);
        $user->setUserName($email);
        $user->setBlocked(false);
        $user->setStatus($activeStatus);
        $user->setUserType($userType);
        $user->setPassword($this->passwordHasher->hashPassword($user, self::QA_PASSWORD));
        $user->markActivated(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $user->bumpAclVersion();
        $manager->persist($user);

        foreach ($groups as $group) {
            $membership = new UsersGroup();
            $membership->setUser($user);
            $membership->setGroup($group);
            $manager->persist($membership);
        }

        if ($role instanceof Role) {
            $user->addRole($role);
        }

        // Deterministic validation code (no randomness, anti-flakiness §9):
        // derived from the email so re-seeding a fresh DB is reproducible.
        $code = new ValidationCode(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $code->setCode(strtoupper(substr(hash('sha256', 'qa-validation-' . $email), 0, 16)));
        $code->setUser($user);
        $manager->persist($code);

        return $user;
    }
}
