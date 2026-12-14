<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

/**
 * Loader for the TPF Workbench seed files in `db/seed/`.
 *
 * The seed migrations `Version20260501000100` to `Version20260501000400` use
 * it to insert the catalogue rows a fresh install starts from (lookups, field
 * types, styles, fields, permissions, API routes, system pages, ...).
 *
 * File rules (one file per table, `db/seed/<table>.sql`):
 *   - TPF Workbench table and column names only;
 *   - one `INSERT INTO ... VALUES` statement per file, one row per line;
 *   - ids are written out, so rows that point at each other stay valid;
 *   - lines that start with `--` are comments.
 *
 * A missing or empty file stops the migration. It never inserts nothing quietly.
 *
 * To change a seeded row before 1.0: edit the line in its file. A fresh install
 * (and every test database reset) then starts from it. Change the live rows of
 * an installed instance in a new migration. See
 * `docs/developer/21-seeding-system-pages.md`.
 *
 * Used inside a class that extends {@see \Doctrine\Migrations\AbstractMigration}.
 */
trait SeedFilesTrait
{
    /**
     * Queue the INSERT statement of `db/seed/<table>.sql`.
     */
    protected function seedTable(string $table): void
    {
        $path = dirname(__DIR__) . '/db/seed/' . $table . '.sql';
        $content = is_file($path) ? file_get_contents($path) : false;
        $this->abortIf($content === false, sprintf('Seed file db/seed/%s.sql is missing or unreadable.', $table));

        $sql = trim((string) preg_replace('/^--.*$/m', '', (string) $content));
        $this->abortIf($sql === '', sprintf('Seed file db/seed/%s.sql holds no statement.', $table));

        $this->addSql($sql);
    }
}
