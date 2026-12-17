<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Entering a record on behalf of a participant (contract C6): a form write may carry `on_behalf_of`, JSON or
 * multipart. It is accepted only when the form allows it (`allow_on_behalf`), the signed-in person holds the right
 * `form.on_behalf` and manages the participant (update on one of their groups; the superuser manages everyone). Then
 * the participant owns the record, the revision names the person as the actor with the kind `on_behalf`, the files
 * live under the participant and the actions run for the participant. Every other answer is `403 user_not_managed`,
 * audited, before anything is written or stored.
 *
 * @phpstan-type World array{page: Page, form: Section, input: string, key: string, interviewer: User, inside: User, outside: User}
 * @phpstan-type ListWorld array{page: Page, form: Section, input: string, key: string, interviewer: User, inside: User, outside: User, tableId: int}
 */
#[PhpUnitGroup('security')]
#[PhpUnitGroup('form-list')]
final class FormOnBehalfTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const SUBMIT = '/cms-api/v1/forms/submit';
    private const UPDATE = '/cms-api/v1/forms/update';
    private const DELETE = '/cms-api/v1/forms/delete';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    // -- the happy path -------------------------------------------------------------------------------------------------

    public function testAnInterviewerEntersARecordForAManagedParticipant(): void
    {
        $world = $this->world('qa_ob_create');
        $token = $this->tokenOf($world['interviewer']);

        $data = $this->assertEnvelopeSuccess($this->submit($token, $world, 'entered for them', $world['inside']));
        $recordIdPublic = $this->publicRecordId($data['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);

        self::assertSame((int) $world['inside']->getId(), $this->ownerOf($recordId), 'The participant owns the record.');
        self::assertSame('entered for them', $this->cellValue($recordId, $world['key']));

        $revision = $this->revisionsOf($recordId)[0] ?? null;
        self::assertIsArray($revision);
        self::assertSame('on_behalf', $revision['actor_kind'], 'The history says the person entered it on behalf of somebody.');
        self::assertSame((int) $world['interviewer']->getId(), self::coerceInt($revision['id_users']), 'The actor is the person who is signed in.');
        self::assertSame((int) $world['inside']->getId(), self::coerceInt($revision['id_owner_users']), 'The owner of the record is the participant.');
        self::assertSame('create', $revision['operation']);
    }

    public function testTheSameThroughAMultipartRequestKeepsTheFileUnderTheParticipant(): void
    {
        $world = $this->world('qa_ob_multipart', withFileInput: true);
        $token = $this->tokenOf($world['interviewer']);
        $uploads = $this->freshUploadsOf((int) $world['form']->getId());

        $data = $this->assertEnvelopeSuccess($this->submitMultipart($token, $world, 'with a file', $world['inside']));
        $recordIdPublic = $this->publicRecordId($data['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);

        self::assertSame((int) $world['inside']->getId(), $this->ownerOf($recordId));
        $stored = $this->filesIn($uploads);
        self::assertCount(1, $stored, 'The upload is stored once; found: ' . implode(', ', $stored));
        $path = str_replace('\\', '/', $stored[0]);
        self::assertStringContainsString('/user_' . $world['inside']->getId() . '/', $path, 'The file lives under the participant, so erasing the participant removes it.');
        self::assertStringNotContainsString('/user_' . $world['interviewer']->getId() . '/', $path);

        $revision = $this->revisionsOf($recordId)[0] ?? null;
        self::assertIsArray($revision);
        self::assertSame('on_behalf', $revision['actor_kind']);
        self::assertSame((int) $world['interviewer']->getId(), self::coerceInt($revision['id_users']));
    }

    public function testTheParticipantsActionsRunForTheParticipant(): void
    {
        $world = $this->world('qa_ob_action');
        $world['inside']->setReceivesEmails(true);
        $this->em->flush();
        $token = $this->tokenOf($world['interviewer']);
        // The table of the form exists after the first save; the action is bound to it.
        $this->assertEnvelopeSuccess($this->submit($token, $world, 'seed'));
        $action = (new ActionFactory($this->em))->createImmediateEmailAction((string) $world['form']->getId());

        $data = $this->assertEnvelopeSuccess($this->submit($token, $world, 'for them', $world['inside']));
        $recordIdPublic = $this->publicRecordId($data['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);

        $jobs = $this->db->fetchAllAssociative(
            'SELECT id_users, id_subject_users FROM scheduled_jobs WHERE id_actions = :action AND id_data_rows = :row',
            ['action' => (int) $action->getId(), 'row' => $recordId],
        );
        self::assertNotSame([], $jobs, 'The finished trigger of the record planned its job.');
        foreach ($jobs as $job) {
            self::assertSame((int) $world['inside']->getId(), self::coerceInt($job['id_users']), 'The participant is the trigger user: the job is theirs, not the interviewer\'s.');
            self::assertSame((int) $world['inside']->getId(), self::coerceInt($job['id_subject_users']));
        }
    }

    public function testNamingOneselfIsAnOrdinaryWrite(): void
    {
        $world = $this->world('qa_ob_self');
        $token = $this->tokenOf($world['interviewer']);

        $data = $this->assertEnvelopeSuccess($this->submit($token, $world, 'mine', $world['interviewer']));
        $recordIdPublic = $this->publicRecordId($data['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);

        self::assertSame((int) $world['interviewer']->getId(), $this->ownerOf($recordId));
        $revision = $this->revisionsOf($recordId)[0] ?? null;
        self::assertIsArray($revision);
        self::assertSame('user', $revision['actor_kind'], 'A person who writes for themselves is not "on behalf".');
    }

    // -- refusals: nothing is written, uploaded or planned ----------------------------------------------------------------

    public function testAParticipantOutsideTheScopeIsRefusedAndNothingIsWritten(): void
    {
        $world = $this->world('qa_ob_outside');
        $token = $this->tokenOf($world['interviewer']);
        $before = $this->auditCountOf($world['interviewer']);

        $envelope = $this->submit($token, $world, 'not yours', $world['outside']);

        $this->assertRefused($envelope, 'not_managed');
        $this->assertNothingWritten($world['form']);
        self::assertGreaterThan($before, $this->auditCountOf($world['interviewer']), 'The refusal is audited.');
        self::assertSame(
            1,
            $this->auditCountOf($world['interviewer'], '%on behalf of user ' . $world['outside']->getId() . ' refused (not_managed)%'),
            'The audit row names the participant and the reason.',
        );
    }

    public function testAMultipartRefusalStoresNoFile(): void
    {
        $world = $this->world('qa_ob_multipart_refused', withFileInput: true);
        $token = $this->tokenOf($world['interviewer']);
        $uploads = $this->freshUploadsOf((int) $world['form']->getId());

        $envelope = $this->submitMultipart($token, $world, 'refused', $world['outside']);

        $this->assertRefused($envelope, 'not_managed');
        $this->assertNothingWritten($world['form']);
        self::assertSame([], $this->filesIn($uploads), 'A refused request stores no upload.');
    }

    public function testAFormWithoutTheSettingRefusesAnyParticipant(): void
    {
        $world = $this->world('qa_ob_off', allow: false);
        $token = $this->tokenOf($world['interviewer']);

        $envelope = $this->submit($token, $world, 'no', $world['inside']);

        $this->assertRefused($envelope, 'on_behalf_not_allowed');
        $this->assertNothingWritten($world['form']);

        // Even the superuser: the form decides first.
        $adminEnvelope = $this->submit($this->loginAsQaAdmin(), $world, 'no', $world['inside']);
        $this->assertRefused($adminEnvelope, 'on_behalf_not_allowed');
        $this->assertNothingWritten($world['form']);
    }

    public function testAPersonWhoManagesTheParticipantButLacksTheRightIsRefused(): void
    {
        $world = $this->world('qa_ob_noright', holdsTheRight: false);
        $token = $this->tokenOf($world['interviewer']);

        $envelope = $this->submit($token, $world, 'no right', $world['inside']);

        $this->assertRefused($envelope, 'on_behalf_not_permitted');
        $this->assertNothingWritten($world['form']);
    }

    public function testReadAccessToTheGroupIsNotManagement(): void
    {
        $world = $this->world('qa_ob_readonly', groupBits: DataAccessSecurityService::PERMISSION_READ);
        $token = $this->tokenOf($world['interviewer']);

        $envelope = $this->submit($token, $world, 'read only', $world['inside']);

        $this->assertRefused($envelope, 'not_managed');
        $this->assertNothingWritten($world['form']);
    }

    public function testTheOwnerOfARecordIsNeverAFormValue(): void
    {
        $world = $this->world('qa_ob_owner_key');
        $token = $this->tokenOf($world['interviewer']);
        $page = (int) $world['page']->getId();
        $section = (int) $world['form']->getId();
        $participant = (int) $world['inside']->getId();

        // At the top of the request: the schema refuses an unknown key.
        $top = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => $page,
            'section_id' => $section,
            'form_data' => ['qa_answer' => 'x'],
            'id_users' => $participant,
        ], $token);
        self::assertSame(400, $top['status'] ?? null, json_encode($top, JSON_THROW_ON_ERROR));

        // Inside the values: a protected field, even next to a participant the person manages.
        $inside = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => $page,
            'section_id' => $section,
            'form_data' => ['qa_answer' => 'x', 'id_users' => $participant],
            'on_behalf_of' => $world['inside']->getPublicId(),
        ], $token);
        self::assertSame(400, $inside['status'] ?? null, json_encode($inside, JSON_THROW_ON_ERROR));

        // As a multipart part next to a participant: still a protected field, never the owner.
        $this->client->request('POST', self::SUBMIT, [
            'page_id' => (string) $page,
            'section_id' => (string) $section,
            'qa_answer' => 'x',
            'id_users' => (string) $participant,
            'on_behalf_of' => $world['inside']->getPublicId(),
        ], [], ['HTTP_Authorization' => 'Bearer ' . $token]);
        $multipart = $this->decode($this->client->getResponse());
        self::assertSame(400, $multipart['status'] ?? null, json_encode($multipart, JSON_THROW_ON_ERROR));

        $this->assertNothingWritten($world['form']);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function participantIdsThatAreNotUserNumbers(): iterable
    {
        yield 'zero' => [0];
        yield 'a negative number' => [-3];
        yield 'a word' => ['abc'];
        yield 'a fraction' => [1.5];
        yield 'a list' => [[1]];
        yield 'a boolean' => [true];
    }

    #[DataProvider('participantIdsThatAreNotUserNumbers')]
    public function testAMalformedParticipantIsRefusedBeforeAnythingIsWritten(mixed $participant): void
    {
        $world = $this->world('qa_ob_malformed');
        $token = $this->tokenOf($world['interviewer']);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => ['qa_answer' => 'x'],
            'on_behalf_of' => $participant,
        ], $token);

        self::assertSame(400, $envelope['status'] ?? null, json_encode($envelope, JSON_THROW_ON_ERROR));
        $this->assertNothingWritten($world['form']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function multipartParticipantsThatAreNotUserNumbers(): iterable
    {
        yield 'empty' => [''];
        yield 'a leading zero' => ['01'];
        yield 'a sign' => ['+5'];
        yield 'a decimal' => ['5.0'];
        yield 'a word' => ['abc'];
        yield 'a space' => [' 5'];
    }

    #[DataProvider('multipartParticipantsThatAreNotUserNumbers')]
    public function testAMultipartParticipantIsReadStrictlyAndNeverCoerced(string $participant): void
    {
        $world = $this->world('qa_ob_multipart_malformed');
        $token = $this->tokenOf($world['interviewer']);

        $this->client->request('POST', self::SUBMIT, [
            'page_id' => (string) $world['page']->getId(),
            'section_id' => (string) $world['form']->getId(),
            'qa_answer' => 'x',
            'on_behalf_of' => $participant,
        ], [], ['HTTP_Authorization' => 'Bearer ' . $token]);

        $envelope = $this->decode($this->client->getResponse());
        self::assertSame(400, $envelope['status'] ?? null, json_encode($envelope, JSON_THROW_ON_ERROR));
        $this->assertNothingWritten($world['form']);
    }

    public function testAVisitorCannotNameAParticipant(): void
    {
        $world = $this->world('qa_ob_visitor', openAccess: true);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => ['qa_answer' => 'anonymous'],
            'on_behalf_of' => $world['inside']->getPublicId(),
        ]);

        self::assertSame(401, $envelope['status'] ?? null, json_encode($envelope, JSON_THROW_ON_ERROR));
        $this->assertNothingWritten($world['form']);
    }

    // -- the superuser --------------------------------------------------------------------------------------------------

    public function testTheSuperuserMayEnterForAnyUserAndAnIdThatIsNoUserIsNotFound(): void
    {
        $world = $this->world('qa_ob_super');
        $admin = $this->loginAsQaAdmin();

        $data = $this->assertEnvelopeSuccess($this->submit($admin, $world, 'by the administrator', $world['outside']));
        $recordIdPublic = $this->publicRecordId($data['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);
        self::assertSame((int) $world['outside']->getId(), $this->ownerOf($recordId));
        $revision = $this->revisionsOf($recordId)[0] ?? null;
        self::assertIsArray($revision);
        self::assertSame('on_behalf', $revision['actor_kind']);

        $unknown = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => ['qa_answer' => 'nobody'],
            'on_behalf_of' => \App\Service\Core\PublicId::generate(),
        ], $admin);
        self::assertSame(400, $unknown['status'] ?? null, json_encode($unknown, JSON_THROW_ON_ERROR));
        self::assertSame('request_invalid', $unknown['error'] ?? null);
    }

    public function testAnIdThatIsNoUserIsNotManagedForEverybodyElse(): void
    {
        $world = $this->world('qa_ob_unknown_user');
        $token = $this->tokenOf($world['interviewer']);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => ['qa_answer' => 'nobody'],
            'on_behalf_of' => \App\Service\Core\PublicId::generate(),
        ], $token);

        $this->assertEnvelope400($envelope);
        self::assertSame('request_invalid', $envelope['error'] ?? null);
        $this->assertNothingWritten($world['form']);
    }

    // -- update ---------------------------------------------------------------------------------------------------------

    public function testAnUpdateOnBehalfChangesTheParticipantsRecordAndOnlyThat(): void
    {
        $world = $this->world('qa_ob_update');
        $token = $this->tokenOf($world['interviewer']);
        $recordIdPublic = $this->publicRecordId($this->assertEnvelopeSuccess($this->submit($token, $world, 'first', $world['inside']))['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);
        $ownPublic = $this->publicRecordId($this->assertEnvelopeSuccess($this->submit($token, $world, 'the interviewer\'s own'))['record_id']);
        $own = $this->internalRecordId($ownPublic);

        // Without naming the participant the interviewer cannot reach the participant's record at all.
        $without = $this->update($token, $world, $recordId, 'sneaky', 1, null);
        self::assertSame(404, $without['status'] ?? null, json_encode($without, JSON_THROW_ON_ERROR));

        $updated = $this->assertEnvelopeSuccess($this->update($token, $world, $recordId, 'second', 1, $world['inside']));
        self::assertSame(2, $updated['version'] ?? null);
        self::assertSame('second', $this->cellValue($recordId, $world['key']));
        self::assertSame((int) $world['inside']->getId(), $this->ownerOf($recordId), 'An update never changes the owner.');
        self::assertSame(
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            $this->triggerOf($recordId),
            'An on-behalf correction is still a finished core-form save.',
        );

        $revisions = $this->revisionsOf($recordId);
        self::assertSame(['create', 'update'], array_column($revisions, 'operation'));
        self::assertSame(['on_behalf', 'on_behalf'], array_column($revisions, 'actor_kind'));
        self::assertSame((int) $world['interviewer']->getId(), self::coerceInt($revisions[1]['id_users']));
        self::assertSame((int) $world['inside']->getId(), self::coerceInt($revisions[1]['id_owner_users']));

        // A record of the interviewer is not the participant's: on behalf of the participant it does not exist.
        $foreign = $this->update($token, $world, $own, 'overwritten', 1, $world['inside']);
        self::assertSame(404, $foreign['status'] ?? null, json_encode($foreign, JSON_THROW_ON_ERROR));
        self::assertSame('the interviewer\'s own', $this->cellValue($own, $world['key']));

        // A participant the person does not manage cannot be reached through an update either.
        $outside = $this->update($token, $world, $recordId, 'third', 2, $world['outside']);
        $this->assertRefused($outside, 'not_managed');
        self::assertSame('second', $this->cellValue($recordId, $world['key']));
    }

    public function testAMultipartUpdateOnBehalfIsDecidedLikeTheJsonOne(): void
    {
        $world = $this->world('qa_ob_update_multipart');
        $token = $this->tokenOf($world['interviewer']);
        $recordIdPublic = $this->publicRecordId($this->assertEnvelopeSuccess($this->submit($token, $world, 'first', $world['inside']))['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);

        $changed = $this->multipartUpdate($token, $world, $recordId, 'changed by multipart', 1, $world['inside']);
        $data = $this->assertEnvelopeSuccess($changed);
        self::assertSame(2, $data['version'] ?? null);
        self::assertSame('changed by multipart', $this->cellValue($recordId, $world['key']));

        $refused = $this->multipartUpdate($token, $world, $recordId, 'refused', 2, $world['outside']);
        $this->assertRefused($refused, 'not_managed');
        self::assertSame('changed by multipart', $this->cellValue($recordId, $world['key']));
    }

    // -- a list is a form too: update and delete through it ------------------------------------------------------------

    public function testAListThatAllowsItChangesAndDeletesTheParticipantsEntry(): void
    {
        $world = $this->listWorld('qa_ob_list');
        $token = $this->tokenOf($world['interviewer']);
        $recordIdPublic = $this->publicRecordId($this->assertEnvelopeSuccess($this->submit($token, $world, 'first', $world['inside']))['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);
        self::assertSame((int) $world['inside']->getId(), $this->ownerOf($recordId));

        // The list shows the person's own entries only; on behalf the entries of the participant are the ones it reaches.
        $updated = $this->assertEnvelopeSuccess($this->update($token, $world, $recordId, 'second', 1, $world['inside']));
        self::assertSame(2, $updated['version'] ?? null);
        self::assertSame('second', $this->cellValue($recordId, $world['key']));

        $refused = $this->delete($token, $world, $recordId, 2, $world['outside']);
        $this->assertRefused($refused, 'not_managed');
        self::assertFalse($this->isDeleted($recordId));

        $without = $this->delete($token, $world, $recordId, 2, null);
        self::assertSame(404, $without['status'] ?? null, 'Without naming the participant the entry is not the interviewer\'s.');
        self::assertFalse($this->isDeleted($recordId));

        $this->assertEnvelopeSuccess($this->delete($token, $world, $recordId, 2, $world['inside']));
        self::assertTrue($this->isDeleted($recordId));

        $revisions = $this->revisionsOf($recordId);
        self::assertSame(['create', 'update', 'delete'], array_column($revisions, 'operation'));
        self::assertSame(['on_behalf', 'on_behalf', 'on_behalf'], array_column($revisions, 'actor_kind'));
        self::assertSame((int) $world['interviewer']->getId(), self::coerceInt($revisions[2]['id_users']));
        self::assertSame((int) $world['inside']->getId(), self::coerceInt($revisions[2]['id_owner_users']));
    }

    public function testAListWithoutTheSettingRefusesTheParticipantOnEveryDoor(): void
    {
        $world = $this->listWorld('qa_ob_list_off', allow: false);
        $token = $this->tokenOf($world['interviewer']);
        $before = $this->snapshotOf($world['tableId']);

        self::assertSame('on_behalf_not_allowed', $this->reasonOf($this->submit($token, $world, 'no', $world['inside'])));
        self::assertSame('on_behalf_not_allowed', $this->reasonOf($this->update($token, $world, 1, 'no', 1, $world['inside'])));
        self::assertSame('on_behalf_not_allowed', $this->reasonOf($this->delete($token, $world, 1, 1, $world['inside'])));

        self::assertSame($before, $this->snapshotOf($world['tableId']), 'Nothing of the list changed.');
    }

    // -- helpers --------------------------------------------------------------------------------------------------------

    /**
     * The bearer token of a user the test created. Every QA user is created with an e-mail address, so a missing one
     * is a broken fixture, not a case to sign in with an empty address.
     */
    private function tokenOf(User $user): string
    {
        $email = $user->getEmail();
        self::assertNotNull($email, 'A QA user is created with an e-mail address.');

        return $this->loginAs($email);
    }

    /**
     * A form page the interviewer and the participants can open, a group the interviewer manages with the participant
     * `inside` in it, and a participant `outside` of it.
     *
     * @return World
     */
    private function world(
        string $prefix,
        bool $allow = true,
        bool $withFileInput = false,
        bool $holdsTheRight = true,
        int $groupBits = DataAccessSecurityService::PERMISSION_UPDATE,
        bool $openAccess = false,
    ): array {
        [$page, $form] = $this->pages->createFormPage($prefix, openAccess: $openAccess);
        $subject = $this->subjectGroup();
        $this->pages->grantGroupAcl($page, $subject);
        if ($allow) {
            $this->pages->setSectionField($form, 'allow_on_behalf', '1');
        }

        $key = 'qa_answer';
        if ($withFileInput) {
            // A form that declares inputs names its keys `section_<id>`; the text goes into the first one.
            $answer = $this->formInput($form, $prefix . '_answer', 'textarea', 'qa_answer', 10);
            $this->formInput($form, $prefix . '_upload', 'file-input', 'qa_attachment', 20);
            $key = 'section_' . $answer->getId();
        }

        return ['page' => $page, 'form' => $form, 'input' => 'qa_answer', 'key' => $key] + $this->people($prefix, $holdsTheRight, $groupBits);
    }

    /**
     * An `entry-form-list` that is its own form, with one text input `title`.
     *
     * @return ListWorld
     */
    private function listWorld(string $prefix, bool $allow = true): array
    {
        [$page, $list, $tableId, , $keys] = $this->declaredList($prefix, ['title' => []], $allow ? ['allow_on_behalf' => '1'] : []);

        return ['page' => $page, 'form' => $list, 'input' => 'title', 'key' => $keys['title'], 'tableId' => $tableId] + $this->people($prefix, true, DataAccessSecurityService::PERMISSION_UPDATE);
    }

    /**
     * The interviewer (a role with `form.on_behalf` and a grant on the managed group, a member of the subject group so
     * the pages are open to them), a participant in the managed group and one outside of it.
     *
     * @return array{interviewer: User, inside: User, outside: User}
     */
    private function people(string $prefix, bool $holdsTheRight, int $groupBits): array
    {
        $groups = new GroupFactory($this->em);
        $managed = $groups->createGroup($prefix . '_managed');
        $elsewhere = $groups->createGroup($prefix . '_elsewhere');

        $roles = new RoleFactory($this->em);
        $role = $roles->createRole($prefix . '_interviewer');
        if ($holdsTheRight) {
            $roles->grantPermission($role, 'form.on_behalf');
        }
        $grants = new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
        $grants->grantGroupAccess($role, (int) $managed->getId(), $groupBits);

        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        $interviewer = $users->createUser('qa.ob.' . $prefix . '.interviewer@tpfwb.test', 'QA interviewer', [$this->subjectGroup()], [$role]);
        $inside = $users->createUser('qa.ob.' . $prefix . '.inside@tpfwb.test', 'QA inside', [$managed]);
        $outside = $users->createUser('qa.ob.' . $prefix . '.outside@tpfwb.test', 'QA outside', [$elsewhere]);
        $grants->assignRoleToUser($interviewer, $role);

        return ['interviewer' => $interviewer, 'inside' => $inside, 'outside' => $outside];
    }

    private function subjectGroup(): Group
    {
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);

        return $subject;
    }

    /**
     * @param World $world
     * @return array<string, mixed>
     */
    private function submit(string $token, array $world, string $value, ?User $onBehalf = null): array
    {
        $body = ['page_id' => (int) $world['page']->getId(), 'section_id' => (int) $world['form']->getId(), 'form_data' => [$world['input'] => $value]];
        if ($onBehalf !== null) {
            $body['on_behalf_of'] = $onBehalf->getPublicId();
        }

        return $this->jsonRequest('POST', self::SUBMIT, $body, $token);
    }

    /**
     * A multipart submit with a file next to the text.
     *
     * @param World $world
     * @return array<string, mixed>
     */
    private function submitMultipart(string $token, array $world, string $value, User $onBehalf): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_');
        file_put_contents($path, "qa attachment\n");
        $this->client->request(
            'POST',
            self::SUBMIT,
            [
                'page_id' => (string) $world['page']->getId(),
                'section_id' => (string) $world['form']->getId(),
                $world['input'] => $value,
                'on_behalf_of' => $onBehalf->getPublicId(),
            ],
            ['qa_attachment' => new UploadedFile($path, 'qa-attachment.txt', 'text/plain', null, true)],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );

        return $this->decode($this->client->getResponse());
    }

    /**
     * @param World $world
     * @return array<string, mixed>
     */
    private function update(string $token, array $world, int $recordId, string $value, int $expectedVersion, ?User $onBehalf): array
    {
        $body = [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => [$world['input'] => $value],
            'update_based_on' => ['record_id' => $this->recordToken($recordId)],
            'expected_version' => $expectedVersion,
        ];
        if ($onBehalf !== null) {
            $body['on_behalf_of'] = $onBehalf->getPublicId();
        }

        return $this->jsonRequest('PUT', self::UPDATE, $body, $token);
    }

    /**
     * @param World $world
     * @return array<string, mixed>
     */
    private function multipartUpdate(string $token, array $world, int $recordId, string $value, int $expectedVersion, User $onBehalf): array
    {
        $this->client->request('PUT', self::UPDATE, [
            'page_id' => (string) $world['page']->getId(),
            'section_id' => (string) $world['form']->getId(),
            $world['input'] => $value,
            'update_based_on' => json_encode(['record_id' => $this->recordToken($recordId)], JSON_THROW_ON_ERROR),
            'expected_version' => (string) $expectedVersion,
            'on_behalf_of' => $onBehalf->getPublicId(),
        ], [], ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_Authorization' => 'Bearer ' . $token]);

        return $this->decode($this->client->getResponse());
    }

    /**
     * Delete through the list the entry sits in.
     *
     * @param World $world
     * @return array<string, mixed>
     */
    private function delete(string $token, array $world, int $recordId, int $expectedVersion, ?User $onBehalf): array
    {
        $body = [
            'record_id' => $this->recordToken($recordId),
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'expected_version' => $expectedVersion,
        ];
        if ($onBehalf !== null) {
            $body['on_behalf_of'] = $onBehalf->getPublicId();
        }

        return $this->jsonRequest('DELETE', self::DELETE, $body, $token);
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function assertRefused(array $envelope, string $reason): void
    {
        self::assertSame(403, $envelope['status'] ?? null, json_encode($envelope, JSON_THROW_ON_ERROR));
        self::assertSame('user_not_managed', $envelope['error'] ?? null);
        self::assertSame($reason, $this->reasonOf($envelope));
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function reasonOf(array $envelope): ?string
    {
        $data = $envelope['data'] ?? null;

        return is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : null;
    }

    /** Nothing was written for the form: no table, no record, no revision. */
    private function assertNothingWritten(Section $form): void
    {
        $name = (string) $form->getId();
        self::assertSame(
            0,
            self::coerceInt($this->db->fetchOne(
                'SELECT COUNT(*) FROM data_rows dr JOIN data_tables dt ON dt.id = dr.id_data_tables WHERE dt.name = :name',
                ['name' => $name],
            )),
            'A refused request writes no record.',
        );
        self::assertSame(
            0,
            self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM data_tables WHERE name = :name', ['name' => $name])),
            'A refused request does not even create the table of the form.',
        );
    }

    /**
     * What a refused request must leave alone for the entries of one table.
     *
     * @return array<string, mixed>
     */
    private function snapshotOf(int $tableId): array
    {
        return [
            'rows' => $this->db->fetchAllAssociative('SELECT id, id_users, version, id_action_trigger_types FROM data_rows WHERE id_data_tables = :t ORDER BY id', ['t' => $tableId]),
            'cells' => $this->db->fetchAllAssociative('SELECT c.id_data_rows, col.field_key, c.id_languages, c.value FROM data_cells c JOIN data_cols col ON col.id = c.id_data_cols JOIN data_rows r ON r.id = c.id_data_rows WHERE r.id_data_tables = :t ORDER BY c.id_data_rows, col.field_key, c.id_languages', ['t' => $tableId]),
            'revisions' => self::coerceInt($this->db->fetchOne("SELECT COUNT(*) FROM revisions rv JOIN data_rows r ON rv.id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND r.id = rv.item_id WHERE r.id_data_tables = :t", ['t' => $tableId])),
        ];
    }

    private function auditCountOf(User $user, ?string $notesLike = null): int
    {
        $sql = 'SELECT COUNT(*) FROM data_access_audits WHERE id_users = :user';
        $params = ['user' => (int) $user->getId()];
        if ($notesLike !== null) {
            $sql .= ' AND notes LIKE :notes';
            $params['notes'] = $notesLike;
        }

        return self::coerceInt($this->db->fetchOne($sql, $params));
    }

    private function ownerOf(int $recordId): ?int
    {
        $owner = $this->db->fetchOne('SELECT id_users FROM data_rows WHERE id = :id', ['id' => $recordId]);

        return $owner === false || $owner === null ? null : self::coerceInt($owner);
    }

    private function triggerOf(int $recordId): string
    {
        return self::coerceString($this->db->fetchOne(
            'SELECT l.lookup_code FROM data_rows r JOIN lookups l ON l.id = r.id_action_trigger_types WHERE r.id = :id',
            ['id' => $recordId],
        ));
    }

    private function cellValue(int $recordId, string $fieldKey): ?string
    {
        $value = $this->db->fetchOne(
            'SELECT c.value FROM data_cells c JOIN data_cols col ON col.id = c.id_data_cols WHERE c.id_data_rows = :row AND col.field_key = :key AND c.id_languages IS NULL',
            ['row' => $recordId, 'key' => $fieldKey],
        );

        return $value === false ? null : self::coerceString($value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function revisionsOf(int $recordId): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT r.version, r.actor_kind, r.id_users, r.id_owner_users, op.lookup_code AS operation FROM revisions r JOIN lookups op ON op.id = r.id_operations WHERE r.id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND r.item_id = :id ORDER BY r.version",
            ['id' => $recordId],
        );
    }

    private function isDeleted(int $recordId): bool
    {
        $deletedId = $this->service(LookupService::class)->getLookupIdByValue('actionTriggerTypes', LookupService::ACTION_TRIGGER_TYPES_DELETED);
        $current = $this->db->fetchOne('SELECT id_action_trigger_types FROM data_rows WHERE id = :id', ['id' => $recordId]);

        return self::coerceInt($current) === $deletedId;
    }
}
