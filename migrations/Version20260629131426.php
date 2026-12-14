<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Convert legacy full-HTML-document mail bodies (tpfwb-mail-config) to the new
 * WYSIWYG content fragments.
 *
 * The mail body fields used to be seeded as complete `<!DOCTYPE html>…<body>`
 * documents with inline-styled markup. Those mangle in the CMS rich-text editor
 * and can no longer be sent verbatim now that {@see App\Service\Auth\MailHtmlRenderer}
 * wraps the body in a shared branded shell at send time (issue #56 mail editor).
 *
 * This backfill replaces any still-default full-document body with the new
 * fragment default (read from the `templates/emails/*.html` files of that time), but
 * ONLY where the stored content still looks like a full document — an admin who
 * already authored a fragment is untouched, and fresh installs already seed the
 * fragments (so this becomes a no-op there). It is therefore idempotent.
 */
final class Version20260629131426 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Convert legacy full-HTML-document mail bodies (tpfwb-mail-config) to WYSIWYG fragments rendered by MailHtmlRenderer.';
    }

    public function up(Schema $schema): void
    {
        // The mail bodies are system texts now (`config/texts/mail.yaml`) and the install no longer seeds them on
        // the page, so a fresh install has no full-document body to convert. An existing install ran this long ago.
        $this->write('Nothing to convert: mail bodies are system texts.');
    }

    public function down(Schema $schema): void
    {
        // Irreversible data backfill: the original full-document bodies are not
        // retained. The new fragments still render and send correctly, so down()
        // is intentionally a no-op (the migration only rewrites default content).
    }
}
