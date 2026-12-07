<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Auth;

use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Entity\ValidationCode;
use App\Entity\ValidationCodeGroup;
use App\Service\Auth\RegistrationService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group as TestGroup;

/**
 * Integration coverage for {@see RegistrationService} — both registration
 * modes driven by the CMS register section:
 *   - code-required (open_registration = 0): the atomic, single-use
 *     consumption of a supplied registration code and its linkage to the
 *     new user;
 *   - open (open_registration = 1): a fresh code is minted server-side,
 *     marked consumed and linked to the new user, and any submitted code is
 *     ignored.
 *
 * Code-required tests use the seeded `register` page (open_registration
 * defaults to 0). Open-mode tests build a qa-scoped register page/section
 * configured with open_registration = 1. Real services are used end to end
 * (no domain mocking). All rows are qa-scoped and rolled back by DAMA.
 *
 * Concurrency note: DAMA wraps the whole test in ONE connection/transaction, so
 * genuinely parallel connections cannot be exercised here. The "only one user
 * per code" guarantee is therefore proven by a deterministic SEQUENTIAL
 * double-use (the second attempt must see consumed != null and be rejected) —
 * the same outcome the FOR UPDATE lock enforces under real concurrency.
 */
#[TestGroup('integration')]
final class RegistrationServiceTest extends QaKernelTestCase
{
    private RegistrationService $service;
    private Group $qaGroup;
    private int $registerPageId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->service(RegistrationService::class);
        $this->qaGroup = (new GroupFactory($this->em))->createGroup('qa_register_group');
        $this->registerPageId = $this->resolveRegisterPageId();
    }

    public function testRegisterWithValidCodeCreatesInvitedUserConsumesAndLinksCode(): void
    {
        $code = $this->seedCode('QAREGVALID1', $this->qaGroup);
        $email = 'qa_register_valid@selfhelp.test';

        $this->service->register($this->registerPageId, $email, $code);

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'A user must be created.');
        self::assertFalse($user->isBlocked(), 'A freshly registered user is invited (pending validation), NOT blocked.');
        self::assertSame(
            LookupService::USER_STATUS_INVITED,
            $user->getStatus()?->getLookupCode(),
            'Registration leaves the account in the invited state pending email validation.'
        );
        self::assertSame(1, $this->groupMembershipCount($user, $this->qaGroup), 'The user joins the code group.');

        // The code row in the database is consumed and linked to the new user.
        $row = $this->codeRow($code);
        self::assertNotNull($row['consumed'], 'A successful registration consumes the code.');
        self::assertSame((int) $user->getId(), (int) $row['id_users'], 'validation_codes.id_users must be the new user id.');
    }

    public function testRegisteredUserHasTheUserTypeSetByCode(): void
    {
        // `users.id_user_types` has no database default: registration sets the type by code.
        $code = $this->seedCode('QAREGTYPE01', $this->qaGroup);
        $email = 'qa_register_type@selfhelp.test';

        $this->service->register($this->registerPageId, $email, $code);

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'A user must be created.');
        $userType = $user->getUserType();
        self::assertInstanceOf(Lookup::class, $userType, 'A registered user has a user type.');
        self::assertSame(LookupService::USER_TYPES, $userType->getTypeCode());
        self::assertSame(LookupService::USER_TYPES_USER, $userType->getLookupCode(), 'A registered user has the user type.');
    }

    public function testRegisterWithoutCodeInCodeRequiredModeIsRejected(): void
    {
        $email = 'qa_register_nocode@selfhelp.test';

        try {
            $this->service->register($this->registerPageId, $email, null);
            self::fail('Registration without a code must be rejected in code-required mode.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('registration code is required', $e->getMessage());
        }

        self::assertNull($this->findUser($email), 'No user may be created without a valid code.');
    }

    public function testRegisterWithInvalidCodeIsRejectedAndCreatesNoUser(): void
    {
        $email = 'qa_register_badcode@selfhelp.test';

        try {
            $this->service->register($this->registerPageId, $email, 'NOSUCHCODE0');
            self::fail('An unknown code must be rejected.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Invalid registration code', $e->getMessage());
        }

        self::assertNull($this->findUser($email), 'A failed registration must not create a user.');
    }

    public function testAlreadyConsumedCodeCannotBeReused(): void
    {
        $code = $this->seedCode('QAREGUSED01', $this->qaGroup, consumed: true);
        $email = 'qa_register_consumed@selfhelp.test';

        try {
            $this->service->register($this->registerPageId, $email, $code);
            self::fail('An already-consumed code must be rejected.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('already been used', $e->getMessage());
        }

        self::assertNull($this->findUser($email));
    }

    public function testFailedRegistrationLeavesTheCodeUnconsumedAndUnlinked(): void
    {
        // A code with no group fails AFTER it is claimed but BEFORE the user is
        // created, proving the transaction rolls back validation_codes untouched
        // and never leaves an orphan user behind.
        $code = $this->seedCode('QAREGNOGRP1', null);
        $email = 'qa_register_nogroup@selfhelp.test';

        try {
            $this->service->register($this->registerPageId, $email, $code);
            self::fail('A code with no group must be rejected.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('no group assigned', $e->getMessage());
        }

        $row = $this->codeRow($code);
        self::assertNull($row['consumed'], 'A failed registration must NOT consume the code.');
        self::assertNull($row['id_users'], 'A failed registration must NOT link the code to a user.');
        self::assertNull($this->findUser($email), 'A failed registration must not create an orphan user.');
    }

    public function testCodeCanBeConsumedOnlyOnceUnderSequentialDoubleUse(): void
    {
        $code = $this->seedCode('QAREGONCE01', $this->qaGroup);
        $firstEmail = 'qa_register_first@selfhelp.test';
        $secondEmail = 'qa_register_second@selfhelp.test';

        $this->service->register($this->registerPageId, $firstEmail, $code);

        try {
            $this->service->register($this->registerPageId, $secondEmail, $code);
            self::fail('Re-using the same code must fail.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('already been used', $e->getMessage());
        }

        $firstUser = $this->findUser($firstEmail);
        self::assertInstanceOf(User::class, $firstUser, 'The first registration must succeed.');
        self::assertNull($this->findUser($secondEmail), 'The second registration must create no user.');

        $row = $this->codeRow($code);
        self::assertNotNull($row['consumed']);
        self::assertSame((int) $firstUser->getId(), (int) $row['id_users'], 'The code stays linked to the FIRST user only.');
    }

    public function testCodeRequiredRegistrationMergesCodeGroupAndSectionGroups(): void
    {
        // The register section configures one group; the supplied code grants a
        // DIFFERENT group. The new user must join the UNION of both — this is
        // the whole point of merging code groups with register-style groups.
        $sectionGroup = (new GroupFactory($this->em))->createGroup('qa_reg_section_grp');
        $codeGroup    = $this->qaGroup;
        $pageId = $this->createCodeRequiredPage($sectionGroup);
        $code   = $this->seedCode('QAREGMERGE1', $codeGroup);
        $email  = 'qa_register_merge@selfhelp.test';

        $this->service->register($pageId, $email, $code);

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'A user must be created.');
        self::assertSame(1, $this->groupMembershipCount($user, $codeGroup), 'The user joins the code group.');
        self::assertSame(1, $this->groupMembershipCount($user, $sectionGroup), 'The user also joins the register-section group.');
        self::assertSame(2, $this->totalGroupMembershipCount($user), 'The user joins exactly the union of the code group and the section group.');
    }

    public function testCodeRequiredRegistrationEnrolsEveryGroupOfAMultiGroupCode(): void
    {
        // A single code can grant several groups (validation_code_groups). They
        // must all be merged with the register-section group, deduplicated.
        $sectionGroup = (new GroupFactory($this->em))->createGroup('qa_reg_multi_section');
        $codeGroupA   = $this->qaGroup;
        $codeGroupB   = (new GroupFactory($this->em))->createGroup('qa_reg_multi_code_b');
        $pageId = $this->createCodeRequiredPage($sectionGroup);
        $code   = $this->seedCodeWithGroups('QAREGMULTI1', $codeGroupA, $codeGroupB);
        $email  = 'qa_register_multicode@selfhelp.test';

        $this->service->register($pageId, $email, $code);

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'A user must be created.');
        self::assertSame(1, $this->groupMembershipCount($user, $codeGroupA), 'The user joins the first code group.');
        self::assertSame(1, $this->groupMembershipCount($user, $codeGroupB), 'The user joins the second code group.');
        self::assertSame(1, $this->groupMembershipCount($user, $sectionGroup), 'The user joins the register-section group.');
        self::assertSame(3, $this->totalGroupMembershipCount($user), 'The user joins the deduplicated union of every code group and the section group.');

        // validation_code_groups is the only link between a code and its groups.
        $row = $this->codeRow($code);
        self::assertNotNull($row['consumed'], 'The multi-group code is consumed.');
        self::assertSame((int) $user->getId(), (int) $row['id_users'], 'The code is linked to the new user.');
        self::assertSame(
            [(int) $codeGroupA->getId(), (int) $codeGroupB->getId()],
            $this->codeGroupIds($code),
            'The consumed code keeps both group links.'
        );
    }

    // -- open registration --------------------------------------------------

    public function testOpenRegistrationCreatesUserWithoutACodeAndMintsAConsumedLinkedCode(): void
    {
        $pageId = $this->createOpenRegistrationPage($this->qaGroup);
        $email = 'qa_register_open@selfhelp.test';

        // No code supplied — open mode must not require one.
        $this->service->register($pageId, $email, null);

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'Open registration creates a user without a code.');
        self::assertFalse($user->isBlocked(), 'A freshly registered user is invited (pending validation), NOT blocked.');
        self::assertSame(
            LookupService::USER_STATUS_INVITED,
            $user->getStatus()?->getLookupCode(),
            'Open registration leaves the account invited pending email validation.'
        );
        self::assertSame(1, $this->groupMembershipCount($user, $this->qaGroup), 'The user joins the section-configured group.');

        // A unique code is minted, consumed immediately and linked to the user.
        $row = $this->codeRowForUser((int) $user->getId());
        self::assertNotNull($row['consumed'], 'The minted code is immediately consumed.');
        self::assertSame(
            [(int) $this->qaGroup->getId()],
            $this->codeGroupIds($row['code']),
            'The minted code carries the section group through validation_code_groups.'
        );
        self::assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $row['code'], 'The code is 8 uppercase alphanumerics.');
    }

    public function testOpenRegistrationIgnoresASubmittedCode(): void
    {
        $pageId = $this->createOpenRegistrationPage($this->qaGroup);
        $email = 'qa_register_open_ignore@selfhelp.test';

        // A bogus value that would be rejected as "Invalid registration code"
        // in code-required mode must be ignored entirely in open mode.
        $this->service->register($pageId, $email, 'qa-bogus-ignored-code');

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'Open registration ignores the submitted code and still creates the user.');

        $row = $this->codeRowForUser((int) $user->getId());
        self::assertNotSame('qa-bogus-ignored-code', $row['code'], 'The submitted code is ignored; a fresh one is minted.');
        self::assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $row['code']);
        self::assertNotNull($row['consumed']);

        // The submitted value never lands in validation_codes.
        $persisted = $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM validation_codes WHERE code = :code',
            ['code' => 'qa-bogus-ignored-code']
        );
        self::assertFalse($persisted, 'The submitted code is never persisted.');
    }

    public function testOpenRegistrationEnrolsTheUserIntoEverySelectedGroup(): void
    {
        // A register style that selected TWO groups (e.g. "subject" + a
        // custom group) must enrol the new user into BOTH — the historical bug
        // only kept the first group because the value was cast with (int).
        $groupA = $this->qaGroup;
        $groupB = (new GroupFactory($this->em))->createGroup('qa_register_group_2');
        $pageId = $this->createOpenRegistrationPage($groupA, $groupB);
        $email  = 'qa_register_multi_group@selfhelp.test';

        $this->service->register($pageId, $email, null);

        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user, 'Open registration creates the user.');
        self::assertSame(1, $this->groupMembershipCount($user, $groupA), 'The user joins the first selected group.');
        self::assertSame(1, $this->groupMembershipCount($user, $groupB), 'The user joins the second selected group.');
        self::assertSame(2, $this->totalGroupMembershipCount($user), 'The user joins exactly the two selected groups — no more, no fewer.');
    }

    // -- helpers ------------------------------------------------------------

    private function resolveRegisterPageId(): int
    {
        $raw = $this->em->getConnection()->fetchOne("SELECT id FROM pages WHERE keyword = 'register' LIMIT 1");
        self::assertNotFalse($raw, 'The seeded register page must exist (run composer test:reset-db).');

        return is_numeric($raw) ? (int) $raw : 0;
    }

    private function seedCode(string $code, ?Group $group, bool $consumed = false): string
    {
        $entity = new ValidationCode();
        $entity->setCode($code);
        if ($consumed) {
            $entity->setConsumed(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        }
        $this->em->persist($entity);
        if ($group !== null) {
            $link = new ValidationCodeGroup();
            $link->setCode($entity);
            $link->setGroup($group);
            $this->em->persist($link);
        }
        $this->em->flush();

        return $code;
    }

    /**
     * Seed a multi-group code: every group is linked via validation_code_groups
     * (the only link between a code and its groups), exactly as
     * RegistrationCodeService::generate does.
     */
    private function seedCodeWithGroups(string $code, Group ...$groups): string
    {
        $entity = new ValidationCode();
        $entity->setCode($code);
        $this->em->persist($entity);

        foreach ($groups as $group) {
            $link = new ValidationCodeGroup();
            $link->setCode($entity);
            $link->setGroup($group);
            $this->em->persist($link);
        }
        $this->em->flush();

        return $code;
    }

    private function findUser(string $email): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower($email)]);
    }

    private function groupMembershipCount(User $user, Group $group): int
    {
        // UsersGroup has a composite identity, so COUNT(ug) is not a valid DQL
        // path expression; hydrate the matching rows and count them instead.
        $rows = $this->em->createQuery(
            'SELECT ug FROM ' . UsersGroup::class . ' ug WHERE ug.user = :user AND ug.group = :group'
        )->setParameter('user', $user)->setParameter('group', $group)->getResult();

        return is_array($rows) ? count($rows) : 0;
    }

    private function totalGroupMembershipCount(User $user): int
    {
        $rows = $this->em->createQuery(
            'SELECT ug FROM ' . UsersGroup::class . ' ug WHERE ug.user = :user'
        )->setParameter('user', $user)->getResult();

        return is_array($rows) ? count($rows) : 0;
    }

    /**
     * Build a qa-scoped register page + register-style section configured for
     * open registration (open_registration = 1) with the given qa groups.
     */
    private function createOpenRegistrationPage(Group ...$groups): int
    {
        return $this->seedRegisterPage('qa_register_open', 'qa_register_open_form', '1', ...$groups);
    }

    /**
     * Build a qa-scoped register page + register-style section configured for
     * code-required registration (open_registration = 0) with the given qa
     * groups as the section's group set, so merge-with-code behaviour can be
     * exercised without touching the shared seeded register section.
     */
    private function createCodeRequiredPage(Group ...$groups): int
    {
        return $this->seedRegisterPage('qa_register_closed', 'qa_register_closed_form', '0', ...$groups);
    }

    /**
     * Build a qa-scoped register page + register-style section with the given
     * open_registration flag and group set (stored as the comma-joined
     * MultiSelect value), so the service resolves the policy without touching
     * the shared seeded register section. All rows roll back with the DAMA
     * transaction.
     */
    private function seedRegisterPage(string $keyword, string $sectionName, string $openFlag, Group ...$groups): int
    {
        $conn = $this->em->getConnection();

        $groupIds = implode(',', array_map(
            static fn(Group $g): string => (string) ($g->getId() ?? 0),
            $groups
        ));

        $conn->executeStatement(
            "INSERT INTO `pages` (`keyword`, `url`, `id_page_types`, `id_page_access_types`, `is_open_access`)
             SELECT :keyword, :url, pt.id, lat.id, 1
             FROM `page_types` pt, `lookups` lat
             WHERE pt.`name` = 'system' AND lat.`type_code` = 'pageAccessTypes' AND lat.`lookup_code` = 'web' LIMIT 1",
            ['keyword' => $keyword, 'url' => '/' . $keyword]
        );
        $conn->executeStatement(
            "INSERT INTO `sections` (`id_styles`, `name`)
             SELECT st.id, :section FROM `styles` st WHERE st.`name` = 'register'",
            ['section' => $sectionName]
        );
        $conn->executeStatement(
            "INSERT INTO `rel_pages_sections` (`id_pages`, `id_sections`, `position`)
             SELECT p.id, s.id, 10 FROM `pages` p, `sections` s
             WHERE p.`keyword` = :keyword AND s.`name` = :section",
            ['keyword' => $keyword, 'section' => $sectionName]
        );
        $conn->executeStatement(
            "INSERT INTO `sections_fields_translation` (`id_sections`, `id_fields`, `id_languages`, `content`)
             SELECT s.id, f.id, 1, :open
             FROM `sections` s JOIN `fields` f ON f.`name` = 'open_registration'
             WHERE s.`name` = :section",
            ['open' => $openFlag, 'section' => $sectionName]
        );
        $conn->executeStatement(
            "INSERT INTO `sections_fields_translation` (`id_sections`, `id_fields`, `id_languages`, `content`)
             SELECT s.id, f.id, 1, :gid
             FROM `sections` s JOIN `fields` f ON f.`name` = 'group'
             WHERE s.`name` = :section",
            ['gid' => $groupIds, 'section' => $sectionName]
        );

        $pageId = $conn->fetchOne("SELECT id FROM `pages` WHERE `keyword` = :keyword", ['keyword' => $keyword]);
        self::assertNotFalse($pageId, 'The qa register page must be created.');

        return is_numeric($pageId) ? (int) $pageId : 0;
    }

    /**
     * @return array{code: string, consumed: ?string, id_users: ?int}
     */
    private function codeRowForUser(int $userId): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT code, consumed, id_users FROM validation_codes WHERE id_users = :uid',
            ['uid' => $userId]
        );
        self::assertIsArray($row, "A validation code must be linked to user {$userId}.");

        $consumed = $row['consumed'] ?? null;
        $idUsers = $row['id_users'] ?? null;

        return [
            'code'      => is_string($row['code'] ?? null) ? $row['code'] : '',
            'consumed'  => is_string($consumed) ? $consumed : null,
            'id_users'  => is_numeric($idUsers) ? (int) $idUsers : null,
        ];
    }

    /**
     * Group ids linked to a code through validation_code_groups, ascending.
     *
     * @return list<int>
     */
    private function codeGroupIds(string $code): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT id_groups FROM validation_code_groups WHERE code = :code ORDER BY id_groups',
            ['code' => $code]
        );

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids);
    }

    /**
     * @return array{consumed: ?string, id_users: ?int}
     */
    private function codeRow(string $code): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT consumed, id_users FROM validation_codes WHERE code = :code',
            ['code' => $code]
        );
        self::assertIsArray($row, "Code {$code} must exist.");

        $consumed = $row['consumed'] ?? null;
        $idUsers = $row['id_users'] ?? null;

        return [
            'consumed' => is_string($consumed) ? $consumed : null,
            'id_users' => is_numeric($idUsers) ? (int) $idUsers : null,
        ];
    }
}
