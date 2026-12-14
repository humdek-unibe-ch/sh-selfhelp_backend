<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Plugin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Plugin\Plugin;
use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Revision\PluginRevisionJournalInterface;
use App\Repository\LookupCodeSql;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * C8, the plugin API of the one revision journal: `PluginRevisionJournalInterface` records every version of a
 * plugin's items under the kind `res:<type>` and reads them back; the host fills the door, the writer and the actor.
 *
 * The QA items plugin registers the type `qa_item`. Everything runs inside the test's rolled back transaction.
 */
#[PhpUnitGroup('revision-journal')]
final class PluginRevisionJournalTest extends QaKernelTestCase
{
    private const TYPE = QaItemPluginFixture::TYPE_CODE;
    private const ITEM = 5;

    private PluginRevisionJournalInterface $journal;
    private Connection $db;
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $journal = self::getContainer()->get('test.plugin_revision_journal');
        self::assertInstanceOf(PluginRevisionJournalInterface::class, $journal);
        $this->journal = $journal;
        $this->db = $this->em->getConnection();
        $this->plugin = QaItemPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
        );
    }

    protected function tearDown(): void
    {
        $requests = $this->service(RequestStack::class);
        while ($requests->getCurrentRequest() !== null) {
            $requests->pop();
        }
        $this->signInAs(null);
        // The cache pool outlives the database rollback: the next test must not find the QA plugin.
        QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        parent::tearDown();
    }

    // == recording and reading ================================================================

    public function testTheFirstVersionIsACreateAndEveryChangeIsTheNextVersion(): void
    {
        self::assertSame(0, $this->journal->currentVersion(self::TYPE, self::ITEM), 'the journal holds nothing yet');

        self::assertSame(1, $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'First', 'questions' => ['a', 'b']]));
        self::assertSame(2, $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Second', 'questions' => ['a', 'b']]));
        self::assertSame(2, $this->journal->currentVersion(self::TYPE, self::ITEM));

        // A state reads back as it was recorded, the keys in alphabetical order.
        self::assertSame(['questions' => ['a', 'b'], 'title' => 'First'], $this->journal->stateAt(self::TYPE, self::ITEM, 1));
        self::assertSame(['questions' => ['a', 'b'], 'title' => 'Second'], $this->journal->stateAt(self::TYPE, self::ITEM, 2));
        self::assertSame('create', $this->operationOf(1));
        self::assertSame('update', $this->operationOf(2));
    }

    public function testAStateThatDoesNotChangeIsNotAVersion(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Same', 'config' => ['b' => 1, 'a' => [3, 2, 1]]]);

        // The same data, an object's keys in another order: not a change. A list keeps its order, so a different order is one.
        self::assertSame(1, $this->journal->recordVersion(self::TYPE, self::ITEM, ['config' => ['a' => [3, 2, 1], 'b' => 1], 'title' => 'Same']));
        self::assertSame(2, $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Same', 'config' => ['b' => 1, 'a' => [1, 2, 3]]]));
        self::assertSame(2, $this->journal->currentVersion(self::TYPE, self::ITEM));
    }

    public function testAStateOutsideTheHistoryReadsAsNothing(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Only']);

        self::assertNull($this->journal->stateAt(self::TYPE, self::ITEM, 2), 'a version that was never recorded');
        self::assertNull($this->journal->stateAt(self::TYPE, self::ITEM, 0));
        self::assertNull($this->journal->stateAt(self::TYPE, self::ITEM, -1));
        self::assertNull($this->journal->stateAt(self::TYPE, 99, 1), 'another item has no history');
        self::assertNull($this->journal->stateAt(self::TYPE, 0, 1));
        self::assertSame(0, $this->journal->currentVersion(self::TYPE, 99));
        self::assertSame(0, $this->journal->currentVersion(self::TYPE, 0));
    }

    public function testEveryItemHasItsOwnHistory(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Five']);
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Five, edited']);
        self::assertSame(1, $this->journal->recordVersion(self::TYPE, 6, ['title' => 'Six']));

        self::assertSame(2, $this->journal->currentVersion(self::TYPE, self::ITEM));
        self::assertSame(1, $this->journal->currentVersion(self::TYPE, 6));
        self::assertSame(['title' => 'Six'], $this->journal->stateAt(self::TYPE, 6, 1));
    }

    public function testAnEmptyStateIsAVersionAndEmptyValuesAreKept(): void
    {
        self::assertSame(1, $this->journal->recordVersion(self::TYPE, self::ITEM, []));
        self::assertSame([], $this->journal->stateAt(self::TYPE, self::ITEM, 1));

        self::assertSame(2, $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => '', 'questions' => [], 'flag' => false, 'score' => 0.0, 'none' => null]));
        self::assertSame(
            ['flag' => false, 'none' => null, 'questions' => [], 'score' => 0.0, 'title' => ''],
            $this->journal->stateAt(self::TYPE, self::ITEM, 2),
        );
    }

    public function testAStateIsRebuiltFromTheNearestCheckpointForAnyVersion(): void
    {
        // Version 20 is a checkpoint (every 20th is): states before, at and after it come out right.
        for ($n = 1; $n <= 25; ++$n) {
            self::assertSame($n, $this->journal->recordVersion(self::TYPE, self::ITEM, ['n' => $n, 'fixed' => 'kept', 'odd' => $n % 2 === 1 ? 'odd' : null]));
        }

        self::assertSame(1, $this->asInt($this->db->fetchOne("SELECT is_checkpoint FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'res:qa_item'") . " AND item_id = 5 AND version = 20")));
        foreach ([1, 7, 19, 20, 21, 25] as $version) {
            self::assertSame(
                ['fixed' => 'kept', 'n' => $version, 'odd' => $version % 2 === 1 ? 'odd' : null],
                $this->journal->stateAt(self::TYPE, self::ITEM, $version),
                "state at version $version",
            );
        }
    }

    // == the history ============================================================================

    public function testTheHistoryListsTheNewestFirstWithWhatChangedAndWhoDidIt(): void
    {
        $editor = $this->signInAs(QaBaselineFixture::QA_EDITOR_EMAIL);
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'One', 'body' => 'x', 'tags' => ['a']]);
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Two', 'body' => 'x', 'tags' => ['a']], 'Reviewed by the team');

        $history = $this->journal->history(self::TYPE, self::ITEM);

        self::assertSame(2, $history['total']);
        self::assertSame(1, $history['page']);
        self::assertSame(20, $history['page_size']);
        $items = $history['items'];
        self::assertCount(2, $items);
        self::assertSame([2, 1], array_map(static fn (array $item): mixed => $item['version'], $items), 'newest first');

        self::assertSame('update', $items[0]['operation']);
        self::assertSame(1, $items[0]['changed_fields'], 'only the title changed');
        self::assertSame('Reviewed by the team', $items[0]['label']);
        self::assertSame('create', $items[1]['operation']);
        self::assertSame(3, $items[1]['changed_fields'], 'the first version holds all three parts');
        self::assertArrayNotHasKey('label', $items[1]);

        foreach ($items as $item) {
            self::assertSame('plugin', $item['source']);
            self::assertSame('user', $item['actor_kind']);
            self::assertSame($editor, $this->asArray($item['actor'])['id']);
            self::assertNull($item['content_ref'], 'a plugin item version is not written for content');
        }
    }

    public function testTheHistoryIsPaged(): void
    {
        for ($n = 1; $n <= 5; ++$n) {
            $this->journal->recordVersion(self::TYPE, self::ITEM, ['n' => $n]);
        }

        $first = $this->journal->history(self::TYPE, self::ITEM, 1, 2);
        self::assertSame(5, $first['total']);
        self::assertSame([5, 4], array_map(static fn (array $item): mixed => $item['version'], $first['items']));
        $last = $this->journal->history(self::TYPE, self::ITEM, 3, 2);
        self::assertSame([1], array_map(static fn (array $item): mixed => $item['version'], $last['items']));
        self::assertSame(100, $this->journal->history(self::TYPE, self::ITEM, 1, 10_000)['page_size'], 'a page holds at most 100');
        self::assertSame(1, $this->journal->history(self::TYPE, self::ITEM, 0, 0)['page'], 'the first page is page 1');

        $none = $this->journal->history(self::TYPE, 99);
        self::assertSame(['items' => [], 'total' => 0, 'page' => 1, 'page_size' => 20], $none);
    }

    public function testThePartsThatDidNotChangeCostNoStorage(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'A', 'body' => str_repeat('long text ', 50), 'tags' => ['x']]);
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'B', 'body' => str_repeat('long text ', 50), 'tags' => ['x']]);

        // Three values for the first version, one more for the title that changed; the body and the tags are stored once.
        self::assertSame(4, $this->asInt($this->db->fetchOne("SELECT COUNT(*) FROM revision_values WHERE scope_key = 'res:qa_item:5'")));
    }

    // == who writes: the host fills it =============================================================

    public function testTheHostFillsTheDoorTheWriterAndTheActor(): void
    {
        $editor = $this->signInAs(QaBaselineFixture::QA_EDITOR_EMAIL);
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'By a person']);

        $row = $this->revisionRow(1);
        self::assertSame('plugin', $row['source']);
        self::assertSame('plugin:' . QaItemPluginFixture::PLUGIN_ID . '@' . $this->plugin->getVersion(), $row['writer']);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame($editor, $this->asInt($row['id_users']));
        self::assertNull($row['id_owner_users'], 'a plugin item belongs to nobody');
        self::assertNull($row['id_scheduled_jobs']);
        self::assertSame('res:qa_item:5', $row['scope_key']);
        self::assertNull($row['content_ref']);
        self::assertNull($row['random_seed']);
    }

    public function testNobodySignedInInAWebRequestIsAVisitorAndOutsideOneTheSystem(): void
    {
        $this->signInAs(null);

        // A public plugin endpoint: a request is being served and nobody is signed in.
        $this->service(RequestStack::class)->push(Request::create('/qa/public-endpoint', 'POST'));
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'From a public endpoint']);
        $this->service(RequestStack::class)->pop();
        self::assertSame('visitor', $this->revisionRow(1)['actor_kind']);
        self::assertNull($this->revisionRow(1)['id_users'], 'a visitor has no account to name');

        // A command or a job without a scope: no person, no request.
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'From a command']);
        self::assertSame('system', $this->revisionRow(2)['actor_kind']);
        self::assertNull($this->revisionRow(2)['id_users']);
    }

    // == deleted and restored ======================================================================

    public function testMarkingAnItemDeletedKeepsItsStateAndRestoringBringsItBack(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Kept']);

        self::assertSame(2, $this->journal->markDeleted(self::TYPE, self::ITEM));
        self::assertSame('mark_deleted', $this->operationOf(2));
        self::assertSame(['title' => 'Kept'], $this->journal->stateAt(self::TYPE, self::ITEM, 2), 'the deleted item stays readable');
        self::assertSame(['title' => 'Kept'], $this->journal->stateAt(self::TYPE, self::ITEM, 1));
        self::assertSame(2, $this->journal->markDeleted(self::TYPE, self::ITEM), 'marking it again stores nothing');

        self::assertSame(3, $this->journal->restore(self::TYPE, self::ITEM));
        self::assertSame('restore', $this->operationOf(3));
        self::assertSame(1, $this->asInt($this->revisionRow(3)['restored_from_version']), 'the content that came back is the one of version 1');
        self::assertSame(['title' => 'Kept'], $this->journal->stateAt(self::TYPE, self::ITEM, 3));
        self::assertSame(3, $this->journal->restore(self::TYPE, self::ITEM), 'restoring an item that is not marked stores nothing');

        // It can be edited again, and no version was ever removed.
        self::assertSame(4, $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Edited']));
        self::assertSame(4, $this->journal->history(self::TYPE, self::ITEM)['total']);
        self::assertSame(['title' => 'Kept'], $this->journal->stateAt(self::TYPE, self::ITEM, 1));
    }

    public function testADeletedItemIsRestoredBeforeItIsEdited(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Gone']);
        $this->journal->markDeleted(self::TYPE, self::ITEM);

        try {
            $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Edited while deleted']);
            self::fail('A deleted item takes no new version.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('restore', $e->getMessage());
        }

        self::assertSame(2, $this->journal->currentVersion(self::TYPE, self::ITEM));
    }

    public function testAnItemWithoutAHistoryCannotBeMarkedDeletedOrRestored(): void
    {
        foreach ([fn () => $this->journal->markDeleted(self::TYPE, 77), fn () => $this->journal->restore(self::TYPE, 77)] as $call) {
            try {
                $call();
                self::fail('There is nothing to mark or restore.');
            } catch (\LogicException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(0, $this->journal->currentVersion(self::TYPE, 77));
    }

    // == a version never disappears (F314) ===========================================================

    public function testThePluginApiOffersNoWayToRemoveAVersion(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(PluginRevisionJournalInterface::class))->getMethods(),
        );
        sort($methods);

        self::assertSame(['currentVersion', 'history', 'markDeleted', 'recordVersion', 'restore', 'stateAt'], $methods);
    }

    public function testTheHistoryOfAPluginThatIsGoneStaysReadableAndNothingNewIsRecorded(): void
    {
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'One']);
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Two']);

        // The plugin is disabled: its type is no longer registered.
        $this->plugin->setEnabled(false);
        $this->em->flush();
        $this->service(PluginCacheInvalidator::class)->invalidatePluginSurfaceCaches();

        self::assertSame(2, $this->journal->currentVersion(self::TYPE, self::ITEM));
        self::assertSame(['title' => 'One'], $this->journal->stateAt(self::TYPE, self::ITEM, 1));
        self::assertSame(['title' => 'Two'], $this->journal->stateAt(self::TYPE, self::ITEM, 2));
        self::assertSame(2, $this->journal->history(self::TYPE, self::ITEM)['total']);

        foreach ([
            fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Three']),
            fn () => $this->journal->markDeleted(self::TYPE, self::ITEM),
            fn () => $this->journal->restore(self::TYPE, self::ITEM),
        ] as $write) {
            try {
                $write();
                self::fail('A type no enabled plugin registers takes no writes.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString(self::TYPE, $e->getMessage());
            }
        }
        self::assertSame(2, $this->journal->currentVersion(self::TYPE, self::ITEM));
    }

    // == what is refused ===================================================================================

    public function testAnUnregisteredTypeIsRefusedForWritesAndReadsNothing(): void
    {
        try {
            $this->journal->recordVersion('qa_unregistered', self::ITEM, ['title' => 'x']);
            self::fail('No enabled plugin registers this type.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('qa_unregistered', $e->getMessage());
        }

        self::assertSame(0, $this->journal->currentVersion('qa_unregistered', self::ITEM));
        self::assertNull($this->journal->stateAt('qa_unregistered', self::ITEM, 1));
        self::assertSame(0, $this->journal->history('qa_unregistered', self::ITEM)['total']);
        self::assertSame(0, $this->asInt($this->db->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'res:qa_unregistered'") . "")));
    }

    public function testAMalformedTypeIsAProgrammingError(): void
    {
        foreach (['', 'QA_ITEM', 'qa item', 'qa_item:5', 'res:qa_item', str_repeat('a', 65)] as $type) {
            try {
                $this->journal->currentVersion($type, self::ITEM);
                self::fail(sprintf('"%s" is not a resource type code.', $type));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testUnusableArgumentsAreRefusedBeforeAnythingIsStored(): void
    {
        $unusable = [
            'an item id below 1' => fn () => $this->journal->recordVersion(self::TYPE, 0, ['title' => 'x']),
            'a negative item id' => fn () => $this->journal->recordVersion(self::TYPE, -3, ['title' => 'x']),
            // The declared type already says "map": the call goes through reflection so it reaches the host the way it
            // would from a plugin that never read the types.
            'a list instead of a map' => fn () => (new \ReflectionMethod($this->journal, 'recordVersion'))->invoke($this->journal, self::TYPE, self::ITEM, ['a', 'b']),
            'an empty key' => fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, ['' => 'x']),
            'a key that is too long' => fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, [str_repeat('k', 256) => 'x']),
            'a value JSON cannot carry' => fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, ['n' => NAN]),
            'a value of a resource' => fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, ['f' => fopen('php://memory', 'r')]),
            'a blank label' => fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'x'], '   '),
            'a label that is too long' => fn () => $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'x'], str_repeat('l', 256)),
            'marking an item below 1' => fn () => $this->journal->markDeleted(self::TYPE, 0),
            'restoring an item below 1' => fn () => $this->journal->restore(self::TYPE, 0),
        ];

        foreach ($unusable as $what => $call) {
            try {
                $call();
                self::fail("$what is a programming error.");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(0, $this->journal->currentVersion(self::TYPE, self::ITEM));
        self::assertSame(0, $this->asInt($this->db->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'res:qa_item'") . "")));
    }

    // == one transaction with the item =============================================================================

    public function testAVersionCommitsOrRollsBackWithTheTransactionOfTheItem(): void
    {
        $this->db->beginTransaction();
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Saved with the item']);
        self::assertSame(1, $this->journal->currentVersion(self::TYPE, self::ITEM), 'the version is there inside the transaction');
        $this->db->rollBack();

        self::assertSame(0, $this->journal->currentVersion(self::TYPE, self::ITEM), 'the item was rolled back, and so was its version');

        $this->db->beginTransaction();
        $this->journal->recordVersion(self::TYPE, self::ITEM, ['title' => 'Saved with the item']);
        $this->db->commit();
        self::assertSame(1, $this->journal->currentVersion(self::TYPE, self::ITEM));
    }

    // == helpers ====================================================================================================

    /**
     * @return array<string, mixed>
     */
    private function revisionRow(int $version): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT r.*, op.lookup_code AS operation, src.lookup_code AS source FROM revisions r'
            . ' JOIN lookups op ON op.id = r.id_operations JOIN lookups src ON src.id = r.id_sources'
            . " WHERE r.id_revision_kinds = " . LookupCodeSql::revisionKindId("'res:qa_item'") . " AND r.item_id = :id AND r.version = :v",
            ['id' => self::ITEM, 'v' => $version],
        );
        self::assertIsArray($row, "version $version of the item");

        return $row;
    }

    private function operationOf(int $version): string
    {
        return $this->asString($this->revisionRow($version)['operation']);
    }

    /** Sign a QA user in (by e-mail) or nobody; returns the user id, 0 for nobody. */
    private function signInAs(?string $email): int
    {
        $tokens = $this->service(TokenStorageInterface::class);
        $userId = 0;
        if ($email === null) {
            $tokens->setToken(null);
        } else {
            $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            self::assertInstanceOf(User::class, $user, $email . ' must be seeded. Run: composer test:reset-db');
            $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
            $userId = (int) $user->getId();
        }
        // The user context remembers the first user it resolved.
        $this->service(UserContextService::class)->reset();

        return $userId;
    }
}
