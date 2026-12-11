<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\Repository\LookupCodeSql;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\RoleRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * What a role may do has a history (contract C2): every change of its permissions or its data-access grants writes a
 * `role` revision, and the journal answers what the role held at a moment (`versionAt`, `stateAt`). That is what an
 * audit needs: "could this person edit pages on the day it happened".
 */
#[PhpUnitGroup('integration')]
final class RoleRevisionTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->service(EntityManagerInterface::class)->getConnection();
    }

    public function testAPermissionChangeWritesARoleRevisionAndTheJournalAnswersWhatTheRoleHeldThen(): void
    {
        $admin = $this->loginAsQaAdmin();
        $read = $this->permissionId('admin.user.read');
        $groups = $this->permissionId('admin.group.read');

        // The role starts with one permission, gains a second one and loses the first.
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', [
            'name' => 'qa_role_history',
            'description' => 'Role with a history',
            'permission_ids' => [$read],
        ], $admin), 201);
        $roleId = $this->intOf($created['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/roles/{$roleId}/permissions", ['permission_ids' => [$groups]], $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/roles/{$roleId}/permissions", ['permission_ids' => [$read]], $admin));

        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/roles/{$roleId}/history", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        self::assertSame(3, $history['total'], 'The creation and the two permission changes are three versions.');
        self::assertSame(3, $history['current_version']);

        // Put the three versions on known days, then ask the journal what the role held on each one.
        $days = [1 => '2026-03-01 10:00:00', 2 => '2026-03-02 10:00:00', 3 => '2026-03-03 10:00:00'];
        foreach ($days as $version => $at) {
            $this->db->executeStatement(
                "UPDATE revisions SET created_at = :at WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'role'") . " AND item_id = :id AND version = :version",
                ['at' => $at, 'id' => $roleId, 'version' => $version],
            );
        }
        $journal = $this->service(RevisionJournal::class);
        $moment = static fn (string $at): \DateTimeImmutable => new \DateTimeImmutable($at, new \DateTimeZone('UTC'));

        self::assertNull($journal->versionAt(RoleRevisionAdapter::KIND, $roleId, $moment('2026-02-28 12:00:00')), 'Before the first revision the role had no history.');
        self::assertSame(1, $journal->versionAt(RoleRevisionAdapter::KIND, $roleId, $moment('2026-03-01 18:00:00')));
        self::assertSame(2, $journal->versionAt(RoleRevisionAdapter::KIND, $roleId, $moment('2026-03-02 18:00:00')));
        self::assertSame(3, $journal->versionAt(RoleRevisionAdapter::KIND, $roleId, $moment('2026-03-09 00:00:00')));

        self::assertSame(['admin.user.read'], $this->permissionsAt($journal, $roleId, 1));
        self::assertSame(['admin.group.read', 'admin.user.read'], $this->permissionsAt($journal, $roleId, 2));
        self::assertSame(['admin.group.read'], $this->permissionsAt($journal, $roleId, 3));
    }

    public function testADataAccessGrantChangeWritesARoleRevisionToo(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', ['name' => 'qa_role_grant_history'], $admin), 201);
        $roleId = $this->intOf($created['id'] ?? null);
        $before = $this->currentVersion($roleId);

        $groupId = $this->coerceInt($this->db->fetchOne('SELECT id FROM `groups` LIMIT 1'));
        $groupTypeId = $this->service(LookupService::class)->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_GROUP);
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/data-access/roles/{$roleId}/permissions", [
            'permissions' => [['resource_type_id' => $groupTypeId, 'resource_id' => $groupId, 'crud_permissions' => 2]],
        ], $admin));

        self::assertSame($before + 1, $this->currentVersion($roleId), 'A new grant is a new version of the role.');
        $journal = $this->service(RevisionJournal::class);
        $part = $journal->stateAt(RoleRevisionAdapter::KIND, $roleId, $before + 1)[RevisionPart::identityOf('data_access', null)] ?? null;
        self::assertInstanceOf(RevisionPart::class, $part);
        self::assertStringContainsString('"resource_id":' . $groupId, $part->value);
    }

    // -- helpers ----------------------------------------------------------------

    /**
     * @return list<string> the permission names of the role at a version, sorted
     */
    private function permissionsAt(RevisionJournal $journal, int $roleId, int $version): array
    {
        $part = $journal->stateAt(RoleRevisionAdapter::KIND, $roleId, $version)[RevisionPart::identityOf('permissions', null)] ?? null;
        self::assertInstanceOf(RevisionPart::class, $part, "Version {$version} of the role holds its permissions.");
        $names = json_decode($part->value, true);
        self::assertIsArray($names);
        $names = array_map(static fn (mixed $name): string => is_string($name) ? $name : '', $names);
        sort($names);

        return $names;
    }

    private function permissionId(string $name): int
    {
        return $this->coerceInt($this->db->fetchOne('SELECT id FROM permissions WHERE name = :name', ['name' => $name]));
    }

    private function currentVersion(int $roleId): int
    {
        return $this->coerceInt($this->db->fetchOne("SELECT COALESCE(MAX(version), 0) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'role'") . " AND item_id = :id", ['id' => $roleId]));
    }

    private function intOf(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), 'Expected an id.');

        return (int) $value;
    }
}
