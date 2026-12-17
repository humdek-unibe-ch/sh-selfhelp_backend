<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * Functional CRUD coverage for the admin Actions API (plan Phase 3 — actions).
 *
 * Complements {@see \App\Tests\Controller\Api\V1\Admin\ActionPermissionTest}
 * (the negative-permission matrix) with the create/read/update/delete contract
 * and the four trigger types (started/updated/finished/deleted). Acts as the
 * seeded qa.admin persona and writes only qa_-prefixed actions backed by a
 * qa_ data table; DAMA rolls every row back per test.
 */
final class AdminActionControllerTest extends QaWebTestCase
{
    use PermissionMatrixProvider;

    private EntityManagerInterface $em;
    private int $dataTableId;

    protected function setUp(): void
    {
        parent::setUp();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->dataTableId = $this->resolveQaDataTableId();
    }

    private function resolveQaDataTableId(): int
    {
        $name = 'qa_action_ctrl_table';
        $table = $this->em->getRepository(DataTable::class)->findOneBy(['name' => $name]);
        if (!$table instanceof DataTable) {
            $table = new DataTable(new \DateTimeImmutable('now'));
            $table->setName($name);
            $table->setDisplayName('QA action controller table');
            $table->setTimestamp(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $this->em->persist($table);
            $this->em->flush();
        }

        return (int) $table->getId();
    }

    private function triggerTypeId(string $code): int
    {
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ACTION_TRIGGER_TYPES,
            'lookupCode' => $code,
        ]);
        self::assertInstanceOf(Lookup::class, $lookup, "Missing actionTriggerTypes lookup '{$code}'. Run: composer test:reset-db");

