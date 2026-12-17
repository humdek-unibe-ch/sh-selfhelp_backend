<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Plugin;

use App\Entity\DataTable;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Exception\NameTakenException;
use App\Plugin\Data\PluginDataTableInterface;
use App\Plugin\Data\PluginRecordFilesInterface;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Users\PluginRecordWriterInterface;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataService;
use App\Service\CMS\FormFileUploadService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\Plugin\QaUsersPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The plugin API doors for a plugin's own data (C20 extended, C31, C32): a visitor's record without an owner,
 * taking it over after signing in, deleting a record, the plugin's tables, and the files of their records. A
 * survey plugin is the first user; nothing here is survey-specific. The QA users plugin
 * ({@see QaUsersPluginFixture}) owns the tables `qa_users_*`.
 */
#[PhpUnitGroup('security')]
final class PluginDataDoorsTest extends QaKernelTestCase
{
    private const PLUGIN = QaUsersPluginFixture::PLUGIN_ID;
    private const TABLE = 'qa_users_answers';
    private const DISPLAY_NAME = 'QA answers';

    private PluginRecordWriterInterface $writer;
    private PluginDataTableInterface $tables;
    private PluginRecordFilesInterface $files;
    private PluginCacheInvalidator $invalidator;
    private bool $itemsInstalled = false;
    /** @var list<string> files stored by a test, removed in tearDown */
    private array $storedFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->service(PluginRecordWriterInterface::class);
        $this->tables = $this->service(PluginDataTableInterface::class);
        $this->files = $this->service(PluginRecordFilesInterface::class);
        $this->invalidator = $this->service(PluginCacheInvalidator::class);
        QaUsersPluginFixture::install($this->em, $this->invalidator);
        $this->signInAs(null);
    }

    protected function tearDown(): void
    {
        $uploads = $this->service(FormFileUploadService::class);
        foreach ($this->storedFiles as $key) {
            $path = $uploads->resolveKey($key);
            if ($path !== null && is_file($path)) {
                unlink($path);
            }
        }
        $this->signInAs(null);
        QaUsersPluginFixture::forget($this->invalidator);
        if ($this->itemsInstalled) {
            QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $this->invalidator);
        }
        parent::tearDown();
    }

    // == records without an owner ===========================================================

    public function testAVisitorsRecordHasNoOwnerAndCanBeChangedAgain(): void
    {
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'first'], columnLabels: ['answer' => 'The answer']);

        self::assertNull($this->row($recordId)['id_users'], 'a visitor owns nothing');
        self::assertSame('The answer', $this->columnLabel('answer'), 'the label is the column\'s display name');

        $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'second'], recordId: $recordId);
        self::assertSame('second', $this->cell($recordId, 'answer'));
        self::assertNull($this->row($recordId)['id_users']);
    }

    public function testARecordWithoutOwnerIsRefusedWhileSomebodyIsSignedIn(): void
    {
        $this->signInAs($this->createUser('qa.p31.signed@tpfwb.test'));

        $this->expectException(\InvalidArgumentException::class);
        $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'not a visitor']);
    }

    public function testAVisitorWriteCannotChangeAUsersRecord(): void
    {
        $owner = $this->createUser('qa.p31.owner@tpfwb.test');
        $this->signInAs($owner);
        $recordId = $this->writer->saveFor(self::PLUGIN, $owner, $owner, self::TABLE, ['answer' => 'mine']);
        $this->signInAs(null);

        try {
            $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'taken'], recordId: $recordId);
            self::fail('A visitor write must not reach a record that has an owner.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_NOT_FOUND, $e->getCode());
        }
        self::assertSame('mine', $this->cell($recordId, 'answer'));
    }

    public function testAVisitorWhoSignsInTakesTheirRecordOver(): void
    {
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'as a visitor']);
        $user = $this->createUser('qa.p31.takeover@tpfwb.test');
        $this->signInAs($user);

        $this->writer->saveFor(self::PLUGIN, $user, $user, self::TABLE, ['answer' => 'signed in now'], recordId: $recordId);

        self::assertSame($user, $this->row($recordId)['id_users'], 'the record is now the user\'s');
        self::assertSame('signed in now', $this->cell($recordId, 'answer'));
    }

    public function testOnlyTheUserItWillBelongToTakesAVisitorsRecordOver(): void
    {
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'as a visitor']);
        $user = $this->createUser('qa.p31.someone@tpfwb.test');
        $this->signInAs($user);

        $this->expectException(ServiceException::class);
        try {
            // The system writes for the user: no person takes the record, so it stays the visitor's.
            $this->writer->saveFor(self::PLUGIN, $user, PluginRecordWriterInterface::SYSTEM_ACTOR, self::TABLE, ['answer' => 'x'], recordId: $recordId);
        } finally {
            self::assertNull($this->row($recordId)['id_users']);
        }
    }

    public function testADeletedRecordIsHiddenButKept(): void
    {
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'to delete']);

        $this->writer->deleteRecord(self::PLUGIN, PluginRecordWriterInterface::SYSTEM_ACTOR, self::TABLE, $recordId);

        $tableId = (int) $this->tables->findId(self::PLUGIN, self::TABLE);
        self::assertNull($this->service(DataService::class)->findRecordInTable($tableId, $recordId), 'gone from the lists');
        self::assertNotNull($this->service(DataService::class)->findRecordInTable($tableId, $recordId, true), 'kept with its history');
    }

    public function testASignedInUserDeletesAsThemselvesButNotAsSomebodyElse(): void
    {
        $owner = $this->createUser('qa.p31.deleter@tpfwb.test');
        $other = $this->createUser('qa.p31.bystander@tpfwb.test');
        $this->signInAs($owner);
        $recordId = $this->writer->saveFor(self::PLUGIN, $owner, $owner, self::TABLE, ['answer' => 'mine']);
        $tableId = (int) $this->tables->findId(self::PLUGIN, self::TABLE);

        try {
            $this->writer->deleteRecord(self::PLUGIN, $other, self::TABLE, $recordId);
            self::fail('A person named as actor must be the one who is signed in.');
        } catch (\InvalidArgumentException) {
            self::assertNotNull($this->service(DataService::class)->findRecordInTable($tableId, $recordId), 'the refused delete left the record');
        }

        $this->writer->deleteRecord(self::PLUGIN, $owner, self::TABLE, $recordId);
        self::assertNull($this->service(DataService::class)->findRecordInTable($tableId, $recordId), 'the signed-in actor deleted it');
    }

    public function testDeletingARecordThatIsNotThereIsNotFound(): void
    {
        $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);

        try {
            $this->writer->deleteRecord(self::PLUGIN, PluginRecordWriterInterface::SYSTEM_ACTOR, self::TABLE, 999999);
            self::fail('A record the table does not have cannot be deleted.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_NOT_FOUND, $e->getCode());
        }

        try {
            $this->writer->deleteRecord(self::PLUGIN, PluginRecordWriterInterface::SYSTEM_ACTOR, 'qa_users_missing', 1);
            self::fail('A table that does not exist has no record to delete.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_NOT_FOUND, $e->getCode());
        }
    }

    public function testAnotherPluginsTableIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writer->saveWithoutOwner(self::PLUGIN, 'qa_other_answers', ['answer' => 'x']);
    }

    // == tables =============================================================================

    public function testATableIsCreatedTaggedAndItsColumnsAreListed(): void
    {
        self::assertNull($this->tables->findId(self::PLUGIN, self::TABLE));
        self::assertSame([], $this->tables->columnNames(self::PLUGIN, self::TABLE));

        $tableId = $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'a', 'photo' => '']);

        $table = $this->em->find(DataTable::class, $tableId);
        self::assertInstanceOf(DataTable::class, $table);
        self::assertSame(self::DISPLAY_NAME, $table->getDisplayName());
        self::assertSame(self::PLUGIN, $table->getPlugin()?->getPluginId(), 'purge finds it');
        self::assertSame($tableId, $this->tables->ensure(self::PLUGIN, self::TABLE, 'Another name'), 'an existing table is kept');
        self::assertSame(['answer', 'photo'], $this->tables->columnNames(self::PLUGIN, self::TABLE));
        self::assertGreaterThan(0, $recordId);
    }

    public function testTheEditorsOfAnItemGetItsNewTable(): void
    {
        $this->itemsInstalled = true;
        QaItemPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $this->invalidator);
        $access = new RoleDataAccessFactory($this->em, $this->service(LookupService::class), $this->service(DataAccessSecurityService::class));
        $editors = $access->createRole('qa_p31_item_editors');
        $access->grantResourceAccess($editors, QaItemPluginFixture::TYPE_CODE, 7, DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $readers = $access->createRole('qa_p31_item_readers');
        $access->grantResourceAccess($readers, QaItemPluginFixture::TYPE_CODE, 7, DataAccessSecurityService::PERMISSION_READ);
        $member = $this->createUser('qa.p31.editor@tpfwb.test', $editors);
        $reader = $this->createUser('qa.p31.reader@tpfwb.test', $readers);

        $tableId = $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME, QaItemPluginFixture::TYPE_CODE, 7);

        $security = $this->service(DataAccessSecurityService::class);
        self::assertTrue($security->hasPermission($member, LookupService::RESOURCE_TYPES_DATA_TABLE, $tableId, DataAccessSecurityService::PERMISSION_DELETE), 'an editor of the item gets full rights');
        self::assertFalse($security->hasPermission($reader, LookupService::RESOURCE_TYPES_DATA_TABLE, $tableId, DataAccessSecurityService::PERMISSION_READ), 'a reader of the item gets nothing');
        self::assertSame(['can_view' => true, 'can_update' => true, 'can_delete' => true], $this->tables->rightsOn(self::PLUGIN, self::TABLE, $member));
        self::assertSame(['can_view' => false, 'can_update' => false, 'can_delete' => false], $this->tables->rightsOn(self::PLUGIN, self::TABLE, $reader));
        self::assertSame(['can_view' => false, 'can_update' => false, 'can_delete' => false], $this->tables->rightsOn(self::PLUGIN, 'qa_users_missing', $member), 'no rights on a table that does not exist');
    }

    public function testTheRightsOnATableFollowEachGrantBit(): void
    {
        $tableId = $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);
        $access = new RoleDataAccessFactory($this->em, $this->service(LookupService::class), $this->service(DataAccessSecurityService::class));
        $role = $access->createRole('qa_p31_table_view_update');
        $access->grantResourceAccess($role, LookupService::RESOURCE_TYPES_DATA_TABLE, $tableId, DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $user = $this->createUser('qa.p31.partial@tpfwb.test', $role);

        self::assertSame(
            ['can_view' => true, 'can_update' => true, 'can_delete' => false],
            $this->tables->rightsOn(self::PLUGIN, self::TABLE, $user),
            'view and update without delete: each bit is answered on its own',
        );
        self::assertSame(
            ['can_view' => false, 'can_update' => false, 'can_delete' => false],
            $this->tables->rightsOn(self::PLUGIN, self::TABLE, 0),
            'a visitor holds nothing',
        );
    }

    public function testADeletedTableIsMarkedDeletedAndKeepsItsRecords(): void
    {
        $tableId = $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'a']);

        $this->tables->delete(self::PLUGIN, self::TABLE);

        self::assertNull($this->tables->findId(self::PLUGIN, self::TABLE), 'the plugin no longer finds it');
        $db = $this->em->getConnection();
        self::assertNotNull($db->fetchOne('SELECT deleted_at FROM data_tables WHERE id = :id', ['id' => $tableId]), 'it is marked deleted');
        self::assertSame(1, self::coerceInt($db->fetchOne('SELECT COUNT(*) FROM data_rows WHERE id = :id', ['id' => $recordId])), 'its record stays');
        $this->tables->delete(self::PLUGIN, self::TABLE);
    }

    public function testADeletedTableComesBackWithItsRecords(): void
    {
        $tableId = $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'a']);
        $this->tables->delete(self::PLUGIN, self::TABLE);

        $this->tables->restore(self::PLUGIN, $tableId);

        self::assertSame($tableId, $this->tables->findId(self::PLUGIN, self::TABLE));
        self::assertSame($recordId, $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'b'], recordId: $recordId), 'its record can be changed again');
        $this->tables->restore(self::PLUGIN, $tableId);
        $this->tables->restore(self::PLUGIN, 999999999);
        self::assertSame($tableId, $this->tables->findId(self::PLUGIN, self::TABLE), 'a live or unknown table is left alone');
    }

    public function testADeletedTableIsNotRestoredOverALiveOneOfItsName(): void
    {
        $tableId = $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);
        $this->tables->delete(self::PLUGIN, self::TABLE);
        $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);

        $this->expectException(NameTakenException::class);
        $this->tables->restore(self::PLUGIN, $tableId);
    }

    public function testAnotherPluginsTableIsNotRestored(): void
    {
        $core = new DataTable(new \DateTimeImmutable('now'));
        $core->setName('qa_core_answers');
        $this->em->persist($core);
        $this->em->flush();

        $this->expectException(\InvalidArgumentException::class);
        $this->tables->restore(self::PLUGIN, (int) $core->getId());
    }

    public function testTheReservedColumnKeysAreTheDataStores(): void
    {
        self::assertTrue($this->tables->isReservedColumnKey('id_users'));
        self::assertTrue($this->tables->isReservedColumnKey('__editor'));
        self::assertFalse($this->tables->isReservedColumnKey('favourite_colour'));
    }

    public function testATableDoorRefusesAnotherPluginsTable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tables->delete(self::PLUGIN, 'core_answers');
    }

    // == files ==============================================================================

    public function testAFileIsStoredForARecordAndServedSandboxed(): void
    {
        $recordId = $this->writer->saveWithoutOwner(self::PLUGIN, self::TABLE, ['answer' => 'with a file']);

        $key = $this->files->store(self::PLUGIN, self::TABLE, $recordId, 'photo', $this->upload('qa-note.txt', 'hello'));
        $this->storedFiles[] = $key;

        self::assertTrue($this->files->isFileKey($key));
        self::assertSame([$key], $this->files->keysIn(json_encode(['key' => $key, 'name' => 'x']) ?: null));
        self::assertSame('qa-note.txt', $this->files->nameOf($key));
        self::assertTrue($this->files->belongsToRecord(self::PLUGIN, self::TABLE, $recordId, $key));
        self::assertFalse($this->files->belongsToRecord(self::PLUGIN, self::TABLE, $recordId + 1, $key), 'not another record\'s');
        self::assertStringContainsString('/guest/', $key, 'a record without an owner keeps its files with the visitors\' files');

        $response = $this->files->download(self::PLUGIN, $key);
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testAFileIsRefusedForARecordThatDoesNotExist(): void
    {
        $this->tables->ensure(self::PLUGIN, self::TABLE, self::DISPLAY_NAME);

        $this->expectException(ServiceException::class);
        $this->files->store(self::PLUGIN, self::TABLE, 999999, 'photo', $this->upload('qa-note.txt', 'hello'));
    }

    public function testAFileOfAnotherTableIsNotServed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->files->download(self::PLUGIN, FormFileUploadService::UPLOAD_DIR . 'guest/table_1/record_1/field_x/1_abcdef12_x.txt');
    }

    // == helpers ============================================================================

    private function upload(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_p31_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }

    private function createUser(string $email, ?\App\Entity\Role $role = null): int
    {
        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));

        return (int) $users->createUser($email, 'QA P31', roles: $role !== null ? [$role] : [])->getId();
    }

    private function signInAs(?int $userId): void
    {
        $tokens = $this->service(TokenStorageInterface::class);
        if ($userId === null) {
            $tokens->setToken(null);
        } else {
            $user = $this->em->getRepository(User::class)->find($userId);
            self::assertInstanceOf(User::class, $user);
            $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        $this->service(UserContextService::class)->reset();
    }

    /** @return array{id_users: int|null} */
    private function row(int $recordId): array
    {
        $owner = $this->em->getConnection()->fetchOne('SELECT id_users FROM data_rows WHERE id = :id', ['id' => $recordId]);

        return ['id_users' => is_int($owner) || (is_string($owner) && ctype_digit($owner)) ? (int) $owner : null];
    }

    private function cell(int $recordId, string $fieldKey): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT c.value FROM data_cells c JOIN data_cols k ON k.id = c.id_data_cols WHERE c.id_data_rows = :row AND k.field_key = :key',
            ['row' => $recordId, 'key' => $fieldKey],
        );

        return is_string($value) ? $value : null;
    }

    private function columnLabel(string $fieldKey): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT k.display_name FROM data_cols k JOIN data_tables t ON t.id = k.id_data_tables WHERE t.name = :table AND k.field_key = :key',
            ['table' => self::TABLE, 'key' => $fieldKey],
        );

        return is_string($value) ? $value : null;
    }
}
