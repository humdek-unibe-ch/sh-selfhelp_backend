<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\Role;
use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminActionReader;
use App\Service\CMS\Admin\AdminActionService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may make, see and change an action (contract C7, steps 3 and 4; P3-A5): the route permission says what a person may
 * do with actions in general, a grant on one action says which ones, and saving an action also needs what it touches
 * (read on the table it listens to, update on every group a task job changes).
 *
 * The route permission itself (`admin.action.create` on the create route, 401 and 403 answers) is the subject of
 * `ActionRoutesPermissionTest`; here the grants are asked directly, with one person for each case.
 */
#[Group('security')]
final class ActionAccessTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const STAFF_PERMISSIONS = ['admin.action.create', 'admin.action.read', 'admin.action.update', 'admin.action.delete'];

    /**
     * A staff person with the action permissions, optionally with grants on a table and on groups.
     *
     * @param list<int> $updatableGroups
     * @return array{id: int, role: Role}
     */
    private function staff(string $slug, ?int $readableTable = null, array $updatableGroups = []): array
    {
        $persona = $this->persona($slug, self::STAFF_PERMISSIONS);
        if ($readableTable !== null) {
            $this->grants()->grantDataTableAccess($persona['role'], $readableTable, DataAccessSecurityService::PERMISSION_READ);
        }
        foreach ($updatableGroups as $groupId) {
            $this->grants()->grantGroupAccess($persona['role'], $groupId, DataAccessSecurityService::PERMISSION_UPDATE);
        }

        return ['id' => (int) $persona['user']->getId(), 'role' => $persona['role']];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function payload(string $name, int $tableId, array $config = []): array
    {
        $payload = [
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_FINISHED),
            'id_data_tables' => $tableId,
            'config' => $config,
        ];
        if ($config === []) {
            // The job's subject and body are keys of its block and job, the texts travel beside the config (P2-A3: no literal text)
            $payload['config'] = $this->config([$this->block('qaaccessblock001', [$this->keyedEmailJob('qaaccessblock001', 'qaaccessjob00001')])]);
            $payload['translations'] = $this->texts('qaaccessblock001', 'qaaccessjob00001', 'qa subject', 'qa body');
        }

        return $payload;
    }

    private function assertRefused(callable $attempt, string $message): void
    {
        try {
            $attempt();
            self::fail($message);
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_FORBIDDEN, $e->getCode(), $message . ' (' . $e->getMessage() . ')');
        }
    }

    public function testCreatingAnActionNeedsReadOnTheTableItListensTo(): void
    {
        $tableId = $this->tableId();
        $without = $this->staff('access.table.without');
        $with = $this->staff('access.table.with', $tableId);
        $this->em->clear();

        $this->actAs($without['id']);
        $this->assertRefused(
            fn () => $this->service(AdminActionService::class)->createAction($this->payload('qa_access_no_table_read', $tableId)),
            'No read grant on the table: no action on it',
        );
        self::assertSame(0, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM actions WHERE name = :n', ['n' => 'qa_access_no_table_read'])), 'Nothing was written.');

        $this->actAs($with['id']);
        $created = $this->service(AdminActionService::class)->createAction($this->payload('qa_access_table_read', $tableId));
        self::assertSame('qa_access_table_read', $created['name']);
    }

    public function testAnActionThatChangesGroupsNeedsUpdateOnEachOfThem(): void
    {
        $tableId = $this->tableId();
        $group = (new GroupFactory($this->em))->createGroup('qa_access_group');
        $groupId = (int) $group->getId();
        $config = $this->config([$this->block('qaaccessgroupblk1', [$this->addGroupJob('qaaccessgroupjob1', [$groupId])])]);
        $withoutGroup = $this->staff('access.group.without', $tableId);
        $withGroup = $this->staff('access.group.with', $tableId, [$groupId]);
        $this->em->clear();

        $this->actAs($withoutGroup['id']);
        $this->assertRefused(
            fn () => $this->service(AdminActionService::class)->createAction($this->payload('qa_access_group_denied', $tableId, $config)),
            'A task job on a group the caller may not update',
        );
        self::assertSame(0, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM actions WHERE name = :n', ['n' => 'qa_access_group_denied'])));

        $this->actAs($withGroup['id']);
        $created = $this->service(AdminActionService::class)->createAction($this->payload('qa_access_group_allowed', $tableId, $config));
        self::assertSame('qa_access_group_allowed', $created['name']);
    }

    public function testTheCreatorsRolesGetFullAccessOnTheNewAction(): void
    {
        $tableId = $this->tableId();
        $creator = $this->staff('access.creator', $tableId);
        $colleague = $this->staff('access.colleague', $tableId);
        $this->em->clear();

        $this->actAs($creator['id']);
        $created = $this->service(AdminActionService::class)->createAction($this->payload('qa_access_creator', $tableId));
        $actionId = self::coerceInt($created['id']);

        self::assertTrue($created['can_update'], 'The creator may update what they made.');
        self::assertTrue($created['can_delete'], 'And delete it.');
        $bits = self::coerceInt($this->db()->fetchOne(
            "SELECT rda.crud_permissions FROM role_data_access rda JOIN lookups l ON l.id = rda.id_resource_types
              WHERE rda.id_roles = :role AND l.lookup_code = 'action' AND rda.resource_id = :id",
            ['role' => (int) $creator['role']->getId(), 'id' => $actionId],
        ));
        self::assertSame(
            DataAccessSecurityService::PERMISSION_CREATE | DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE | DataAccessSecurityService::PERMISSION_DELETE,
            $bits,
            'The role of the creator that holds admin.action.create has every right on the action.',
        );
        self::assertSame(0, self::coerceInt($this->db()->fetchOne(
            "SELECT COUNT(*) FROM role_data_access rda JOIN lookups l ON l.id = rda.id_resource_types
              WHERE rda.id_roles = :role AND l.lookup_code = 'action' AND rda.resource_id = :id",
            ['role' => (int) $colleague['role']->getId(), 'id' => $actionId],
        )), 'A colleague whose role did not make the action gets nothing from it.');

        $this->actAs($colleague['id']);
        $this->assertRefused(
            fn () => $this->service(AdminActionReader::class)->getActionById($actionId),
            'A colleague without a grant on the action cannot read it',
        );
    }

    public function testTheListShowsOnlyTheActionsTheCallerMayReadAndWhatTheyMayDoWithEach(): void
    {
        $readable = (int) $this->action('qa_access_list_read', $this->config([$this->block('qaaccesslistblk1', [$this->emailJob('qaaccesslistjob01')])]))->getId();
        $editable = (int) $this->action('qa_access_list_edit', $this->config([$this->block('qaaccesslistblk2', [$this->emailJob('qaaccesslistjob02')])]))->getId();
        $hidden = (int) $this->action('qa_access_list_hidden', $this->config([$this->block('qaaccesslistblk3', [$this->emailJob('qaaccesslistjob03')])]))->getId();
        $viewer = $this->persona('access.list.viewer', ['admin.action.read', 'admin.action.update', 'admin.action.delete']);
        $this->grants()->grantActionAccess($viewer['role'], $readable, DataAccessSecurityService::PERMISSION_READ);
        $this->grants()->grantActionAccess($viewer['role'], $editable, DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        // Saving an action also needs read on the table it listens to.
        $this->grants()->grantDataTableAccess($viewer['role'], $this->tableId(), DataAccessSecurityService::PERMISSION_READ);
        $viewerId = (int) $viewer['user']->getId();
        $this->em->clear();

        $this->actAs($viewerId);
        $service = $this->service(AdminActionService::class);
        $reader = $this->service(AdminActionReader::class);
        $list = $reader->getActions(1, 100);

        $byId = [];
        foreach (self::asList($list['actions']) as $row) {
            $row = self::asArray($row);
            $byId[self::coerceInt($row['id'])] = $row;
        }
        self::assertArrayHasKey($readable, $byId);
        self::assertArrayHasKey($editable, $byId);
        self::assertArrayNotHasKey($hidden, $byId, 'An action without a grant is not in the list.');
        self::assertFalse($byId[$readable]['can_update'], 'Read only: no update.');
        self::assertFalse($byId[$readable]['can_delete']);
        self::assertTrue($byId[$editable]['can_update'], 'The route permission and the grant on this action together.');
        self::assertFalse($byId[$editable]['can_delete'], 'The grant has no delete bit: the route permission alone is not enough.');

        $this->assertRefused(fn () => $reader->getActionById($hidden), 'The detail of an action without a grant');
        self::assertSame($readable, self::coerceInt($reader->getActionById($readable)['id']));

        $this->assertRefused(fn () => $service->updateAction($readable, ['name' => 'qa_access_list_read_renamed']), 'Update without the update bit of the grant');
        $service->updateAction($editable, ['name' => 'qa_access_list_edit_renamed']);
        self::assertSame('qa_access_list_edit_renamed', $reader->getActionById($editable)['name']);
        $this->assertRefused(fn () => $service->deleteAction($editable), 'Delete without the delete bit of the grant');

        $this->actAs($this->admin());
        $all = $this->service(AdminActionReader::class)->getActions(1, 100);
        $ids = array_map(static fn (mixed $row): int => self::coerceInt(self::asArray($row)['id']), self::asList($all['actions']));
        self::assertContains($hidden, $ids, 'The administrator sees every action.');
    }

    public function testChangingTheTableOfAnActionNeedsReadOnTheNewTable(): void
    {
        $actionId = (int) $this->action('qa_access_retable', $this->config([$this->block('qaaccessretblk01', [$this->emailJob('qaaccessretjob001')])]))->getId();
        $otherTable = $this->tableId('qa_access_other_table');
        $editor = $this->persona('access.retable', ['admin.action.read', 'admin.action.update']);
        $this->grants()->grantActionAccess($editor['role'], $actionId, DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $editorId = (int) $editor['user']->getId();
        $this->em->clear();

        $this->actAs($editorId);
        $this->assertRefused(
            fn () => $this->service(AdminActionService::class)->updateAction($actionId, ['id_data_tables' => $otherTable]),
            'Moving the action to a table the caller may not read',
        );
        self::assertSame($this->tableId(), self::coerceInt($this->db()->fetchOne('SELECT id_data_tables FROM actions WHERE id = :id', ['id' => $actionId])), 'The table did not change.');
    }
}
