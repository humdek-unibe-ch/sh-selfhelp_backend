<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\EventListener;

use App\Service\CMS\Admin\SystemPagePublisher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Doctrine\Migrations\Events;
use Doctrine\Migrations\Version\Direction;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Publishes the system pages after a `doctrine:migrations:migrate` run that brought the database to the latest
 * version (F140).
 *
 * The migrations create and change the system pages as drafts. This listener, like
 * {@see MigrationsCacheInvalidationListener}, runs for every caller of the migrate command (the manager's update
 * step, `scripts/fresh-test-install.php`, `app:test:reset-db`, a local run), so a fresh install serves published
 * system pages and a content migration reaches the visitors ({@see SystemPagePublisher} for the rules). Publishing
 * must never fail the migration: errors are logged and swallowed, the page then keeps serving its draft.
 *
 * It does nothing for a dry run, a down run, a run that executed no migration, and a run that stopped before the
 * latest version (the schema is not the one the code reads then).
 */
#[AsDoctrineListener(event: Events::onMigrationsMigrated)]
final class PublishSystemPagesAfterMigrationsListener
{
    public function __construct(
        private readonly SystemPagePublisher $publisher,
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private readonly DependencyFactory $migrations,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onMigrationsMigrated(MigrationsEventArgs $args): void
    {
        $plan = $args->getPlan();
        if ($args->getMigratorConfiguration()->isDryRun() || $plan->getDirection() !== Direction::UP || count($plan) === 0) {
            return;
        }

        try {
            if (count($this->migrations->getMigrationStatusCalculator()->getNewMigrations()) > 0) {
                return;
            }

            // Doctrine Migrations commits a migration only while the native connection still is in a transaction,
            // and the implicit commit of every DDL statement ended it. The connection therefore counts one open
            // transaction per migration that ran. The publisher opens real transactions (nested ones as
            // savepoints, which MySQL then does not know), so it starts on a connection that counts none.
            $args->getConnection()->close();

            $result = $this->publisher->publishPending();
        } catch (\Throwable $e) {
            $this->logger->error('The system pages could not be published after the migrations.', [
                'exception' => $e->getMessage(),
            ]);

            return;
        }

        if ($result['published'] !== [] || $result['updated'] !== []) {
            $this->logger->info('System pages published after the migrations.', [
                'published' => $result['published'],
                'updated' => $result['updated'],
            ]);
        }
        if ($result['left'] !== []) {
            // An editor published these; this release changed their draft. The live copy stays as the editor left it.
            $this->logger->warning('System pages published by an editor differ from their draft after the migrations; review and publish them.', [
                'pages' => $result['left'],
            ]);
        }
    }
}
