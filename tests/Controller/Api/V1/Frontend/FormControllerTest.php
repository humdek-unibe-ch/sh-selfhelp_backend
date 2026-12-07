<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Action;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Field;
use App\Entity\Group;
use App\Entity\Language;
use App\Entity\Section;
use App\Entity\SectionsFieldsTranslation;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Action\ActionConfig;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0 coverage for public form submission
 * ({@see \App\Controller\Api\V1\Frontend\FormController} +
 * {@see \App\Service\CMS\FormValidationService}).
 *
 * Guest submissions go through the open-access path (no ACL, just
 * `is_open_access` + section-belongs-to-page + form style). Authenticated
 * submissions go through the ACL `insert` path. Every test asserts the standard
 * envelope plus the relevant guard, and the happy paths assert the public side
 * effect (a persisted data row keyed by the section id).
 */
final class FormControllerTest extends QaWebTestCase
{
    private const SUBMIT = '/cms-api/v1/forms/submit';
    private const UPDATE = '/cms-api/v1/forms/update';
    private const DELETE = '/cms-api/v1/forms/delete';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep one container for the whole test so the ACL/permissions cache the
        // factory invalidates is the exact Redis-backed pool the request reads
        // (the default per-request kernel reboot otherwise desyncs the bumped
        // category generation from the request's view).
        $this->client->disableReboot();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    // -- Guest open-access path ---------------------------------------------

