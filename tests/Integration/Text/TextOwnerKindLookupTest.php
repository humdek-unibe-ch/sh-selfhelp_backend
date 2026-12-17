<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Repository\LookupCodeSql;
use App\Service\CMS\DataRevision\RecordRevisionAdapter;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\Kind\AssetFolderRevisionAdapter;
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\Kind\CmsAppRevisionAdapter;
use App\Service\Revision\Kind\DataColumnRevisionAdapter;
use App\Service\Revision\Kind\FirebaseAppRevisionAdapter;
use App\Service\Revision\Kind\DataTableRevisionAdapter;
use App\Service\Revision\Kind\GlobalValuesRevisionAdapter;
use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\Kind\LanguageRevisionAdapter;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use App\Service\Revision\Kind\NavigationItemRevisionAdapter;
use App\Service\Revision\Kind\NavigationMenuRevisionAdapter;
use App\Service\Revision\Kind\NavigationSettingsRevisionAdapter;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\Kind\PageRevisionAdapter;
use App\Service\Revision\Kind\PluginSettingsRevisionAdapter;
use App\Service\Revision\Kind\RegistrationCodeRevisionAdapter;
use App\Service\Revision\Kind\RoleRevisionAdapter;
use App\Service\Revision\Kind\SchedulerSettingsRevisionAdapter;
use App\Service\Revision\Kind\SettingsPageRevisionAdapter;
use App\Service\Revision\Kind\UserRevisionAdapter;
use App\Service\Text\TextStore;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use PHPUnit\Framework\Attributes\Group;

/**
 * The owner kind of a text and the kind of a version are lookups (D263, P1-A1 to P1-A3): two closed groups whose keys
 * refuse to delete a kind in use, one row per core kind, and no write of a kind no row covers.
 */
#[Group('text-store')]
final class TextOwnerKindLookupTest extends QaKernelTestCase
{
    private const GERMAN = 1;

    private TextStore $texts;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->texts = $this->service(TextStore::class);
        $this->db = $this->em->getConnection();
    }

    public function testTheColumnsAreLookupIdsWithoutCascade(): void
    {
        self::assertSame('NO', $this->nullable('texts', 'id_text_owner_kinds'));
        self::assertSame('NO', $this->nullable('revisions', 'id_revision_kinds'));

        foreach (['fk_texts_id_text_owner_kinds', 'fk_revisions_id_revision_kinds'] as $key) {
            $rule = $this->db->fetchOne(
                'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = :key',
                ['key' => $key],
            );
            self::assertContains($rule, ['RESTRICT', 'NO ACTION'], $key . ' neither cascades nor sets null.');
        }

        self::assertFalse($this->nullable('texts', 'owner_kind'), 'The string column of the owner kind is gone.');
        self::assertFalse($this->nullable('revisions', 'kind'), 'The string column of the journal kind is gone.');
    }

    public function testEveryCoreKindIsOneLookupRow(): void
    {
        $ownerKinds = [
            TextStore::OWNER_SECTION,
            TextStore::OWNER_PAGE,
            TextStore::OWNER_NAVIGATION_ITEM,
            TextStore::OWNER_NAVIGATION_SETTINGS,
            TextStore::OWNER_ACTION,
            TextStore::OWNER_ASSET,
            TextStore::OWNER_GLOBAL,
            TextStore::OWNER_SYSTEM,
        ];
        $journalKinds = [
            RecordRevisionAdapter::KIND,
            PageRevisionAdapter::KIND,
            PageAccessRevisionAdapter::KIND,
            ActionRevisionAdapter::KIND,
            AssetRevisionAdapter::KIND,
            GroupRevisionAdapter::KIND,
            RoleRevisionAdapter::KIND,
            MembershipRevisionAdapter::KIND,
            NavigationItemRevisionAdapter::KIND,
            NavigationMenuRevisionAdapter::KIND,
            NavigationSettingsRevisionAdapter::KIND,
            GlobalValuesRevisionAdapter::KIND,
            'system_texts',
            LanguageRevisionAdapter::KIND,
            CmsAppRevisionAdapter::KIND,
            UserRevisionAdapter::KIND,
            DataTableRevisionAdapter::KIND,
            DataColumnRevisionAdapter::KIND,
            SettingsPageRevisionAdapter::KIND,
            AssetFolderRevisionAdapter::KIND,
            PluginSettingsRevisionAdapter::KIND,
            SchedulerSettingsRevisionAdapter::KIND,
            RegistrationCodeRevisionAdapter::KIND,
            FirebaseAppRevisionAdapter::KIND,
        ];

        $owners = $this->coreCodes(LookupCodeSql::TEXT_OWNER_KINDS);
        $journal = $this->coreCodes(LookupCodeSql::REVISION_KINDS);

        self::assertCount(8, $owners);
        self::assertSame(self::sortedList($ownerKinds), self::sortedList($owners), 'Each owner kind is one row.');
        self::assertCount(24, $journal);
        self::assertSame(self::sortedList($journalKinds), self::sortedList($journal), 'Each journal kind is one row.');
    }

    public function testAnUnknownOwnerKindIsRefused(): void
    {
        $before = $this->textCount();

        $refused = null;
        try {
            $this->texts->write('no_such_kind', 1, 'label', self::GERMAN, 'x');
        } catch (\Throwable $e) {
            $refused = $e;
        }

        self::assertInstanceOf(NotNullConstraintViolationException::class, $refused, 'A text of a kind no lookup row covers is refused.');
        self::assertSame($before, $this->textCount(), 'Nothing was written.');
    }

    public function testAKindInUseCannotBeDeleted(): void
    {
        $this->texts->write(TextStore::OWNER_GLOBAL, 0, 'qa_tok_kind', self::GERMAN, 'x');

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->db->executeStatement(
            'DELETE FROM lookups WHERE type_code = :type AND lookup_code = :code',
            ['type' => LookupCodeSql::TEXT_OWNER_KINDS, 'code' => TextStore::OWNER_GLOBAL],
        );
    }

    /** `IS_NULLABLE` of a column, or false when the table has no such column. */
    private function nullable(string $table, string $column): string|false
    {
        $value = $this->db->fetchOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => $table, 'column' => $column],
        );

        return $value === false ? false : self::coerceString($value);
    }

    /**
     * @return list<string>
     */
    private function coreCodes(string $typeCode): array
    {
        return array_map(
            static fn (mixed $code): string => is_string($code) ? $code : '',
            $this->db->fetchFirstColumn('SELECT lookup_code FROM lookups WHERE type_code = :type AND id_plugins IS NULL', ['type' => $typeCode]),
        );
    }

    private function textCount(): int
    {
        return self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM texts'));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sortedList(array $values): array
    {
        sort($values);

        return $values;
    }
}
