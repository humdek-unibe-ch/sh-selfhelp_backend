<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

/*
 * One randomization draw in its own process and its own database connection, for the concurrency tests of the
 * randomizer (ActionRandomizationTest).
 *
 *   php draw_for_action.php <actionId> <seed> <blockKeys comma separated> <userId or ->
 *
 * It draws through the real `ActionRandomizer::pick()` inside its own transaction, commits, and prints one JSON line:
 * `{"ok":true,"position":N,"blocks":["..."]}` or `{"ok":false,"error":"..."}`.
 */

use App\Kernel;
use App\Service\Action\ActionRandomizer;
use App\Service\Action\ActionSnapshot;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;

// Same environment handling as save_with_expected_version.php (F266): the test environment before bootEnv, and no
// connection settings inherited from a parent that is not the test run.
$_SERVER['APP_ENV'] = 'test';
$_ENV['APP_ENV'] = 'test';
putenv('APP_ENV=test');
foreach (['DATABASE_URL', 'REDIS_URL', 'MERCURE_URL', 'MERCURE_PUBLIC_URL', 'MERCURE_JWT_SECRET', 'MAILER_DSN'] as $envKey) {
    unset($_SERVER[$envKey], $_ENV[$envKey]);
    putenv($envKey);
}

require dirname(__DIR__, 2) . '/bootstrap.php';

/** @var list<string> $cliArgs */
$cliArgs = isset($_SERVER['argv']) && is_array($_SERVER['argv'])
    ? array_values(array_map(static fn (mixed $a): string => is_scalar($a) ? (string) $a : '', $_SERVER['argv']))
    : [];
[$actionId, $seed, $blockCsv, $userArg] = array_map('strval', array_pad(array_slice($cliArgs, 1), 4, ''));

$kernel = new Kernel('test', filter_var($_SERVER['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN));
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
if (!$container instanceof ContainerInterface) {
    echo json_encode(['ok' => false, 'error' => 'test container missing']), "\n";
    exit(1);
}
$randomizer = $container->get(ActionRandomizer::class);
$entityManager = $container->get(EntityManagerInterface::class);

if (!$randomizer instanceof ActionRandomizer || !$entityManager instanceof EntityManagerInterface) {
    echo json_encode(['ok' => false, 'error' => 'services missing']), "\n";
    exit(1);
}

$blockKeys = array_values(array_filter(explode(',', $blockCsv), static fn (string $key): bool => $key !== ''));
$snapshot = new ActionSnapshot(
    (int) $actionId,
    1,
    'qa_race_action',
    'finished',
    null,
    [],
    ['randomize' => true, 'randomizer' => ['random_elements' => 1]],
    false,
    [],
    $seed,
);

$connection = $entityManager->getConnection();
try {
    $connection->beginTransaction();
    $pick = $randomizer->pick($snapshot, $blockKeys, $userArg === '-' || $userArg === '' ? null : (int) $userArg, true);
    $connection->commit();
    echo json_encode(['ok' => true, 'position' => $pick->position, 'blocks' => $pick->blockKeys]), "\n";
} catch (Throwable $e) {
    if ($connection->isTransactionActive()) {
        $connection->rollBack();
    }
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]), "\n";
}