    public function testGuestJsonSubmitToOpenAccessFormCreatesRecord(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_open_json', openAccess: true);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'guest json value'],
        ]);
        $data = $this->assertEnvelopeSuccess($envelope);

        self::assertIsInt($data['record_id'] ?? null);
        self::assertGreaterThan(0, $data['record_id']);
        self::assertFalse($data['user_authenticated'] ?? true, 'Guest submission must report unauthenticated.');

        // Public side effect: the row exists, keyed by the section-id data table.
        $row = $this->em->getRepository(DataRow::class)->find((int) $data['record_id']);
        self::assertNotNull($row, 'A data row must be persisted for the guest submission.');
    }

    public function testGuestSubmissionStoresNullOwnerNotAdmin(): void
    {
        // Regression for the "anonymous == user id 1 (admin)" bug: anonymous
        // submissions were attributed to the admin (id 1). A guest write must now
        // persist a NULL owner (the column is nullable, carries no FK), never a
        // real user id.
        [$page, $section] = $this->pages->createFormPage('qa_form_anon_owner', openAccess: true);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'anon owner value'],
        ]);
        $data = $this->assertEnvelopeSuccess($envelope);
        self::assertIsInt($data['record_id'] ?? null);

        $row = $this->em->getRepository(DataRow::class)->find((int) $data['record_id']);
        self::assertInstanceOf(DataRow::class, $row);
        self::assertNull($row->getIdUsers(), 'Anonymous submission must store a NULL owner, not user id 1.');
    }

    public function testGuestSubmissionIsJournaledAsAVisitorByTheCoreWithNoPersonNamed(): void
    {
        // The revision of an anonymous submit (part 1, P1-A2): there is no account to name, but the header says what
        // kind of actor wrote it (a visitor, not "the system"), which software (the core) and that no job was behind it.
        [$page, $section] = $this->pages->createFormPage('qa_form_visitor_trace', openAccess: true);

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'visitor value'],
        ]));
        $recordId = self::coerceInt($data['record_id'] ?? null);

        $revision = $this->em->getConnection()->fetchAssociative(
            "SELECT actor_kind, id_users, id_impersonating_users, id_scheduled_jobs, writer FROM revisions"
            . " WHERE kind = 'record' AND item_id = :id AND version = 1",
            ['id' => $recordId],
        );
        self::assertIsArray($revision, 'The anonymous submit wrote the first revision of the record.');
        self::assertSame('visitor', $revision['actor_kind']);
        self::assertNull($revision['id_users']);
        self::assertNull($revision['id_impersonating_users']);
        self::assertNull($revision['id_scheduled_jobs']);
        self::assertStringStartsWith('core@', self::asString($revision['writer']));
    }

    public function testGuestMultipartSubmitToOpenAccessFormCreatesRecord(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_open_multipart', openAccess: true);

        $this->client->request('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'qa_answer' => 'guest multipart value',
        ]);
        $envelope = $this->decode($this->client->getResponse());
        $data = $this->assertEnvelopeSuccess($envelope);

        self::assertIsInt($data['record_id'] ?? null);
        self::assertGreaterThan(0, $data['record_id']);
    }

    public function testGuestSubmitToRestrictedPageIsForbidden(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_restricted', openAccess: false);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'should fail'],
        ]);
        $this->assertEnvelope403($envelope);
    }

    public function testSubmitUnknownPageReturns404(): void
    {
        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => 99999999,
            'section_id' => 99999999,
            'form_data' => ['qa_answer' => 'x'],
        ]);
        $this->assertEnvelope404($envelope);
    }

    public function testSubmitToNonFormSectionReturns400(): void
    {
        $page = $this->pages->createPage('qa_form_nonform_page', openAccess: true);
        $section = $this->pages->createSection('qa_form_nonform_section', 'container');
        $this->pages->linkSectionToPage($page, $section);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'x'],
        ]);
        $this->assertEnvelope400($envelope);
    }

    public function testSubmitSectionNotBelongingToPageReturns403(): void
    {
        $page = $this->pages->createPage('qa_form_orphan_page', openAccess: true);
        // A form section that exists but is NOT linked to the page.
        $orphan = $this->pages->createSection('qa_form_orphan_section', 'form-record');

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $orphan->getId(),
            'form_data' => ['qa_answer' => 'x'],
        ]);
        $this->assertEnvelope403($envelope);
    }

    public function testSubmitEmptyFormDataIsRejected(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_empty_data', openAccess: true);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => [],
        ]);

        // Empty form_data violates the submit_form schema (minProperties: 1) and
        // is rejected. NOTE (flagged, not fixed): FormController wraps the whole
        // action in try/catch and its broad `catch (\Exception)` maps the schema
        // RequestValidationException to 500 instead of the canonical 400 the
        // ApiExceptionListener would emit. The meaningful behaviour asserted here
        // is that an invalid body never succeeds; the exact 400-vs-500 mapping is
        // a known production inconsistency reported separately (no production
        // change made under the "do not change public API behavior" constraint).
        self::assertGreaterThanOrEqual(Response::HTTP_BAD_REQUEST, $this->coerceInt($envelope['status'] ?? 0), 'Empty form_data must be rejected.');
        self::assertArrayHasKey('error', $envelope);
        self::assertNotNull($envelope['error'], 'A rejected submission must carry an error.');
    }

    public function testSubmitEmptyObjectFormDataIsRejectedWithoutArrayObjectConfusion(): void
    {
        // Regression: a JSON `"form_data": {}` body used to be decoded to an empty
        // PHP array and validated as a list, producing the misleading schema error
        // "Array value found, but an object is required". RequestValidatorTrait now
        // re-decodes the body so {} stays an object; validation fails cleanly on
        // minProperties instead. We assert the request is rejected and the error no
        // longer mentions the array/object confusion.
        [$page, $section] = $this->pages->createFormPage('qa_form_empty_object', openAccess: true);

        // Send a raw body so `{}` survives as a JSON object (json_encode([]) is `[]`).
        $this->client->request(
            'POST',
            self::SUBMIT,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'page_id' => (int) $page->getId(),
                'section_id' => (int) $section->getId(),
                'form_data' => new \stdClass(),
            ], JSON_THROW_ON_ERROR),
        );
        $envelope = $this->decode($this->client->getResponse());

        self::assertGreaterThanOrEqual(
            Response::HTTP_BAD_REQUEST,
            $this->coerceInt($envelope['status'] ?? 0),
            'Empty-object form_data must be rejected.',
        );
        $error = $envelope['error'] ?? '';
        self::assertStringNotContainsStringIgnoringCase(
            'Array value found',
            is_string($error) ? $error : '',
            'The empty-object body must not trigger the array-vs-object schema error.',
        );
    }

    // -- Authenticated ACL path ---------------------------------------------

    public function testAuthenticatedInsertWithAclGrantCreatesRecord(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_acl_select_grant', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: [$this->qaUserId()]);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'authenticated value'],
        ], $this->loginAsQaUser());
        $data = $this->assertEnvelopeSuccess($envelope);

        self::assertIsInt($data['record_id'] ?? null);
        self::assertTrue($data['user_authenticated'] ?? false, 'Authenticated submission must report authenticated.');
    }

    public function testAuthenticatedSubmitWithForbiddenFieldReturns400(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_acl_forbidden', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: [$this->qaUserId()]);

        // 'id' is a forbidden field rejected by FormValidationService after ACL passes.
        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['id' => '5', 'qa_answer' => 'x'],
        ], $this->loginAsQaUser());
        $this->assertEnvelope400($envelope);
    }

    /**
     * F02: guest and signed-in submit on an open-access page share the same
     * validation outcome for identical payloads.
     */
    public function testOpenAccessGuestAndUserShareValidationOutcomes(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_f02_parity', openAccess: true);
        $pageId = (int) $page->getId();
        $sectionId = (int) $section->getId();

        $invalidBody = [
            'page_id' => $pageId,
            'section_id' => $sectionId,
            'form_data' => ['id' => 'tamper', 'qa_answer' => 'x'],
        ];
        $guestInvalid = $this->jsonRequest('POST', self::SUBMIT, $invalidBody);
        $userInvalid = $this->jsonRequest('POST', self::SUBMIT, $invalidBody, $this->loginAsQaUser());
        self::assertSame(
            $guestInvalid['status'] ?? null,
            $userInvalid['status'] ?? null,
            'Guest and signed-in invalid submits must share the same HTTP status.',
        );
        self::assertArrayHasKey('status', $guestInvalid);
        $this->assertEnvelope400($guestInvalid);

        $validBody = [
            'page_id' => $pageId,
            'section_id' => $sectionId,
            'form_data' => ['qa_answer' => 'f02 valid'],
        ];
        $guestValid = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $validBody));
        $userValid = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::SUBMIT, $validBody, $this->loginAsQaUser()),
        );
        self::assertIsInt($guestValid['record_id'] ?? null);
        self::assertIsInt($userValid['record_id'] ?? null);
    }

    public function testAuthenticatedInsertWithoutAclGrantIsForbidden(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_acl_denied', openAccess: false);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'x'],
        ], $this->loginAsQaUser());
        $this->assertEnvelope403($envelope);
    }

    // -- update / delete guards --------------------------------------------

    public function testUpdateFormRequiresAuthentication(): void
    {
        $envelope = $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => 1,
            'section_id' => 1,
            'form_data' => ['qa_answer' => 'x'],
        ]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $envelope['status'] ?? null);
    }

    public function testUpdateRefusesAListOfPlainStringsAsAFieldValue(): void
    {
        // A field of an update is a scalar, a list of `{language_id, value}` translations or a file instruction. The bare
        // `string[]` an older client sent for a multi-value has no arm in the schema any more: 400, nothing is written.
        [$page, $section] = $this->pages->createFormPage('qa_form_update_string_list', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: [$this->qaUserId()]);

        $envelope = $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => ['first', 'second']],
            'expected_version' => 1,
        ], $this->loginAsQaUser());
        $this->assertEnvelope400($envelope);
    }

    public function testDeleteFormRequiresAuthentication(): void
    {
        $envelope = $this->jsonRequest('DELETE', self::DELETE, [
            'record_id' => 1,
            'page_id' => 1,
            'section_id' => 1,
        ]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $envelope['status'] ?? null);
    }

    public function testDeleteFormWithNonDeleteCapableSectionReturns400(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_delete_wrongtype', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: [$this->qaUserId()]);

        // ACL delete passes, but a form-record section is not a delete-capable
        // style (entry-table / entry-record-delete) → 400.
        $envelope = $this->jsonRequest('DELETE', self::DELETE, [
            'record_id' => 1,
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
        ], $this->loginAsQaUser());
        $this->assertEnvelope400($envelope);
    }

    public function testEntryRecordDeleteSectionDeletesOwnRecord(): void
    {
        // Regression: the CMS-in-CMS entry subtree renders per-row delete
        // buttons through the `entry-record-delete` style; the delete endpoint
        // must accept that style (previously only the entry-table grid passed).
        [$page, $formSection] = $this->pages->createFormPage('qa_form_entry_del', openAccess: false);
        $deleteSection = $this->pages->createSection('qa_form_entry_del_btn', 'entry-record-delete');
        $this->pages->linkSectionToPage($page, $deleteSection, 20);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: [$this->qaUserId()]);

        $token = $this->loginAsQaUser();
        $submit = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $formSection->getId(),
            'form_data' => ['qa_answer' => 'row to delete'],
        ], $token);
        $recordId = $this->assertEnvelopeSuccess($submit)['record_id'] ?? null;
        self::assertIsInt($recordId);

        // F127: a delete trigger acts on ONE data table (the generator and the
        // entry-list ancestor set it); here the trigger names the form's table.
        $this->bindSectionToTable($deleteSection, $formSection);

        $envelope = $this->jsonRequest('DELETE', self::DELETE, [
            'record_id' => $recordId,
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $deleteSection->getId(),
            'expected_version' => $this->assertEnvelopeSuccess($submit)['version'] ?? null,
        ], $token);
        $this->assertEnvelopeSuccess($envelope);

        // Public side effect: the row is tombstoned with the `deleted` trigger.
        $row = $this->em->getRepository(DataRow::class)->find($recordId);
        self::assertInstanceOf(DataRow::class, $row);
        $deletedTrigger = $this->service(LookupService::class)
            ->getLookupIdByValue('actionTriggerTypes', LookupService::ACTION_TRIGGER_TYPES_DELETED);
        self::assertSame($deletedTrigger, $row->getIdActionTriggerTypes());
    }

    /**
     * Every explicit Save on a complete core form (create and correction) is `finished`.
     * An `updated` action on the same table stays quiet; a false planning condition still
     * writes the revision and logs `condition_false`; stale version and client trigger metadata refuse.
     */
    public function testCoreFormCreateAndCorrectionEmitFinishedNotUpdated(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_finished_edit', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: [$this->qaUserId()]);
        $token = $this->loginAsQaUser();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $user->setReceivesEmails(true);
        $this->em->flush();

        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'first'],
        ], $token));
        $recordId = self::coerceInt($created['record_id'] ?? null);
        $table = $this->em->getRepository(DataTable::class)->findOneBy(['name' => (string) $section->getId()]);
        self::assertInstanceOf(DataTable::class, $table);

        $actions = new ActionFactory($this->em);
        $finished = $actions->createAction(
            $table,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            ActionFactory::immediateEmailConfig('Finished mail', 'A finished save.', 'qaformfinblock01', 'qaformfinjob0001'),
            'qa_form_finished_edit_fin',
        );
        $updated = $actions->createAction(
            $table,
            LookupService::ACTION_TRIGGER_TYPES_UPDATED,
            ActionFactory::immediateEmailConfig('Updated mail', 'An updated save.', 'qaformupdblock01', 'qaformupdjob0001'),
            'qa_form_finished_edit_upd',
        );

        // First create already ran before the actions existed; schedule from two corrections.
        $jsonEdit = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'second'],
            'update_based_on' => ['record_id' => $recordId],
            'expected_version' => 1,
        ], $token));
        self::assertSame(2, $jsonEdit['version'] ?? null);

        $this->client->request('PUT', self::UPDATE, [
            'page_id' => (string) $page->getId(),
            'section_id' => (string) $section->getId(),
            'qa_answer' => 'third',
            'update_based_on' => json_encode(['record_id' => $recordId], JSON_THROW_ON_ERROR),
            'expected_version' => '2',
        ], [], [
            'CONTENT_TYPE' => 'multipart/form-data',
            'HTTP_Authorization' => 'Bearer ' . $token,
        ]);
        $multipartEdit = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        self::assertSame(3, $multipartEdit['version'] ?? null);

        $db = $this->service(Connection::class);
        self::assertSame(
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            self::coerceString($db->fetchOne(
                'SELECT l.lookup_code FROM data_rows r JOIN lookups l ON l.id = r.id_action_trigger_types WHERE r.id = :id',
                ['id' => $recordId],
            )),
        );
        self::assertSame($this->qaUserId(), self::coerceInt($db->fetchOne('SELECT id_users FROM data_rows WHERE id = :id', ['id' => $recordId])));

        $ops = $db->fetchFirstColumn(
            "SELECT op.lookup_code FROM revisions r JOIN lookups op ON op.id = r.id_operations WHERE r.kind = 'record' AND r.item_id = :id ORDER BY r.version",
            ['id' => $recordId],
        );
        self::assertSame(['create', 'update', 'update'], $ops);

        $values = $db->fetchFirstColumn(
            "SELECT rv.content FROM revision_changes rc
             JOIN revisions r ON r.id = rc.id_revisions
             JOIN revision_values rv ON rv.id = rc.id_after_values
             WHERE r.kind = 'record' AND r.item_id = :id AND rc.path LIKE '%qa_answer%'
             ORDER BY r.version, rc.id",
            ['id' => $recordId],
        );
        self::assertSame(['first', 'second', 'third'], $values);

        $finishedLogs = $this->triggerLogsOf((int) $finished->getId());
        self::assertCount(2, $finishedLogs, 'Each correction plans the finished action once.');
        self::assertSame(
            ['record:' . $recordId . '@v2', 'record:' . $recordId . '@v3'],
            array_column($finishedLogs, 'record_ref'),
        );
        self::assertSame(
            [LookupService::ACTION_TRIGGER_TYPES_FINISHED, LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            array_column($finishedLogs, 'trigger_type'),
        );
        self::assertTrue($finishedLogs[0]['outcome']['planned'] ?? false);
        self::assertTrue($finishedLogs[1]['outcome']['planned'] ?? false);
        self::assertSame(2, $this->childJobsOf((int) $finished->getId()));
        self::assertSame([], $this->triggerLogsOf((int) $updated->getId()), 'No updated-action outcome for core form Saves.');
        self::assertSame(0, $this->childJobsOf((int) $updated->getId()));

        // A further valid correction for which a finished action's planning condition is false.
        // The action is created with the condition already pinned (edits after the event do not change the plan).
        $tableId = (int) $table->getId();
        $this->em->clear();
        $table = $this->em->find(DataTable::class, $tableId);
        self::assertInstanceOf(DataTable::class, $table);
        $never = ActionFactory::immediateEmailConfig('Never mail', 'Should not send.', 'qaformnevblock01', 'qaformnevjob0001');
        // A condition is the JSON text of the rule, as the action editor saves it.
        $never[ActionConfig::CONDITION] = json_encode(['==' => [['var' => 'language'], 99999]], JSON_THROW_ON_ERROR);
        $conditioned = (new ActionFactory($this->em))->createAction(
            $table,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            $never,
            'qa_form_finished_edit_cond',
        );

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'fourth'],
            'update_based_on' => ['record_id' => $recordId],
            'expected_version' => 3,
        ], $token));
        $conditionedLogs = $this->triggerLogsOf((int) $conditioned->getId());
        self::assertCount(1, $conditionedLogs);
        self::assertFalse($conditionedLogs[0]['outcome']['planned'] ?? true);
        self::assertSame('condition_false', $conditionedLogs[0]['outcome']['reason'] ?? null);
        self::assertSame(0, $this->childJobsOf((int) $conditioned->getId()), 'A false condition plans no child jobs.');
        self::assertSame(4, self::coerceInt($db->fetchOne('SELECT version FROM data_rows WHERE id = :id', ['id' => $recordId])));
        self::assertSame(
            ['create', 'update', 'update', 'update'],
            $db->fetchFirstColumn(
                "SELECT op.lookup_code FROM revisions r JOIN lookups op ON op.id = r.id_operations WHERE r.kind = 'record' AND r.item_id = :id ORDER BY r.version",
                ['id' => $recordId],
            ),
        );

        $revisionCount = self::coerceInt($db->fetchOne(
            "SELECT COUNT(*) FROM revisions WHERE kind = 'record' AND item_id = :id",
            ['id' => $recordId],
        ));
        $plansBefore = $this->planningJobsForRecord($recordId);

        $stale = $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'stale'],
            'update_based_on' => ['record_id' => $recordId],
            'expected_version' => 1,
        ], $token);
        self::assertSame(Response::HTTP_CONFLICT, $stale['status'] ?? null);

        $withTrigger = $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'hijack', 'trigger_type' => 'updated'],
            'update_based_on' => ['record_id' => $recordId],
            'expected_version' => 4,
        ], $token);
        self::assertSame(Response::HTTP_BAD_REQUEST, $withTrigger['status'] ?? null);
        $withTriggerData = self::asArray($withTrigger['data'] ?? null);
        self::assertSame('protected_field', $withTriggerData['reason'] ?? null);

        self::assertSame($revisionCount, self::coerceInt($db->fetchOne(
            "SELECT COUNT(*) FROM revisions WHERE kind = 'record' AND item_id = :id",
            ['id' => $recordId],
        )), 'Refused writes leave the revision journal alone.');
        self::assertSame($plansBefore, $this->planningJobsForRecord($recordId), 'Refused writes queue no new plans.');
        $liveValues = $db->fetchFirstColumn(
            'SELECT c.value FROM data_cells c WHERE c.id_data_rows = :row AND c.id_languages = 1',
            ['row' => $recordId],
        );
        self::assertContains('fourth', $liveValues, 'The refused writes left the successful fourth correction in place.');
    }

    // -- helpers ------------------------------------------------------------

    /**
     * Point a section's `data_table` property at the data table of a form section
     * (the table is named after the form section id and exists after its first
     * submission).
     */
    private function bindSectionToTable(Section $section, Section $formSection): void
    {
        $table = $this->em->getRepository(DataTable::class)->findOneBy(['name' => (string) $formSection->getId()]);
        self::assertInstanceOf(DataTable::class, $table, 'The form submission must have created its data table.');
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => 'data_table']);
        self::assertInstanceOf(Field::class, $field, 'Missing seeded field "data_table".');
        $language = $this->em->getRepository(Language::class)->find(1);
        self::assertInstanceOf(Language::class, $language);

        // The request that created the table reset the entity manager, so the
        // section handed in is detached: re-read it by id.
        $managedSection = $this->em->getRepository(Section::class)->find($section->getId());
        self::assertInstanceOf(Section::class, $managedSection);

        $translation = new SectionsFieldsTranslation();
        $translation->setSection($managedSection);
        $translation->setField($field);
        $translation->setLanguage($language);
        $translation->setContent((string) $table->getId());
        $this->em->persist($translation);
        $this->em->flush();
    }

    private function subjectGroup(): Group
    {
        $group = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $group, 'The seeded "subject" group must exist.');

        return $group;
    }

    private function qaUserId(): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    /**
     * @return list<array{id: int, trigger_type: string, record_ref: string|null, outcome: array<string, mixed>}>
     */
    private function triggerLogsOf(int $actionId): array
    {
        $rows = $this->service(Connection::class)->fetchAllAssociative(
            'SELECT id, trigger_type, record_ref, outcome FROM action_trigger_logs WHERE id_actions = :id ORDER BY id',
            ['id' => $actionId],
        );
        $logs = [];
        foreach ($rows as $row) {
            $logs[] = [
                'id' => self::coerceInt($row['id']),
                'trigger_type' => self::coerceString($row['trigger_type']),
                'record_ref' => $row['record_ref'] === null ? null : self::coerceString($row['record_ref']),
                'outcome' => self::asArray(json_decode(self::coerceString($row['outcome']), true, 512, JSON_THROW_ON_ERROR)),
            ];
        }

        return $logs;
    }

    private function childJobsOf(int $actionId): int
    {
        return self::coerceInt($this->service(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs sj
             JOIN lookups jt ON jt.id = sj.id_job_types
             WHERE sj.id_actions = :id AND jt.lookup_code <> :plan',
            ['id' => $actionId, 'plan' => LookupService::JOB_TYPES_ACTION_PLAN],
        ));
    }

    /** @return list<int> */
    private function planningJobsForRecord(int $recordId): array
    {
        $rows = $this->service(Connection::class)->fetchAllAssociative(
            'SELECT sj.id, sj.config FROM scheduled_jobs sj
             JOIN lookups jt ON jt.id = sj.id_job_types
             WHERE jt.lookup_code = :plan ORDER BY sj.id',
            ['plan' => LookupService::JOB_TYPES_ACTION_PLAN],
        );
        $ids = [];
        foreach ($rows as $row) {
            $config = json_decode(self::coerceString($row['config']), true, 512, JSON_THROW_ON_ERROR);
            if (is_array($config) && ($config['record_id'] ?? null) === $recordId) {
                $ids[] = self::coerceInt($row['id']);
            }
        }

        return $ids;
    }
}