        return (int) $lookup->getId();
    }

    /**
     * @return array<string, mixed> the created action's `data` payload
     */
    private function createAction(string $slug, string $triggerCode = LookupService::ACTION_TRIGGER_TYPES_FINISHED): array
    {
        $payload = [
            'name' => 'qa_action_' . $slug . '_' . uniqid('', false),
            'id_action_trigger_types' => $this->triggerTypeId($triggerCode),
            'id_data_tables' => $this->dataTableId,
            'config' => ['blocks' => []],
        ];

        $envelope = $this->jsonRequest('POST', '/cms-api/v1/admin/actions', $payload, $this->loginAsQaAdmin());
        $data = $this->assertEnvelopeSuccess($envelope, Response::HTTP_CREATED);
        self::assertArrayHasKey('id', $data, 'Created action must return an id');

        return $data;
    }

    public function testCreateActionPersistsAllTriggerTypes(): void
    {
        $triggers = [
            LookupService::ACTION_TRIGGER_TYPES_STARTED,
            LookupService::ACTION_TRIGGER_TYPES_UPDATED,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            LookupService::ACTION_TRIGGER_TYPES_DELETED,
        ];

        foreach ($triggers as $code) {
            $data = $this->createAction('trigger_' . $code, $code);

            self::assertStringStartsWith('qa_action_trigger_' . $code, $this->asString($data['name'] ?? null));
            self::assertSame($this->dataTableId, $this->asArray($data['data_table'] ?? null)['id'] ?? null);
            self::assertSame(
                $code,
                $this->asArray($data['action_trigger_type'] ?? null)['lookup_code'] ?? null,
                "Created action should echo the {$code} trigger type"
            );
        }
    }

    public function testGetActionByIdReturnsDetail(): void
    {
        $created = $this->createAction('detail');
        $actionId = $this->asInt($created['id']);

        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/actions/' . $actionId, null, $this->loginAsQaAdmin());
        $data = $this->assertEnvelopeSuccess($envelope);

        self::assertSame($actionId, $data['id']);
        self::assertSame($created['name'], $data['name']);
        self::assertArrayHasKey('action_trigger_type', $data);
        self::assertArrayHasKey('data_table', $data);
    }

    public function testListActionsIncludesCreatedAction(): void
    {
        $created = $this->createAction('list');
        $name = $this->asString($created['name']);

        $envelope = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/actions?pageSize=50&search=' . rawurlencode($name),
            null,
            $this->loginAsQaAdmin()
        );
        $data = $this->assertEnvelopeSuccess($envelope);

        self::assertArrayHasKey('actions', $data);
        $names = array_column($this->asList($data['actions']), 'name');
        self::assertContains($name, $names, 'Created action must appear in the filtered list');
    }

    public function testUpdateActionChangesName(): void
    {
        $created = $this->createAction('update');
        $actionId = $this->asInt($created['id']);
        $newName = 'qa_action_update_changed_' . uniqid('', false);

        $envelope = $this->jsonRequest(
            'PUT',
            '/cms-api/v1/admin/actions/' . $actionId,
            ['name' => $newName],
            $this->loginAsQaAdmin()
        );
        $data = $this->assertEnvelopeSuccess($envelope);

        self::assertSame($actionId, $data['id']);
        self::assertSame($newName, $data['name']);
    }

    public function testDeleteActionRemovesIt(): void
    {
        $created = $this->createAction('delete');
        $actionId = $this->asInt($created['id']);
        $token = $this->loginAsQaAdmin();

        $envelope = $this->jsonRequest('DELETE', '/cms-api/v1/admin/actions/' . $actionId, null, $token);
        $data = $this->assertEnvelopeSuccess($envelope);
        self::assertTrue($data['deleted'] ?? null);

        $missing = $this->jsonRequest('GET', '/cms-api/v1/admin/actions/' . $actionId, null, $token);
        $this->assertEnvelope404($missing);
    }

    public function testCreateActionWithMissingRequiredFieldsIsRejected(): void
    {
        $envelope = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/actions',
            ['name' => 'qa_action_invalid'],
            $this->loginAsQaAdmin()
        );

        $this->assertEnvelope400($envelope);
    }

    public function testGetUnknownActionReturnsNotFound(): void
    {
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/actions/999999', null, $this->loginAsQaAdmin());

        $this->assertEnvelope404($envelope);
    }

    /**
     * P2-A3 (text store): a notification names its texts by key (rule 6.2b); a literal text is refused and nothing
     * is created.
     */
    public function testASaveWithALiteralNotificationTextIsRefused(): void
    {
        $envelope = $this->jsonRequest('POST', '/cms-api/v1/admin/actions', $this->actionWithSubject('qa_literal_text', 'Welcome to the study'), $this->loginAsQaAdmin());

        $this->assertEnvelopeError($envelope, Response::HTTP_BAD_REQUEST);
        self::assertSame('action_text_literal', $this->asArray($envelope['data'] ?? null)['code'] ?? null);
        self::assertSame(0, $this->countActionsNamed('qa_literal_text'), 'Nothing is created.');
    }

    /**
     * P2-A3 (text store): a text key that names a block or job by its position (the shape of older editors) is refused
     * like a literal text, not rewritten.
     */
    public function testASaveWithAnIndexKeyIsRefusedLikeALiteralText(): void
    {
        $envelope = $this->jsonRequest('POST', '/cms-api/v1/admin/actions', $this->actionWithSubject('qa_literal_index_key', 'block_0.job_1.notification.subject'), $this->loginAsQaAdmin());

        $this->assertEnvelopeError($envelope, Response::HTTP_BAD_REQUEST);
        self::assertSame('action_text_index_key', $this->asArray($envelope['data'] ?? null)['code'] ?? null);
        self::assertSame(0, $this->countActionsNamed('qa_literal_index_key'), 'Nothing is created.');
    }

    /**
     * P2-A8 (text store): the export of actions reads each action. qa.admin gets the action bundle (the trigger table by
     * name), every other persona 403, no token 401.
     */
    #[PhpUnitGroup('security')]
    public function testExportingActionsNeedsTheReadPermission(): void
    {
        $created = $this->createAction('export_matrix');
        $uri = '/cms-api/v1/admin/actions/export?ids=' . $this->asInt($created['id']);

        $this->assertAdminOnlyMatrix('GET', $uri);

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $this->loginAsQaAdmin()));
        self::assertSame('tpfwb/action-bundle', $data['format'] ?? null);
        self::assertSame('3.0', $data['version'] ?? null);
        $entry = $this->asArray($this->asList($data['actions'] ?? null)[0] ?? null);
        self::assertSame($created['name'], $entry['name'] ?? null);
        self::assertSame('@table:qa_action_ctrl_table', $entry['table'] ?? null, 'The trigger table travels by name.');
    }

    /**
     * P2-A8 (text store): the `ids` of an export must be whole numbers; an action that does not exist answers 404.
     */
    #[PhpUnitGroup('security')]
    public function testExportingActionsAnswers400ForBadIdsAnd404ForAnUnknownAction(): void
    {
        $token = $this->loginAsQaAdmin();

        foreach (['', '?ids=', '?ids=abc', '?ids=1,,2', '?ids=0'] as $query) {
            $this->assertEnvelope400($this->jsonRequest('GET', '/cms-api/v1/admin/actions/export' . $query, null, $token));
        }
        $this->assertEnvelope404($this->jsonRequest('GET', '/cms-api/v1/admin/actions/export?ids=999999', null, $token));
    }

    /**
     * P2-A8 (text store): the import of an action bundle creates actions, so it needs the create permission: qa.admin
     * gets 201, every other persona 403, no token 401, and a refused import creates nothing.
     */
    #[PhpUnitGroup('security')]
    public function testImportingAnActionBundleNeedsTheCreatePermission(): void
    {
        $created = $this->createAction('import_matrix');
        $name = $this->asString($created['name']);
        $bundle = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/actions/export?ids=' . $this->asInt($created['id']), null, $this->loginAsQaAdmin()));

        $this->assertAdminOnlyMatrix('POST', '/cms-api/v1/admin/actions/import', ['bundle' => $bundle], Response::HTTP_CREATED);

        self::assertSame(2, $this->countActionsNamed($name), 'Only the import of qa.admin made an action: the source and one new one.');
    }

    /**
     * P2-A8 (text store): the import answers the new actions; a table that does not exist here answers 400
     * `bundle_reference` with the place of the reference, and creates nothing.
     */
    public function testImportingAnActionBundleAnswersTheNewActionsAndRefusesAMissingTable(): void
    {
        $created = $this->createAction('import_shape');
        $name = $this->asString($created['name']);
        $token = $this->loginAsQaAdmin();
        $uri = '/cms-api/v1/admin/actions/import';
        $bundle = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/actions/export?ids=' . $this->asInt($created['id']), null, $token));

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', $uri, ['bundle' => $bundle], $token), Response::HTTP_CREATED);
        self::assertSame(1, $data['imported'] ?? null);
        self::assertSame([], $data['warnings'] ?? null);
        $new = $this->asArray($this->asList($data['actions'] ?? null)[0] ?? null);
        self::assertNotSame($this->asInt($created['id']), $new['id'] ?? null, 'An import makes a new action.');
        self::assertSame($name, $new['name'] ?? null);
        self::assertSame(2, $this->countActionsNamed($name));

        $missing = $this->asArray(json_decode(str_replace('@table:qa_action_ctrl_table', '@table:qa_action_missing_table', json_encode($bundle, JSON_THROW_ON_ERROR)), true, 512, JSON_THROW_ON_ERROR));
        $envelope = $this->jsonRequest('POST', $uri, ['bundle' => $missing], $token);

        $this->assertEnvelopeError($envelope, Response::HTTP_BAD_REQUEST);
        $refusal = $this->asArray($envelope['data'] ?? null);
        self::assertSame('bundle_reference', $refusal['code'] ?? null);
        self::assertSame('actions[0].table', $this->asArray($this->asList($refusal['errors'] ?? null)[0] ?? null)['path'] ?? null);
        self::assertSame(2, $this->countActionsNamed($name), 'A refused bundle creates nothing.');

        // A bundle without a version fails the request schema
        $this->assertEnvelope400($this->jsonRequest('POST', $uri, ['bundle' => ['format' => 'tpfwb/action-bundle']], $token));
    }

    /**
     * @return array<string, mixed> an action with one mail job whose subject is the given value
     */
    private function actionWithSubject(string $name, string $subject): array
    {
        return [
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_FINISHED),
            'id_data_tables' => $this->dataTableId,
            'config' => ['blocks' => [[
                'key' => 'qaliteralblock01',
                'jobs' => [[
                    'key' => 'qaliteraljob0001',
                    'job_name' => 'qa_literal_job',
                    'notification' => ['notification_types' => LookupService::NOTIFICATION_TYPES_EMAIL, 'recipient' => '{{recipient.email}}', 'subject' => $subject],
                ]],
            ]]],
        ];
    }

    private function countActionsNamed(string $name): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM actions WHERE name = ?', [$name]));
    }
}
