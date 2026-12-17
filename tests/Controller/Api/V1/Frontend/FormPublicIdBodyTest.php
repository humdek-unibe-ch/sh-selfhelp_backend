<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Form write bodies name records and participants by public id (D313).
 *
 * @phpstan-type World array{page: Page, form: Section, input: string, key: string, interviewer: User, inside: User}
 */
#[PhpUnitGroup('security')]
#[PhpUnitGroup('form-list')]
final class FormPublicIdBodyTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const SUBMIT = '/cms-api/v1/forms/submit';
    private const UPDATE = '/cms-api/v1/forms/update';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testUpdateByPublicId(): void
    {
        $world = $this->world('qa_pbody_upd');
        $token = $this->tokenOf($world['interviewer']);
        $created = $this->assertEnvelopeSuccess($this->submit($token, $world, 'first'));
        $publicId = $created['record_id'] ?? null;
        self::assertIsString($publicId);
        $internalId = $this->internalId($publicId);
        $version = self::coerceInt($this->db->fetchOne('SELECT version FROM data_rows WHERE id = :id', ['id' => $internalId]));

        $updated = $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => [$world['input'] => 'second'],
            'update_based_on' => ['record_id' => $publicId],
            'expected_version' => $version,
        ], $token);
        $this->assertEnvelopeSuccess($updated);
        self::assertSame('second', $this->cellValue($internalId, $world['key']));
    }

    public function testUpdateByIntegerIs400(): void
    {
        $world = $this->world('qa_pbody_int');
        $token = $this->tokenOf($world['interviewer']);
        $created = $this->assertEnvelopeSuccess($this->submit($token, $world, 'first'));
        $publicId = $created['record_id'] ?? null;
        self::assertIsString($publicId);
        $internalId = $this->internalId($publicId);
        $version = self::coerceInt($this->db->fetchOne('SELECT version FROM data_rows WHERE id = :id', ['id' => $internalId]));

        $envelope = $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => [$world['input'] => 'second'],
            'update_based_on' => ['record_id' => $internalId],
            'expected_version' => $version,
        ], $token);
        $this->assertEnvelope400($envelope);
        self::assertSame('request_invalid', $envelope['error'] ?? null);
    }

    public function testOnBehalfOfUserIdIs400(): void
    {
        $world = $this->world('qa_pbody_old');
        $token = $this->tokenOf($world['interviewer']);
        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => [$world['input'] => 'for them'],
            'on_behalf_of_user_id' => (int) $world['inside']->getId(),
        ], $token);
        $this->assertEnvelope400($envelope);
        self::assertSame('request_invalid', $envelope['error'] ?? null);
    }

    public function testOnBehalfOfPublicIdWrites(): void
    {
        $world = $this->world('qa_pbody_ob');
        $token = $this->tokenOf($world['interviewer']);
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => [$world['input'] => 'for them'],
            'on_behalf_of' => $world['inside']->getPublicId(),
        ], $token));
        $recordId = $created['record_id'] ?? null;
        self::assertIsString($recordId);
        self::assertTrue(PublicId::isValid($recordId));
        $internalId = $this->internalId($recordId);
        $owner = $this->db->fetchOne('SELECT id_users FROM data_rows WHERE id = :id', ['id' => $internalId]);
        self::assertSame((int) $world['inside']->getId(), self::coerceInt($owner));
    }

    /**
     * @return World
     */
    private function world(string $prefix): array
    {
        [$page, $form] = $this->pages->createFormPage($prefix, openAccess: false);
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);
        $this->pages->grantGroupAcl($page, $subject);
        $this->pages->setSectionField($form, 'allow_on_behalf', '1');

        $groups = new GroupFactory($this->em);
        $managed = $groups->createGroup($prefix . '_managed');
        $roles = new RoleFactory($this->em);
        $role = $roles->createRole($prefix . '_interviewer');
        $roles->grantPermission($role, 'form.on_behalf');
        $grants = new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
        $grants->grantGroupAccess($role, (int) $managed->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

        $users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $interviewer = $users->createUser('qa.pbody.' . $prefix . '.interviewer@tpfwb.test', 'QA interviewer', [$subject], [$role]);
        $inside = $users->createUser('qa.pbody.' . $prefix . '.inside@tpfwb.test', 'QA inside', [$managed]);
        $grants->assignRoleToUser($interviewer, $role);

        return [
            'page' => $page,
            'form' => $form,
            'input' => 'qa_answer',
            'key' => 'qa_answer',
            'interviewer' => $interviewer,
            'inside' => $inside,
        ];
    }

    /**
     * @param World $world
     * @return array<string, mixed>
     */
    private function submit(string $token, array $world, string $value): array
    {
        return $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['form']->getId(),
            'form_data' => [$world['input'] => $value],
        ], $token);
    }

    private function tokenOf(User $user): string
    {
        return $this->loginAs((string) $user->getEmail());
    }

    private function internalId(string $publicId): int
    {
        return self::coerceInt($this->db->fetchOne('SELECT id FROM data_rows WHERE public_id = :p', ['p' => $publicId]));
    }

    private function cellValue(int $recordId, string $fieldKey): ?string
    {
        $value = $this->db->fetchOne(
            'SELECT c.value FROM data_cells c JOIN data_cols col ON col.id = c.id_data_cols WHERE c.id_data_rows = :row AND col.field_key = :key AND c.id_languages IS NULL',
            ['row' => $recordId, 'key' => $fieldKey],
        );

        return $value === false ? null : self::coerceString($value);
    }
}
