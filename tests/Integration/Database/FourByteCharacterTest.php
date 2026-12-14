<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Section;
use App\Entity\Style;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Text\TextStore;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A 4-byte character (emoji) is stored and read back where the 2026-12-11 database review found utf8mb3 (F651, D269).
 */
#[Group('integration')]
final class FourByteCharacterTest extends QaKernelTestCase
{
    private const EMOJI = 'Ich fühle mich 😀 heute';

    public function testARecordCellKeepsAnEmoji(): void
    {
        $userId = $this->qaUserId();
        $recordId = $this->service(DataService::class)->saveData(
            'qa_dbf_emoji_cell',
            [
                'id_users' => $userId,
                'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED,
                'qa_message' => self::EMOJI,
            ],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
        );
        self::assertGreaterThan(0, $recordId);

        $value = $this->em->getConnection()->fetchOne(
            'SELECT value FROM data_cells WHERE id_data_rows = :id ORDER BY id LIMIT 1',
            ['id' => $recordId],
        );
        self::assertSame(self::EMOJI, $value);
    }

    public function testATextKeepsAnEmoji(): void
    {
        $style = $this->em->getRepository(Style::class)->findOneBy([]);
        self::assertInstanceOf(Style::class, $style);
        $section = new Section();
        $section->setName('qa_dbf_emoji_text');
        $section->setStyle($style);
        $this->em->persist($section);
        $this->em->flush();

        $texts = $this->service(TextStore::class);
        $texts->write(TextStore::OWNER_SECTION, (int) $section->getId(), 'content', 1, self::EMOJI);
        $all = $texts->all(TextStore::OWNER_SECTION, [(int) $section->getId()], [1], ['content']);
        self::assertSame(self::EMOJI, $all[(int) $section->getId()]['content'][1] ?? null);
    }

    public function testAPublishedPageKeepsAnEmoji(): void
    {
        $pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        [$page, $section] = $pages->createFormPage('qa_dbf_emoji_pub', openAccess: true);
        $this->service(TextStore::class)->write(
            TextStore::OWNER_SECTION,
            (int) $section->getId(),
            'label',
            1,
            self::EMOJI,
        );
        $this->service(PageVersionService::class)->publishAsSystem((int) $page->getId(), 'emoji');

        $json = $this->em->getConnection()->fetchOne(
            'SELECT published_json FROM pages WHERE id = :id',
            ['id' => $page->getId()],
        );
        self::assertIsString($json);
        self::assertStringContainsString('😀', $json);
    }

    public function testATransactionLogKeepsAnEmoji(): void
    {
        $tx = $this->service(TransactionService::class)->logTransaction(
            LookupService::TRANSACTION_TYPES_INSERT,
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            'qa_dbf_emoji_tx',
            null,
            false,
            'Note 😀',
        );
        $this->em->flush();

        $log = $this->em->getConnection()->fetchOne(
            'SELECT transaction_log FROM transactions WHERE id = :id',
            ['id' => $tx->getId()],
        );
        self::assertIsString($log);
        $decoded = json_decode($log, true);
        self::assertIsArray($decoded);
        self::assertSame('Note 😀', $decoded['verbal_log'] ?? null);
    }

    private function qaUserId(): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }
}
