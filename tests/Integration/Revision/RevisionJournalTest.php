<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Revision;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Core\LookupService;
use App\Service\Revision\ActorKind;
use App\Service\Revision\RevisionDraft;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionKindAdapter;
use App\Service\Revision\RevisionPart;
use App\Service\Revision\RevisionTrace;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\Group;

/**
 * The revision journal on its own (contract C2), without any real kind of item: a made-up kind `qa_item` with its
 * own adapter proves what the journal promises to every kind that uses it.
 *
 *  - a header says who, what, through which door, with which software and for which content;
 *  - values are stored once per scope (an item), found by digest and confirmed by bytes, never shared between items;
 *  - a checkpoint lists the whole state every 20 versions and a past state is rebuilt from the nearest checkpoint;
 *  - erasing a scope removes that item's history and the files it named, and nothing of any other item;
 *  - a version of an item exists once, and no foreign key ties a header to the item it describes.
 */
#[Group('revision-journal')]
final class RevisionJournalTest extends QaKernelTestCase
{
    private const KIND = 'qa_item';

    /** Where the stored files of the made-up kind live; public because the adapter below is a class of its own. */
    public const FILE_DIRECTORY = 'uploads/qa-items/';

    private RevisionJournal $journal;
    private RevisionKindAdapter $adapter;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journal = $this->service(RevisionJournal::class);
        $this->db = $this->em->getConnection();
        // The journal refuses a kind that is no `revisionKinds` lookup (D263); the made-up kind gets its row here.
        $this->db->insert('lookups', [
            'type_code' => LookupCodeSql::REVISION_KINDS,
            'lookup_code' => self::KIND,
            'lookup_value' => 'QA item',
            'lookup_description' => 'Made-up kind of the journal test',
        ]);
        $this->adapter = new class implements RevisionKindAdapter {
            public function kind(): string
            {
                return 'qa_item';
            }

            public function scopeKey(int $itemId): string
            {
                return 'qa_item:' . $itemId;
            }

            public function liveState(int $itemId): array
            {
                return [];
            }

            public function fileMarker(): string
            {
                return '%' . RevisionJournalTest::FILE_DIRECTORY . '%';
            }

            public function fileKeysIn(string $content): array
            {
                preg_match_all('#' . preg_quote(RevisionJournalTest::FILE_DIRECTORY, '#') . '[A-Za-z0-9._-]+#', $content, $matches);

                return array_values(array_unique($matches[0]));
            }
        };
    }

    // -- the header --------------------------------------------------------------------------------

    public function testAHeaderSaysWhoWhatThroughWhichDoorWithWhichSoftwareAndForWhichContent(): void
    {
        $actor = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $trace = new RevisionTrace(ActorKind::User, $actor, null, null, 'core@qa-journal');

        $this->write(9001, 1, [], ['title' => 'Alpha'], $trace, LookupService::DATA_REVISION_OPERATIONS_CREATE, [
            'contentRef' => 'page:7@v2',
            'pageRef' => 'page:7@v2',
            'membershipRef' => 'qa-membership-3',
            'randomSeed' => 'qa-seed-1',
            'ownerUserId' => $actor,
        ]);

        $row = $this->db->fetchAssociative(
            'SELECT r.*, op.lookup_code AS operation, src.lookup_code AS source FROM revisions r'
            . ' JOIN lookups op ON op.id = r.id_operations JOIN lookups src ON src.id = r.id_sources'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = 9001 AND r.version = 1',
            ['kind' => self::KIND],
        );
        self::assertIsArray($row);
        self::assertSame('qa_item:9001', $row['scope_key']);
        self::assertSame('create', $row['operation']);
        self::assertSame('system', $row['source']);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame('core@qa-journal', $row['writer']);
        self::assertSame($actor, $this->asInt($row['id_users']));
        self::assertSame($actor, $this->asInt($row['id_owner_users']));
        self::assertNull($row['id_impersonating_users']);
        self::assertNull($row['id_scheduled_jobs']);
        self::assertSame('page:7@v2', $row['content_ref']);
        self::assertSame('page:7@v2', $row['page_ref']);
        self::assertSame('qa-membership-3', $row['membership_ref']);
        self::assertSame('qa-seed-1', $row['random_seed']);
        self::assertSame(0, $this->asInt($row['is_checkpoint']));

        $header = $this->journal->header(self::KIND, 9001, 1);
        self::assertSame('user', $header['actor_kind']);
        self::assertSame($actor, $this->asArray($header['actor'])['id']);
        self::assertNull($header['impersonated_by']);
        self::assertNull($header['job_id']);
        self::assertSame('page:7@v2', $header['content_ref']);
        self::assertSame('page:7@v2', $header['page_ref']);
        self::assertSame(1, $header['changed_fields']);
        self::assertSame('page:7@v2', $this->journal->contentRefOf(self::KIND, 9001, 1));
        self::assertSame('page:7@v2', $this->journal->pageRefOf(self::KIND, 9001, 1));
        self::assertNull($this->journal->contentRefOf(self::KIND, 9001, 2), 'A version that does not exist names no reference.');
    }

    public function testTheHistoryIsNewestFirstAndAReaderOfSomePartsSeesOnlyWhatTouchedThem(): void
    {
        $item = 9002;
        $this->write($item, 1, [], ['a' => 'a1', 'b' => 'b1'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
        $this->write($item, 2, ['a' => 'a1', 'b' => 'b1'], ['a' => 'a2', 'b' => 'b1']);
        $this->write($item, 3, ['a' => 'a2', 'b' => 'b1'], ['a' => 'a2', 'b' => 'b2']);
        $this->write($item, 4, ['a' => 'a2', 'b' => 'b2'], ['a' => 'a2', 'b' => 'b2'], null, LookupService::DATA_REVISION_OPERATIONS_DELETE);

        $everything = $this->journal->history(self::KIND, $item);
        self::assertSame([4, 3, 2, 1], array_column($everything['items'], 'version'), 'Newest first.');
        self::assertSame(4, $everything['total']);
        self::assertSame([0, 1, 1, 2], array_column($everything['items'], 'changed_fields'));

        // A reader who may see only part `a`: the update of `b` alone is left out (it would show that a hidden part changed).
        $onlyA = $this->journal->history(self::KIND, $item, 1, 20, ['a']);
        self::assertSame([4, 2, 1], array_column($onlyA['items'], 'version'), 'Create and delete describe the item and stay; the update of `b` goes.');
        self::assertSame(3, $onlyA['total']);
        self::assertSame([0, 1, 1], array_column($onlyA['items'], 'changed_fields'), 'Only the visible parts are counted.');

        // A reader of nothing still sees what describes the item itself.
        $none = $this->journal->history(self::KIND, $item, 1, 20, []);
        self::assertSame([4, 1], array_column($none['items'], 'version'));

        // Paging.
        $page = $this->journal->history(self::KIND, $item, 2, 3);
        self::assertSame([1], array_column($page['items'], 'version'));
        self::assertSame(4, $page['total']);
        self::assertSame(4, $this->journal->currentVersion(self::KIND, $item));
        self::assertSame(0, $this->journal->currentVersion(self::KIND, 987654));
        self::assertTrue($this->journal->hasRevisions(self::KIND, $item));
        self::assertFalse($this->journal->hasRevisions(self::KIND, 987654));
    }

    // -- values --------------------------------------------------------------------------------------

    public function testValuesAreStoredOncePerItemAndNeverSharedBetweenItems(): void
    {
        $first = 9010;
        $second = 9011;
        $this->write($first, 1, [], ['title' => 'A', 'body' => 'Shared text'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
        $this->write($first, 2, ['title' => 'A', 'body' => 'Shared text'], ['title' => 'B', 'body' => 'Shared text']);
        $this->write($first, 3, ['title' => 'B', 'body' => 'Shared text'], ['title' => 'A', 'body' => 'Shared text']);

        // A, B and the body: the unchanged body is not stored again, the revert to A reuses the stored A.
        self::assertSame(3, $this->valueCount($first));
        self::assertSame(1, $this->valueCount($first, 'A'));
        // Version 2 changed the title only: one change, and the body is not part of it.
        self::assertCount(1, $this->journal->changes(self::KIND, $first, 2));
        self::assertSame('title', $this->journal->changes(self::KIND, $first, 2)[0]->path);

        // The same text in another item is that item's own value: erasing one item must never touch the other.
        $this->write($second, 1, [], ['title' => 'A'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
        self::assertSame(1, $this->valueCount($second, 'A'));
        self::assertSame(2, $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM revision_values WHERE content_hash = :hash AND scope_key IN (:one, :two)',
            ['hash' => hash('sha256', 'A'), 'one' => 'qa_item:' . $first, 'two' => 'qa_item:' . $second],
        )), 'One stored value per item.');
    }

    public function testAnEmptyChangeIsAHeaderOnly(): void
    {
        $this->write(9012, 1, [], ['title' => 'Same'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);

        // The delete of an item that holds nothing new still is a version.
        $this->write(9012, 2, ['title' => 'Same'], ['title' => 'Same'], null, LookupService::DATA_REVISION_OPERATIONS_DELETE);

        self::assertSame([], $this->journal->changes(self::KIND, 9012, 2));
        self::assertSame('Same', $this->journal->stateAt(self::KIND, 9012, 2)['title|0']->value);
    }

    // -- checkpoints -----------------------------------------------------------------------------------

    public function testACheckpointListsTheWholeStateEveryTwentyVersionsAndAPastStateIsRebuiltFromIt(): void
    {
        $item = 9020;
        $previous = [];
        for ($version = 1; $version <= 45; ++$version) {
            $state = ['counter' => (string) $version, 'static' => 'same'];
            $this->write($item, $version, $previous, $state, null, $version === 1 ? LookupService::DATA_REVISION_OPERATIONS_CREATE : LookupService::DATA_REVISION_OPERATIONS_UPDATE);
            $previous = $state;
        }

        $checkpoints = [];
        foreach ($this->db->fetchFirstColumn(
            'SELECT version FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND is_checkpoint = 1 ORDER BY version',
            ['kind' => self::KIND, 'item' => $item],
        ) as $version) {
            $checkpoints[] = $this->asInt($version);
        }
        self::assertSame(
            [20, 40],
            $checkpoints,
            'A checkpoint at every 20th version.',
        );
        foreach ([20, 40] as $version) {
            self::assertSame(2, $this->asInt($this->db->fetchOne(
                'SELECT COUNT(*) FROM revision_changes ch JOIN revisions r ON r.id = ch.id_revisions'
                . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item AND r.version = :version AND ch.is_snapshot = 1',
                ['kind' => self::KIND, 'item' => $item, 'version' => $version],
            )), "The checkpoint at version $version lists both parts.");
        }
        // The checkpoint costs references, not copies: the values were stored once each, whatever the checkpoints say.
        self::assertSame(46, $this->valueCount($item), '45 counters and the one static text.');

        // Cut the history before the checkpoint at version 20: a state after it must not need any of it.
        $this->db->executeStatement(
            'DELETE ch FROM revision_changes ch JOIN revisions r ON r.id = ch.id_revisions'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item AND r.version BETWEEN 2 AND 19',
            ['kind' => self::KIND, 'item' => $item],
        );

        $state = $this->journal->stateAt(self::KIND, $item, 37);
        self::assertSame('37', $state['counter|0']->value);
        self::assertSame('same', $state['static|0']->value);
        self::assertSame('20', $this->journal->stateAt(self::KIND, $item, 20)['counter|0']->value);
        self::assertSame('45', $this->journal->stateAt(self::KIND, $item, 45)['counter|0']->value);

        $diff = $this->journal->compare(self::KIND, $item, 22, 38);
        self::assertCount(1, $diff, 'The static part did not change between the two.');
        self::assertNotNull($diff[0]['before']);
        self::assertNotNull($diff[0]['after']);
        self::assertSame(['22', '38'], [$diff[0]['before']->value, $diff[0]['after']->value]);

        $this->expectException(ServiceException::class);
        $this->journal->stateAt(self::KIND, $item, 99);
    }

    public function testAnItemWhoseHistoryBeginsLateStartsFromABaselineThatIsAWholeState(): void
    {
        $item = 9021;
        $draft = $this->draft($item, 7, LookupService::DATA_REVISION_OPERATIONS_BASELINE);

        $this->db->beginTransaction();
        try {
            $this->journal->appendSnapshot($draft, $this->parts(['a' => 'one', 'b' => 'two']));
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        self::assertSame(1, $this->asInt($this->db->fetchOne(
            'SELECT is_checkpoint FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND version = 7',
            ['kind' => self::KIND, 'item' => $item],
        )), 'A baseline is stored whole.');
        $state = $this->journal->stateAt(self::KIND, $item, 7);
        self::assertSame(['one', 'two'], [$state['a|0']->value, $state['b|0']->value]);
        self::assertSame([], $this->journal->changes(self::KIND, $item, 7), 'A baseline changes nothing: it is where history starts.');
    }

    public function testACheckpointVersionNeedsTheWholeState(): void
    {
        $this->expectException(\LogicException::class);

        $this->journal->append($this->draft(9022, 20, LookupService::DATA_REVISION_OPERATIONS_UPDATE), []);
    }

    // -- erasure ----------------------------------------------------------------------------------------

    public function testErasingAScopeRemovesThatItemsHistoryAndNamesItsFilesAndTouchesNothingElse(): void
    {
        $erased = 9030;
        $kept = 9031;
        $fileA = self::FILE_DIRECTORY . 'a.txt';
        $fileB = self::FILE_DIRECTORY . 'b.txt';

        $this->write($erased, 1, [], ['note' => 'v1 ' . $fileA], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
        $this->write($erased, 2, ['note' => 'v1 ' . $fileA], ['note' => 'v2 ' . $fileB, 'other' => 'plain']);
        $this->write($kept, 1, [], ['note' => 'kept ' . self::FILE_DIRECTORY . 'c.txt'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);

        $revisionsBefore = $this->revisionCount($kept);
        $valuesBefore = $this->valueCount($kept);

        $this->db->beginTransaction();
        $result = $this->journal->eraseScope('qa_item:' . $erased, $this->adapter);
        $this->db->commit();

        self::assertSame(2, $result->revisions);
        self::assertGreaterThan(0, $result->changes);
        self::assertSame(3, $result->values, 'The two notes and the plain one.');
        $keys = $result->fileKeys;
        sort($keys);
        self::assertSame([$fileA, $fileB], $keys, 'The files the erased values named, for the caller to delete after its commit.');

        self::assertSame(0, $this->revisionCount($erased));
        self::assertSame(0, $this->valueCount($erased));
        self::assertSame(0, $this->changeCount($erased));
        self::assertFalse($this->journal->hasRevisions(self::KIND, $erased));

        self::assertSame($revisionsBefore, $this->revisionCount($kept), 'Another item keeps its revisions.');
        self::assertSame($valuesBefore, $this->valueCount($kept), 'Another item keeps its values.');
        self::assertStringContainsString('c.txt', $this->journal->stateAt(self::KIND, $kept, 1)['note|0']->value);

        $nothing = $this->journal->eraseScope('qa_item:999999', $this->adapter);
        self::assertSame([0, 0, 0, []], [$nothing->revisions, $nothing->changes, $nothing->values, $nothing->fileKeys]);
    }

    public function testErasingManyItemsAtOnceLeavesTheOthersWhole(): void
    {
        $this->write(9040, 1, [], ['secret' => 'S1', 'plain' => 'P1'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
        $this->write(9040, 2, ['secret' => 'S1', 'plain' => 'P1'], ['secret' => 'S2', 'plain' => 'P1']);
        $this->write(9041, 1, [], ['secret' => 'S1', 'plain' => 'P1'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
        $this->write(9042, 1, [], ['secret' => 'S9'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);

        // Whole items at once: every revision, change and value of the selected items.
        $this->db->beginTransaction();
        $whole = $this->journal->eraseItemScopes($this->adapter, 'SELECT :first UNION SELECT :second', ['first' => 9040, 'second' => 9041]);
        $this->db->commit();

        self::assertSame(3, $whole->revisions);
        self::assertSame(0, $this->revisionCount(9040) + $this->revisionCount(9041));
        self::assertSame(0, $this->valueCount(9040) + $this->valueCount(9041));
        self::assertSame(1, $this->revisionCount(9042));
        self::assertSame(1, $this->valueCount(9042));
        self::assertSame('S9', $this->journal->stateAt(self::KIND, 9042, 1)['secret|0']->value, 'An item that was not selected keeps all of it.');
    }

    public function testErasingAPersonKeepsTheRevisionsAndOnlyClearsTheNames(): void
    {
        $actor = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $admin = $this->userId(QaBaselineFixture::QA_ADMIN_EMAIL);
        $trace = new RevisionTrace(ActorKind::User, $actor, $admin, null, 'core@qa-journal');
        $this->write(9050, 1, [], ['a' => '1'], $trace, LookupService::DATA_REVISION_OPERATIONS_CREATE, ['ownerUserId' => $actor]);

        $this->db->beginTransaction();
        $detachedAdmin = $this->journal->detachUser($admin);
        $this->db->commit();

        self::assertGreaterThanOrEqual(1, $detachedAdmin);
        $row = $this->db->fetchAssociative(
            'SELECT id_users, id_impersonating_users, id_owner_users FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = 9050',
            ['kind' => self::KIND],
        );
        self::assertIsArray($row);
        self::assertNull($row['id_impersonating_users'], 'The administrator is no longer named.');
        self::assertSame($actor, $this->asInt($row['id_users']), 'Everyone else stays.');
        self::assertSame(1, $this->revisionCount(9050), 'The revision itself stays.');
    }

    // -- the shape of the tables --------------------------------------------------------------------------

    public function testAVersionOfAnItemExistsOnceAndAHeaderIsTiedToNoItem(): void
    {
        $this->write(9060, 1, [], ['a' => '1'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);

        try {
            $this->write(9060, 1, [], ['a' => '1'], null, LookupService::DATA_REVISION_OPERATIONS_CREATE);
            self::fail('Two writers must never both create version 1 of the same item.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(1, $this->revisionCount(9060));
        }

        // The item column and the scope carry no foreign key: erasing an item is an explicit act of the journal, never a cascade.
        $referenced = $this->db->fetchFirstColumn(
            'SELECT REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'revisions' AND REFERENCED_TABLE_NAME IS NOT NULL"
            . " AND COLUMN_NAME IN ('kind', 'item_id', 'scope_key')",
        );
        self::assertSame([], $referenced);

        // The headers point at people, lookups, the audit event and the job: each of them SET NULL, so removing any of them keeps the history.
        $rules = $this->db->fetchAllKeyValue(
            'SELECT COLUMN_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS rc'
            . ' JOIN information_schema.KEY_COLUMN_USAGE k ON k.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND k.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA'
            . " WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'revisions' AND rc.TABLE_NAME = 'revisions'",
        );
        foreach (['id_users', 'id_impersonating_users', 'id_owner_users', 'id_transactions', 'id_scheduled_jobs'] as $column) {
            self::assertSame('SET NULL', $rules[$column] ?? null, "Deleting what $column names must not delete history.");
        }
        foreach (['id_sources', 'id_operations'] as $column) {
            self::assertContains($rules[$column] ?? null, ['RESTRICT', 'NO ACTION'], "A lookup entry in use ($column) cannot be removed from under the history.");
        }
    }

    // -- helpers ----------------------------------------------------------------------------------------

    /**
     * Write the next revision of an item the way a kind's writer does: the change is the difference of the two states.
     *
     * @param array<string, string> $before path => value before
     * @param array<string, string> $after path => value after
     * @param array{contentRef?: string, pageRef?: string, membershipRef?: string, randomSeed?: string, ownerUserId?: int} $extra
     */
    private function write(
        int $itemId,
        int $version,
        array $before,
        array $after,
        ?RevisionTrace $trace = null,
        string $operation = LookupService::DATA_REVISION_OPERATIONS_UPDATE,
        array $extra = [],
    ): int {
        $draft = $this->draft($itemId, $version, $operation, $trace, $extra);
        $stateAfter = $this->parts($after);
        $changes = RevisionJournal::diff($this->parts($before), $stateAfter);

        $this->db->beginTransaction();
        try {
            $id = $this->journal->append($draft, $changes, $stateAfter);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $id;
    }

    /**
     * @param array{contentRef?: string, pageRef?: string, membershipRef?: string, randomSeed?: string, ownerUserId?: int} $extra
     */
    private function draft(int $itemId, int $version, string $operation, ?RevisionTrace $trace = null, array $extra = []): RevisionDraft
    {
        return new RevisionDraft(
            self::KIND,
            $itemId,
            $this->adapter->scopeKey($itemId),
            $version,
            $operation,
            LookupService::DATA_REVISION_SOURCES_SYSTEM,
            $trace ?? new RevisionTrace(ActorKind::System, null, null, null, 'core@qa-journal'),
            $extra['ownerUserId'] ?? null,
            null,
            null,
            $extra['contentRef'] ?? null,
            $extra['pageRef'] ?? null,
            $extra['membershipRef'] ?? null,
            $extra['randomSeed'] ?? null,
        );
    }

    /**
     * @param array<string, string> $values
     * @return array<string, RevisionPart>
     */
    private function parts(array $values): array
    {
        $parts = [];
        foreach ($values as $path => $value) {
            $part = new RevisionPart((string) $path, (string) $path, null, $value);
            $parts[$part->identity()] = $part;
        }

        return $parts;
    }

    private function userId(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    private function revisionCount(int $itemId): int
    {
        return $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item',
            ['kind' => self::KIND, 'item' => $itemId],
        ));
    }

    private function changeCount(int $itemId): int
    {
        return $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM revision_changes ch JOIN revisions r ON r.id = ch.id_revisions WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item',
            ['kind' => self::KIND, 'item' => $itemId],
        ));
    }

    private function valueCount(int $itemId, ?string $content = null): int
    {
        $sql = 'SELECT COUNT(*) FROM revision_values WHERE scope_key = :scope';
        $params = ['scope' => $this->adapter->scopeKey($itemId)];
        if ($content !== null) {
            $sql .= ' AND content_hash = :hash AND BINARY content = BINARY :content';
            $params['hash'] = hash('sha256', $content);
            $params['content'] = $content;
        }

        return $this->asInt($this->db->fetchOne($sql, $params));
    }
}
