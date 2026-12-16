<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Base for Doctrine migration round-trip tests (Slice 4 / plan §15).
 *
 * Every migration must be reversible AND produce a schema that matches the
 * ORM mapping. This base proves that by driving the real Doctrine console
 * against a DEDICATED throwaway database, so it never touches the shared
 * `*_test` database that the rest of the suite + DAMA depend on:
 *
 *   drop -> create -> migrate latest -> schema:validate
 *        -> migrate prev -> migrate latest -> schema:validate   (round-trip)
 *
 * WHY a plain TestCase (not KernelTestCase): these tests run DDL, which
 * commits implicitly in MySQL and would break DAMA's transaction rollback.
 * By using subprocess console commands against a separate database and never
 * opening the Doctrine default connection, DAMA is never engaged.
 *
 * WHY a separate database: `migrate prev` reverts seed migrations (lookups /
 * styles / api_routes), so doing it on the shared test DB would corrupt the
 * QA baseline for every later test in the run. The throwaway DB name is the
 * configured db name + `_migrt`, and the `when@test` config appends `_test`
 * and the `TEST_TOKEN` of the run (`config/packages/doctrine.yaml`
 * `dbname_suffix`), so the effective database is `tpfwb_migrt_test` without
 * a token and `tpfwb_migrt_testdec9` with `TEST_TOKEN=dec9`
 * ({@see self::throwawayDatabaseNameOf()}). It is isolated from the shared
 * test database and still satisfies the "name must contain _test" safety
 * convention.
 *
 * WHY the token is in the name (F203, F312): two runs at once with different
 * tokens (two workers of one machine, ParaTest processes) must not drop each
 * other's throwaway database. The children therefore get the token of this
 * run; it used to be pinned empty, which gave every run one name.
 *
 * WHY a Redis database of its own: the application cache is Redis, and Redis is
 * not per database (F92). After a `migrate` that reaches the latest version the
 * console child publishes the system pages (F140), and the revision journal
 * names the operation of each revision by the id of its lookup, read through
 * that cache. A throwaway database numbers its lookups by its own history (a
 * `prev` and `latest` give the reverted rows new ids), so an id that a run on
 * another database cached names another lookup here: the revision is written
 * with the wrong operation, or refused by the foreign key. The children
 * therefore run on Redis database {@see self::CHILD_REDIS_DATABASE} and every
 * test starts with the pools of that database empty.
 *
 * These tests are slow (a full migrate from scratch) and require CREATE
 * DATABASE privilege, so they are tagged `#[Group('migration')]` and run in
 * the release-tier `migration-test.yml` workflow, not the PR gate.
 */
abstract class MigrationRoundTripTestCase extends TestCase
{
    /** The Redis database of the console children (the last of the 16 a Redis server has by default). */
    private const CHILD_REDIS_DATABASE = 15;

    /** The cache pools of the application that are Redis pools (`config/packages/cache.yaml`). */
    private const CHILD_CACHE_POOLS = ['cache.global', 'cache.user_frontend', 'cache.admin', 'cache.lookups', 'cache.permissions'];

    private string $projectDir;
    private string $throwawayDatabaseUrl;

    /** The database name the children must report before anything is dropped (F388). */
    private string $expectedDatabaseName;

    /** True once a child has shown that it points at {@see self::$expectedDatabaseName}; tearDown drops only then. */
    private bool $childDatabaseVerified = false;

    protected function setUp(): void
    {
        $this->projectDir = dirname(__DIR__, 2);

        $rawUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '';
        $baseUrl = is_string($rawUrl) ? $rawUrl : '';
        if ($baseUrl === '') {
            self::markTestSkipped('DATABASE_URL is not set; migration round-trip needs a reachable test DB server.');
        }

        $this->throwawayDatabaseUrl = $this->throwawayUrlFor($baseUrl);
        $this->expectedDatabaseName = self::throwawayDatabaseNameOf(self::databaseNameOfUrl($baseUrl), self::currentTestToken());

        // F388: before anything is dropped, a harmless `create --if-not-exists` tells which database the children
        // really use. Anything but the throwaway name (an inherited or overriding DATABASE_URL, a missing suffix) stops
        // the test here, so a round trip can never drop or migrate the shared test database.
        $probe = $this->console(['doctrine:database:create', '--if-not-exists']);
        if ($probe['exit'] !== 0) {
            self::markTestSkipped(
                "Could not create the throwaway migration database (need CREATE DATABASE privilege):\n" . $probe['output']
            );
        }
        $this->assertChildDatabase($probe['output'], 'create --if-not-exists');
        $this->childDatabaseVerified = true;

        // Fresh throwaway database for this test.
        $drop = $this->console(['doctrine:database:drop', '--force', '--if-exists']);
        $this->assertChildDatabase($drop['output'], 'drop');
        $create = $this->console(['doctrine:database:create']);
        if ($create['exit'] !== 0) {
            self::markTestSkipped(
                "Could not create the throwaway migration database (need CREATE DATABASE privilege):\n" . $create['output']
            );
        }
        $this->assertChildDatabase($create['output'], 'create');

        // The Redis database of the children may still hold the lookup ids of the database of an earlier test. The
        // exit code is not read: without a Redis server (the migration workflow has none) there is nothing to clear.
        $this->console(array_merge(['cache:pool:clear'], self::CHILD_CACHE_POOLS));
    }

