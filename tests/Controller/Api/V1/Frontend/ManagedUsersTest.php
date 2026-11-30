<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Group;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The picker of a form that may be filled in for a participant (contract C6): `GET /cms-api/v1/users/managed` lists, a
 * page at a time and as id and label only, the users the signed-in person manages: the update bit on a group of the
 * user (the superuser manages everyone). The route needs the right `form.on_behalf`.
 */
#[PhpUnitGroup('security')]
final class ManagedUsersTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use PermissionMatrixProvider;

    private const URI = '/cms-api/v1/users/managed';

    private EntityManagerInterface $em;
    private Connection $db;
    private UserFactory $users;
    private RoleFactory $roles;
    private RoleDataAccessFactory $grants;
    private GroupFactory $groups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class));
        $this->roles = new RoleFactory($this->em);
        $this->grants = new RoleDataAccessFactory($this->em, $this->service(LookupService::class), $this->service(DataAccessSecurityService::class));
        $this->groups = new GroupFactory($this->em);
    }

    public function testOnlyThoseWhoHoldTheRightMayAsk(): void
    {
        $this->assertAdminOnlyMatrix('GET', self::URI);
    }

    public function testAnInterviewerSeesTheUsersOfTheirGroupAndNobodyElse(): void
    {
        $managed = $this->groups->createGroup('qa_mu_scope_g');
        $other = $this->groups->createGroup('qa_mu_scope_h');
        $interviewer = $this->interviewer('qa_mu_scope', [(int) $managed->getId() => DataAccessSecurityService::PERMISSION_UPDATE]);
        $bea = $this->participant('qa.mu.scope.bea@selfhelp.test', 'Bea Beta', [$managed]);
        $ada = $this->participant('qa.mu.scope.ada@selfhelp.test', 'Ada Alpha', [$managed]);
        $this->participant('qa.mu.scope.cleo@selfhelp.test', 'Cleo Gamma', [$other]);

        $envelope = $this->get($interviewer);
        $data = $this->assertEnvelopeSuccess($envelope);
        $this->assertLastResponseMatchesSchema('responses/frontend/users_managed');

        self::assertSame(
            [['id' => (int) $ada->getId(), 'label' => 'Ada Alpha'], ['id' => (int) $bea->getId(), 'label' => 'Bea Beta']],
            $data['items'] ?? null,
            'The users of the group, by label, as id and label only (no e-mail address, no other key).',
        );
        self::assertSame(2, $data['total'] ?? null);
        self::assertSame(1, $data['page'] ?? null);
        self::assertSame(20, $data['page_size'] ?? null);
        self::assertStringNotContainsString('@', (string) json_encode($data, JSON_THROW_ON_ERROR), 'No e-mail address anywhere in the answer.');
    }

    public function testASearchNarrowsTheScopeAndNeverLeavesIt(): void
    {
        $managed = $this->groups->createGroup('qa_mu_search_g');
        $other = $this->groups->createGroup('qa_mu_search_h');
        $interviewer = $this->interviewer('qa_mu_search', [(int) $managed->getId() => DataAccessSecurityService::PERMISSION_UPDATE]);
        $this->participant('qa.mu.search.ada@selfhelp.test', 'Ada Alpha', [$managed]);
        $bea = $this->participant('qa.mu.search.bea@selfhelp.test', 'Bea Beta', [$managed]);
        $this->participant('qa.mu.search.cleo@selfhelp.test', 'Cleo Gamma', [$other]);

        self::assertSame([(int) $bea->getId()], $this->ids($this->get($interviewer, 'search=Beta')));
        self::assertSame([(int) $bea->getId()], $this->ids($this->get($interviewer, 'search=qa.mu.search.bea'), 'The e-mail address is searched, not shown.'));
        self::assertSame([], $this->ids($this->get($interviewer, 'search=Cleo')), 'A user outside the scope is not found by name.');
        self::assertSame([], $this->ids($this->get($interviewer, 'search=qa.mu.search.cleo')), 'Nor by e-mail address.');
        self::assertSame([], $this->ids($this->get($interviewer, 'search=%25')), 'A percent sign is a character, not a wildcard.');
        self::assertSame([], $this->ids($this->get($interviewer, 'search=_')), 'An underscore is a character, not a wildcard.');
        self::assertCount(2, $this->ids($this->get($interviewer, 'search=%20')), 'A blank search is no search.');
    }

    public function testReadAccessToAGroupManagesNobody(): void
    {
        $group = $this->groups->createGroup('qa_mu_read_g');
        $interviewer = $this->interviewer('qa_mu_read', [(int) $group->getId() => DataAccessSecurityService::PERMISSION_READ]);
        $this->participant('qa.mu.read.ada@selfhelp.test', 'Ada Alpha', [$group]);

        $data = $this->assertEnvelopeSuccess($this->get($interviewer));

        self::assertSame([], $data['items'] ?? null);
        self::assertSame(0, $data['total'] ?? null);
    }

    public function testThePersonWhoHoldsNoGrantOnAnyGroupManagesNobody(): void
    {
        $group = $this->groups->createGroup('qa_mu_none_g');
        $interviewer = $this->interviewer('qa_mu_none', []);
        $this->participant('qa.mu.none.ada@selfhelp.test', 'Ada Alpha', [$group]);

        self::assertSame([], $this->ids($this->get($interviewer)));
    }

    public function testTheGroupFilterNarrowsTheScopeInEveryNotation(): void
    {
        $first = $this->groups->createGroup('qa_mu_groups_a');
        $second = $this->groups->createGroup('qa_mu_groups_b');
        $unmanaged = $this->groups->createGroup('qa_mu_groups_c');
        $interviewer = $this->interviewer('qa_mu_groups', [
            (int) $first->getId() => DataAccessSecurityService::PERMISSION_UPDATE,
            (int) $second->getId() => DataAccessSecurityService::PERMISSION_UPDATE,
        ]);
        $ada = $this->participant('qa.mu.groups.ada@selfhelp.test', 'Ada Alpha', [$first]);
        $bea = $this->participant('qa.mu.groups.bea@selfhelp.test', 'Bea Beta', [$second]);
        $this->participant('qa.mu.groups.cleo@selfhelp.test', 'Cleo Gamma', [$unmanaged]);

        $adaId = (int) $ada->getId();
        $beaId = (int) $bea->getId();
        self::assertSame([$adaId, $beaId], $this->ids($this->get($interviewer)), 'Without a filter: every managed user.');
        self::assertSame([$adaId], $this->ids($this->get($interviewer, 'group_ids=' . $first->getId())));
        self::assertSame([$adaId, $beaId], $this->ids($this->get($interviewer, 'group_ids=' . $first->getId() . ',' . $second->getId())));
        self::assertSame([$adaId, $beaId], $this->ids($this->get($interviewer, 'group_ids[]=' . $first->getId() . '&group_ids[]=' . $second->getId())));
        self::assertSame([], $this->ids($this->get($interviewer, 'group_ids=' . $unmanaged->getId())), 'A group the person does not manage lists nobody.');
        self::assertSame([], $this->ids($this->get($interviewer, 'group_ids=abc')), 'A filter of only junk lists nobody (it is never "no filter").');
        self::assertSame([], $this->ids($this->get($interviewer, 'group_ids=')), 'An empty filter lists nobody.');
    }

    public function testAPageHoldsAtMostFiftyUsers(): void
    {
        $group = $this->groups->createGroup('qa_mu_page_g');
        $interviewer = $this->interviewer('qa_mu_page', [(int) $group->getId() => DataAccessSecurityService::PERMISSION_UPDATE]);
        for ($i = 1; $i <= 55; ++$i) {
            $this->participant(sprintf('qa.mu.page.%02d@selfhelp.test', $i), sprintf('Participant %02d', $i), [$group]);
        }

        $first = $this->assertEnvelopeSuccess($this->get($interviewer, 'page_size=500'));
        self::assertSame(50, $first['page_size'] ?? null, 'A larger page is cut to the maximum.');
        self::assertCount(50, is_array($first['items'] ?? null) ? $first['items'] : []);
        self::assertSame(55, $first['total'] ?? null);

        $second = $this->assertEnvelopeSuccess($this->get($interviewer, 'page_size=500&page=2'));
        self::assertCount(5, is_array($second['items'] ?? null) ? $second['items'] : []);
        self::assertSame(2, $second['page'] ?? null);

        $small = $this->assertEnvelopeSuccess($this->get($interviewer, 'page_size=10&page=3'));
        $labels = array_column(is_array($small['items'] ?? null) ? $small['items'] : [], 'label');
        self::assertSame(array_map(static fn (int $n): string => sprintf('Participant %02d', $n), range(21, 30)), $labels, 'Ordered by label, page by page.');

        $zero = $this->assertEnvelopeSuccess($this->get($interviewer, 'page_size=0&page=0'));
        self::assertSame(1, $zero['page_size'] ?? null, 'A page holds at least one user.');
        self::assertSame(1, $zero['page'] ?? null);
    }

    public function testTheLabelIsANameNeverAnAddress(): void
    {
        $group = $this->groups->createGroup('qa_mu_label_g');
        $interviewer = $this->interviewer('qa_mu_label', [(int) $group->getId() => DataAccessSecurityService::PERMISSION_UPDATE]);
        $named = $this->participant('qa.mu.label.named@selfhelp.test', 'Nora Named', [$group]);
        $unnamed = $this->participant('qa.mu.label.unnamed@selfhelp.test', '', [$group]);
        $handle = $this->participant('qa.mu.label.handle@selfhelp.test', '', [$group]);
        $handle->setUserName('qa_mu_handle');
        $addressAsName = $this->participant('qa.mu.label.address@selfhelp.test', 'qa.mu.label.shown@selfhelp.test', [$group]);
        $this->em->flush();

        $data = $this->assertEnvelopeSuccess($this->get($interviewer));
        $labels = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            self::assertIsArray($item);
            $labels[self::coerceInt($item['id'] ?? null)] = $item['label'] ?? null;
        }

        self::assertSame('Nora Named', $labels[(int) $named->getId()] ?? null);
        self::assertSame('User ' . $unnamed->getId(), $labels[(int) $unnamed->getId()] ?? null, 'A user name that is an address is not a label.');
        self::assertSame('qa_mu_handle', $labels[(int) $handle->getId()] ?? null, 'Without a name the handle is the label.');
        self::assertSame('User ' . $addressAsName->getId(), $labels[(int) $addressAsName->getId()] ?? null, 'A name that is an address is not a label.');
    }

    public function testSystemAccountsAreNeverListed(): void
    {
        $group = $this->groups->createGroup('qa_mu_system_g');
        $interviewer = $this->interviewer('qa_mu_system', [(int) $group->getId() => DataAccessSecurityService::PERMISSION_UPDATE]);
        $person = $this->participant('qa.mu.system.person@selfhelp.test', 'A Person', [$group]);
        $system = $this->participant('qa.mu.system.account@selfhelp.test', 'The Machine', [$group]);
        $this->db->executeStatement('UPDATE users SET is_system = 1 WHERE id = :id', ['id' => (int) $system->getId()]);

        self::assertSame([(int) $person->getId()], $this->ids($this->get($interviewer)));
    }

    public function testTheSuperuserSeesEveryoneButTheSystemAccounts(): void
    {
        $group = $this->groups->createGroup('qa_mu_super_g');
        $person = $this->participant('qa.mu.super.person@selfhelp.test', 'Zed Person', [$group]);
        $system = $this->participant('qa.mu.super.account@selfhelp.test', 'Zed Machine', [$group]);
        $this->db->executeStatement('UPDATE users SET is_system = 1 WHERE id = :id', ['id' => (int) $system->getId()]);
        $admin = $this->loginAsQaAdmin();

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::URI . '?search=Zed', null, $admin));
        self::assertSame([(int) $person->getId()], $this->idsOf($data));

        $everyone = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::URI . '?page_size=50', null, $admin));
        self::assertGreaterThanOrEqual(2, $everyone['total'] ?? 0, 'The administrator is not limited to a group.');

        $inGroup = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::URI . '?group_ids=' . $group->getId(), null, $admin));
        self::assertSame([(int) $person->getId()], $this->idsOf($inGroup), 'The group filter narrows the administrator too.');
    }

    // -- helpers --------------------------------------------------------------------------------------------------------

    /**
     * A person who holds `form.on_behalf` and the given bits on the given groups, through one role.
     *
     * @param array<int, int> $groupBits group id => crud bits
     * @return string the bearer token of the person
     */
    private function interviewer(string $prefix, array $groupBits): string
    {
        $role = $this->roles->createRole($prefix . '_role');
        $this->roles->grantPermission($role, 'form.on_behalf');
        foreach ($groupBits as $groupId => $bits) {
            $this->grants->grantGroupAccess($role, $groupId, $bits);
        }
        $user = $this->users->createUser('qa.mu.' . $prefix . '.interviewer@selfhelp.test', 'QA interviewer ' . $prefix, [], [$role]);
        $this->grants->assignRoleToUser($user, $role);
        $email = $user->getEmail();
        self::assertNotNull($email, 'A QA user is created with an e-mail address.');

        return $this->loginAs($email);
    }

    /**
     * @param list<Group> $groups
     */
    private function participant(string $email, string $name, array $groups): User
    {
        return $this->users->createUser($email, $name, $groups);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $token, string $query = ''): array
    {
        return $this->jsonRequest('GET', self::URI . ($query === '' ? '' : '?' . $query), null, $token);
    }

    /**
     * The user ids of an answer, in the order served.
     *
     * @param array<string, mixed> $envelope
     * @return list<int>
     */
    private function ids(array $envelope, string $message = ''): array
    {
        self::assertSame(200, $envelope['status'] ?? null, $message . ' ' . json_encode($envelope, JSON_THROW_ON_ERROR));
        $data = $envelope['data'] ?? null;
        self::assertIsArray($data);

        return $this->idsOf($data);
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<int>
     */
    private function idsOf(array $data): array
    {
        $ids = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            self::assertIsArray($item);
            $ids[] = self::coerceInt($item['id'] ?? null);
        }

        return $ids;
    }
}
