<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\JSON\JsonSchemaValidationService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registration codes and their groups go through the link table `validation_code_groups`
 * alone: `validation_codes` has no group column, the answer carries `group_ids` and
 * `group_names` (no `id_groups`, no `group_name`), and creating, listing, filtering,
 * exporting and redeeming a code all work with the link rows only.
 *
 * Codes are 8-character random strings (the primary key), so they cannot carry a `qa_`
 * prefix; the groups do. Everything rolls back with the DAMA transaction.
 */
#[Group('contract')]
final class AdminRegistrationCodeGroupsTest extends QaWebTestCase
{
    private const BASE = '/cms-api/v1/admin/registration-codes';

    private JsonSchemaValidationService $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = $this->service(JsonSchemaValidationService::class);
    }

    public function testCodesCarryTheirGroupsThroughTheLinkTableAlone(): void
    {
        // One kernel for the whole chain so the DAMA transaction stays consistent across requests.
        $this->client->disableReboot();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $groupA = (new GroupFactory($em))->createGroup('qa_regcode_link_a');
        $groupB = (new GroupFactory($em))->createGroup('qa_regcode_link_b');
        $idA = (int) $groupA->getId();
        $idB = (int) $groupB->getId();
        $admin = $this->loginAsQaAdmin();

        self::assertSame(
            0,
            self::coerceInt($em->getConnection()->fetchOne(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'validation_codes' AND COLUMN_NAME = 'id_groups'",
            )),
            'validation_codes has no group column: validation_code_groups is the only link.',
        );

        // Create: two codes that grant both groups.
        $generated = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::BASE . '/generate', ['count' => 2, 'group_ids' => [$idA, $idB]], $admin),
            Response::HTTP_CREATED,
        );
        $this->assertResponseMatchesSchema('responses/admin/registration_codes_generate');
        $codes = $this->codeRows($generated);
        self::assertCount(2, $codes);

        foreach ($codes as $row) {
            $this->assertGroupFields($row, [$idA => (string) $groupA->getName(), $idB => (string) $groupB->getName()]);

            $linked = $em->getConnection()->fetchFirstColumn(
                'SELECT id_groups FROM validation_code_groups WHERE code = :code ORDER BY id_groups',
                ['code' => $row['code']],
            );
            self::assertSame([$idA, $idB], array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $linked), 'The link table holds both groups of the code.');
        }

        // List: the same fields, found by the code.
        $code = $this->codeOf($codes[0]);
        $listed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '?search=' . urlencode($code), null, $admin));
        $this->assertResponseMatchesSchema('responses/admin/registration_codes_list');
        $match = $this->findCode($this->codeRows($listed), $code);
        self::assertNotNull($match, 'The generated code is listed.');
        $this->assertGroupFields($match, [$idA => (string) $groupA->getName(), $idB => (string) $groupB->getName()]);

        // Redeem: self-registration with the code enrols the user in every linked group.
        $registered = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/auth/register', [
                'page_id' => $this->registerPageId($em),
                'email' => 'qa_regcode_groups@selfhelp.test',
                'code' => $code,
            ]),
            Response::HTTP_CREATED,
        );
        self::assertTrue($registered['registered'] ?? null, 'The code is accepted.');

        $memberOf = $em->getConnection()->fetchFirstColumn(
            'SELECT ug.id_groups FROM rel_groups_users ug JOIN users u ON u.id = ug.id_users WHERE u.email = :email',
            ['email' => 'qa_regcode_groups@selfhelp.test'],
        );
        $memberIds = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $memberOf);
        self::assertContains($idA, $memberIds, 'The user joined the first group of the code.');
        self::assertContains($idB, $memberIds, 'The user joined the second group of the code.');

        $consumed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '?search=' . urlencode($code), null, $admin));
        $consumedRow = $this->findCode($this->codeRows($consumed), $code);
        self::assertNotNull($consumedRow);
        self::assertTrue($consumedRow['is_consumed'] ?? null, 'The redeemed code shows as consumed.');
        $this->assertGroupFields($consumedRow, [$idA => (string) $groupA->getName(), $idB => (string) $groupB->getName()]);
    }

    public function testListAndExportFilterByGroupThroughTheLinkTable(): void
    {
        $this->client->disableReboot();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $groupA = (new GroupFactory($em))->createGroup('qa_regcode_filter_a');
        $groupB = (new GroupFactory($em))->createGroup('qa_regcode_filter_b');
        $idA = (int) $groupA->getId();
        $idB = (int) $groupB->getId();
        $admin = $this->loginAsQaAdmin();

        $onlyA = $this->generate($admin, 2, [$idA]);
        $onlyB = $this->generate($admin, 1, [$idB]);
        $both = $this->generate($admin, 1, [$idA, $idB]);

        $forA = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '?id_groups=' . $idA . '&pageSize=100', null, $admin));
        $this->assertResponseMatchesSchema('responses/admin/registration_codes_list');
        $rowsA = $this->codeRows($forA);
        self::assertEqualsCanonicalizing(array_merge($onlyA, $both), array_map($this->codeOf(...), $rowsA), 'The filter by group A lists the codes linked to A.');
        foreach ($rowsA as $row) {
            self::assertContains($idA, $this->intList($row['group_ids'] ?? null), 'Every listed code grants group A.');
            self::assertArrayNotHasKey('id_groups', $row);
            self::assertArrayNotHasKey('group_name', $row);
        }

        $forB = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '?id_groups=' . $idB . '&pageSize=100', null, $admin));
        self::assertEqualsCanonicalizing(array_merge($onlyB, $both), array_map($this->codeOf(...), $this->codeRows($forB)), 'The filter by group B lists the codes linked to B.');

        // The CSV export applies the same filter; its `group_name` column joins every group of a code.
        $this->client->request('GET', self::BASE . '/export?id_groups=' . $idB, [], [], $this->authHeaders($admin));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $csv = (string) $this->client->getInternalResponse()->getContent();
        foreach (array_merge($onlyB, $both) as $code) {
            self::assertStringContainsString($code, $csv, 'The export of group B holds the codes linked to B.');
        }
        foreach ($onlyA as $code) {
            self::assertStringNotContainsString($code, $csv, 'The export of group B does not hold a code linked to A only.');
        }
        self::assertStringContainsString((string) $groupA->getName() . '; ' . (string) $groupB->getName(), $csv, 'A code of both groups names both groups.');
    }

    /**
     * Generate $count codes for $groupIds through the API and return the code values.
     *
     * @param list<int> $groupIds
     * @return list<string>
     */
    private function generate(string $admin, int $count, array $groupIds): array
    {
        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::BASE . '/generate', ['count' => $count, 'group_ids' => $groupIds], $admin),
            Response::HTTP_CREATED,
        );

        return array_map($this->codeOf(...), $this->codeRows($data));
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function codeRows(array $data): array
    {
        $codes = $data['codes'] ?? null;
        self::assertIsArray($codes);

        $rows = [];
        foreach ($codes as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function codeOf(array $row): string
    {
        $code = $row['code'] ?? null;
        self::assertIsString($code);

        return $code;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    private function findCode(array $rows, string $code): ?array
    {
        foreach ($rows as $row) {
            if (($row['code'] ?? null) === $code) {
                return $row;
            }
        }

        return null;
    }

    /**
     * A code reports every group it grants as `group_ids` and `group_names`, aligned index by index,
     * and nothing else (no `id_groups`, no `group_name`).
     *
     * @param array<string, mixed> $row
     * @param array<int, string> $expectedNamesById group id => group name
     */
    private function assertGroupFields(array $row, array $expectedNamesById): void
    {
        self::assertArrayNotHasKey('id_groups', $row, 'A code has no primary group.');
        self::assertArrayNotHasKey('group_name', $row, 'A code reports group_names only.');

        $ids = $this->intList($row['group_ids'] ?? null);
        $names = $row['group_names'] ?? null;
        self::assertIsArray($names);
        self::assertEqualsCanonicalizing(array_keys($expectedNamesById), $ids, 'group_ids lists every group of the code.');
        self::assertCount(count($ids), $names, 'group_names has one name per group id.');

        foreach ($ids as $index => $id) {
            self::assertSame($expectedNamesById[$id] ?? null, $names[$index] ?? null, 'group_names is aligned with group_ids index by index.');
        }
    }

    /**
     * @return list<int>
     */
    private function intList(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(static fn (mixed $id): int => is_int($id) ? $id : 0, $value));
    }

    private function assertResponseMatchesSchema(string $schemaName): void
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $errors = $this->schema->validate(self::asObject($decoded), $schemaName);
        self::assertSame([], $errors, "Response failed schema {$schemaName}:\n" . implode("\n", $errors));
    }

    private function registerPageId(EntityManagerInterface $em): int
    {
        $raw = $em->getConnection()->fetchOne("SELECT id FROM pages WHERE keyword = 'register' LIMIT 1");
        self::assertNotFalse($raw, 'The seeded register page must exist (run composer test:reset-db).');

        return self::coerceInt($raw);
    }
}