    protected function tearDown(): void
    {
        if ($this->childDatabaseVerified) {
            $this->console(['doctrine:database:drop', '--force', '--if-exists']);
        }
    }

    /**
     * The URL the children get. Overridden only by the harness's own guard test, to point a child at the wrong
     * database on purpose.
     */
    protected function throwawayUrlFor(string $baseUrl): string
    {
        return $this->deriveThrowawayUrl($baseUrl);
    }

    /**
     * Fail, before anything else runs, unless the console output names the expected throwaway database. Doctrine's
     * create and drop commands name the database they act on in backticks.
     */
    private function assertChildDatabase(string $output, string $step): void
    {
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $named = preg_match('/`([^`]+)`/', $plain, $match) === 1 ? $match[1] : null;
        self::assertSame(
            $this->expectedDatabaseName,
            $named,
            sprintf("The console child of the migration round trip does not point at its throwaway database (step %s); nothing was dropped.\n%s", $step, $plain),
        );
    }

    /** The database name in the path of a `scheme://user:pass@host[:port]/name[?query]` URL. */
    private static function databaseNameOfUrl(string $url): string
    {
        if (preg_match('#@[^/]+/([^?]+)#', $url, $match) !== 1) {
            self::fail('DATABASE_URL has no database name.');
        }

        return rawurldecode($match[1]);
    }

    /**
     * Full chain: migrate to latest, validate, revert the latest migration,
     * re-apply it, validate again. Proves the head migration is reversible and
     * the whole chain produces the ORM-mapped schema.
     *
     * A head migration named in `$irreversible` is one-way by decision: for it
     * the test proves instead that `prev` is refused and leaves the schema as it
     * was. Every other head must still go down and up again.
     *
     * @param list<string> $irreversible class names without the namespace
     */
    protected function assertChainRoundTrips(array $irreversible = []): void
    {
        $this->migrate('latest');
        $this->assertSchemaInSync('after first migrate to latest');

        $head = $this->headMigration();
        if (in_array($head, $irreversible, true)) {
            $result = $this->console(['doctrine:migrations:migrate', 'prev', '--no-interaction', '--allow-no-migration']);
            self::assertNotSame(0, $result['exit'], $head . ' is listed as irreversible, but it went down. Take it off the list.');
            self::assertStringContainsString('irreversible', $result['output'], $head . ' must refuse to go down, not fail in some other way.');
            $this->assertSchemaInSync('after the refused prev of ' . $head);

            return;
        }

        // Round-trip the head migration: down one, then back up.
        $this->migrate('prev');
        $this->migrate('latest');
        $this->assertSchemaInSync('after prev -> latest round-trip');
    }

    /** The class name (without the namespace) of the newest migration file. */
    private function headMigration(): string
    {
        $files = glob($this->projectDir . '/migrations/Version*.php') ?: [];
        self::assertNotSame([], $files, 'No migrations found.');
        sort($files);

        return basename((string) end($files), '.php');
    }

    /**
     * Per-migration round-trip: migrate up to and including $version, revert
     * just that migration (prev), re-apply it, then continue to latest and
     * validate the ORM is in sync.
     */
    protected function assertMigrationRoundTrips(string $version): void
    {
        $this->migrate($version);
        $this->migrate('prev'); // down $version
        $this->migrate($version); // up $version again
        $this->migrate('latest');
        $this->assertSchemaInSync(sprintf('after round-trip of migration %s', $version));
    }

    /**
     * Run one integer-valued SQL expression on the throwaway database, for
     * tests that check the data a migration writes or removes between steps.
     */
    protected function queryInt(string $expression): int
    {
        $result = $this->console(['dbal:run-sql', sprintf("SELECT CONCAT('qa_result=', (%s)) AS r", $expression)]);
        self::assertSame(0, $result['exit'], sprintf("dbal:run-sql failed:\n%s", $result['output']));
        if (preg_match('/qa_result=(\d+)/', $result['output'], $match) !== 1) {
            self::fail(sprintf("dbal:run-sql returned no qa_result:\n%s", $result['output']));
        }

        return (int) $match[1];
    }

    /** Run a write statement on the throwaway database. */
    protected function execSql(string $sql): void
    {
        $result = $this->console(['dbal:run-sql', $sql]);
        self::assertSame(0, $result['exit'], sprintf("dbal:run-sql failed:\n%s", $result['output']));
    }

    protected function migrate(string $target): void
    {
        $result = $this->console(['doctrine:migrations:migrate', $target, '--no-interaction', '--allow-no-migration']);
        self::assertSame(
            0,
            $result['exit'],
            sprintf("doctrine:migrations:migrate %s failed:\n%s", $target, $result['output'])
        );
    }

