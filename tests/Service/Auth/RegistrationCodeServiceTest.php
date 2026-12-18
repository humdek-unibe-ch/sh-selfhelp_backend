<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Auth;

use App\Entity\Group;
use App\Entity\ValidationCode;
use App\Entity\ValidationCodeGroup;
use App\Service\Auth\RegistrationCodeService;
use App\Service\Revision\Kind\RegistrationCodeRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group as TestGroup;

/**
 * Integration coverage for {@see RegistrationCodeService} generation: configured
 * maximums, exact-count uniqueness, collision-safe accounting and the overall
 * available-code cap. All rows are qa-scoped and rolled back by DAMA.
 *
 * The generation path uses real SQL against the seeded schema (no mocks) so the
 * INSERT-IGNORE-with-pre-SELECT accounting is exercised exactly as in production.
 */
#[TestGroup('integration')]
final class RegistrationCodeServiceTest extends QaKernelTestCase
{
    private Group $qaGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->qaGroup = (new GroupFactory($this->em))->createGroup('qa_regcode_group');
    }

    public function testGenerateCreatesExactlyTheRequestedNumberOfUniqueCodes(): void
    {
        $service = $this->service(RegistrationCodeService::class);

        $result = $service->generate(25, [$this->qaGroupId()]);
        $codes = $result['codes'];

        self::assertCount(25, $codes, 'generate() must return exactly the requested number of codes.');

        $values = array_map(static fn (array $c): string => $c['code'], $codes);
        self::assertCount(25, array_unique($values), 'Every generated code must be unique.');

        foreach ($codes as $code) {
            self::assertSame($code['id'], $code['code'], 'Entity id mirrors the code value.');
            self::assertArrayNotHasKey('id_groups', $code, 'A code has no primary group column.');
            self::assertArrayNotHasKey('group_name', $code, 'A code reports group_names only.');
            self::assertSame([$this->qaGroupId()], $code['group_ids'], 'A single-group code reports exactly its one group id.');
            self::assertSame([$this->qaGroup->getName()], $code['group_names']);
            self::assertFalse($code['is_consumed'], 'A freshly generated code is not consumed.');
            self::assertNull($code['consumed_at']);
            self::assertNull($code['id_users'], 'A freshly generated code is not linked to a user.');
            self::assertNull($code['user_email']);
        }

        // Every returned code is actually persisted, unconsumed, in the group.
        foreach ($values as $value) {
            $row = $this->em->getRepository(ValidationCode::class)->find($value);
            self::assertInstanceOf(ValidationCode::class, $row, "Code {$value} must be persisted.");
            self::assertNull($row->getConsumed());

            $linked = $this->em->getConnection()->fetchFirstColumn(
                'SELECT id_groups FROM validation_code_groups WHERE code = :code',
                ['code' => $value]
            );
            self::assertSame([$this->qaGroupId()], array_map(static fn ($v): int => is_numeric($v) ? (int) $v : 0, $linked), "Code {$value} is linked to the group through validation_code_groups.");
        }
    }

    public function testGenerateRejectsCountAboveTheConfiguredRequestMaximum(): void
    {
        // requestMax = 5: the schema deliberately has no hardcoded maximum, the
        // service is the single source of truth (also surfaced as config.generate_max).
        $service = $this->codesWithLimits(10000, 5);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Count must be between 1 and 5.');

        $service->generate(6, [$this->qaGroupId()]);
    }

    public function testGenerateRejectsNonPositiveCount(): void
    {
        $service = $this->service(RegistrationCodeService::class);

        $this->expectException(\InvalidArgumentException::class);
        $service->generate(0, [$this->qaGroupId()]);
    }

    public function testGenerateRejectsUnknownGroup(): void
    {
        $service = $this->service(RegistrationCodeService::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Group not found.');

        $service->generate(1, [999_999_999]);
    }

    public function testGenerateRejectsAnEmptyGroupSelection(): void
    {
        $service = $this->service(RegistrationCodeService::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one group must be selected.');

        $service->generate(1, []);
    }

    public function testGenerateAssignsEverySelectedGroupToEachCode(): void
    {
        // Generating with several groups must link ALL of them via
        // validation_code_groups (the only link between a code and its groups),
        // so each code can enrol a user into every group.
        $groupB = (new GroupFactory($this->em))->createGroup('qa_regcode_group_b');
        $service = $this->service(RegistrationCodeService::class);

        $result = $service->generate(3, [$this->qaGroupId(), (int) $groupB->getId()]);
        $codes  = $result['codes'];

        self::assertCount(3, $codes);

        $expectedIds   = [$this->qaGroupId(), (int) $groupB->getId()];
        $expectedNames = [(string) $this->qaGroup->getName(), (string) $groupB->getName()];
        sort($expectedIds);

        foreach ($codes as $code) {
            self::assertArrayNotHasKey('id_groups', $code, 'A code has no primary group column.');
            self::assertArrayNotHasKey('group_name', $code, 'A code reports group_names only.');
            self::assertSame($expectedIds, $this->sortedInts($code['group_ids']), 'Every selected group id is reported.');
            self::assertEqualsCanonicalizing($expectedNames, $code['group_names'], 'Every selected group name is reported.');

            // The link rows are actually persisted for each code.
            $linked = $this->em->getConnection()->fetchFirstColumn(
                'SELECT id_groups FROM validation_code_groups WHERE code = :code ORDER BY id_groups',
                ['code' => $code['code']]
            );
            $linkedIds = array_map(static fn ($v): int => is_numeric($v) ? (int) $v : 0, $linked);
            self::assertSame($expectedIds, $linkedIds, 'validation_code_groups holds every selected group for the code.');
        }
    }

    public function testGenerateNeverReturnsOrDuplicatesAnExistingCode(): void
    {
        // Pre-seed a known code; generation must account for it (the pre-SELECT
        // branch) so it is never re-issued and the count stays exact.
        $existing = $this->seedCode('QAEXISTS1');

        $service = $this->service(RegistrationCodeService::class);
        $result = $service->generate(40, [$this->qaGroupId()]);
        $values = array_map(static fn (array $c): string => $c['code'], $result['codes']);

        self::assertCount(40, $values);
        self::assertCount(40, array_unique($values), 'No duplicates within a batch.');
        self::assertNotContains($existing, $values, 'A pre-existing code must never be re-issued.');

        // The pre-existing code is untouched (still unconsumed, still present).
        $row = $this->em->getRepository(ValidationCode::class)->find($existing);
        self::assertInstanceOf(ValidationCode::class, $row);
        self::assertNull($row->getConsumed());
    }

    public function testACodeOfAUserIsUsed(): void
    {
        $service = $this->service(RegistrationCodeService::class);
        $before = $service->getStats();
        $code = $this->seedCode('QAUSER01');
        $user = $this->em->getRepository(\App\Entity\User::class)->findOneBy(['email' => 'qa.admin@tpfwb.test']);
        self::assertInstanceOf(\App\Entity\User::class, $user);
        $entity = $this->em->getRepository(ValidationCode::class)->find($code);
        self::assertInstanceOf(ValidationCode::class, $entity);
        $entity->setUser($user);
        $this->em->flush();

        $available = $service->getAll(['status' => 'available'], 1, 100);
        $availableCodes = array_map(static fn (array $row): string => $row['code'], $available['codes']);
        self::assertNotContains($code, $availableCodes);

        $used = $service->getAll(['status' => 'used'], 1, 100);
        $usedRow = null;
        foreach ($used['codes'] as $row) {
            if ($row['code'] === $code) {
                $usedRow = $row;
                break;
            }
        }
        self::assertNotNull($usedRow);
        self::assertTrue($usedRow['is_consumed']);

        $after = $service->getStats();
        self::assertSame($before['available'], $after['available']);
        self::assertSame($before['used'] + 1, $after['used']);
    }

    public function testGenerateRespectsTheOverallAvailableCodeCap(): void
    {
        $available = $this->availableCodeCount();

        // totalMax equal to the current available count => zero headroom, so any
        // generation must be refused without inserting a row.
        $service = $this->codesWithLimits($available, 10000);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('table limit');

        $service->generate(1, [$this->qaGroupId()]);
    }

    private function codesWithLimits(int $totalMax, int $requestMax): RegistrationCodeService
    {
        return new RegistrationCodeService(
            $this->em,
            new \Symfony\Component\Clock\NativeClock(),
            $this->service(RevisionRecorder::class),
            $this->service(RegistrationCodeRevisionAdapter::class),
            $this->service(RevisionHistoryService::class),
            $totalMax,
            $requestMax,
        );
    }

    private function qaGroupId(): int
    {
        return (int) $this->qaGroup->getId();
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function sortedInts(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private function availableCodeCount(): int
    {
        $raw = $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM validation_codes WHERE consumed IS NULL AND id_users IS NULL');

        return is_numeric($raw) ? (int) $raw : 0;
    }

    private function seedCode(string $code): string
    {
        $entity = new ValidationCode(new \DateTimeImmutable('now'));
        $entity->setCode($code);
        $this->em->persist($entity);

        $link = new ValidationCodeGroup();
        $link->setCode($entity);
        $link->setGroup($this->qaGroup);
        $this->em->persist($link);
        $this->em->flush();

        return $code;
    }
}
