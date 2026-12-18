<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\User;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Preview of a data source reads the rows the page would read (D332).
 */
final class DataQueryPreviewRowsTest extends QaWebTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    public function testTheRowsOfTheEntry(): void
    {
        $table = $this->seedPreviewTable();
        $admin = $this->loginAsQaAdmin();
        $payload = $this->entryPayload((int) $table->getId(), 5);

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/data/query-preview', $payload, $admin));
        self::assertSame([], $data['errors'] ?? null);
        self::assertSame([], $data['warnings'] ?? null);
        $rows = self::asList($data['rows'] ?? null);
        self::assertCount(5, $rows);
        self::assertSame(
            ['2026-01-30', '2026-01-29', '2026-01-28', '2026-01-27', '2026-01-26'],
            array_map(static fn (mixed $row): string => self::coerceString(self::asArray($row)['event_date'] ?? ''), $rows),
        );

        $hundred = $payload;
        $hundred['limit'] = 100;
        $allMatching = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/data/query-preview', $hundred, $admin));
        self::assertCount(21, self::asList($allMatching['rows'] ?? null));

        $unfiltered = $hundred;
        $unfiltered['filter'] = null;
        unset($unfiltered['route_params']);
        $capped = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/data/query-preview', $unfiltered, $admin));
        self::assertCount(25, self::asList($capped['rows'] ?? null));
    }

    public function testACallerWithoutTheDeleteBitSeesOnlyTheirGroups(): void
    {
        $groups = new GroupFactory($this->em);
        $groupA = $groups->createGroup('qa_preview_group_a');
        $groupB = $groups->createGroup('qa_preview_group_b');
        $users = $this->users();
        $personA = $users->createUser('qa.preview.a@tpfwb.test', 'qa_preview_a', [$groupA]);
        $personB = $users->createUser('qa.preview.b@tpfwb.test', 'qa_preview_b', [$groupB]);

        $tables = $this->tables();
        $table = $tables->createTable('qa_preview_groups');
        $recordA = $tables->addRow('qa_preview_groups', ['title' => 'A'], (int) $personA->getId());
        $tables->addRow('qa_preview_groups', ['title' => 'B'], (int) $personB->getId());

        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_preview_scope');
        $roles->grantPermission($role, 'admin.data.read');
        $access = new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
        $access->grantDataTableAccess($role, (int) $table->getId(), DataAccessSecurityService::PERMISSION_READ);
        $access->grantGroupAccess($role, (int) $groupA->getId());
        $caller = $users->createUser('qa.preview.caller@tpfwb.test', 'qa_preview_caller', [], [$role]);

        $token = $this->loginAs((string) $caller->getEmail());
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/data/query-preview', [
            'table' => (int) $table->getId(),
            'filter' => null,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'limit' => 25,
            'current_user' => false,
            'retrieve' => 'JSON',
        ], $token));
        $rows = self::asList($data['rows'] ?? null);
        self::assertCount(1, $rows);
        self::assertSame((string) $recordA, self::coerceString(self::asArray($rows[0])['record_id'] ?? ''));
        self::assertSame(
            ['Only records of people in your groups are shown here. The page shows every matching record.'],
            $data['warnings'] ?? null,
        );
    }

    public function testAMissingValueReadsNothing(): void
    {
        $table = $this->seedPreviewTable();
        $admin = $this->loginAsQaAdmin();
        $payload = $this->entryPayload((int) $table->getId(), 5);
        unset($payload['route_params']);

        $missingData = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/data/query-preview', $payload, $admin));
        self::assertArrayHasKey('rows', $missingData);
        self::assertNull($missingData['rows']);
        self::assertContains('Route token {{route.from}} has no sample value in this preview.', self::asList($missingData['warnings'] ?? null));

        $parent = $this->entryPayload((int) $table->getId(), 5);
        $parent['filter'] = [
            'mode' => 'and',
            'children' => [
                ['column' => 'title', 'operator' => 'eq', 'value' => '{{parent.title}}'],
            ],
        ];
        $parentData = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/data/query-preview', $parent, $admin));
        self::assertArrayHasKey('rows', $parentData);
        self::assertNull($parentData['rows']);
        self::assertContains('{{parent.title}} is known only on the page, so no records are shown here.', self::asList($parentData['warnings'] ?? null));
    }

    public function testNoPersonIsNamed(): void
    {
        $table = $this->seedPreviewTable();
        $admin = $this->loginAsQaAdmin();
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/data/query-preview',
            $this->entryPayload((int) $table->getId(), 5),
            $admin,
        ));
        $rows = self::asList($data['rows'] ?? null);
        self::assertNotSame([], $rows);
        foreach ($rows as $row) {
            $keys = array_keys(self::asArray($row));
            sort($keys);
            self::assertSame(['entry_date', 'event_date', 'record_id', 'title'], $keys);
        }
    }

    public function testTheColumnListNamesTheType(): void
    {
        $this->seedPreviewTable();
        $admin = $this->loginAsQaAdmin();
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/data/tables/qa_preview_rows/columns',
            null,
            $admin,
        ));
        $columns = self::asList($data['columns'] ?? null);
        $types = [];
        foreach ($columns as $column) {
            $row = self::asArray($column);
            $types[self::coerceString($row['fieldKey'] ?? '')] = $row['valueType'] ?? null;
        }
        self::assertSame('date', $types['event_date'] ?? null);
        self::assertSame('text', $types['title'] ?? null);
        self::assertSame('text', $types['record_id'] ?? null);
        self::assertSame('datetime', $types['entry_date'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function entryPayload(int $tableId, int $limit): array
    {
        return [
            'table' => $tableId,
            'filter' => [
                'mode' => 'and',
                'children' => [
                    ['column' => 'event_date', 'operator' => 'gte', 'value' => '{{route.from}}', 'type' => 'date'],
                ],
            ],
            'sort' => [['column' => 'event_date', 'direction' => 'desc']],
            'limit' => $limit,
            'current_user' => false,
            'retrieve' => 'JSON',
            'route_params' => ['from' => '2026-01-10'],
        ];
    }

    private function seedPreviewTable(): DataTable
    {
        $tables = $this->tables();
        $table = $tables->createTable('qa_preview_rows');
        $ownerId = $this->qaAdminId();
        for ($day = 1; $day <= 30; ++$day) {
            $tables->addRow('qa_preview_rows', [
                'title' => 'Day ' . $day,
                'event_date' => sprintf('2026-01-%02d', $day),
            ], $ownerId);
        }

        $dateType = $this->service(LookupService::class)->getLookupIdByCode(
            LookupService::DATA_COL_VALUE_TYPES,
            LookupService::DATA_COL_VALUE_TYPES_DATE,
        );
        self::assertNotNull($dateType);
        $this->em->getConnection()->executeStatement(
            "UPDATE data_cols SET id_value_type = :type WHERE id_data_tables = :t AND field_key = 'event_date'",
            ['type' => $dateType, 't' => (int) $table->getId()],
        );
        $this->em->clear();

        $reloaded = $this->em->getRepository(DataTable::class)->find((int) $table->getId());
        self::assertInstanceOf(DataTable::class, $reloaded);

        return $reloaded;
    }

    private function tables(): DataTableFactory
    {
        return new DataTableFactory($this->em, $this->service(DataService::class));
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    private function qaAdminId(): int
    {
        $admin = $this->em->getRepository(User::class)->findOneBy([
            'email' => QaBaselineFixture::QA_ADMIN_EMAIL,
        ]);
        self::assertInstanceOf(User::class, $admin);

        return (int) $admin->getId();
    }
}
