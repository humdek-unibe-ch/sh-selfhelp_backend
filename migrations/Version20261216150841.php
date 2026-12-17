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
 * Opaque public ids and user times (D313, D314; task `2026-12-16-pre-release-architecture` P2).
 *
 * `users.public_id`, `users.created_at`, `users.activated_at`; `data_rows.public_id`;
 * `user_2fa_codes.challenge`. Unique indexes on the two token hashes. Nothing is back-filled (rule 8.4).
 */
final class Version20261216150841 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add public ids to users and data rows, 2FA challenges, user times, and unique token indexes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE data_rows ADD public_id CHAR(36) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_data_rows_public_id ON data_rows (public_id)');
        $this->addSql('ALTER TABLE user_2fa_codes ADD challenge CHAR(36) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_user_2fa_codes_challenge ON user_2fa_codes (challenge)');
        $this->addSql('ALTER TABLE users ADD public_id CHAR(36) NOT NULL, ADD created_at DATETIME NOT NULL, ADD activated_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_users_public_id ON users (public_id)');
        $this->addSql('CREATE UNIQUE INDEX uq_users_token ON users (token)');
        $this->addSql('CREATE UNIQUE INDEX uq_users_password_reset_token ON users (password_reset_token)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uq_data_rows_public_id ON data_rows');
        $this->addSql('ALTER TABLE data_rows DROP public_id');
        $this->addSql('DROP INDEX uq_user_2fa_codes_challenge ON user_2fa_codes');
        $this->addSql('ALTER TABLE user_2fa_codes DROP challenge');
        $this->addSql('DROP INDEX uq_users_public_id ON users');
        $this->addSql('DROP INDEX uq_users_token ON users');
        $this->addSql('DROP INDEX uq_users_password_reset_token ON users');
        $this->addSql('ALTER TABLE users DROP public_id, DROP created_at, DROP activated_at');
    }
}
