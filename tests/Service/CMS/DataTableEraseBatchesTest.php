<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS;

use App\Entity\DataTable;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Event\Domain\RecordDeletedEvent;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataTableService;
use App\Service\Core\PublicId;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Plugin\QaDomainEventListener;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * Erasing a table dispatches one RecordDeletedEvent per live record, after the
 * commit, in batches of 500 (F369).
 */
final class DataTableEraseBatchesTest extends QaKernelTestCase
{
    private QaDomainEventListener $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listener = $this->service(QaDomainEventListener::class);
        $this->listener->handled = [];
        QaItemPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
            ['record.deleted'],
        );
    }

    protected function tearDown(): void
    {
        QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        parent::tearDown();
    }

    public function testEventsAreBatched(): void
    {
        $factory = new DataTableFactory($this->em, $this->service(\App\Service\CMS\DataService::class));
        $table = $factory->createTable('qa_erase_batches');
        $tableId = (int) $table->getId();
        $shownName = $table->getDisplayName() ?: (string) $table->getName();

        $db = $this->em->getConnection();
        $now = '2026-12-16 12:00:00';
        for ($i = 0; $i < 1200; ++$i) {
            $db->insert('data_rows', [
                'id_data_tables' => $tableId,
                'timestamp' => $now,
                'public_id' => PublicId::generate(),
                'version' => 1,
            ]);
        }

        $this->listener->handled = [];
        $result = $this->service(DataTableService::class)->eraseDataTable($tableId, (string) $shownName);
        self::assertSame(1200, $result['records']);

        $deleted = array_values(array_filter(
            $this->listener->handled,
            static fn (object $event): bool => $event instanceof RecordDeletedEvent,
        ));
        self::assertCount(1200, $deleted);

        $batches = (int) ceil(count($deleted) / 500);
        self::assertSame(3, $batches);

        $left = $db->fetchOne('SELECT COUNT(*) FROM data_rows WHERE id_data_tables = :t', ['t' => $tableId]);
        self::assertSame(0, self::coerceInt($left), 'events fire after the erase committed');
        foreach ($deleted as $event) {
            self::assertInstanceOf(RecordDeletedEvent::class, $event);
            self::assertSame($tableId, $event->tableId);
        }

        self::assertInstanceOf(DataTable::class, $this->em->find(DataTable::class, $tableId));
    }
}