    protected function assertSchemaInSync(string $context): void
    {
        // `doctrine:schema:validate` checks BOTH the mapping and DB sync; its
        // exit code is non-zero if either fails and the output names which.
        $result = $this->console(['doctrine:schema:validate']);
        self::assertSame(
            0,
            $result['exit'],
            sprintf("Schema/mapping not in sync (%s):\n%s", $context, $result['output'])
        );
    }

    /**
     * Run `bin/console <args> --env=test` against the throwaway DB, capturing
     * output. DATABASE_URL is overridden in the child env (Symfony Dotenv does
     * not override already-set vars). TEST_TOKEN is the token of this run so the
     * throwaway name stays unique per worker (F203 / F312).
     *
     * @param list<string> $args
     * @return array{exit:int, output:string}
     */
    private function console(array $args): array
    {
        $command = array_merge([PHP_BINARY, $this->projectDir . '/bin/console'], $args, ['--env=test']);

        $env = $this->childEnv();
        // Standard error goes to a file: a child that writes more than a pipe holds (a few KB on Windows) to a pipe
        // nobody reads yet would wait for ever while this process waits for the end of the other pipe.
        $stderrPath = tempnam(sys_get_temp_dir(), 'migrt_err_');
        if ($stderrPath === false) {
            return ['exit' => 1, 'output' => 'Could not create a temporary file for the console subprocess.'];
        }

        $descriptors = [1 => ['pipe', 'w'], 2 => ['file', $stderrPath, 'w']];
        $process = proc_open($command, $descriptors, $pipes, $this->projectDir, $env);

        if (!is_resource($process)) {
            @unlink($stderrPath);

            return ['exit' => 1, 'output' => 'Failed to start console subprocess.'];
        }

        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        $exit = proc_close($process);
        $stderr = file_get_contents($stderrPath) ?: '';
        @unlink($stderrPath);

        return ['exit' => $exit, 'output' => trim($stdout . "\n" . $stderr)];
    }

    /**
     * @return array<string, string>
     */
    private function childEnv(): array
    {
        $env = getenv();
        $env['DATABASE_URL'] = $this->throwawayDatabaseUrl;
        $env['APP_ENV'] = 'test';
        // Keep this run's token so two workers with different TEST_TOKEN values
        // get different throwaway names (`_testdec` vs `_testdec9`). Pinning empty
        // was F203 / F312: every run shared one database and dropped the other.
        $env['TEST_TOKEN'] = self::currentTestToken();

        $redisUrl = $this->childRedisUrl();
        if ($redisUrl !== null) {
            $env['REDIS_URL'] = $redisUrl;
        }

        return $env;
    }

    /**
     * Effective throwaway database name for a configured db name and TEST_TOKEN
     * (inspection helper for F203 / F312 / P9-A2). Matches Doctrine's
     * `dbname_suffix: '_test%env(default::TEST_TOKEN)%'` on the `_migrt` URL.
     */
    public static function throwawayDatabaseNameOf(string $configuredDatabaseName, string $testToken = ''): string
    {
        return $configuredDatabaseName . '_migrt_test' . $testToken;
    }

    /**
     * The TEST_TOKEN of this process (empty string when unset).
     */
    public static function currentTestToken(): string
    {
        $raw = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN') ?: '';

        return is_string($raw) ? $raw : '';
    }

    /**
     * The REDIS_URL of this run with its database replaced by the one of the children
     * ({@see self::CHILD_REDIS_DATABASE}; the one before it when the run itself uses that one), or null when the
     * URL has no `redis://host[:port][/db][?query]` form, in which case the children keep it as it is.
     */
    private function childRedisUrl(): ?string
    {
        $raw = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL') ?: '';
        if (!is_string($raw) || preg_match('~^(rediss?://[^/?]+)(?:/(\d*))?(\?.*)?$~', $raw, $match) !== 1) {
            return null;
        }

        $own = ($match[2] ?? '') === '' ? 0 : (int) $match[2];
        $child = $own === self::CHILD_REDIS_DATABASE ? self::CHILD_REDIS_DATABASE - 1 : self::CHILD_REDIS_DATABASE;

        return $match[1] . '/' . $child . ($match[3] ?? '');
    }

    /**
     * Append `_migrt` to the database name in a DATABASE_URL so the throwaway
     * DB is isolated from the shared test DB. The dbname is the path segment
     * after `@host[:port]/` and before any `?query`.
     */
    private function deriveThrowawayUrl(string $url): string
    {
        $derived = preg_replace('#(@[^/]+/)([^?]+)#', '${1}${2}_migrt', $url, 1);

        // Fallback: if the URL had no recognizable dbname segment, fail loudly
        // rather than silently reusing the shared test database.
        self::assertIsString($derived);
        self::assertNotSame($url, $derived, 'Could not derive an isolated throwaway database name from DATABASE_URL.');

        return $derived;
    }
}
